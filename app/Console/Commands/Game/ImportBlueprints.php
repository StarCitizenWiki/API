<?php

declare(strict_types=1);

namespace App\Console\Commands\Game;

use App\Models\Game\Blueprint;
use App\Models\Game\BlueprintData;
use App\Models\Game\Commodity\Commodity;
use App\Services\Game\SlugService;
use App\Support\Filters\FilterCache;
use App\Support\Game\ImportPivotSync;
use App\Traits\PromptsForGameVersion;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ImportBlueprints extends Command implements PromptsForMissingInput
{
    use PromptsForGameVersion;

    /**
     * @var string
     */
    protected $signature = 'game:import-blueprints {version : Game version code to import} {--path=blueprints.json : Relative path to the blueprints JSON file on the scunpacked disk}';

    /**
     * @var string
     */
    protected $description = 'Import game blueprints for a specific game version';

    public function handle(): int
    {
        $path = (string) $this->option('path');

        $gameVersion = $this->resolveGameVersionFromOptionOrArgument();

        if ($gameVersion === null) {
            return self::FAILURE;
        }

        $payload = $this->readScunpackedJson($gameVersion, $path);

        if ($payload === null) {
            return self::FAILURE;
        }

        $imported = $created = $skipped = 0;
        $commodityIds = Commodity::query()->pluck('id', 'uuid')->all();

        foreach ($payload as $blueprint) {
            if (! is_array($blueprint) || ! $this->isValidBlueprintPayload($blueprint)) {
                $skipped++;

                continue;
            }

            $created += (int) DB::transaction(fn (): bool => $this->importBlueprint($blueprint, $gameVersion->id, $commodityIds));
            $imported++;
        }

        FilterCache::bust(FilterCache::NAMESPACE_BLUEPRINTS);

        $this->info(sprintf(
            'Imported %d blueprints for version %s (%d new identities, %d existing identities). Skipped %d invalid.',
            $imported,
            $gameVersion->code,
            $created,
            $imported - $created,
            $skipped,
        ));

        return self::SUCCESS;
    }

    private function importBlueprint(array $payload, int $versionId, array $commodityIds): bool
    {
        $blueprint = Blueprint::query()->lockForUpdate()->firstOrCreate(['uuid' => (string) $payload['UUID']]);
        if ($blueprint->slug === null) {
            app(SlugService::class)->assignUniqueSlug($blueprint, $this->slugName($payload), "blueprint-{$blueprint->id}");
        }

        $ingredientUuids = $this->extractIngredientResourceTypeUuids($payload);
        $data = BlueprintData::query()->updateOrCreate(
            ['blueprint_id' => $blueprint->id, 'game_version_id' => $versionId],
            [
                'key' => (string) $payload['Key'],
                'category_uuid' => (string) $payload['CategoryUUID'],
                'output_item_uuid' => (string) Arr::get($payload, 'Output.UUID'),
                'output_name' => Arr::get($payload, 'Output.Name'),
                'output_class' => Arr::get($payload, 'Output.Class'),
                'craft_time_seconds' => $this->extractCraftTimeSeconds($payload),
                'is_available_by_default' => (bool) Arr::get($payload, 'Availability.Default', false),
                'ingredient_resource_type_uuids' => $ingredientUuids,
                'data' => $payload,
            ],
        );

        $this->replaceResourceLinks($data, $this->ingredientIds($ingredientUuids, $commodityIds), $this->returnQuantities($payload, $commodityIds));

        return $blueprint->wasRecentlyCreated;
    }

    private function slugName(array $payload): string
    {
        $outputName = Arr::get($payload, 'Output.Name');

        return ($outputName !== '' ? $outputName : null) ?? $payload['Key'];
    }

    private function isValidBlueprintPayload(array $blueprintPayload): bool
    {
        return ($blueprintPayload['UUID'] ?? null) !== null
            && ($blueprintPayload['Key'] ?? null) !== null
            && ($blueprintPayload['CategoryUUID'] ?? null) !== null
            && Arr::get($blueprintPayload, 'Output.UUID') !== null;
    }

    private function extractCraftTimeSeconds(array $blueprintPayload): ?int
    {
        $craftTimeSeconds = Arr::get($blueprintPayload, 'Tiers.0.CraftTimeSeconds');

        return is_numeric($craftTimeSeconds) ? (int) $craftTimeSeconds : null;
    }

    /**
     * @return array<int, string>
     */
    private function extractIngredientResourceTypeUuids(array $blueprintPayload): array
    {
        $uuids = [];

        foreach ($blueprintPayload['Tiers'] ?? [] as $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $this->collectIngredientResourceTypeUuids($tier['Requirements'] ?? null, $uuids);
        }

        return array_values(array_keys($uuids));
    }

    /**
     * @param  array<string, bool>  $uuids
     */
    private function collectIngredientResourceTypeUuids(mixed $node, array &$uuids): void
    {
        if (! is_array($node)) {
            return;
        }

        if (($node['Kind'] ?? null) === 'resource') {
            $uuid = $node['UUID'] ?? null;

            if ($uuid !== null) {
                $uuids[$uuid] = true;
            }

            return;
        }

        foreach ($node['Children'] ?? [] as $child) {
            $this->collectIngredientResourceTypeUuids($child, $uuids);
        }
    }

    private function ingredientIds(array $uuids, array $commodityIds): array
    {
        $ids = [];
        foreach ($uuids as $uuid) {
            if (isset($commodityIds[$uuid])) {
                $ids[] = $commodityIds[$uuid];
            } else {
                $this->warn(sprintf('Skipping unknown ingredient resource type UUID: %s', $uuid));
            }
        }

        return $ids;
    }

    private function returnQuantities(array $payload, array $commodityIds): array
    {
        $returns = Arr::get($payload, 'Dismantle.Returns', []);
        $quantities = [];

        foreach (is_array($returns) ? $returns : [] as $return) {
            $uuid = $return['UUID'] ?? null;
            if (($return['Kind'] ?? null) !== 'resource' || $uuid === null) {
                continue;
            }

            if (isset($commodityIds[$uuid])) {
                $quantities[$commodityIds[$uuid]] = (float) ($return['QuantityScu'] ?? 0);
            } else {
                $this->warn(sprintf('Skipping unknown dismantle return resource type UUID: %s', $uuid));
            }
        }

        return $quantities;
    }

    private function replaceResourceLinks(BlueprintData $data, array $ingredients, array $returns): void
    {
        $ingredientRows = $returnRows = [];
        foreach ($ingredients as $resourceId) {
            $ingredientRows[] = ['blueprint_data_id' => $data->id, 'resource_type_id' => $resourceId];
        }
        foreach ($returns as $resourceId => $quantity) {
            $returnRows[] = ['blueprint_data_id' => $data->id, 'resource_type_id' => $resourceId, 'quantity_scu' => $quantity];
        }

        ImportPivotSync::replaceForParents($data->ingredients(), [$data->id], $ingredientRows);
        ImportPivotSync::replaceForParents($data->dismantleReturns(), [$data->id], $returnRows);
    }
}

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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportBlueprints extends Command implements PromptsForMissingInput
{
    use PromptsForGameVersion;

    private const int CHUNK_SIZE = 250;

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

        foreach (array_chunk($payload, self::CHUNK_SIZE) as $chunk) {
            try {
                [$batchImported, $batchCreated, $batchSkipped] = DB::transaction(
                    fn (): array => $this->importChunk($chunk, $gameVersion->id, $commodityIds),
                );
            } catch (UniqueConstraintViolationException) {
                [$batchImported, $batchCreated, $batchSkipped] = DB::transaction(
                    fn (): array => $this->importChunk($chunk, $gameVersion->id, $commodityIds, batchIdentities: false),
                );
            }
            $imported += $batchImported;
            $created += $batchCreated;
            $skipped += $batchSkipped;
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

    /** @return array{int, int, int} */
    private function importChunk(array $chunk, int $versionId, array $commodityIds, bool $batchIdentities = true): array
    {
        $payloads = array_filter($chunk, fn (mixed $payload): bool => is_array($payload) && $this->isValidBlueprintPayload($payload));
        $imported = count($payloads);
        $skipped = count($chunk) - $imported;
        if ($payloads === []) {
            return [0, 0, $skipped];
        }

        [$blueprints, $created] = $batchIdentities ? $this->prepareIdentities($payloads) : [null, 0];
        $rowsByBlueprintId = $ingredients = $returns = [];
        $slugService = app(SlugService::class);
        $now = now();

        foreach ($payloads as $payload) {
            $blueprint = $blueprints[$payload['UUID']] ?? Blueprint::query()->firstOrCreate(['uuid' => (string) $payload['UUID']]);
            $created += (int) $blueprint->wasRecentlyCreated;
            $outputName = Arr::get($payload, 'Output.Name');

            if ($blueprint->slug === null) {
                $slugService->assignUniqueSlug($blueprint, $this->slugName($payload), "blueprint-{$blueprint->id}");
            }

            $ingredientUuids = $this->extractIngredientResourceTypeUuids($payload);
            $id = $blueprint->id;
            $rowsByBlueprintId[$id] = [
                'blueprint_id' => $id,
                'game_version_id' => $versionId,
                'key' => (string) $payload['Key'],
                'category_uuid' => (string) $payload['CategoryUUID'],
                'output_item_uuid' => (string) Arr::get($payload, 'Output.UUID'),
                'output_name' => $outputName,
                'output_class' => Arr::get($payload, 'Output.Class'),
                'craft_time_seconds' => $this->extractCraftTimeSeconds($payload),
                'is_available_by_default' => (bool) Arr::get($payload, 'Availability.Default', false),
                'ingredient_resource_type_uuids' => json_encode($ingredientUuids, JSON_THROW_ON_ERROR),
                'data' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $ingredients[$id] = $this->ingredientIds($ingredientUuids, $commodityIds);
            $returns[$id] = $this->returnQuantities($payload, $commodityIds);
        }

        if ($rowsByBlueprintId !== []) {
            $updateColumns = array_diff(array_keys(reset($rowsByBlueprintId)), ['blueprint_id', 'game_version_id', 'created_at']);
            BlueprintData::query()->upsert(array_values($rowsByBlueprintId), ['blueprint_id', 'game_version_id'], array_values($updateColumns));

            $dataIds = BlueprintData::query()
                ->where('game_version_id', $versionId)
                ->whereIn('blueprint_id', array_keys($rowsByBlueprintId))
                ->pluck('id', 'blueprint_id');
            $this->replaceResourceLinks($dataIds->all(), $ingredients, $returns);
        }

        return [$imported, $created, $skipped];
    }

    /** @return array{Collection<string, Blueprint>|null, int} */
    private function prepareIdentities(array $payloads): array
    {
        $firstByUuid = [];
        foreach ($payloads as $payload) {
            $uuid = $payload['UUID'];
            if (! is_string($uuid) || ! Str::isUuid($uuid) || strtolower($uuid) !== $uuid) {
                return [null, 0];
            }
            $firstByUuid[$uuid] ??= $payload;
        }

        $lockByUuid = static fn (array $keys) => Blueprint::query()
            ->whereIn('uuid', $keys)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'uuid', 'slug'])
            ->keyBy('uuid');

        $uuids = array_keys($firstByUuid);
        $blueprints = $lockByUuid($uuids);
        $missing = array_values(array_diff($uuids, $blueprints->keys()->all()));
        $created = 0;
        if ($missing !== []) {
            $now = now();
            $created = Blueprint::query()->insertOrIgnore(array_map(
                static fn (string $uuid): array => ['uuid' => $uuid, 'created_at' => $now, 'updated_at' => $now],
                $missing,
            ));
            $blueprints = $blueprints->union($lockByUuid($missing));
        }

        $claims = $byId = [];
        foreach ($firstByUuid as $uuid => $payload) {
            $blueprint = $blueprints[$uuid];
            if ($blueprint->slug === null) {
                $base = Str::slug($this->slugName($payload));
                $fallback = "blueprint-{$blueprint->id}";
                $claims[$blueprint->id] = ['base' => $base === '' ? $fallback : $base, 'fallback' => $fallback];
                $byId[$blueprint->id] = $blueprint;
            }
        }

        $slugs = app(SlugService::class)->planClaimsInOrder(Blueprint::class, $claims);
        if ($slugs !== null && $slugs !== []) {
            asort($slugs, SORT_STRING);
            $rows = [];
            foreach ($slugs as $id => $slug) {
                $byId[$id]->slug = $slug;
                $rows[] = ['id' => $id, 'uuid' => $byId[$id]->uuid, 'slug' => $slug];
            }
            Blueprint::query()->upsert($rows, ['id'], ['slug', 'updated_at']);
        }

        return [$blueprints, $created];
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

    private function replaceResourceLinks(array $dataIds, array $ingredients, array $returns): void
    {
        $ingredientRows = $returnRows = [];
        foreach ($dataIds as $blueprintId => $dataId) {
            foreach ($ingredients[$blueprintId] as $resourceId) {
                $ingredientRows[] = ['blueprint_data_id' => $dataId, 'resource_type_id' => $resourceId];
            }
            foreach ($returns[$blueprintId] as $resourceId => $quantity) {
                $returnRows[] = ['blueprint_data_id' => $dataId, 'resource_type_id' => $resourceId, 'quantity_scu' => $quantity];
            }
        }

        $blueprint = new BlueprintData;
        ImportPivotSync::replaceForParents($blueprint->ingredients(), array_values($dataIds), $ingredientRows);
        ImportPivotSync::replaceForParents($blueprint->dismantleReturns(), array_values($dataIds), $returnRows);
    }
}

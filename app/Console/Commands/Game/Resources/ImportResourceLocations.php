<?php

declare(strict_types=1);

namespace App\Console\Commands\Game\Resources;

use App\Enums\Game\ResourceKind;
use App\Models\Game\Commodity\Commodity;
use App\Models\Game\Resource\ResourceData;
use App\Models\Game\Resource\ResourceLocation;
use App\Models\Game\Resource\ResourceProvider;
use App\Models\Game\StarmapLocationData;
use App\Support\Filters\FilterCache;
use App\Support\Game\MiningGroups;
use App\Traits\PromptsForGameVersion;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ImportResourceLocations extends Command implements PromptsForMissingInput
{
    use PromptsForGameVersion;

    private const array LOCATION_MATCH_COLUMNS = [
        'resource_data_id', 'resource_provider_id', 'group_name', 'relative_probability',
        'commodity_id', 'quality_min', 'quality_max', 'min_percentage', 'max_percentage',
    ];

    protected $signature = 'game:import-resource-locations {version : Game version code to import} {--path=resources/locations.json : Relative path to the locations JSON file on the scunpacked disk}';

    protected $description = 'Import game resource locations for a specific game version';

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

        $resourceDataLookup = $this->buildResourceDataLookup($gameVersion->id);
        $starmapLookup = $this->buildStarmapLookup($gameVersion->id);
        $commodityLookup = $this->buildCommodityLookup();

        $imported = 0;
        $skipped = 0;
        $skippedResources = 0;

        $providerPlacements = [];
        $locationPlacements = [];

        foreach ($payload as $provider) {
            if (! is_array($provider)) {
                $skipped++;

                continue;
            }

            $locations = $provider['Locations'] ?? [];

            if (! is_array($locations)) {
                continue;
            }

            $areas = $provider['Areas'] ?? [];

            if (! is_array($areas)) {
                $areas = [];
            }

            $groups = $provider['Groups'] ?? [];

            if (! is_array($groups)) {
                continue;
            }

            $starmapLocationDataIds = [];

            foreach ($locations as $location) {
                if (! is_array($location)) {
                    continue;
                }

                $objectUuid = $location['Object'] ?? null;

                if ($objectUuid !== null) {
                    $starmapDataId = $starmapLookup->get($objectUuid);

                    if ($starmapDataId !== null) {
                        $starmapLocationDataIds[] = $starmapDataId;
                    }
                }
            }

            $starmapLocationDataIds = array_values(array_unique($starmapLocationDataIds));

            $areaData = $this->buildAreaData($areas);

            $providerName = $provider['Provider']['Name'] ?? null;

            $resourceProvider = ResourceProvider::query()->updateOrCreate(
                [
                    'game_version_id' => $gameVersion->id,
                    'provider_name' => $providerName,
                ],
                [
                    'areas' => $areaData,
                ],
            );

            if ($starmapLocationDataIds !== []) {
                $providerPlacements[$resourceProvider->id] = array_values(array_unique(array_merge(
                    $providerPlacements[$resourceProvider->id] ?? [],
                    $starmapLocationDataIds,
                )));
            }

            [$locationIds, $unresolved] = $this->importProviderLocations($resourceProvider->id, $groups, $locations, $resourceDataLookup, $commodityLookup);
            $imported += count($locationIds);
            $skippedResources += $unresolved;
            if ($starmapLocationDataIds !== []) {
                foreach (array_unique($locationIds) as $id) {
                    $locationPlacements[$id] = array_values(array_unique(array_merge(
                        $locationPlacements[$id] ?? [],
                        $starmapLocationDataIds,
                    )));
                }
            }
        }

        DB::transaction(function () use ($gameVersion, $providerPlacements, $locationPlacements): void {
            $this->cleanPivotTables($gameVersion->id);
            $this->insertPlacements(new ResourceProvider()->starmapLocationData(), $providerPlacements);
            $this->insertPlacements(new ResourceLocation()->starmapLocationData(), $locationPlacements);
        });

        FilterCache::bust(FilterCache::NAMESPACE_COMMODITIES);

        $this->info(sprintf(
            'Imported %d resource locations for version %s. Synced %d provider placements, %d location placements. Skipped %d invalid providers, %d unresolved resource UUIDs.',
            $imported,
            $gameVersion->code,
            count($providerPlacements),
            count($locationPlacements),
            $skipped,
            $skippedResources,
        ));

        return self::SUCCESS;
    }

    /** @return array{list<int>, int} */
    private function importProviderLocations(int $providerId, array $groups, array $locations, Collection $resourceDataLookup, Collection $commodityLookup): array
    {
        $skipped = 0;
        $ids = [];
        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            $groupName = $this->normalizeGroupName($group['GroupName'] ?? 'Unknown');
            $groupProbability = round((float) ($group['GroupProbability'] ?? 0), 6);
            $deposits = $group['Deposits'] ?? [];
            if (! is_array($deposits)) {
                continue;
            }

            foreach ($deposits as $deposit) {
                if (! is_array($deposit)) {
                    continue;
                }

                $resourceDataId = $this->resolveResourceDataId($deposit, $resourceDataLookup);
                if ($resourceDataId === null) {
                    $skipped++;

                    continue;
                }

                $rows = $this->buildLocationRows($resourceDataId, $providerId, $groupName, $groupProbability, $deposit, $locations, $commodityLookup);
                foreach ($rows as $row) {
                    $ids[] = ResourceLocation::query()->updateOrCreate(Arr::only($row, self::LOCATION_MATCH_COLUMNS), $row)->id;
                }
            }
        }

        return [$ids, $skipped];
    }

    /** @param array<int, list<int>> $placements */
    private function insertPlacements(BelongsToMany $relation, array $placements): void
    {
        $pivot = $relation->newPivot();
        $ownerColumn = $relation->getForeignPivotKeyName();
        $rows = [];
        foreach ($placements as $ownerId => $starmapIds) {
            foreach ($starmapIds as $starmapId) {
                $rows[] = [$ownerColumn => $ownerId, 'starmap_location_data_id' => $starmapId];

                if (count($rows) === 1000) {
                    $pivot->newQuery()->insert($rows);
                    $rows = [];
                }
            }
        }

        if ($rows !== []) {
            $pivot->newQuery()->insert($rows);
        }
    }

    private function cleanPivotTables(int $gameVersionId): void
    {
        $providerIds = ResourceProvider::query()
            ->where('game_version_id', $gameVersionId)
            ->pluck('id');

        if ($providerIds->isEmpty()) {
            return;
        }

        new ResourceProvider()->starmapLocationData()->newPivot()->newQuery()
            ->whereIn('resource_provider_id', $providerIds)
            ->delete();

        $locationIds = ResourceLocation::query()
            ->whereIn('resource_provider_id', $providerIds)
            ->pluck('id');

        if ($locationIds->isNotEmpty()) {
            new ResourceLocation()->starmapLocationData()->newPivot()->newQuery()
                ->whereIn('resource_location_id', $locationIds)
                ->delete();
        }
    }

    /**
     * @return Collection<string, int>
     */
    private function buildResourceDataLookup(int $gameVersionId): Collection
    {
        return ResourceData::query()
            ->join('game_resources', 'game_resources.id', '=', 'game_resource_data.resource_id')
            ->where('game_resource_data.game_version_id', $gameVersionId)
            ->pluck('game_resource_data.id', 'game_resources.uuid');
    }

    /**
     * @return Collection<string, int>
     */
    private function buildStarmapLookup(int $gameVersionId): Collection
    {
        return StarmapLocationData::query()
            ->join('game_starmap_locations', 'game_starmap_locations.id', '=', 'game_starmap_location_data.starmap_location_id')
            ->where('game_starmap_location_data.game_version_id', $gameVersionId)
            ->pluck('game_starmap_location_data.id', 'game_starmap_locations.uuid');
    }

    private function resolveResourceDataId(array $deposit, Collection $lookup): ?int
    {
        $resourceUuid = $deposit['ResourceUUID'] ?? null;

        if ($resourceUuid === null) {
            return null;
        }

        return $lookup->get($resourceUuid);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildLocationRows(
        int $resourceDataId,
        int $resourceProviderId,
        string $groupName,
        float $groupProbability,
        array $deposit,
        array $locations,
        Collection $commodityLookup,
    ): array {
        $relativeProbability = round((float) ($deposit['RelativeProbability'] ?? 0), 10);
        $resourceKind = ResourceKind::fromGroupName($groupName);
        $commodityKey = $deposit['ResourceKey'] ?? null;
        $locationData = [
            'locations' => collect($locations)->map(fn (array $loc): array => [
                'key' => $loc['Key'] ?? null,
                'object_uuid' => $loc['Object'] ?? null,
                'location_uuid' => $loc['Location'] ?? null,
                'tag' => $loc['Tag'] ?? null,
                'match_strategy' => $loc['MatchStrategy'] ?? null,
                'system' => $loc['System'] ?? null,
                'name' => $loc['Name'] ?? null,
                'type' => $loc['Type'] ?? null,
            ])->all(),
            'clustering' => $deposit['Clustering'] ?? null,
            'harvestable_setup' => $deposit['HarvestableSetup'] ?? null,
        ];

        $qualities = $deposit['ResourceQualities'] ?? null;

        if (is_array($qualities) && $qualities !== []) {
            return $this->explodeQualityRows(
                $resourceDataId,
                $resourceProviderId,
                $groupName,
                $groupProbability,
                $relativeProbability,
                $resourceKind,
                $commodityKey,
                $qualities,
                $locationData,
                $commodityLookup,
            );
        }

        return [[
            'resource_data_id' => $resourceDataId,
            'resource_provider_id' => $resourceProviderId,
            'group_name' => $groupName,
            'group_probability' => $groupProbability,
            'relative_probability' => $relativeProbability,
            'resource_kind' => $resourceKind,
            'commodity_id' => $commodityLookup->get($commodityKey),
            'quality_min' => null,
            'quality_max' => null,
            'quality_mean' => null,
            'quality_stddev' => null,
            'min_percentage' => null,
            'max_percentage' => null,
            'data' => $locationData,
        ]];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function explodeQualityRows(
        int $resourceDataId,
        int $resourceProviderId,
        string $groupName,
        float $groupProbability,
        float $relativeProbability,
        ResourceKind $resourceKind,
        ?string $commodityKey,
        array $qualities,
        array $locationData,
        Collection $commodityLookup,
    ): array {
        $rows = [];

        foreach ($qualities as $quality) {
            if (! is_array($quality)) {
                continue;
            }

            $qualityRange = $quality['QualityRange'] ?? $quality;

            $qualityCommodityKey = $quality['ResourceKey'] ?? $commodityKey;

            $rows[] = [
                'resource_data_id' => $resourceDataId,
                'resource_provider_id' => $resourceProviderId,
                'group_name' => $groupName,
                'group_probability' => $groupProbability,
                'relative_probability' => $relativeProbability,
                'resource_kind' => $resourceKind,
                'commodity_id' => $commodityLookup->get($qualityCommodityKey),
                'quality_min' => isset($qualityRange['Min']) && is_numeric($qualityRange['Min']) ? (int) $qualityRange['Min'] : null,
                'quality_max' => isset($qualityRange['Max']) && is_numeric($qualityRange['Max']) ? (int) $qualityRange['Max'] : null,
                'quality_mean' => isset($qualityRange['Mean']) && is_numeric($qualityRange['Mean']) ? (int) $qualityRange['Mean'] : null,
                'quality_stddev' => isset($qualityRange['Stddev']) && is_numeric($qualityRange['Stddev']) ? (int) $qualityRange['Stddev'] : null,
                'min_percentage' => isset($quality['MinPercentage']) && is_numeric($quality['MinPercentage']) ? round((float) $quality['MinPercentage'], 4) : null,
                'max_percentage' => isset($quality['MaxPercentage']) && is_numeric($quality['MaxPercentage']) ? round((float) $quality['MaxPercentage'], 4) : null,
                'data' => array_merge($locationData, array_filter([
                    'quality_quantization' => isset($quality['QualityQuantization']) && is_array($quality['QualityQuantization']) && $quality['QualityQuantization'] !== []
                        ? array_map(static fn (int $v): int => $v, $quality['QualityQuantization'])
                        : null,
                ])),
            ];
        }

        return $rows;
    }

    private function buildCommodityLookup(): Collection
    {
        return Commodity::query()->pluck('id', 'key');
    }

    /**
     * @return array<int, mixed>|null
     */
    private function buildAreaData(array $areas): ?array
    {
        if ($areas === []) {
            return null;
        }

        $data = [];

        foreach ($areas as $area) {
            if (! is_array($area)) {
                continue;
            }

            $modifiers = $area['Modifiers'] ?? [];

            $data[] = [
                'name' => (string) ($area['Name'] ?? ''),
                'global_modifier' => isset($area['GlobalModifier']) && is_numeric($area['GlobalModifier'])
                    ? (float) $area['GlobalModifier']
                    : null,
                'modifiers' => is_array($modifiers) ? collect($modifiers)->map(static fn (array $m): array => [
                    'modifier' => (int) ($m['Modifier'] ?? 0),
                    'resource_uuid' => $m['ResourceUUID'] ?? null,
                    'group_name' => $m['GroupName'] ?? null,
                ])->all() : [],
            ];
        }

        return $data === [] ? null : $data;
    }

    private function normalizeGroupName(string $groupName): string
    {
        return match ($groupName) {
            'FPS mineables' => 'FPS_Mineables',
            default => MiningGroups::TYPO_ALIASES[$groupName] ?? $groupName,
        };
    }
}

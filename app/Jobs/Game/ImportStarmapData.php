<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Models\Game\EntityTag;
use App\Models\Game\StarmapAmenity;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use App\Support\Filters\FilterCache;
use App\Support\Game\ImportPivotSync;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;

class ImportStarmapData implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly int $gameVersionId,
        private readonly string $path = 'starmap.json',
        private readonly string $diskName = 'scunpacked',
    ) {}

    /**
     * @throws JsonException
     */
    public function handle(): void
    {
        $contents = Storage::disk($this->diskName)->get($this->path);
        $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $entries = is_array($payload) ? $payload : [];

        if ($entries === []) {
            return;
        }

        $entityTagMap = EntityTag::query()->pluck('id', 'uuid')->toArray();

        $validEntries = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && ($entry['UUID'] ?? null) !== null) {
                $validEntries[(string) $entry['UUID']] = $entry;
            }
        }

        if ($validEntries === []) {
            return;
        }

        $uuids = array_keys($validEntries);

        $identities = StarmapLocation::query()->get(['id', 'uuid', 'slug'])->keyBy('id');
        $slugsAcrossVersions = $identities->pluck('slug', 'uuid')->all();
        $usedSlugs = array_fill_keys(array_filter(
            $slugsAcrossVersions,
            static fn (?string $slug, string $uuid): bool => $slug !== null && ($slug !== '' || ! isset($validEntries[$uuid])),
            ARRAY_FILTER_USE_BOTH,
        ), true);

        $slugMap = [];
        $suffixes = [];

        foreach ($validEntries as $uuid => $entry) {
            $preserved = $slugsAcrossVersions[$uuid] ?? null;

            if ($preserved !== null && $preserved !== '') {
                $slugMap[$uuid] = $preserved;

                continue;
            }

            $base = Str::slug($this->extractName($entry));
            $slug = $base;
            $suffix = $suffixes[$base] ?? 2;
            while (isset($usedSlugs[$slug])) {
                $slug = $base.'-'.$suffix++;
            }

            $suffixes[$base] = $suffix;
            $usedSlugs[$slug] = true;
            $slugMap[$uuid] = $slug;
        }

        StarmapLocation::upsert(
            array_map(fn (string $uuid): array => [
                'uuid' => $uuid,
                'slug' => $slugMap[$uuid],
            ], $uuids),
            ['uuid'],
            ['slug'],
        );

        $locationIdMap = StarmapLocation::query()
            ->whereIn('uuid', $uuids)
            ->pluck('id', 'uuid')
            ->toArray();

        foreach ($locationIdMap as $uuid => $id) {
            $identities[$id] = new StarmapLocation(['uuid' => $uuid, 'slug' => $slugMap[$uuid]]);
        }

        $locationDataRows = [];
        $amenityEntries = [];
        $entryAmenityUuids = [];
        $now = now();

        foreach ($validEntries as $uuid => $entry) {
            $name = $this->extractName($entry);

            $hierarchyTagUuid = Arr::get($entry, 'LocationHierarchyTag.UUID');

            $locationDataRows[$uuid] = [
                'starmap_location_id' => $locationIdMap[$uuid],
                'game_version_id' => $this->gameVersionId,
                'parent_data_id' => null,
                'star_data_id' => null,
                'location_hierarchy_entity_tag_id' => $hierarchyTagUuid !== null ? ($entityTagMap[$hierarchyTagUuid] ?? null) : null,
                'name' => $name,
                'description' => $entry['Description'] ?? null,
                'type_name' => $this->extractTypeName($entry),
                'system' => null,
                'size' => is_numeric($entry['Size'] ?? null) ? (float) $entry['Size'] : null,
                'is_scannable' => (bool) ($entry['IsScannable'] ?? false),
                'block_travel' => (bool) ($entry['BlockTravel'] ?? false),
                'data' => json_encode($entry, JSON_THROW_ON_ERROR),
                'type_classification' => trim((string) Arr::get($entry, 'Type.Classification')) ?: null,
                'jurisdiction_name' => trim((string) Arr::get($entry, 'Jurisdiction.Name')) ?: null,
                'affiliation_name' => trim((string) Arr::get($entry, 'Affiliation.DisplayName')) ?: null,
                'respawn_location_type' => trim((string) Arr::get($entry, 'RespawnLocationType')) ?: null,
                'hide_in_starmap' => (bool) ($entry['HideInStarmap'] ?? false),
                'hide_in_world' => (bool) ($entry['HideInWorld'] ?? false),
                'hide_minor_locations' => (bool) ($entry['OnlyShowWhenParentSelected'] ?? false),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            foreach ($entry['Amenities'] ?? [] as $amenity) {
                if (! is_array($amenity)) {
                    continue;
                }

                $aUuid = trim($amenity['UUID'] ?? '');

                if ($aUuid === '') {
                    continue;
                }

                $amenityEntries[$aUuid] = [
                    'name' => ($amenity['Name'] ?? null) ?? $aUuid,
                    'display_name' => $amenity['DisplayName'] ?? null,
                ];
                $entryAmenityUuids[$uuid][$aUuid] = $aUuid;
            }
        }

        $mainUpdateColumns = [
            'location_hierarchy_entity_tag_id', 'name', 'description', 'type_name',
            'size', 'is_scannable', 'block_travel', 'data',
            'type_classification', 'jurisdiction_name', 'affiliation_name',
            'respawn_location_type', 'hide_in_starmap', 'hide_in_world',
            'hide_minor_locations',
        ];

        DB::transaction(function () use ($locationDataRows, $validEntries, $uuids, $locationIdMap, $amenityEntries, $entryAmenityUuids, $mainUpdateColumns): void {
            StarmapLocationData::query()->upsert(
                array_values($locationDataRows),
                ['starmap_location_id', 'game_version_id'],
                [...$mainUpdateColumns, 'updated_at'],
            );

            $locationDataIdMap = StarmapLocationData::query()
                ->where('game_version_id', $this->gameVersionId)
                ->whereIn('starmap_location_id', array_values($locationIdMap))
                ->pluck('id', 'starmap_location_id')
                ->toArray();

            $solarSystemLookup = $this->buildSolarSystemLookup($validEntries);
            $resolvedHierarchy = [];

            foreach ($uuids as $uuid) {
                $this->resolveHierarchyData(
                    $uuid,
                    $validEntries,
                    $resolvedHierarchy,
                    $solarSystemLookup,
                    $locationIdMap,
                    $locationDataIdMap,
                );
            }

            $hierarchyRows = [];
            foreach ($uuids as $uuid) {
                $hierarchyRows[] = $resolvedHierarchy[$uuid] + Arr::only($locationDataRows[$uuid], [
                    'starmap_location_id', 'game_version_id', 'name', 'type_name', 'data', 'created_at', 'updated_at',
                ]);
            }

            StarmapLocationData::query()->upsert(
                $hierarchyRows,
                ['starmap_location_id', 'game_version_id'],
                ['parent_data_id', 'star_data_id', 'system', 'updated_at'],
            );

            $this->syncAmenitiesBulk($amenityEntries, $entryAmenityUuids, $locationIdMap, $locationDataIdMap);
        });

        $this->runPostSteps($identities);

        FilterCache::bust(FilterCache::NAMESPACE_STARMAP_LOCATIONS);
        FilterCache::bust(FilterCache::NAMESPACE_COMMODITIES);
    }

    /** @param Collection<int, StarmapLocation> $identities */
    private function runPostSteps(Collection $identities): void
    {
        StarmapLocationData::withoutTimestamps(function () use ($identities): void {
            DB::transaction(function () use ($identities): void {
                StarmapLocationData::query()->where('game_version_id', $this->gameVersionId)
                    ->select([
                        'id', 'starmap_location_id', 'parent_data_id', 'star_data_id', 'location_hierarchy_entity_tag_id',
                        'location_uuid', 'location_slug', 'parent_name', 'parent_type_name', 'parent_location_uuid',
                        'parent_location_slug', 'star_system_name', 'star_name', 'star_type_name',
                        'star_location_uuid', 'star_location_slug', 'tag_uuid', 'tag_name', 'child_count', 'has_resources',
                    ])
                    ->withCount(['children' => fn ($query) => $query->where('game_version_id', $this->gameVersionId)])
                    ->withExists('resourceLocations')
                    ->chunkById(500, fn (Collection $locations) => $this->updateLocationDetails($locations, $identities));
            });
        });
    }

    /**
     * @param  Collection<int, StarmapLocationData>  $locations
     * @param  Collection<int, StarmapLocation>  $identities
     */
    private function updateLocationDetails(Collection $locations, Collection $identities): void
    {
        $relativeIds = $locations->pluck('parent_data_id')->merge($locations->pluck('star_data_id'))->filter()->unique()->values();
        $relatives = StarmapLocationData::query()->whereKey($relativeIds->all())
            ->get(['id', 'starmap_location_id', 'name', 'type_name'])->keyBy('id');
        $tags = EntityTag::query()->whereKey($locations->pluck('location_hierarchy_entity_tag_id')->filter()->unique()->values()->all())
            ->get(['id', 'uuid', 'name'])->keyBy('id');

        foreach ($locations as $row) {
            $values = ['has_resources' => $row->resource_locations_exists];
            $identity = $identities->get($row->starmap_location_id);
            if ($identity !== null) {
                $values += ['location_uuid' => $identity->uuid, 'location_slug' => $identity->slug];
            }
            $tag = $tags->get($row->location_hierarchy_entity_tag_id);
            if ($tag !== null) {
                $values += ['tag_uuid' => $tag->uuid, 'tag_name' => $tag->name];
            }

            $parent = $relatives->get($row->parent_data_id);
            $star = $relatives->get($row->star_data_id);
            if ($star !== null && ($row->parent_data_id === null || $parent !== null)) {
                $starIdentity = $identities->get($star->starmap_location_id);
                $values += [
                    'star_system_name' => $star->name,
                    'star_name' => $star->name,
                    'star_type_name' => $star->type_name,
                    'star_location_uuid' => $starIdentity?->uuid,
                    'star_location_slug' => $starIdentity?->slug,
                ];

                if ($parent !== null) {
                    $parentIdentity = $identities->get($parent->starmap_location_id);
                    $values += [
                        'parent_name' => $parent->name,
                        'parent_type_name' => $parent->type_name,
                        'parent_location_uuid' => $parentIdentity?->uuid,
                        'parent_location_slug' => $parentIdentity?->slug,
                    ];
                }
            }

            if ($row->children_count > 0) {
                $values['child_count'] = $row->children_count;
            }

            $row->fill($values);
            if ($row->isDirty()) {
                $row->save();
            }
        }
    }

    private function extractName(array $entry): string
    {
        $name = $entry['Name'] ?? null;

        return $name ?? (string) ($entry['UUID'] ?? 'Unknown Location');
    }

    private function extractTypeName(array $entry): string
    {
        $typeName = Arr::get($entry, 'Type.Name');

        return $typeName ?? 'Unknown';
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @param  array<string, array{parent_data_id: int|null, star_data_id: int|null, system: string|null}>  $resolvedHierarchy
     * @param  array<string, string>  $solarSystemLookup
     * @param  array<string, int>  $locationIdMap
     * @param  array<int, int>  $locationDataIdMap
     * @return array{parent_data_id: int|null, star_data_id: int|null, system: string|null}
     */
    private function resolveHierarchyData(
        string $uuid,
        array &$entries,
        array &$resolvedHierarchy,
        array &$solarSystemLookup,
        array $locationIdMap,
        array $locationDataIdMap,
    ): array {
        if (array_key_exists($uuid, $resolvedHierarchy)) {
            return $resolvedHierarchy[$uuid];
        }

        $current = $entries[$uuid] ?? null;

        if ($current === null) {
            return $resolvedHierarchy[$uuid] = [
                'parent_data_id' => null,
                'star_data_id' => null,
                'system' => null,
            ];
        }

        $currentType = $this->extractTypeName($current);
        $parentUuid = $current['ParentUUID'] ?? null;
        $currentName = $this->extractName($current);

        if ($currentType === 'SolarSystem') {
            return $resolvedHierarchy[$uuid] = [
                'parent_data_id' => null,
                'star_data_id' => null,
                'system' => $currentName,
            ];
        }

        $currentLocationId = $locationIdMap[$uuid] ?? null;
        $currentDataId = $currentLocationId !== null ? ($locationDataIdMap[$currentLocationId] ?? null) : null;

        if ($parentUuid !== null) {
            if (! isset($entries[$parentUuid])) {
                return $resolvedHierarchy[$uuid] = [
                    'parent_data_id' => null,
                    'star_data_id' => null,
                    'system' => null,
                ];
            }

            $parentHierarchy = $this->resolveHierarchyData(
                $parentUuid, $entries, $resolvedHierarchy, $solarSystemLookup, $locationIdMap, $locationDataIdMap,
            );

            $parentLocationId = $locationIdMap[$parentUuid] ?? null;

            return $resolvedHierarchy[$uuid] = [
                'parent_data_id' => $parentLocationId !== null ? ($locationDataIdMap[$parentLocationId] ?? null) : null,
                'star_data_id' => $currentType === 'Star'
                    ? $currentDataId
                    : $parentHierarchy['star_data_id'],
                'system' => $parentHierarchy['system'],
            ];
        }

        if ($currentType !== 'Star') {
            return $resolvedHierarchy[$uuid] = [
                'parent_data_id' => null,
                'star_data_id' => null,
                'system' => null,
            ];
        }

        $system = $this->resolveSystemNameForStar($current, $entries, $solarSystemLookup);

        return $resolvedHierarchy[$uuid] = [
            'parent_data_id' => null,
            'star_data_id' => $currentDataId,
            'system' => $system,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, array<string, mixed>>  $entries
     * @param  array<string, string>  $solarSystemLookup
     */
    private function resolveSystemNameForStar(array $entry, array &$entries, array &$solarSystemLookup): ?string
    {
        $solarSystemUuid = $this->resolveSolarSystemUuidForStar($entry, $solarSystemLookup);

        if ($solarSystemUuid !== null) {
            $solarSystem = $entries[$solarSystemUuid] ?? null;

            if (is_array($solarSystem)) {
                return $this->extractName($solarSystem);
            }
        }

        return $this->extractName($entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, string>  $solarSystemLookup
     */
    private function resolveSolarSystemUuidForStar(array $entry, array &$solarSystemLookup): ?string
    {
        $normalizedStarName = $this->normalizeSystemLookupKey($this->extractName($entry));

        if ($normalizedStarName === null) {
            return null;
        }

        return $solarSystemLookup[$normalizedStarName] ?? null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @return array<string, string>
     */
    private function buildSolarSystemLookup(array &$entries): array
    {
        $lookup = [];

        foreach ($entries as $uuid => $entry) {
            if ($this->extractTypeName($entry) !== 'SolarSystem') {
                continue;
            }

            $normalizedSystemName = $this->normalizeSystemLookupKey($this->extractName($entry));

            if ($normalizedSystemName !== null) {
                $lookup[$normalizedSystemName] = $uuid;
            }
        }

        return $lookup;
    }

    private function normalizeSystemLookupKey(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $normalized = Str::of($name)
            ->trim()
            ->lower()
            ->replaceMatches('/\s+system$/', '')
            ->squish()
            ->value();

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @param  array<string, array{name: string, display_name: string|null}>  $amenityEntries
     * @param  array<string, list<string>>  $entryAmenityUuids
     * @param  array<string, int>  $locationIdMap
     * @param  array<int, int>  $locationDataIdMap
     */
    private function syncAmenitiesBulk(
        array $amenityEntries,
        array $entryAmenityUuids,
        array $locationIdMap,
        array $locationDataIdMap,
    ): void {
        if ($amenityEntries === []) {
            return;
        }

        $amenityRows = [];
        foreach ($amenityEntries as $aUuid => $aData) {
            $amenityRows[] = [
                'uuid' => $aUuid,
                'name' => $aData['name'],
                'display_name' => $aData['display_name'],
            ];
        }

        StarmapAmenity::upsert(
            $amenityRows,
            ['uuid'],
            ['name', 'display_name'],
        );

        $amenityIdMap = StarmapAmenity::query()
            ->whereIn('uuid', array_keys($amenityEntries))
            ->pluck('id', 'uuid')
            ->toArray();

        $pivotRows = [];
        foreach ($entryAmenityUuids as $locationUuid => $aUuids) {
            $locationDataId = $locationDataIdMap[$locationIdMap[$locationUuid]] ?? null;

            if ($locationDataId === null) {
                continue;
            }

            foreach ($aUuids as $aUuid) {
                $amenityId = $amenityIdMap[$aUuid] ?? null;

                if ($amenityId === null) {
                    continue;
                }

                $pivotRows[] = [
                    'location_data_id' => $locationDataId,
                    'amenity_id' => $amenityId,
                ];
            }
        }

        ImportPivotSync::replaceForParents(new StarmapLocationData()->amenities(), array_values($locationDataIdMap), $pivotRows);
    }
}

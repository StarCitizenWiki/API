<?php

declare(strict_types=1);

use App\Jobs\Game\ImportStarmapData;
use App\Models\Game\GameVersion;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use App\Support\Filters\FilterCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('scunpacked');

    $this->version = GameVersion::factory()->create();
});

function dispatchStarmapImport(int $versionId, array $payload, string $file = 'starmap.json'): void
{
    Storage::disk('scunpacked')->put($file, json_encode($payload, JSON_THROW_ON_ERROR));

    (new ImportStarmapData($versionId, $file, 'scunpacked'))->handle();
}

it('creates location data on first import', function (): void {
    $payload = starmapPayload();

    dispatchStarmapImport($this->version->id, $payload);

    $data = StarmapLocationData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($data)->not->toBeNull()
        ->and($data->name)->toBe('Port Olisar');
});

it('persists the row when source data changes', function (): void {
    $payload = starmapPayload();

    dispatchStarmapImport($this->version->id, $payload);

    $payload[0]['Name'] = 'Port Tressler';
    dispatchStarmapImport($this->version->id, $payload);

    $data = StarmapLocationData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($data->name)->toBe('Port Tressler');
});

it('updates hierarchy links without replacing the location row', function (): void {
    $payload = starmapPayload();
    $payload[0]['ParentUUID'] = $systemUuid = fake()->uuid();
    $payload[] = ['UUID' => $systemUuid, 'Name' => 'Stanton System', 'Type' => ['Name' => 'SolarSystem']];

    dispatchStarmapImport($this->version->id, $payload);

    $location = StarmapLocationData::query()->where('name', 'Port Olisar')->sole();
    $parent = StarmapLocationData::query()->where('name', 'Stanton System')->sole();
    expect($location->parent_data_id)->toBe($parent->id)
        ->and($location->system)->toBe('Stanton System');

    unset($payload[0]['ParentUUID']);
    $payload[0]['Description'] = 'Updated station description.';
    dispatchStarmapImport($this->version->id, $payload);

    $location->refresh();
    expect($location->parent_data_id)->toBeNull()
        ->and($location->system)->toBeNull()
        ->and($location->data['Description'])->toBe('Updated station description.');
});

it('busts the commodity filter cache when the job runs', function (): void {
    $indexKey = 'filters:index:commodities';
    $cacheKey = FilterCache::commoditiesKey($this->version->code);

    Cache::forever($indexKey, [$cacheKey]);
    Cache::forever($cacheKey, ['cached-commodity-filters']);

    dispatchStarmapImport($this->version->id, starmapPayload());

    expect(Cache::get($indexKey))->toBeNull()
        ->and(Cache::get($cacheKey))->toBeNull();
});

describe('slug stability', function (): void {
    it('keeps slugs byte-identical across repeated imports of the same data', function (): void {
        $payload = starmapPayloadWithDuplicates();

        dispatchStarmapImport($this->version->id, $payload);
        $afterFirst = StarmapLocation::query()->orderBy('uuid')->pluck('slug', 'uuid')->all();

        dispatchStarmapImport($this->version->id, $payload);
        $afterSecond = StarmapLocation::query()->orderBy('uuid')->pluck('slug', 'uuid')->all();

        expect($afterSecond)->toBe($afterFirst);
    });

    it('reserves slugs from other imports without checking each candidate in SQL', function (): void {
        StarmapLocation::factory()->create(['slug' => 'qv-logistics-station']);
        StarmapLocation::factory()->create(['slug' => 'qv-logistics-station-3']);

        $payload = starmapPayloadWithDuplicates();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            dispatchStarmapImport($this->version->id, $payload);
            $queries = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'select')
                && str_contains($query['query'], '"slug"')
                && str_contains($query['query'], 'from "game_starmap_locations"'));
        } finally {
            DB::disableQueryLog();
        }

        expect($queries)->toHaveCount(1)
            ->and(StarmapLocation::whereIn('uuid', array_column(array_slice($payload, 1), 'UUID'))
                ->orderBy('uuid')->pluck('slug')->all())
            ->toBe(['qv-logistics-station-2', 'qv-logistics-station-4', 'qv-logistics-station-5']);
    });

    it('preserves an existing slug instead of bumping it to a suffixed variant', function (): void {
        $uniqueUuid = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        StarmapLocation::factory()->create([
            'uuid' => $uniqueUuid,
            'slug' => 'onyx-facility-s2b1',
        ]);

        $payload = starmapPayloadWithDuplicates();

        dispatchStarmapImport($this->version->id, $payload);

        expect(StarmapLocation::where('uuid', $uniqueUuid)->value('slug'))->toBe('onyx-facility-s2b1');
    });
});

/**
 * @return list<array<string, mixed>>
 */
function starmapPayload(): array
{
    return [
        [
            'UUID' => '11111111-1111-1111-1111-111111111111',
            'Name' => 'Port Olisar',
            'Description' => 'A prominent space station.',
            'Type' => ['Name' => 'Manmade', 'Classification' => 'Manmade'],
            'Size' => 1.0,
            'IsScannable' => true,
            'BlockTravel' => false,
            'HideInStarmap' => false,
            'HideInWorld' => false,
            'OnlyShowWhenParentSelected' => false,
            'Jurisdiction' => ['Name' => 'UEE'],
            'Affiliation' => ['DisplayName' => 'United Empire of Earth'],
            'RespawnLocationType' => 'Hospital',
            'Amenities' => [],
        ],
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function starmapPayloadWithDuplicates(): array
{
    $base = [
        'Description' => 'A procedurally generated station.',
        'Type' => ['Name' => 'Manmade', 'Classification' => 'Manmade'],
        'Size' => 1.0,
        'IsScannable' => true,
        'BlockTravel' => false,
        'HideInStarmap' => false,
        'HideInWorld' => false,
        'OnlyShowWhenParentSelected' => false,
        'Jurisdiction' => ['Name' => 'UEE'],
        'Affiliation' => ['DisplayName' => 'United Empire of Earth'],
        'RespawnLocationType' => 'Hospital',
        'Amenities' => [],
    ];

    return [
        ['UUID' => '22222222-2222-2222-2222-222222222222', 'Name' => 'Onyx Facility S2B1'] + $base,
        ['UUID' => '33333333-3333-3333-3333-333333333333', 'Name' => 'QV Logistics Station'] + $base,
        ['UUID' => '44444444-4444-4444-4444-444444444444', 'Name' => 'QV Logistics Station'] + $base,
        ['UUID' => '55555555-5555-5555-5555-555555555555', 'Name' => 'QV Logistics Station'] + $base,
    ];
}

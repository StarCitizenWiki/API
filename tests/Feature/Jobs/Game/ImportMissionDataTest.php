<?php

declare(strict_types=1);

use App\Jobs\Game\ImportMissionData;
use App\Models\Game\Blueprint;
use App\Models\Game\BlueprintData;
use App\Models\Game\Commodity\Commodity;
use App\Models\Game\Faction;
use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\Mission\Mission;
use App\Models\Game\Mission\MissionData;
use App\Models\Game\Mission\MissionRewardGroup;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('scunpacked');

    $this->version = GameVersion::factory()->create();
});

function createMissionRewardItem(string $uuid, string $name, GameVersion $version): Item
{
    $item = Item::factory()->create([
        'uuid' => $uuid,
        'slug' => str($name)->slug(),
    ]);

    ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'name' => $name,
    ]);

    return $item;
}

function dispatchMissionImport(int $versionId, array $payload, string $file = 'contracts/contract.json'): void
{
    Storage::disk('scunpacked')->put($file, json_encode($payload, JSON_THROW_ON_ERROR));

    (new ImportMissionData($versionId, $file, 'scunpacked'))->handle();
}

it('runs the import writes inside a transaction', function (): void {
    $item = createMissionRewardItem(fake()->uuid(), 'Transaction reward', $this->version);
    $baseline = DB::transactionLevel();
    $writes = [];
    $events = [];
    Event::listen(TransactionBeginning::class, function () use (&$events): void {
        $events[] = 'begin';
    });
    Event::listen(TransactionCommitted::class, function () use (&$events): void {
        $events[] = 'commit';
    });
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)\b/i', $query->sql)) {
            $writes[] = [$query->sql, $query->connection->transactionLevel()];
        }
    });

    $payload = missionPayload();
    $payload['UUID'] = fake()->uuid();
    $payload['RewardItems'] = [['Items' => [['UUID' => $item->uuid]]]];
    dispatchMissionImport($this->version->id, $payload);

    expect($events)->toContain('begin', 'commit');
    $matching = array_values(array_filter($writes, fn ($write) => str_contains($write[0], 'game_mission_reward_groups')));
    expect($matching)->not->toBeEmpty();
    foreach ($matching as $write) {
        expect($write[1])->toBeGreaterThan($baseline);
    }
    $matching = array_values(array_filter($writes, fn ($write) => str_contains($write[0], 'game_mission_reward_group_item')));
    expect($matching)->not->toBeEmpty();
    foreach ($matching as $write) {
        expect($write[1])->toBeGreaterThan($baseline);
    }
});

it('does not import a mission when its batch is cancelled', function (): void {
    $payload = missionPayload();
    Storage::disk('scunpacked')->put('contracts/contract.json', json_encode($payload, JSON_THROW_ON_ERROR));
    [$job] = (new ImportMissionData($this->version->id, 'contracts/contract.json'))->withFakeBatch(cancelledAt: now()->toImmutable());

    $job->handle();

    expect(Mission::query()->where('uuid', $payload['UUID'])->exists())->toBeFalse();
});

it('clears hauling links and reward groups on reimport', function (): void {
    $item = createMissionRewardItem(fake()->uuid(), 'Hauling reward', $this->version);
    $payload = missionPayload();
    $payload['HaulingOrders'] = [['Kind' => 'MissionItem', 'UUID' => $item->uuid]];
    $payload['RewardItems'] = [['Items' => [['UUID' => $item->uuid, 'Amount' => 2]]]];

    dispatchMissionImport($this->version->id, $payload);

    $data = MissionData::query()->where('game_version_id', $this->version->id)->sole();
    expect($data->items()->sole()->item_id)->toBe($item->id)
        ->and($data->rewardGroups()->sole()->items()->sole()->amount)->toBe(2);

    unset($payload['HaulingOrders'], $payload['RewardItems']);
    dispatchMissionImport($this->version->id, $payload);

    expect($data->items()->exists())->toBeFalse()
        ->and($data->rewardGroups()->exists())->toBeFalse();
});

it('creates mission data on first import', function (): void {
    $payload = missionPayload();

    dispatchMissionImport($this->version->id, $payload);

    $mission = Mission::query()->where('uuid', $payload['UUID'])->first();
    expect($mission)->not->toBeNull();

    $missionData = MissionData::query()
        ->where('mission_id', $mission->id)
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($missionData)->not->toBeNull()
        ->and($missionData->title)->toBe('Eliminate the Target')
        ->and($missionData->has_combat)->toBeTrue();
});

it('persists the row when source data changes', function (): void {
    $payload = missionPayload();

    dispatchMissionImport($this->version->id, $payload);

    $missionData = MissionData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    $payload['DisplayTitle'] = 'Eliminate the Updated Target';
    dispatchMissionImport($this->version->id, $payload);

    $missionData->refresh();

    expect($missionData->title)->toBe('Eliminate the Updated Target');
});

it('computes the mission key from blueprint pool UUIDs', function (): void {
    $payload = missionPayload(blueprints: true);

    dispatchMissionImport($this->version->id, $payload);

    $missionData = MissionData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    $expectedKey = md5('11111111-1111-1111-1111-111111111111');

    expect($missionData->mission_key)->toBe($expectedKey);
});

it('groups mixed-case pool UUIDs together and commits one blueprint link', function (): void {
    $blueprint = BlueprintData::factory()->for($this->version, 'gameVersion')->create();
    $item = ItemData::factory()->for($this->version, 'gameVersion')->create();
    $poolUuid = 'abcdefab-cdef-4abc-8def-abcdefabcdef';
    $payload = missionPayload();
    $payload['Blueprints'] = [
        ['PoolUUID' => $poolUuid, 'PoolContents' => [
            ['BlueprintUUID' => $blueprint->blueprint->uuid, 'ItemUUID' => $item->item->uuid],
        ]],
        ['PoolUUID' => strtoupper($poolUuid), 'PoolContents' => [
            ['BlueprintUUID' => strtoupper($blueprint->blueprint->uuid), 'ItemUUID' => strtoupper($item->item->uuid)],
        ]],
    ];

    dispatchMissionImport($this->version->id, $payload);

    $mission = MissionData::query()->sole();
    $link = $mission->blueprints()->sole();
    expect($mission->mission_key)->toBe(md5($poolUuid))
        ->and($link->id)->toBe($blueprint->id)
        ->and($link->pivot->item_data_id)->toBe($item->id)
        ->and($link->pivot->pool_uuid)->toBe($poolUuid);
});

it('sets a null mission key when there are no blueprints', function (): void {
    $payload = missionPayload(blueprints: false);

    dispatchMissionImport($this->version->id, $payload);

    $missionData = MissionData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($missionData->mission_key)->toBeNull();
});

describe('reward items', function (): void {
    it('imports grouped RewardItems into separate reward groups', function (): void {
        $weapon = createMissionRewardItem('44444444-4444-4444-4444-444444444444', 'Energy Cell', $this->version);
        $armor = createMissionRewardItem('55555555-5555-5555-5555-555555555555', 'Combat Armor', $this->version);

        $payload = missionPayload();
        $payload['RewardItems'] = [
            [
                'Weight' => 0.5,
                'AwardOnlyToMissionOwner' => true,
                'Items' => [
                    ['UUID' => $weapon->uuid, 'Amount' => 10, 'SendToHome' => true],
                ],
            ],
            [
                'Items' => [
                    ['UUID' => $armor->uuid, 'Amount' => 3, 'SendToHome' => false],
                ],
            ],
        ];

        dispatchMissionImport($this->version->id, $payload);

        $missionData = MissionData::query()
            ->where('game_version_id', $this->version->id)
            ->first();

        $groups = $missionData->rewardGroups()->orderBy('group_index')->get();

        expect($groups)->toHaveCount(2)
            ->and($groups[0]->group_index)->toBe(0)
            ->and($groups[0]->weight)->toBe(0.5)
            ->and($groups[0]->award_only_to_mission_owner)->toBeTrue()
            ->and($groups[1]->group_index)->toBe(1)
            ->and($groups[1]->weight)->toBeNull()
            ->and($groups[1]->award_only_to_mission_owner)->toBeNull();

        $firstItems = $groups[0]->items()->get();
        expect($firstItems)->toHaveCount(1)
            ->and($firstItems[0]->amount)->toBe(10)
            ->and($firstItems[0]->send_to_home)->toBeTrue();

        $secondItems = $groups[1]->items()->get();
        expect($secondItems)->toHaveCount(1)
            ->and($secondItems[0]->amount)->toBe(3)
            ->and($secondItems[0]->send_to_home)->toBeFalse();

        dispatchMissionImport($this->version->id, $payload);
        expect($missionData->rewardGroups()->count())->toBe(2);
    });

    it('skips reward items whose item UUID is unknown', function (): void {
        $known = createMissionRewardItem('77777777-7777-7777-7777-777777777777', 'MedPen', $this->version);

        $payload = missionPayload();
        $payload['RewardItems'] = [
            [
                'Items' => [
                    ['UUID' => $known->uuid, 'Amount' => 1, 'SendToHome' => false],
                    ['UUID' => '00000000-0000-0000-0000-000000000000', 'Amount' => 99, 'SendToHome' => false],
                ],
            ],
        ];

        dispatchMissionImport($this->version->id, $payload);

        $missionData = MissionData::query()
            ->where('game_version_id', $this->version->id)
            ->first();

        $group = $missionData->rewardGroups()->first();
        expect($group)->not->toBeNull()
            ->and($group->items()->count())->toBe(1);
    });
});

describe('cross-version lookup isolation', function (): void {
    beforeEach(function (): void {
        $this->versionB = GameVersion::factory()->create();
    });

    it('resolves reward item data ids for the importing version, not a previously cached one', function (): void {
        $item = Item::factory()->create([
            'uuid' => '99999999-9999-9999-9999-999999999999',
            'slug' => 'versioned-reward-item',
        ]);

        $itemDataA = ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $this->version->id,
        ]);

        $itemDataB = ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $this->versionB->id,
        ]);

        $payload = missionPayload();
        $payload['RewardItems'] = [
            ['Items' => [['UUID' => $item->uuid, 'Amount' => 1, 'SendToHome' => false]]],
        ];

        dispatchMissionImport($this->version->id, $payload);
        dispatchMissionImport($this->versionB->id, $payload);

        $dataA = MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail();
        $dataB = MissionData::query()->where('game_version_id', $this->versionB->id)->firstOrFail();

        expect($dataA->rewardGroups()->firstOrFail()->items()->firstOrFail()->item_data_id)->toBe($itemDataA->id)
            ->and($dataB->rewardGroups()->firstOrFail()->items()->firstOrFail()->item_data_id)->toBe($itemDataB->id);
    });

    it('links identities added between mission imports on the same worker', function (): void {
        $expectedLinks = [];
        foreach ([$this->version->id => 'Stanton', $this->versionB->id => 'Pyro'] as $versionId => $system) {
            $blueprint = BlueprintData::factory()->create(['game_version_id' => $versionId]);
            $item = ItemData::factory()->create(['game_version_id' => $versionId]);
            $location = StarmapLocationData::factory()->create(['game_version_id' => $versionId, 'system' => $system.' System']);
            $faction = Faction::factory()->create();
            $commodity = Commodity::factory()->create();
            $poolUuid = fake()->uuid();

            $payload = missionPayload();
            $payload['Blueprint'] = [
                'PoolUUID' => $poolUuid,
                'PoolContents' => [
                    ['BlueprintUUID' => $blueprint->blueprint->uuid, 'ItemUUID' => $item->item->uuid],
                    ['BlueprintUUID' => 'invalid-reference', 'ItemUUID' => $item->item->uuid],
                ],
            ];
            $payload['AvailabilityLocations'] = [['ResolvedLocations' => [['UUID' => $location->location_uuid], ['UUID' => 'invalid-reference']]]];
            $payload['Faction'] = ['UUID' => $faction->uuid];
            $payload['HaulingOrders'] = [
                ['Kind' => 'Resource', 'UUID' => 'invalid-reference'],
                ['ItemKind' => 'Or', 'OrOptions' => [[
                    ['Kind' => 'Resource', 'ItemUUID' => $commodity->uuid],
                    ['Kind' => 'Entity', 'Items' => [['ItemUUID' => $item->item->uuid]]],
                ]]],
            ];
            dispatchMissionImport($versionId, $payload);
            $expectedLinks[$versionId] = compact('blueprint', 'item', 'poolUuid', 'location', 'system', 'faction', 'commodity');
        }

        foreach ($expectedLinks as $versionId => $links) {
            $mission = MissionData::query()->where('game_version_id', $versionId)->sole();
            $blueprint = $mission->blueprints()->sole();
            expect($blueprint->id)->toBe($links['blueprint']->id)
                ->and($blueprint->pivot->item_data_id)->toBe($links['item']->id)
                ->and($blueprint->pivot->pool_uuid)->toBe($links['poolUuid']);
            $location = $mission->starmapLocations()->sole();
            expect($location->id)->toBe($links['location']->id)
                ->and($location->pivot->purpose)->toBe('availability')
                ->and($mission->star_systems)->toBe([$links['system']]);
            expect($mission->faction_id)->toBe($links['faction']->id)
                ->and($mission->commodities()->sole()->id)->toBe($links['commodity']->id)
                ->and($mission->items()->sole()->id)->toBe($links['item']->id);
        }
    });

    it('skips blueprint pools without UUIDs while syncing versioned pivots on reimport', function (): void {
        $blueprint = Blueprint::factory()->create([
            'uuid' => '88888888-8888-8888-8888-888888888888',
        ]);

        $blueprintDataA = BlueprintData::factory()->create([
            'blueprint_id' => $blueprint->id,
            'game_version_id' => $this->version->id,
        ]);

        $blueprintDataB = BlueprintData::factory()->create([
            'blueprint_id' => $blueprint->id,
            'game_version_id' => $this->versionB->id,
        ]);

        $item = Item::factory()->create([
            'uuid' => '77777777-7777-7777-7777-777777777777',
            'slug' => 'blueprint-pool-item',
        ]);

        $itemDataA = ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $this->version->id,
        ]);

        $itemDataB = ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $this->versionB->id,
        ]);

        $payload = missionPayload();
        $payload['Blueprints'] = [
            [
                'PoolUUID' => '11111111-1111-1111-1111-111111111111',
                'Chance' => 1.0,
                'PoolContents' => [
                    ['BlueprintUUID' => $blueprint->uuid, 'ItemUUID' => $item->uuid],
                ],
            ],
        ];

        $payload['Blueprints'][] = [
            'PoolContents' => [
                ['BlueprintUUID' => $blueprint->uuid, 'ItemUUID' => $item->uuid],
            ],
        ];

        Log::shouldReceive('warning')->times(3)->with(
            'Skipping mission blueprint pool without a pool UUID.',
            ['mission_uuid' => $payload['UUID'], 'mission_key' => md5('11111111-1111-1111-1111-111111111111'), 'pool_index' => 1],
        );

        dispatchMissionImport($this->version->id, $payload);
        dispatchMissionImport($this->versionB->id, $payload);

        $pivotA = MissionData::query()
            ->where('game_version_id', $this->version->id)
            ->firstOrFail()
            ->blueprints()
            ->firstOrFail();

        $pivotB = MissionData::query()
            ->where('game_version_id', $this->versionB->id)
            ->firstOrFail()
            ->blueprints()
            ->firstOrFail();

        expect($pivotA->id)->toBe($blueprintDataA->id)
            ->and($pivotA->pivot->item_data_id)->toBe($itemDataA->id)
            ->and($pivotA->pivot->pool_uuid)->toBe('11111111-1111-1111-1111-111111111111')
            ->and($pivotB->id)->toBe($blueprintDataB->id)
            ->and($pivotB->pivot->item_data_id)->toBe($itemDataB->id)
            ->and($pivotB->pivot->pool_uuid)->toBe('11111111-1111-1111-1111-111111111111')
            ->and(MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail()->blueprints()->count())->toBe(1)
            ->and(MissionData::query()->where('game_version_id', $this->versionB->id)->firstOrFail()->blueprints()->count())->toBe(1);

        $payload['Blueprints'][0]['Chance'] = 0.5;
        dispatchMissionImport($this->version->id, $payload);

        $reimported = MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail()->blueprints()->get();
        expect($reimported)->toHaveCount(1)
            ->and((float) $reimported[0]->pivot->chance)->toBe(0.5)
            ->and($reimported[0]->pivot->pool_uuid)->toBe('11111111-1111-1111-1111-111111111111');

        Log::shouldReceive('warning')->once()->with(
            'Skipping mission blueprint pool without a pool UUID.',
            ['mission_uuid' => $payload['UUID'], 'mission_key' => null, 'pool_index' => 0],
        );

        $payload['Blueprints'] = [$payload['Blueprints'][1]];
        dispatchMissionImport($this->version->id, $payload);

        $dataA = MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail();
        $dataB = MissionData::query()->where('game_version_id', $this->versionB->id)->firstOrFail();
        expect($dataA->mission_key)->toBeNull()
            ->and($dataA->blueprints()->count())->toBe(0)
            ->and($dataB->blueprints()->count())->toBe(1)
            ->and($dataB->blueprints()->firstOrFail()->pivot->pool_uuid)->toBe('11111111-1111-1111-1111-111111111111');
    });

    it('syncs starmap locations and derived star systems for the importing version', function (): void {
        $location = StarmapLocation::factory()->create([
            'uuid' => '66666666-6666-6666-6666-666666666666',
        ]);

        $locationDataA = StarmapLocationData::factory()->create([
            'starmap_location_id' => $location->id,
            'game_version_id' => $this->version->id,
            'system' => 'Stanton System',
        ]);

        $locationDataB = StarmapLocationData::factory()->create([
            'starmap_location_id' => $location->id,
            'game_version_id' => $this->versionB->id,
            'system' => 'Pyro System',
        ]);

        $payload = missionPayload();
        $payload['LocationPools'] = [
            ['Purpose' => 'target', 'ResolvedLocations' => [['UUID' => $location->uuid]]],
        ];

        dispatchMissionImport($this->version->id, $payload);
        dispatchMissionImport($this->versionB->id, $payload);

        $dataA = MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail();
        $dataB = MissionData::query()->where('game_version_id', $this->versionB->id)->firstOrFail();

        expect($dataA->starmapLocations()->firstOrFail()->id)->toBe($locationDataA->id)
            ->and($dataB->starmapLocations()->firstOrFail()->id)->toBe($locationDataB->id)
            ->and($dataA->star_systems)->toBe(['Stanton'])
            ->and($dataB->star_systems)->toBe(['Pyro']);
    });
});

it('writes location links together and changes the purpose on reimport', function (): void {
    $a = StarmapLocation::factory()->create();
    $b = StarmapLocation::factory()->create();
    foreach ([$a, $b] as $location) {
        StarmapLocationData::factory()->create([
            'starmap_location_id' => $location->id,
            'game_version_id' => $this->version->id,
            'system' => 'Stanton System',
        ]);
    }

    $payload = missionPayload();
    $payload['LocationPools'] = [
        ['Purpose' => 'origin', 'ResolvedLocations' => [['UUID' => $a->uuid]]],
        ['Purpose' => 'target', 'ResolvedLocations' => [['UUID' => $b->uuid]]],
    ];
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        dispatchMissionImport($this->version->id, $payload);
        $inserts = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'insert into "game_mission_data_starmap_location"'));
    } finally {
        DB::disableQueryLog();
    }
    expect($inserts)->toHaveCount(1);

    unset($payload['LocationPools'][0]);
    $payload['LocationPools'][1]['Purpose'] = null;
    dispatchMissionImport($this->version->id, $payload);
    $linked = MissionData::query()->sole()->starmapLocations()->get()->sole();
    expect($linked->starmap_location_id)->toBe($b->id)
        ->and($linked->pivot->purpose)->toBeNull();
});

it('keeps the previous reward groups when reward replacement fails mid-chain', function (): void {
    $first = createMissionRewardItem('20202020-2020-2020-2020-202020202020', 'First Reward', $this->version);
    $second = createMissionRewardItem('21212121-2121-2121-2121-212121212121', 'Second Reward', $this->version);

    $payload = missionPayload();
    $payload['UUID'] = '23232323-2323-2323-2323-232323232323';
    $payload['RewardItems'] = [
        ['Items' => [['UUID' => $first->uuid, 'Amount' => 1, 'SendToHome' => false]]],
    ];

    dispatchMissionImport($this->version->id, $payload, 'contracts/reward-rollback.json');

    $missionData = MissionData::query()->where('game_version_id', $this->version->id)->firstOrFail();
    expect($missionData->rewardGroups()->count())->toBe(1);

    $replacement = missionPayload();
    $replacement['UUID'] = $payload['UUID'];
    $replacement['RewardItems'] = [
        ['Items' => [['UUID' => $second->uuid, 'Amount' => 2, 'SendToHome' => false]]],
        ['Items' => [['UUID' => $first->uuid, 'Amount' => 3, 'SendToHome' => false]]],
    ];
    Storage::disk('scunpacked')->put('contracts/reward-rollback.json', json_encode($replacement, JSON_THROW_ON_ERROR));

    MissionRewardGroup::creating(function (MissionRewardGroup $group): void {
        if ($group->group_index === 1) {
            throw new RuntimeException('injected reward failure');
        }
    });

    try {
        expect(fn () => (new ImportMissionData($this->version->id, 'contracts/reward-rollback.json', 'scunpacked'))->handle())
            ->toThrow(RuntimeException::class, 'injected reward failure');
    } finally {
        MissionRewardGroup::flushEventListeners();
    }

    $groups = $missionData->rewardGroups()->get();
    expect($groups)->toHaveCount(1)
        ->and($groups->first()->items()->firstOrFail()->amount)->toBe(1)
        ->and($groups->first()->items()->firstOrFail()->item_data_id)->toBe(
            ItemData::query()->where('item_id', $first->id)->where('game_version_id', $this->version->id)->firstOrFail()->id
        )
        ->and(MissionData::query()->where('game_version_id', $this->version->id)->count())->toBe(1);
});

function missionPayload(bool $blueprints = false): array
{
    $payload = [
        'UUID' => '22222222-2222-2222-2222-222222222222',
        'DisplayTitle' => 'Eliminate the Target',
        'Title' => 'Eliminate the Target',
        'DisplayDescription' => 'Take out the marked target.',
        'Description' => 'Take out the marked target.',
        'DebugName' => 'Combat_Eliminate',
        'Type' => 'Combat',
        'MissionType' => ['Name' => 'Bounty', 'UUID' => '33333333-3333-3333-3333-333333333333'],
        'MissionGiver' => 'Miles Eckhart',
        'Illegal' => false,
        'Shareable' => false,
        'OnceOnly' => false,
        'AvailableInPrison' => false,
        'NotForRelease' => false,
        'WorkInProgress' => false,
        'CalculatedReward' => true,
        'CombatSummary' => ['Total' => ['Min' => 3, 'Max' => 5]],
        'Combat' => [['Role' => 'enemy']],
    ];

    if ($blueprints) {
        $payload['Blueprints'] = [
            [
                'PoolUUID' => '11111111-1111-1111-1111-111111111111',
                'Chance' => 1.0,
                'PoolContents' => [],
            ],
        ];
    }

    return $payload;
}

it('queries a missing reward by UUID only once per mission', function (bool $identityOnly): void {
    $known = createMissionRewardItem(fake()->uuid(), 'MedPen', $this->version);
    $missing = fake()->uuid();
    if ($identityOnly) {
        Item::factory()->create(['uuid' => $missing]);
    }
    $payload = missionPayload();
    $payload['RewardItems'] = [['Items' => [
        ['UUID' => $missing], ['UUID' => $known->uuid], ['UUID' => $missing], ['UUID' => 'invalid'],
    ]]];

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        dispatchMissionImport($this->version->id, $payload);
        $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'select')
            && in_array($missing, $query['bindings'], true));
    } finally {
        DB::disableQueryLog();
    }

    expect($reads)->toHaveCount(1)
        ->and(MissionRewardGroup::query()->sole()->items()->pluck('item_data_id')->all())
        ->toBe([ItemData::query()->where('item_id', $known->id)->value('id')]);
})->with(['unknown identity' => false, 'missing version' => true]);

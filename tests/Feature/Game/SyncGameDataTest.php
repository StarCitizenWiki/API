<?php

declare(strict_types=1);

use App\Console\Commands\Game\SyncGameData;
use App\Jobs\Game\AddBatchJobs;
use App\Jobs\Game\ImportItemData;
use App\Jobs\Game\ImportVehicleData;
use App\Jobs\Game\SyncVehicleInstalledItems;
use App\Models\Game\BlueprintData;
use App\Models\Game\GameVersion;
use App\Models\Game\Manufacturer;
use App\Models\Game\VehicleData;
use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Console\Command;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function putSyncItem(string $name): string
{
    $disk = Storage::disk('scunpacked');
    $manufacturer = json_decode($disk->get('manufacturers.json'), true, flags: JSON_THROW_ON_ERROR)[0]['Reference'];
    $uuid = (string) Str::uuid();
    $disk->put("items/{$name}.json", json_encode(['Item' => [
        'reference' => $uuid,
        'name' => $name,
        'className' => $name,
        'stdItem' => ['Manufacturer' => ['UUID' => $manufacturer]],
    ]], JSON_THROW_ON_ERROR));

    return $uuid;
}

function queuedBatchId(string $queue): string
{
    $payload = DB::table('jobs')->where('queue', $queue)->value('payload');
    expect($payload)->not->toBeNull();
    $job = unserialize(json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['data']['command']);

    return $job->batchId;
}

beforeEach(function (): void {
    Storage::fake('scunpacked');

    $this->fixturesPath = storage_path('framework/testing/'.Str::uuid());
    File::ensureDirectoryExists($this->fixturesPath);

    config()->set('translations.labels_json', "{$this->fixturesPath}/labels.json");
    config()->set('translations.sources.zh_CN', "{$this->fixturesPath}/zh.ini");
    config()->set('translations.sources.de_DE', "{$this->fixturesPath}/de.ini");

    File::put(
        "{$this->fixturesPath}/labels.json",
        json_encode([
            'item.alpha' => 'Alpha',
        ], JSON_THROW_ON_ERROR)
    );
    File::put("{$this->fixturesPath}/zh.ini", "item.alpha=\"Alpha ZH\"\n");
    File::put("{$this->fixturesPath}/de.ini", "item.alpha=\"Alpha DE\"\n");

    $this->resourceTypeUuid = fake()->uuid();

    Storage::disk('scunpacked')->put('manufacturers.json', json_encode([
        [
            'Reference' => fake()->uuid(),
            'Name' => 'Test Manufacturer',
            'Code' => 'TST',
        ],
    ], JSON_THROW_ON_ERROR));

    Storage::disk('scunpacked')->put('tags.json', json_encode([
        fake()->uuid() => 'Test Tag',
    ], JSON_THROW_ON_ERROR));

    Storage::disk('scunpacked')->put('resources/commodities.json', json_encode([
        [
            'UUID' => $this->resourceTypeUuid,
            'Key' => 'test_resource',
            'Name' => 'Test Resource',
            'Description' => 'A test resource.',
            'RefinedVersionUUID' => null,
            'RefinedVersionName' => null,
            'ValidateDefaultCargoBox' => true,
            'HasDefaultCargoContainers' => false,
            'CargoContainers' => [],
            'QualityDistributionUUID' => null,
            'QualityLocationOverrideUUID' => null,
            'Tier' => null,
        ],
    ], JSON_THROW_ON_ERROR));

    Storage::disk('scunpacked')->put('resources/resources.json', json_encode([], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('resources/locations.json', json_encode([], JSON_THROW_ON_ERROR));

    Storage::disk('scunpacked')->put('starmap.json', json_encode([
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
    ], JSON_THROW_ON_ERROR));

    Storage::disk('scunpacked')->put('blueprints.json', json_encode([], JSON_THROW_ON_ERROR));
});

it('imports blueprints for the selected game version', function (): void {
    $version = GameVersion::factory()->create([
        'code' => '4.0.0-LIVE',
        'channel' => 'live',
        'released_at' => now(),
        'is_default' => true,
    ]);

    Storage::disk('scunpacked')->put('blueprints.json', json_encode([
        [
            'UUID' => fake()->uuid(),
            'Key' => 'BP_SYNC_ONLY',
            'Kind' => 'creation',
            'CategoryUUID' => fake()->uuid(),
            'Output' => [
                'UUID' => fake()->uuid(),
                'Class' => 'sync_only_output',
                'Name' => 'Sync Only Output',
            ],
            'Availability' => [
                'Default' => true,
            ],
            'Tiers' => [
                [
                    'CraftTimeSeconds' => 45,
                    'Requirements' => [
                        'Kind' => 'root',
                        'Children' => [
                            [
                                'Kind' => 'resource',
                                'UUID' => $this->resourceTypeUuid,
                                'Name' => 'Test Resource',
                                'QuantityScu' => 1.5,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    Bus::fake();

    $this->artisan('game:sync-data', ['--game-version' => $version->code])
        ->assertExitCode(Command::SUCCESS);

    expect(BlueprintData::query()->where('key', 'BP_SYNC_ONLY')->exists())->toBeTrue();
});

it('imports manufacturers, tags and blueprints even without item or vehicle files', function (): void {
    $version = GameVersion::factory()->create([
        'code' => '4.0.1-LIVE',
        'channel' => 'live',
        'released_at' => now(),
        'is_default' => true,
    ]);

    Bus::fake();

    Storage::disk('scunpacked')->put('items/readme.txt', '{}');

    $this->artisan('game:sync-data', ['--game-version' => $version->code])
        ->expectsOutputToContain('No item files found in scunpacked-data/items.')
        ->assertExitCode(Command::SUCCESS);

    expect(Manufacturer::query()->where('code', 'TST')->exists())->toBeTrue();
});

it('fails the no-jobs sync when the real price command has no default version', function (): void {
    $version = GameVersion::factory()->create(['is_default' => false]);
    Bus::fake();

    expect(GameVersion::query()->where('is_default', true)->exists())->toBeFalse()
        ->and(Storage::disk('scunpacked')->allFiles('items'))->toBeEmpty()
        ->and(Storage::disk('scunpacked')->allFiles('ships'))->toBeEmpty();

    Log::shouldReceive('error')->once()->with('Game sync finalize command failed.', [
        'command' => 'game:import-item-prices',
        'exit_code' => Command::FAILURE,
        'game_version' => $version->code,
    ]);

    $this->artisan('game:sync-data', ['--game-version' => $version->code])
        ->assertExitCode(Command::FAILURE);

    expect(Manufacturer::query()->where('code', 'TST')->exists())->toBeTrue();
    Bus::assertBatchCount(0);
});

it('fails before dispatching the import batch when blueprint import fails', function (): void {
    Bus::fake();

    $version = GameVersion::factory()->create([
        'code' => '4.0.1-LIVE',
        'channel' => 'live',
        'released_at' => now(),
        'is_default' => true,
    ]);

    Storage::disk('scunpacked')->put('items/test.json', json_encode([
        'Item' => [
            'reference' => fake()->uuid(),
        ],
    ], JSON_THROW_ON_ERROR));

    File::put(config('translations.labels_json'), 'not-json');

    $this->artisan('game:sync-data', ['--game-version' => $version->code])
        ->assertExitCode(Command::FAILURE);

    Bus::assertNotDispatched(ImportItemData::class);
    Bus::assertNotDispatched(ImportVehicleData::class);
    Bus::assertNotDispatched(AddBatchJobs::class);
});

it('dispatches item and vehicle import jobs in a single batch', function (): void {
    $version = GameVersion::factory()->create([
        'code' => '4.1.0-LIVE',
        'channel' => 'live',
        'released_at' => now(),
        'is_default' => true,
    ]);

    Storage::disk('scunpacked')->put('items/weapon.json', json_encode([
        'Item' => ['reference' => fake()->uuid()],
    ], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('ships/aurora.json', json_encode([
        'ship' => ['reference' => fake()->uuid()],
    ], JSON_THROW_ON_ERROR));

    Bus::fake();

    $this->artisan('game:sync-data', ['--game-version' => $version->code])
        ->assertExitCode(Command::SUCCESS);

    Bus::assertBatchCount(1);

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->every(
        static fn ($job): bool => $job instanceof AddBatchJobs
    ));
});

it('imports one item file per job', function (): void {
    config()->set('queue.default', 'database');
    $queue = 'sync-'.Str::uuid();
    config()->set('queue.connections.database.queue', $queue);
    $version = GameVersion::factory()->create(['is_default' => true]);
    $uuids = array_map(static fn (int $index): string => putSyncItem("TEST_ITEM_{$index}"), range(1, 51));

    $this->artisan('game:sync', ['--game-version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(queuedBatchId($queue));
    $run = static fn () => app('queue.worker')->runNextJob('database', $queue, new WorkerOptions);
    $run();
    $jobNames = DB::table('jobs')->where('queue', $queue)->pluck('payload')
        ->map(static fn (string $payload): string => json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['displayName']);
    $fileCount = count($uuids);
    expect($batch->fresh()->pendingJobs)->toBe($fileCount)
        ->and($jobNames->all())->toBe(array_fill(0, $fileCount, ImportItemData::class));

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        for ($i = 0; $i < $fileCount; $i++) {
            $run();
        }
        $writes = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'insert into "game_item_data"'));
    } finally {
        DB::disableQueryLog();
    }

    expect($writes)->toHaveCount($fileCount)
        ->and($batch->fresh()->finished())->toBeTrue()
        ->and($batch->fresh()->failedJobs)->toBe(0)
        ->and(DB::table('game_item_data')->join('game_items', 'item_id', '=', 'game_items.id')
            ->where('game_version_id', $version->id)->whereIn('uuid', $uuids)->count())->toBe(51);
});

it('prompts for a game version when none is provided and none exists', function (): void {
    $this->artisan('game:sync-data')
        ->expectsOutputToContain('No game versions exist.')
        ->assertExitCode(Command::FAILURE);
});

it('prompts for a game version when the option is omitted', function (): void {
    GameVersion::factory()->create([
        'code' => '3.24.2-LIVE',
        'released_at' => now()->subYear(),
        'is_default' => true,
    ]);
    $newest = GameVersion::factory()->create([
        'code' => '4.0.0-LIVE',
        'released_at' => now(),
        'is_default' => false,
    ]);

    Storage::disk('scunpacked')->put('blueprints.json', json_encode([
        [
            'UUID' => fake()->uuid(),
            'Key' => 'BP_PROMPTED',
            'Kind' => 'creation',
            'CategoryUUID' => fake()->uuid(),
            'Output' => [
                'UUID' => fake()->uuid(),
                'Class' => 'prompted_output',
                'Name' => 'Prompted Output',
            ],
            'Availability' => [
                'Default' => true,
            ],
            'Tiers' => [
                [
                    'CraftTimeSeconds' => 45,
                    'Requirements' => [
                        'Kind' => 'root',
                        'Children' => [
                            [
                                'Kind' => 'resource',
                                'UUID' => $this->resourceTypeUuid,
                                'Name' => 'Test Resource',
                                'QuantityScu' => 1.5,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR));

    Bus::fake();

    $this->artisan('game:sync-data')
        ->expectsQuestion('Select game version to import', $newest->code)
        ->assertExitCode(Command::SUCCESS);

    expect(BlueprintData::query()
        ->where('game_version_id', $newest->id)
        ->where('key', 'BP_PROMPTED')
        ->exists())->toBeTrue();
});

it('fails when the provided game version does not exist', function (): void {
    $this->artisan('game:sync-data', ['--game-version' => '9.9.9-LIVE'])
        ->expectsOutputToContain('does not exist.')
        ->assertExitCode(Command::FAILURE);
});

it('registers every loader before dispatching a large batch', function (): void {
    Bus::fake();
    $jobs = collect(array_fill(0, 100001, new ImportVehicleData(1, 'ships/test.json')));
    $method = new ReflectionMethod(SyncGameData::class, 'dispatchChunkedBatch');
    $method->invoke(app(SyncGameData::class), collect(), $jobs, static function (): void {});
    Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 101);
});

it('schedules installed item repair only from successful finalization', function (): void {
    $version = GameVersion::factory()->create(['is_default' => true]);
    Storage::disk('scunpacked')->put('ships/ship.json', '{}');
    Bus::fake();
    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    Bus::assertNotDispatched(SyncVehicleInstalledItems::class);
    $batch = Bus::batched(fn ($batch): bool => true)->first();
    expect($batch->thenCallbacks())->toHaveCount(1);
    Artisan::shouldReceive('call')->andReturn(0);
    $completed = Mockery::mock(Batch::class);
    $completed->shouldReceive('cancelled')->andReturnFalse();
    ($batch->thenCallbacks()[0])($completed);
    Bus::assertDispatched(SyncVehicleInstalledItems::class);
});

it('does not run the success callback when a batch job fails', function (): void {
    Queue::fake();
    $jobs = collect(array_fill(0, 1001, new ImportVehicleData(1, 'ships/test.json')));
    $method = new ReflectionMethod(SyncGameData::class, 'dispatchChunkedBatch');
    $method->invoke(app(SyncGameData::class), collect(), $jobs, static function (): void {
        SyncVehicleInstalledItems::dispatch(1);
    });
    $id = Queue::pushed(AddBatchJobs::class)->first()->batchId;
    $batch = app(BatchRepository::class)->find($id);
    $batch->recordFailedJob('failed-loader', new RuntimeException('failed'));
    $batch->recordSuccessfulJob('successful-loader');
    expect($batch->fresh()->cancelled())->toBeTrue();
    Queue::assertNotPushed(SyncVehicleInstalledItems::class);
});

it('does not finalize a cancelled batch when pending jobs reach zero', function (): void {
    $version = GameVersion::factory()->create(['is_default' => true]);
    Storage::disk('scunpacked')->put('ships/ship.json', '{}');
    Bus::fake();
    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batch = Bus::batched(fn ($batch): bool => true)->first();
    $cancelled = Mockery::mock(Batch::class);
    $cancelled->shouldReceive('cancelled')->andReturnTrue();
    ($batch->thenCallbacks()[0])($cancelled);
    Bus::assertNotDispatched(SyncVehicleInstalledItems::class);
});

it('repairs installed items when the vehicle import finishes first', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.queue', 'j3-'.Str::uuid());
    $version = GameVersion::factory()->create(['is_default' => true]);
    $itemUuid = fake()->uuid();
    $manufacturerUuid = fake()->uuid();
    Storage::disk('scunpacked')->put('manufacturers.json', json_encode([['Reference' => $manufacturerUuid, 'Name' => 'Queue Manufacturer', 'Code' => 'QUE']], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('items/item.json', json_encode(['Item' => ['reference' => $itemUuid, 'name' => 'Queue Item', 'className' => 'QUEUE_ITEM']], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('ships/ship.json', json_encode(['UUID' => fake()->uuid(), 'ClassName' => 'QUEUE_SHIP', 'Name' => 'Queue Ship', 'Manufacturer' => ['UUID' => $manufacturerUuid], 'Loadout' => [['UUID' => $itemUuid]]], JSON_THROW_ON_ERROR));

    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batchId = queuedBatchId(config('queue.connections.database.queue'));
    $batch = app(BatchRepository::class)->find($batchId);
    expect($batch->totalJobs)->toBe(2)->and($batch->options['then'])->toHaveCount(1);
    $worker = app('queue.worker');
    $queue = config('queue.connections.database.queue');
    $run = static fn () => $worker->runNextJob('database', $queue, new WorkerOptions);
    $run();
    $run();
    expect($batch->fresh()->pendingJobs)->toBe(2);
    $itemJob = DB::table('jobs')->where('queue', $queue)->where('payload', 'like', '%ImportItemData%')->value('id');
    expect($itemJob)->not->toBeNull();
    DB::table('jobs')->where('id', $itemJob)->update(['available_at' => now()->addHour()->timestamp]);
    $run();
    $vehicle = VehicleData::where('game_version_id', $version->id)->firstOrFail();
    $repairJobs = DB::table('jobs')->where('queue', $queue)->where('payload', 'like', '%SyncVehicleInstalledItems%');
    expect($vehicle->installedItems()->count())->toBe(0)
        ->and($batch->fresh()->pendingJobs)->toBe(1)
        ->and($repairJobs->exists())->toBeFalse();
    DB::table('jobs')->where('id', $itemJob)->update(['available_at' => now()->timestamp]);
    $run();
    expect($batch->fresh()->pendingJobs)->toBe(0);
    $repair = $repairJobs->value('id');
    expect($repair)->not->toBeNull();
    DB::table('jobs')->where('queue', $queue)->where('id', '<>', $repair)->update(['available_at' => now()->addHour()->timestamp]);
    $run();
    expect($vehicle->installedItems()->whereHas('item', fn ($query) => $query->where('uuid', $itemUuid))->count())->toBe(1);
});

it('does not finalize a cancelled real database queue batch', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.queue', 'j3-'.Str::uuid());
    $version = GameVersion::factory()->create(['is_default' => true]);
    Storage::disk('scunpacked')->put('ships/ship.json', '{}');
    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(queuedBatchId(config('queue.connections.database.queue')));
    $batch->cancel();
    app('queue.worker')->runNextJob('database', config('queue.connections.database.queue'), new WorkerOptions);
    expect($batch->fresh()->pendingJobs)->toBe(0)
        ->and(DB::table('jobs')->where('queue', config('queue.connections.database.queue'))->count())->toBe(0);
});

it('registers both real database queue loaders across the chunk boundary', function (): void {
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.queue', 'j3-'.Str::uuid());
    $jobs = collect(range(1, 1001))->map(fn (int $number) => new ImportVehicleData(1, "ships/{$number}.json"));
    $method = new ReflectionMethod(SyncGameData::class, 'dispatchChunkedBatch');
    $method->invoke(app(SyncGameData::class), collect(), $jobs, null);
    $batch = app(BatchRepository::class)->find(queuedBatchId(config('queue.connections.database.queue')));
    expect($batch->totalJobs)->toBe(2)->and($batch->pendingJobs)->toBe(2);
    $worker = app('queue.worker');
    $queue = config('queue.connections.database.queue');
    $worker->runNextJob('database', $queue, new WorkerOptions);
    expect($batch->fresh()->pendingJobs)->toBe(1001)->and($batch->fresh()->finished())->toBeFalse();
    $worker->runNextJob('database', $queue, new WorkerOptions);
    expect($batch->fresh()->pendingJobs)->toBe(1001)
        ->and(DB::table('jobs')->where('queue', $queue)->count())->toBe(1001);
});

it('loads item and vehicle jobs separately in one batch', function (): void {
    config()->set('queue.default', 'database');
    $queue = 'sync-'.Str::uuid();
    config()->set('queue.connections.database.queue', $queue);
    $version = GameVersion::factory()->create(['is_default' => true]);
    $disk = Storage::disk('scunpacked');
    foreach (range(1, 999) as $index) {
        $disk->put("items/{$index}.json", '{}');
    }
    $disk->put('ships/first.json', '{}');

    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(queuedBatchId($queue));
    expect($batch->totalJobs)->toBe(2);

    $worker = app('queue.worker');
    $worker->runNextJob('database', $queue, new WorkerOptions);
    $jobCounts = DB::table('jobs')->where('queue', $queue)->pluck('payload')
        ->map(static fn (string $payload): string => json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['displayName'])
        ->countBy();
    expect($batch->fresh()->pendingJobs)->toBe(1000)
        ->and($jobCounts->get(ImportItemData::class))->toBe(999)
        ->and($jobCounts->has(ImportVehicleData::class))->toBeFalse()
        ->and($jobCounts->get(AddBatchJobs::class))->toBe(1);

    $worker->runNextJob('database', $queue, new WorkerOptions);
    expect($batch->fresh()->pendingJobs)->toBe(1000)
        ->and(DB::table('jobs')->where('queue', $queue)->where('payload', 'like', '%ImportVehicleData%')->count())->toBe(1);
});

it('registers 101 loaders in the real database queue', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');
    config()->set('queue.default', 'database');
    $queue = 'j3-'.Str::uuid();
    config()->set('queue.connections.database.queue', $queue);
    $jobs = collect(range(1, 100001))->map(fn (int $number) => new ImportVehicleData(1, "ships/{$number}.json"));
    $method = new ReflectionMethod(SyncGameData::class, 'dispatchChunkedBatch');
    $method->invoke(app(SyncGameData::class), collect(), $jobs, null);
    $batch = app(BatchRepository::class)->find(queuedBatchId($queue));
    expect($batch->totalJobs)->toBe(101)->and($batch->pendingJobs)->toBe(101)
        ->and(DB::table('jobs')->where('queue', $queue)->count())->toBe(101);
});

it('logs a failed sync batch and skips finalization', function (): void {
    Queue::fake();
    Log::shouldReceive('error')->once()->withArgs(fn ($message, $context) => str_contains($message, 'game sync') && str_contains($message, 'finalization') && isset($context['batch_id'], $context['exception']));
    $jobs = collect([new ImportVehicleData(1, 'ships/test.json')]);
    $method = new ReflectionMethod(SyncGameData::class, 'dispatchChunkedBatch');
    $method->invoke(app(SyncGameData::class), collect(), $jobs, static function (): void {
        SyncVehicleInstalledItems::dispatch(1);
    });
    $batch = app(BatchRepository::class)->find(Queue::pushed(AddBatchJobs::class)->first()->batchId);
    $batch->recordFailedJob('failed-loader', new RuntimeException('failed'));
    Queue::assertNotPushed(SyncVehicleInstalledItems::class);
});

it('logs each failed finalize command and returns failure', function (): void {
    $version = GameVersion::factory()->create();
    Bus::fake();
    Artisan::shouldReceive('call')->times(3)->andReturn(1);
    Log::shouldReceive('error')->times(3)->withArgs(fn ($message, $context) => str_contains($message, 'finalize') && isset($context['command'], $context['exit_code'], $context['game_version']));
    $method = new ReflectionMethod(SyncGameData::class, 'finalizeSync');
    expect($method->invoke(null, $version))->toBe(Command::FAILURE);
});

it('shows committed item and vehicle filters even when another batch job fails', function (): void {
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'sync-filters']);
    $version = GameVersion::factory()->create(['is_default' => true]);
    Storage::disk('scunpacked')->put('items/rifle.json', json_encode(['Item' => [
        'reference' => fake()->uuid(), 'name' => 'Pulse Rifle', 'className' => 'PULSE_RIFLE', 'type' => 'Weapon',
    ]], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('ships/fighter.json', json_encode([
        'UUID' => fake()->uuid(), 'Name' => 'Scout', 'ClassName' => 'SCOUT', 'Role' => 'Fighter',
    ], JSON_THROW_ON_ERROR));
    Storage::disk('scunpacked')->put('ships/invalid.json', '{');

    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(queuedBatchId('sync-filters'));
    app()->detectEnvironment(fn () => 'production');
    $this->getJson(route('items.filters'))->assertOk()->assertJsonPath('filters.type', []);
    $this->getJson(route('vehicles.filters'))->assertOk()->assertJsonPath('filters.role', []);

    $this->artisan('queue:work', [
        'connection' => 'database',
        '--queue' => 'sync-filters',
        '--stop-when-empty' => true,
        '--tries' => 1,
        '--sleep' => 0,
        '--memory' => 0,
    ])->assertSuccessful();

    expect($batch->fresh()->failedJobs)->toBe(1);
    $this->getJson(route('items.filters'))->assertOk()->assertJsonPath('filters.type.0.value', 'Weapon');
    $this->getJson(route('vehicles.filters'))->assertOk()->assertJsonPath('filters.role.0.value', 'Fighter');
});

it('logs a permanently failed import in the real database queue', function (): void {
    config()->set('queue.default', 'database');
    $queue = 'j4-'.Str::uuid();
    config()->set('queue.connections.database.queue', $queue);
    $version = GameVersion::factory()->create(['is_default' => true]);
    $first = putSyncItem('a-first');
    Storage::disk('scunpacked')->put('items/broken.json', '{');
    $last = putSyncItem('z-last');
    Log::shouldReceive('error')->once()->withArgs(fn ($message, $context) => str_contains($message, 'game sync') && isset($context['batch_id'], $context['exception']));
    Log::shouldReceive('error')->withArgs(fn ($message) => $message === 'Syntax error')->zeroOrMoreTimes();
    $this->artisan('game:sync-data', ['--game-version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(queuedBatchId($queue));
    $worker = app('queue.worker');
    for ($i = 0; $i < 4; $i++) {
        $worker->runNextJob('database', $queue, new WorkerOptions(maxTries: 1));
    }
    expect($batch->fresh()->cancelled())->toBeTrue()
        ->and(DB::table('game_items')->where('uuid', $first)->exists())->toBeTrue()
        ->and(DB::table('game_items')->where('uuid', $last)->exists())->toBeFalse()
        ->and(DB::table('jobs')->where('queue', $queue)->where('payload', 'like', '%SyncVehicleInstalledItems%')->exists())->toBeFalse();
});

<?php

declare(strict_types=1);

use App\Jobs\Game\ImportItemPrices;
use App\Jobs\Game\ImportMissionData;
use App\Models\Game\GameVersion;
use App\Models\Game\Mission\MissionData;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use Illuminate\Bus\BatchRepository;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('logs a failed mission batch and skipped linking and counters', function (): void {
    Queue::fake();
    Storage::fake('scunpacked');
    $version = GameVersion::factory()->create();
    Storage::disk('scunpacked')->put('contracts/test.json', '{}');
    Log::shouldReceive('error')->once()->withArgs(fn ($message, $context) => str_contains($message, 'mission') && str_contains($message, 'linking') && isset($context['batch_id'], $context['exception']));
    $this->artisan('game:import-missions', ['version' => $version->code])->assertSuccessful();
    $job = Queue::pushed(ImportMissionData::class)->first();
    app(BatchRepository::class)->find($job->batchId)->recordFailedJob('failed', new RuntimeException('failed'));
});

it('imports one mission file per job and updates counts after the batch succeeds', function (): void {
    config()->set('queue.default', 'database');
    $queue = 'mission-test-'.fake()->uuid();
    config()->set('queue.connections.database.queue', $queue);
    Storage::fake('scunpacked');
    $version = GameVersion::factory()->create();
    $location = StarmapLocation::factory()->create();
    $data = StarmapLocationData::factory()->create([
        'starmap_location_id' => $location->id,
        'game_version_id' => $version->id,
        'mission_count' => 0,
    ]);
    foreach (range(1, 2) as $index) {
        Storage::disk('scunpacked')->put("contracts/mission-{$index}.json", json_encode([
            'UUID' => fake()->uuid(),
            'Title' => "Mission {$index}",
            'LocationPools' => [['ResolvedLocations' => [['UUID' => $location->uuid]]]],
        ], JSON_THROW_ON_ERROR));
    }

    $this->artisan('game:import-missions', ['version' => $version->code])->assertSuccessful();
    $batch = app(BatchRepository::class)->find(DB::table('job_batches')->sole(['id'])->id);
    $jobNames = DB::table('jobs')->where('queue', $queue)->pluck('payload')
        ->map(static fn (string $payload): string => json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['displayName']);
    expect($batch->totalJobs)->toBe(2)
        ->and($jobNames->all())->toBe(array_fill(0, 2, ImportMissionData::class));

    $worker = app('queue.worker');
    $worker->runNextJob('database', $queue, new WorkerOptions);
    expect($batch->fresh()->pendingJobs)->toBe(1)
        ->and(MissionData::query()->where('game_version_id', $version->id)->count())->toBe(1)
        ->and($data->fresh()->mission_count)->toBe(0);

    $worker->runNextJob('database', $queue, new WorkerOptions);
    expect($batch->fresh()->finished())->toBeTrue()
        ->and($batch->fresh()->failedJobs)->toBe(0)
        ->and($data->fresh()->mission_count)->toBe(2);
});

it('logs a failed price batch and skipped enrichment', function (): void {
    Queue::fake();
    GameVersion::factory()->create(['is_default' => true]);
    Log::shouldReceive('error')->once()->withArgs(fn ($message, $context) => str_contains($message, 'price') && str_contains($message, 'enrichment') && isset($context['batch_id'], $context['exception']));
    $this->artisan('game:import-item-prices')->assertSuccessful();
    $job = Queue::pushed(ImportItemPrices::class)->first();
    app(BatchRepository::class)->find($job->batchId)->recordFailedJob('failed', new RuntimeException('failed'));
});

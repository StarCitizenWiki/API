<?php

declare(strict_types=1);

namespace App\Console\Commands\Game;

use App\Jobs\Game\ImportMissionData;
use App\Jobs\Game\LinkMissionChains;
use App\Models\Game\BlueprintData;
use App\Models\Game\StarmapLocationData;
use App\Traits\PromptsForGameVersion;
use Illuminate\Bus\Batch;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImportMissions extends Command implements PromptsForMissingInput
{
    use PromptsForGameVersion;

    protected $signature = 'game:import-missions {version : Game version code to import}';

    protected $description = 'Import missions for a specific game version using queued jobs with chain linking';

    public function handle(): int
    {
        $gameVersion = $this->resolveGameVersionFromOptionOrArgument();

        if ($gameVersion === null) {
            return self::FAILURE;
        }

        $disk = Storage::disk($gameVersion->getStorageDiskName());

        $missionFiles = collect($disk->files('contracts'))
            ->filter(static fn (string $path): bool => str_ends_with($path, '.json'))
            ->values();

        if ($missionFiles->isEmpty()) {
            $this->warn('No contract files found in scunpacked-data/contracts.');

            return self::SUCCESS;
        }

        $versionId = $gameVersion->id;
        $versionCode = $gameVersion->code;
        $diskName = $gameVersion->getStorageDiskName();

        $jobs = $missionFiles->map(
            static fn (string $path): ImportMissionData => new ImportMissionData($versionId, $path, $diskName),
        )->all();

        Bus::batch($jobs)
            ->then(static function () use ($versionId): void {
                LinkMissionChains::dispatchSync($versionId);
            })
            ->then(static function () use ($versionId): void {
                self::syncCounts(
                    StarmapLocationData::query()->where('game_version_id', $versionId)
                        ->select(['id', 'mission_count'])->withCount('missions'),
                    'mission_count',
                );
            })
            ->then(static function () use ($versionId): void {
                BlueprintData::withoutTimestamps(static function () use ($versionId): void {
                    self::syncCounts(
                        BlueprintData::query()->where('game_version_id', $versionId)
                            ->select(['id', 'unlocking_missions_count'])
                            ->withCount(['missions' => static fn ($query) => $query->where('game_mission_data.game_version_id', $versionId)]),
                        'unlocking_missions_count',
                    );
                });
            })
            ->catch(static function (Batch $batch, Throwable $exception) use ($versionCode): void {
                Log::error('Failed mission import batch; linking and counters skipped.', [
                    'batch_id' => $batch->id,
                    'game_version' => $versionCode,
                    'exception' => $exception,
                ]);
            })
            ->dispatch();

        $this->info(sprintf(
            'Dispatched batch with %d jobs for version %s.',
            count($jobs),
            $versionCode,
        ));

        return self::SUCCESS;
    }

    private static function syncCounts(Builder $rows, string $column): void
    {
        $model = $rows->getModel();
        DB::transaction(static function () use ($rows, $column, $model): void {
            $rows->chunkById(1000, static function (Collection $page) use ($column, $model): void {
                $changed = [];
                foreach ($page as $row) {
                    $count = (int) $row->missions_count;
                    if ($count !== $row->$column) {
                        $changed[$count][] = $row->id;
                    }
                }

                foreach ($changed as $count => $ids) {
                    $model->newQuery()->whereKey($ids)->update([$column => $count]);
                }
            });
        });
    }
}

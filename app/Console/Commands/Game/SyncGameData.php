<?php

declare(strict_types=1);

namespace App\Console\Commands\Game;

use App\Jobs\Game\AddBatchJobs;
use App\Jobs\Game\ComputeBespokeItems as ComputeBespokeItemsJob;
use App\Jobs\Game\ComputeItemSetItems as ComputeItemSetItemsJob;
use App\Jobs\Game\ComputeItemVariantGradeLinks as ComputeItemVariantGradeLinksJob;
use App\Jobs\Game\ComputeItemVariantGroups as ComputeItemVariantGroupsJob;
use App\Jobs\Game\ImportItemData;
use App\Jobs\Game\ImportStarmapData;
use App\Jobs\Game\ImportVehicleData;
use App\Jobs\Game\SyncVehicleInstalledItems;
use App\Models\Game\GameVersion;
use App\Models\Game\ItemData;
use App\Models\Game\Manufacturer;
use App\Traits\PromptsForGameVersion;
use Closure;
use Illuminate\Bus\Batch;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class SyncGameData extends Command
{
    use PromptsForGameVersion;

    /**
     * @var string
     */
    protected $signature = 'game:sync-data {--game-version= : Specific game version code}';

    /**
     * @var array<int, string>
     */
    protected $aliases = ['game:sync'];

    private const int FILES_PER_LOADER = 1000;

    /**
     * @var string
     */
    protected $description = 'Sync game labels, manufacturers, entity tags, resource types, and game data imports, then import UEX prices.';

    public function handle(): int
    {
        $gameVersion = $this->resolveGameVersion();

        if ($gameVersion === null) {
            return self::FAILURE;
        }

        $diskName = $gameVersion->getStorageDiskName();

        if (Artisan::call('game:import-labels') !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (Artisan::call('game:import-manufacturers', ['--disk' => $diskName]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        Manufacturer::query()->updateOrCreate([
            'uuid' => '00000000-0000-0000-0000-000000000000',
        ], [
            'name' => 'Unknown',
            'code' => 'UNKN',
        ]);

        if (Artisan::call('game:import-tags', ['--disk' => $diskName]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (Artisan::call('game:import-factions', ['--disk' => $diskName]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->dispatchStarmapImport($gameVersion);

        if (Artisan::call('game:import-resource-data', [
            'version' => $gameVersion->code,
        ]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        if (Artisan::call('game:import-blueprints', [
            'version' => $gameVersion->code,
        ]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $versionId = $gameVersion->id;
        $itemJobs = collect(Storage::disk($diskName)->files('items'))
            ->filter(static fn (string $path): bool => Str::endsWith($path, '.json'))
            ->map(static fn (string $path): ImportItemData => new ImportItemData($versionId, $path, diskName: $diskName))
            ->values();

        if ($itemJobs->isEmpty()) {
            $this->warn('No item files found in scunpacked-data/items.');
        }

        $vehicleJobs = $this->collectVehicleJobs($gameVersion);

        if ($itemJobs->isEmpty() && $vehicleJobs->isEmpty()) {
            return self::finalizeSync($gameVersion);
        }

        $this->dispatchChunkedBatch($itemJobs, $vehicleJobs, static function (Batch $batch) use ($versionId): void {
            if (! $batch->cancelled()) {
                self::finalizeSync(GameVersion::query()->findOrFail($versionId));
            }
        });

        return self::SUCCESS;
    }

    private static function finalizeSync(GameVersion $gameVersion): int
    {
        SyncVehicleInstalledItems::dispatch($gameVersion->id);
        ComputeItemVariantGroupsJob::dispatch($gameVersion->id);
        ComputeItemSetItemsJob::dispatch($gameVersion->id);
        ComputeItemVariantGradeLinksJob::dispatch($gameVersion->id);

        $status = self::callFinalizeCommand('game:backfill-shipmatrix-ids', ['--game-version' => $gameVersion->code], $gameVersion);

        ComputeBespokeItemsJob::dispatch($gameVersion->id);

        self::syncItemCraftability($gameVersion->id);

        $missionsStatus = self::callFinalizeCommand('game:import-missions', ['version' => $gameVersion->code], $gameVersion);
        $pricesStatus = self::callFinalizeCommand('game:import-item-prices', [], $gameVersion);

        return $status === self::SUCCESS && $missionsStatus === self::SUCCESS && $pricesStatus === self::SUCCESS
            ? self::SUCCESS : self::FAILURE;
    }

    private static function callFinalizeCommand(string $command, array $arguments, GameVersion $gameVersion): int
    {
        $status = Artisan::call($command, $arguments);

        if ($status !== self::SUCCESS) {
            Log::error('Game sync finalize command failed.', [
                'command' => $command,
                'exit_code' => $status,
                'game_version' => $gameVersion->code,
            ]);
        }

        return $status;
    }

    private static function syncItemCraftability(int $gameVersionId): void
    {
        ItemData::where('game_version_id', $gameVersionId)
            ->whereHas('craftingBlueprints')
            ->where('is_craftable', false)
            ->chunkById(5000, fn ($items) => ItemData::whereIn('id', $items->pluck('id'))
                ->update(['is_craftable' => true]));

        ItemData::where('game_version_id', $gameVersionId)
            ->whereDoesntHave('craftingBlueprints')
            ->where('is_craftable', true)
            ->chunkById(5000, fn ($items) => ItemData::whereIn('id', $items->pluck('id'))
                ->update(['is_craftable' => false]));
    }

    private function resolveGameVersion(): ?GameVersion
    {
        $versionCode = $this->option('game-version');

        if (! is_string($versionCode) || $versionCode === '') {
            $versionCode = $this->promptForGameVersionCode() ?? '';
        }

        if ($versionCode === '') {
            return null;
        }

        return $this->resolveGameVersionFromOptionOrArgument($versionCode);
    }

    /**
     * @return Collection<int, ImportVehicleData>
     */
    private function collectVehicleJobs(GameVersion $gameVersion): Collection
    {
        $shipFiles = collect(Storage::disk($gameVersion->getStorageDiskName())->files('ships'))
            ->filter(static fn (string $path): bool => Str::endsWith($path, '.json'))
            ->reject(static fn (string $path): bool => Str::endsWith($path, '-raw.json'))
            ->values();

        if ($shipFiles->isEmpty()) {
            $this->warn('No ship files found in scunpacked-data/ships.');

            return collect();
        }

        $diskName = $gameVersion->getStorageDiskName();

        return $shipFiles->map(static fn (string $path): ImportVehicleData => new ImportVehicleData($gameVersion->id, $path, $diskName));
    }

    private function dispatchStarmapImport(GameVersion $gameVersion): void
    {
        $diskName = $gameVersion->getStorageDiskName();

        if (Storage::disk($diskName)->missing('starmap.json')) {
            $this->warn('No starmap file found in scunpacked-data/starmap.json.');

            return;
        }

        new ImportStarmapData($gameVersion->id, 'starmap.json', $diskName)->handle();
    }

    /**
     * @param  Collection<int, ImportItemData>  $itemJobs
     * @param  Collection<int, ImportVehicleData>  $vehicleJobs
     */
    private function dispatchChunkedBatch(Collection $itemJobs, Collection $vehicleJobs, ?Closure $then): void
    {
        if ($itemJobs->isEmpty() && $vehicleJobs->isEmpty()) {
            return;
        }

        $itemLoaders = $itemJobs->chunk(self::FILES_PER_LOADER)
            ->map(static fn (Collection $jobs): AddBatchJobs => new AddBatchJobs($jobs));
        $vehicleLoaders = $vehicleJobs->chunk(self::FILES_PER_LOADER)
            ->map(static fn (Collection $jobs): AddBatchJobs => new AddBatchJobs($jobs));
        $pendingBatch = Bus::batch($itemLoaders->concat($vehicleLoaders));

        if ($then !== null) {
            $pendingBatch->then($then);
        }

        $pendingBatch->catch(static function (Batch $batch, Throwable $exception): void {
            Log::error('Failed game sync batch; finalization skipped.', [
                'batch_id' => $batch->id,
                'exception' => $exception,
            ]);
        });

        $pendingBatch->dispatch();
    }
}

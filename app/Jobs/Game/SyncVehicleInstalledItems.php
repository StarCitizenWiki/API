<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Models\Game\ItemData;
use App\Models\Game\VehicleData;
use App\Support\Game\ImportPivotSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SyncVehicleInstalledItems implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly int $gameVersionId) {}

    public function handle(): void
    {
        VehicleData::query()->where('game_version_id', $this->gameVersionId)->select('id')
            ->chunkById(25, function (Collection $vehicles): void {
                try {
                    if (DB::transaction(fn (): bool => $this->syncLockedChunk($vehicles->modelKeys()))) {
                        return;
                    }
                } catch (Throwable) {
                }

                foreach ($vehicles as $vehicle) {
                    self::syncVehicle($vehicle);
                }
            });
    }

    public static function syncVehicle(VehicleData $vehicle): void
    {
        DB::transaction(function () use ($vehicle): void {
            $fresh = self::lockedLoadouts()->findOrFail($vehicle->id);
            self::syncLockedLoadout($fresh, $fresh->data['Loadout'] ?? []);
        });
    }

    public static function syncLockedLoadout(VehicleData $vehicle, array $loadout): void
    {
        $ids = self::installedItemQuery($vehicle->game_version_id)
            ->whereIn('game_items.uuid', self::extractPortUuids($loadout))
            ->pluck('game_item_data.id')->all();

        ImportPivotSync::syncIdsForLockedParent($vehicle->installedItems(), $ids);
    }

    private static function lockedLoadouts(): Builder
    {
        return VehicleData::query()->select(['id', 'game_version_id', 'data'])
            ->lock('for no key update');
    }

    private static function installedItemQuery(int $versionId): Builder
    {
        return ItemData::query()->join('game_items', 'game_items.id', '=', 'game_item_data.item_id')
            ->where('game_item_data.game_version_id', $versionId);
    }

    /** @param list<int> $vehicleIds */
    private function syncLockedChunk(array $vehicleIds): bool
    {
        $vehicles = self::lockedLoadouts()->whereKey($vehicleIds)
            ->where('game_version_id', $this->gameVersionId)->orderBy('id')->get();
        if ($vehicles->count() !== count($vehicleIds)) {
            return false;
        }

        $uuidsByVehicle = $needed = [];
        foreach ($vehicles as $vehicle) {
            $uuids = self::extractPortUuids($vehicle->data['Loadout'] ?? []);
            $uuidsByVehicle[$vehicle->id] = $uuids;
            $needed += array_fill_keys($uuids, true);
        }

        $idsByUuid = [];
        foreach (array_chunk(array_keys($needed), 1000) as $uuids) {
            foreach ($uuids as $uuid) {
                if (! is_string($uuid) || ! Str::isUuid($uuid) || strtolower($uuid) !== $uuid) {
                    return false;
                }
            }
            $idsByUuid += self::installedItemQuery($this->gameVersionId)
                ->whereIn('game_items.uuid', $uuids)->pluck('game_item_data.id', 'game_items.uuid')->all();
        }

        $links = [];
        foreach ($uuidsByVehicle as $id => $uuids) {
            $links[$id] = [];
            foreach ($uuids as $uuid) {
                if (isset($idsByUuid[$uuid])) {
                    $links[$id][] = $idsByUuid[$uuid];
                }
            }
        }
        ImportPivotSync::syncIdsForLockedParents(new VehicleData()->installedItems(), $links);

        return true;
    }

    private static function extractPortUuids(array $loadout): array
    {
        $uuids = [];
        foreach ($loadout as $port) {
            $uuid = $port['UUID'] ?? null;
            if (is_string($uuid) && $uuid !== '') {
                $uuids[] = $uuid;
            }
            if (isset($port['Loadout']) && is_array($port['Loadout'])) {
                $uuids = array_merge($uuids, self::extractPortUuids($port['Loadout']));
            }
        }

        return array_unique(array_filter($uuids));
    }
}

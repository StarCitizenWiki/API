<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\Concerns;

use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

trait ResolvesGameVersion
{
    protected function gameVersion(): GameVersion
    {
        $gameVersion = request()->attributes->get('game_version');

        if ($gameVersion instanceof GameVersion) {
            return $gameVersion;
        }

        $resolved = GameVersion::resolveRequestedOrDefault($this->gameVersionCode());
        request()->attributes->set('game_version', $resolved);

        return $resolved;
    }

    protected function gameVersionCode(): ?string
    {
        $code = request()->attributes->get('game_version_code');

        if ($code !== null) {
            return $code;
        }

        $code = request()->query('version');
        request()->attributes->set('game_version_code', $code);

        return $code;
    }

    protected function loadItemForVersion(string $uuid): ?Item
    {
        foreach (['eager_loaded_game_items', 'eager_loaded_port_items'] as $attribute) {
            $eagerLoaded = request()->attributes->get($attribute);

            if ($eagerLoaded !== null && $eagerLoaded->has($uuid)) {
                $cached = $eagerLoaded->get($uuid);

                if ($cached instanceof ItemData) {
                    $cached->item->setRelation('data', collect([$cached]));

                    return $cached->item;
                }

                return $cached;
            }
        }

        $version = $this->gameVersion();

        return Item::query()
            ->where('uuid', $uuid)
            ->with([
                'data' => static function ($builder) use ($version): void {
                    $builder
                        ->where('game_version_id', $version->id)
                        ->with(['manufacturer', 'gameVersion', 'variantGroupItem']);
                },
            ])
            ->first();
    }

    /**
     * @return ItemData|null The item data with required relations, or null if not found
     */
    protected function loadItemDataForVersion(string $uuid): ?ItemData
    {
        $eagerLoaded = request()->attributes->get('eager_loaded_port_items');

        if ($eagerLoaded !== null && $eagerLoaded->has($uuid)) {
            return $eagerLoaded->get($uuid);
        }

        $version = $this->gameVersion();

        return ItemData::query()
            ->where('game_version_id', $version->id)
            ->whereHas('item', fn (Builder $query) => $query->where('uuid', $uuid))
            ->with(['item', 'manufacturer', 'gameVersion', 'variantGroupItem'])
            ->first();
    }

    /**
     * @param  array<int, string>  $uuids
     * @return Collection<string, ItemData> Collection keyed by item UUID
     */
    protected function eagerLoadPortItemData(array $uuids): Collection
    {
        if ($uuids === []) {
            return collect();
        }

        return ItemData::query()
            ->forRequestedOrDefaultVersion($this->gameVersionCode())
            ->whereHas('item', fn (Builder $query) => $query->whereIn('uuid', $uuids))
            ->with(['item', 'manufacturer', 'gameVersion', 'variantGroupItem'])
            ->get()
            ->keyBy(fn (ItemData $itemData) => $itemData->item->uuid);
    }

    protected function loadVehicleForVersion(string $uuid): ?Vehicle
    {
        return Vehicle::query()
            ->where('uuid', $uuid)
            ->with([
                'data' => fn ($query) => $query->selectLink()->where('game_version_id', $this->gameVersion()->id),
            ])
            ->first(['id', 'uuid', 'slug']);
    }

    protected function scopeItemForVersion(Builder $query): Builder
    {
        return $query->withDataForVersion($this->gameVersionCode());
    }
}

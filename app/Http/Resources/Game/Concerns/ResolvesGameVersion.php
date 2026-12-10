<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\Concerns;

use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\Vehicle;
use App\Models\Game\VehicleData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

trait ResolvesGameVersion
{
    private const array ITEM_DATA_RELATIONS = ['manufacturer', 'gameVersion', 'variantGroupItem'];

    /**
     * Get the resolved GameVersion for this request.
     *
     * The version is resolved once per request by ResolveGameVersion middleware
     * and stored in request attributes for efficient access.
     */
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

    /**
     * Get the game version code from the request (may be null for default).
     */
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

    /**
     * Load an Item with data for the current game version.
     *
     * This method ensures the item is loaded with version-specific ItemData
     * matching the request's resolved game version.
     *
     * @param  string  $uuid  The item UUID to load
     * @return Item|null The item with loaded data, or null if not found
     */
    protected function loadItemForVersion(string $uuid): ?Item
    {
        return $this->loadItemDataForVersion($uuid)?->item;
    }

    /**
     * Load ItemData for the current game version by item UUID.
     *
     * @param  string  $uuid  The item UUID to load
     * @return ItemData|null The item data with its item bound to this row, or null if not found
     */
    protected function loadItemDataForVersion(string $uuid): ?ItemData
    {
        $itemData = $this->itemDataCache()->getOrPut(strtolower($uuid), fn (): ?ItemData => $this->itemDataQueryForVersion()
            ->whereHas('item', fn (Builder $query) => $query->where('uuid', $uuid))
            ->first());

        if ($itemData !== null) {
            $itemData->item->setRelation('data', collect([$itemData]));
        }

        return $itemData;
    }

    /** @return Collection<string, ItemData|null> Item data by UUID, including misses for the request version. */
    protected function itemDataCache(): Collection
    {
        $attributes = request()->attributes;
        if (! $attributes->has('eager_loaded_game_items')) {
            $attributes->set('eager_loaded_game_items', collect());
        }

        return $attributes->get('eager_loaded_game_items');
    }

    protected function eagerLoadVehiclePortItems(VehicleData $vehicleData): void
    {
        $linkedItemIds = $vehicleData->installedItems()->select('game_item_data.item_id');
        $items = Item::query()
            ->whereIn('id', $linkedItemIds)
            ->with(['data' => static fn (HasMany $data): HasMany => $data
                ->chaperone('item')
                ->where('game_version_id', $vehicleData->game_version_id)
                ->with(self::ITEM_DATA_RELATIONS)])
            ->get(['id', 'uuid', 'slug', 'updated_at']);

        $cache = $this->itemDataCache();
        foreach ($items as $item) {
            $cache->put($item->uuid, $item->data->first());
        }
    }

    /**
     * Eager load ItemData for multiple item UUIDs to prevent N+1 queries.
     *
     * @param  array<int, string>  $uuids  The item UUIDs to load
     * @return Collection<int, ItemData> Matching rows to inspect for nested ports
     */
    protected function eagerLoadPortItemData(array $uuids): Collection
    {
        if ($uuids === []) {
            return collect();
        }

        $items = $this->itemDataQueryForVersion()
            ->whereHas('item', fn (Builder $query) => $query->whereIn('uuid', $uuids))
            ->get();

        // PostgreSQL returns canonical UUIDs even when a port uses capitals, braces, or different hyphens.
        $byHex = $items->keyBy(static fn (ItemData $itemData): string => str_replace('-', '', $itemData->item->uuid));
        $cache = $this->itemDataCache();
        foreach ($uuids as $uuid) {
            $key = strtolower($uuid);
            $cache->put($key, $byHex->get(str_replace(['-', '{', '}'], '', $key)));
        }

        return $items;
    }

    /** @return Builder<ItemData> */
    private function itemDataQueryForVersion(): Builder
    {
        return ItemData::query()
            ->where('game_version_id', $this->gameVersion()->id)
            ->with(['item', ...self::ITEM_DATA_RELATIONS]);
    }

    /**
     * Load a Vehicle with data for the current game version.
     *
     * @param  string  $uuid  The vehicle UUID to load
     * @return Vehicle|null The vehicle with loaded data, or null if not found
     */
    protected function loadVehicleForVersion(string $uuid): ?Vehicle
    {
        return Vehicle::query()
            ->where('uuid', $uuid)
            ->with([
                'data' => fn ($query) => $query->where('game_version_id', $this->gameVersion()->id),
            ])
            ->first();
    }

    /**
     * Apply version filtering to an Item query builder.
     *
     * Use this when you need to customize the query before execution.
     */
    protected function scopeItemForVersion(Builder $query): Builder
    {
        return $query->withDataForVersion($this->gameVersionCode());
    }
}

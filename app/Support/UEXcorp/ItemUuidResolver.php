<?php

declare(strict_types=1);

namespace App\Support\UEXcorp;

use App\Models\Game\Item;
use App\Models\Game\ItemData;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Resolves UEX item rows to wiki item UUIDs.
 *
 * UEX UUIDs can belong to a different item, so an unambiguous name match wins over the UEX UUID.
 */
final class ItemUuidResolver
{
    /** @var array<string, string> wiki uuid => normalized name */
    private array $nameByUuid = [];

    /** @var array<string, string|null> normalized name => wiki uuid, null when several player-relevant items share the name */
    private array $uuidByName = [];

    /** @var Collection<string, string> slug => wiki uuid */
    private readonly Collection $uuidBySlug;

    /** @var array<string, string> uex uuid => wiki uuid */
    private readonly array $uuidOverrides;

    /** @var array<string, string> uex item name => wiki uuid, for items without a UEX UUID */
    private readonly array $nameOverrides;

    public function __construct(int $gameVersionId)
    {
        $this->uuidOverrides = config('uexcorp.item_uuid_overrides', []);
        $this->nameOverrides = config('uexcorp.item_name_to_uuid_overrides', []);

        $this->uuidBySlug = Item::query()
            ->whereNotNull('slug')
            ->where('slug', '!=', '')
            ->pluck('uuid', 'slug');

        $items = ItemData::query()
            ->where('game_item_data.game_version_id', $gameVersionId)
            ->join('game_items', 'game_item_data.item_id', '=', 'game_items.id')
            ->toBase()
            ->get(['game_items.uuid', 'game_item_data.name', 'game_item_data.is_player_relevant']);

        foreach ($items as $item) {
            $name = Str::slug($item->name ?? '');

            if ($name === '') {
                continue;
            }

            $this->nameByUuid[$item->uuid] = $name;

            if (! $item->is_player_relevant) {
                continue;
            }

            $this->uuidByName[$name] = array_key_exists($name, $this->uuidByName) ? null : $item->uuid;
        }
    }

    public function resolve(?string $uexUuid, ?string $itemName): ?string
    {
        $name = Str::slug($itemName ?? '');

        if ($uexUuid === null || $uexUuid === '') {
            return $this->nameOverrides[$itemName ?? '']
                ?? $this->uuidByName[$name]
                ?? $this->uuidBySlug->get($name);
        }

        if (isset($this->uuidOverrides[$uexUuid])) {
            return $this->uuidOverrides[$uexUuid];
        }

        if ($name === '' || ($this->nameByUuid[$uexUuid] ?? null) === $name) {
            return $uexUuid;
        }

        return $this->uuidByName[$name] ?? $uexUuid;
    }

    /**
     * Whether the row's UEX UUID belongs to a different item than the one its name resolves to.
     */
    public function isMisfiled(string $uexUuid, string $wikiUuid): bool
    {
        return $wikiUuid !== $uexUuid && ! isset($this->uuidOverrides[$uexUuid]);
    }
}

<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Jobs\Game\Concerns\BuildsUexLinks;
use App\Jobs\Game\Concerns\FiltersUexVersions;
use App\Jobs\Game\Concerns\MapsUexPrices;
use App\Jobs\Game\Concerns\UexPriceJobDefaults;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Support\UEXcorp\TerminalLocationMapper;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

class EnrichItemPrices implements ShouldQueue
{
    use Batchable;
    use BuildsUexLinks;
    use Dispatchable;
    use FiltersUexVersions;
    use InteractsWithQueue;
    use MapsUexPrices;
    use Queueable;
    use SerializesModels;
    use UexPriceJobDefaults;

    public int $tries = 3;

    public int $timeout = 600;

    /**
     * @param  array<int, string>  $itemUuids
     */
    public function __construct(
        private readonly int $gameVersionId,
        private readonly array $itemUuids,
        private readonly ?string $previousVersionCode = null,
    ) {}

    public function handle(): void
    {
        if (! $this->prepareVersionFilter()) {
            return;
        }

        $items = Item::query()
            ->whereIn('uuid', $this->itemUuids)
            ->pluck('id', 'uuid');

        $itemDataCollection = ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('item_id', $items->values())
            ->whereNotNull('uex_prices')
            ->get()
            ->keyBy('item_id');

        $mapper = new TerminalLocationMapper($this->gameVersionId);

        $locationDataLookup = $this->locationDataLookup();

        $updatedCount = 0;

        foreach ($this->itemUuids as $uuid) {
            $itemId = $items->get($uuid);

            if ($itemId === null) {
                continue;
            }

            $itemData = $itemDataCollection->get($itemId);

            if ($itemData === null) {
                continue;
            }

            $enriched = $this->enrichItem($uuid, $itemData, $mapper, $locationDataLookup);

            if ($enriched) {
                $updatedCount++;
            }
        }

        Log::info('UEX item prices enrichment chunk completed', [
            'count' => $updatedCount,
            'chunk_size' => count($this->itemUuids),
            'game_version_id' => $this->gameVersionId,
        ]);
    }

    /**
     * @param  Collection<string, int>  $locationDataLookup
     */
    private function enrichItem(
        string $uuid,
        ItemData $itemData,
        TerminalLocationMapper $mapper,
        Collection $locationDataLookup,
    ): bool {
        $apiUrl = config('uexcorp.api_url');

        $storedPrices = $itemData->uex_prices;
        $uexIds = collect($storedPrices)->pluck('uex_item_id')->filter()->unique()->values()->all();
        $apiPrices = [];

        foreach ($uexIds as $uexId) {
            $response = Http::timeout(30)->get("{$apiUrl}/items_prices", ['id_item' => $uexId]);

            usleep(self::THROTTLE_MICROSECONDS);

            if (! $response->successful()) {
                Log::warning('UEX per-item price API failed', [
                    'uuid' => $uuid,
                    'uex_id' => $uexId,
                    'status' => $response->status(),
                ]);

                return false;
            }

            $rows = $this->decodeUexRows($response, "item {$uexId} prices");
            if ($rows === []) {
                return false;
            }

            if (! array_any($rows, self::hasValidTerminalId(...))) {
                throw new UnexpectedValueException("No valid terminals for UEX item {$uexId}");
            }

            foreach ($rows as $row) {
                $apiPrices[] = [...$row, 'id_item' => $uexId];
            }
        }

        if ($apiPrices === []) {
            return false;
        }

        $mapped = $this->mapTerminalPrices(
            collect($apiPrices),
            $mapper,
            $locationDataLookup,
            ['price_buy', 'price_sell'],
            uexIdField: 'id_item',
            trailingFields: fn (array $p): array => ['uex_link' => self::buildItemLink($p['item_name'] ?? null), 'uex_item_id' => $p['id_item']],
            enrichment: true,
            storedPrices: $storedPrices,
        );

        if ($mapped === []) {
            Log::warning('UEX item prices enrichment rejected every row', [
                'uuid' => $uuid,
                'uex_ids' => $uexIds,
            ]);
        } elseif ($this->coversStoredTerminals($apiPrices, $storedPrices)) {
            $itemData->update(['uex_prices' => $mapped]);
        }

        return true;
    }

    protected function failedLogMessage(): string
    {
        return 'UEX item prices enrichment job failed';
    }

    /**
     * @return array<string, mixed>
     */
    protected function failedLogContext(): array
    {
        return ['chunk_size' => count($this->itemUuids)];
    }
}

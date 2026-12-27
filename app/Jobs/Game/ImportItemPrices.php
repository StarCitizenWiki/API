<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Jobs\Game\Concerns\BuildsUexLinks;
use App\Jobs\Game\Concerns\FiltersUexVersions;
use App\Jobs\Game\Concerns\MapsUexPrices;
use App\Jobs\Game\Concerns\UexPriceJobDefaults;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\Vehicle;
use App\Models\Game\VehicleData;
use App\Support\UEXcorp\ItemUuidResolver;
use App\Support\UEXcorp\TerminalLocationMapper;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ImportItemPrices implements ShouldQueue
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

    public int $timeout = 300;

    private const string API_URL = 'https://api.uexcorp.uk/2.0/items_prices_all';

    public function __construct(
        private readonly int $gameVersionId,
        private readonly ?string $previousVersionCode = null,
    ) {}

    public function handle(): void
    {
        if (! $this->prepareVersionFilter()) {
            return;
        }

        $response = Http::timeout(60)->get(self::API_URL);

        if (! $response->successful()) {
            Log::error('UEX API request failed', [
                'status' => $response->status(),
                'game_version_id' => $this->gameVersionId,
            ]);

            $exception = $response->toException();
            if ($exception !== null) {
                throw $exception;
            }

            return;
        }

        $data = $this->decodeUexRows($response, 'bulk item prices');

        $mapper = new TerminalLocationMapper($this->gameVersionId);
        $this->processPrices($data, $mapper);
        $this->processVehiclePrices($mapper);
    }

    private function processPrices(array $apiData, TerminalLocationMapper $mapper): void
    {
        $resolver = new ItemUuidResolver($this->gameVersionId);
        $grouped = collect();
        $nameMatchedUuids = [];
        $misfiled = [];
        $misfiledIds = [];

        foreach (collect($apiData)->groupBy(fn (array $p): string => strtolower($p['item_uuid'] ?? '').'|'.($p['item_name'] ?? ''), preserveKeys: true) as $prices) {
            $uexUuid = strtolower($prices->first()['item_uuid'] ?? '');
            $itemName = $prices->first()['item_name'] ?? null;
            $wikiUuid = $resolver->resolve($uexUuid, $itemName);

            if ($wikiUuid === null) {
                continue;
            }

            if ($uexUuid === '') {
                $nameMatchedUuids[$wikiUuid] = true;
            } elseif ($resolver->isMisfiled($uexUuid, $wikiUuid)) {
                $misfiled[] = ['name' => $itemName, 'uex_uuid' => $uexUuid, 'wiki_uuid' => $wikiUuid];
                $misfiledIds[$uexUuid] = [...($misfiledIds[$uexUuid] ?? []), ...$prices->pluck('id_item')->filter()->unique()];
            }

            $grouped->put($wikiUuid, $grouped->get($wikiUuid, collect())->union($prices));
        }

        if ($misfiled !== []) {
            Log::warning('UEX item UUIDs contradict item names', [
                'count' => count($misfiled),
                'items' => array_slice($misfiled, 0, 50),
            ]);
        }

        $uuids = $grouped->keys()->all();

        if ($uuids === []) {
            Log::warning('UEX API returned no item UUIDs');

            return;
        }

        $misfiledIds = array_diff_key($misfiledIds, $grouped->all());
        $items = Item::query()
            ->whereIn('uuid', [...$uuids, ...array_keys($misfiledIds)])
            ->pluck('id', 'uuid');

        $missingUuids = collect($uuids)->diff($items->keys());
        if ($missingUuids->isNotEmpty()) {
            Log::warning('UEX items not found in database', [
                'count' => $missingUuids->count(),
                'uuids' => $missingUuids->take(10)->toArray(),
            ]);
        }

        $itemDataCollection = ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('item_id', $items->values())
            ->get()
            ->keyBy('item_id');

        $locationDataLookup = $this->locationDataLookup();

        $updatedCount = 0;

        foreach ($grouped as $uuid => $prices) {
            $itemId = $items->get($uuid);

            if ($itemId === null) {
                continue;
            }

            $itemData = $itemDataCollection->get($itemId);

            if ($itemData === null) {
                Log::debug('ItemData not found for item', [
                    'item_id' => $itemId,
                    'game_version_id' => $this->gameVersionId,
                ]);

                continue;
            }

            $mapped = $this->mapTerminalPrices(
                $prices->sortKeys(),
                $mapper,
                $locationDataLookup,
                ['price_buy', 'price_sell'],
                uexIdField: 'id_item',
                trailingFields: fn (array $p): array => ['uex_link' => self::buildItemLink($p['item_name'] ?? null), 'uex_item_id' => $p['id_item'] ?? null],
                storedPrices: $itemData->uex_prices,
            );

            $itemData->update(['uex_prices' => $mapped]);

            $updatedCount++;
        }

        foreach ($misfiledIds as $uuid => $ids) {
            $itemData = $itemDataCollection->get($items->get($uuid));
            if ($itemData?->uex_prices === null) {
                continue;
            }

            $stored = collect($itemData->uex_prices);
            $remaining = $stored->whereNotNull('uex_item_id')->isEmpty()
                ? []
                : $stored->whereNotIn('uex_item_id', $ids)->values()->all();

            $itemData->update(['uex_prices' => $remaining ?: null]);
        }

        Log::info('UEX prices imported', [
            'count' => $updatedCount,
            'game_version_id' => $this->gameVersionId,
            'slug_matched_empty_uuid' => count($nameMatchedUuids),
        ]);
    }

    private function processVehiclePrices(TerminalLocationMapper $mapper): void
    {
        $apiUrl = config('uexcorp.api_url');

        $vehiclesResponse = Http::timeout(60)->get("{$apiUrl}/vehicles");

        if (! $vehiclesResponse->successful()) {
            Log::error('UEX vehicles API request failed', [
                'status' => $vehiclesResponse->status(),
                'game_version_id' => $this->gameVersionId,
            ]);

            return;
        }

        $vehiclesList = collect($this->decodeUexRows($vehiclesResponse, 'vehicle list'));

        if ($vehiclesList->isEmpty()) {
            Log::warning('UEX vehicles API returned empty data');

            return;
        }

        $uuidOverrides = collect(config('uexcorp.vehicle_uuid_overrides', []));
        $nameOverrides = collect(config('uexcorp.vehicle_name_to_uuid_overrides', []));

        $idVehicleToUuid = $this->buildVehicleIdMapping($vehiclesList, $uuidOverrides, $nameOverrides);

        $purchasePrices = $this->fetchBulkPrices("{$apiUrl}/vehicles_purchases_prices_all", 'purchase');
        $rentalPrices = $this->fetchBulkPrices("{$apiUrl}/vehicles_rentals_prices_all", 'rental');

        $locationDataLookup = $this->locationDataLookup();

        $vehicleUuids = $idVehicleToUuid->values()->unique()->filter()->values()->toArray();

        $vehicleIds = Vehicle::query()
            ->whereIn('uuid', $vehicleUuids)
            ->pluck('id', 'uuid');

        $vehicleDataCollection = VehicleData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('vehicle_id', $vehicleIds->values())
            ->get()
            ->keyBy('vehicle_id');

        $vehicleIdToVehicleDataId = collect();
        foreach ($vehicleIds as $uuid => $vehicleId) {
            $vehicleData = $vehicleDataCollection->get($vehicleId);
            if ($vehicleData !== null) {
                $vehicleIdToVehicleDataId->put($uuid, $vehicleData);
            }
        }

        $purchaseGrouped = $purchasePrices->groupBy(fn (array $price) => $idVehicleToUuid->get($price['id_vehicle'] ?? null));
        $rentalGrouped = $rentalPrices->groupBy(fn (array $price) => $idVehicleToUuid->get($price['id_vehicle'] ?? null));
        $uuidToIds = $idVehicleToUuid->filter()->groupBy(fn ($uuid) => $uuid, preserveKeys: true);

        $updatedCount = 0;

        foreach ($uuidToIds as $wikiUuid => $ids) {
            if ($wikiUuid === null) {
                continue;
            }

            $vehicleData = $vehicleIdToVehicleDataId->get($wikiUuid);

            if ($vehicleData === null) {
                continue;
            }

            $purchases = $purchaseGrouped->get($wikiUuid, collect());
            $rentals = $rentalGrouped->get($wikiUuid, collect());

            $jsonValues = [];

            if ($purchases->isNotEmpty()) {
                $jsonValues['uex_purchase_prices'] = $this->mapTerminalPrices(
                    $purchases,
                    $mapper,
                    $locationDataLookup,
                    ['price_buy'],
                    uexIdField: 'id_vehicle',
                    trailingFields: fn (array $p, int $terminalId): array => [
                        'uex_link' => self::buildVehicleLink($terminalId, 'price_buy'),
                        'uex_vehicle_id' => self::positiveUexId($p['id_vehicle']),
                    ],
                    storedPrices: $vehicleData->uex_purchase_prices,
                );
            }

            if ($rentals->isNotEmpty()) {
                $jsonValues['uex_rental_prices'] = $this->mapTerminalPrices(
                    $rentals,
                    $mapper,
                    $locationDataLookup,
                    ['price_rent'],
                    uexIdField: 'id_vehicle',
                    trailingFields: fn (array $p, int $terminalId): array => [
                        'uex_link' => self::buildVehicleLink($terminalId, 'price_rent'),
                        'uex_vehicle_id' => self::positiveUexId($p['id_vehicle']),
                    ],
                    storedPrices: $vehicleData->uex_rental_prices,
                );
            }

            if ($jsonValues !== []) {
                $vehicleData->update($jsonValues);

                $updatedCount++;
            }
        }

        Log::info('UEX vehicle prices imported', [
            'count' => $updatedCount,
            'game_version_id' => $this->gameVersionId,
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $vehiclesList
     * @param  Collection<string, string>  $uuidOverrides
     * @param  Collection<string, string>  $nameOverrides
     * @return Collection<int, string>
     */
    private function buildVehicleIdMapping(Collection $vehiclesList, Collection $uuidOverrides, Collection $nameOverrides): Collection
    {
        $mapping = collect();

        foreach ($vehiclesList as $vehicle) {
            if (! is_array($vehicle) || ! array_key_exists('id', $vehicle)) {
                continue;
            }

            $idVehicle = (int) $vehicle['id'];
            $uexUuid = $vehicle['uuid'] ?? null;
            $vehicleName = $vehicle['name'] ?? null;

            if ($nameOverrides->has($vehicleName)) {
                $mapping->put($idVehicle, $nameOverrides->get($vehicleName));

                continue;
            }

            if ($uexUuid === null || $uexUuid === '') {
                $mapping->put($idVehicle, null);

                continue;
            }

            $mapping->put($idVehicle, $uuidOverrides->get($uexUuid, $uexUuid));
        }

        return $mapping;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchBulkPrices(string $url, string $type): Collection
    {
        $response = Http::timeout(60)->get($url);

        if (! $response->successful()) {
            Log::error("UEX vehicle {$type} prices API failed", [
                'status' => $response->status(),
                'game_version_id' => $this->gameVersionId,
            ]);

            throw $response->toException() ?? new RequestException($response);
        }

        return collect($this->decodeUexRows($response, "bulk vehicle {$type} prices"));
    }

    protected function reportMissingGameVersion(): void
    {
        Log::error('Game version not found', ['game_version_id' => $this->gameVersionId]);
    }

    protected function failedLogMessage(): string
    {
        return 'UEX price import job failed';
    }
}

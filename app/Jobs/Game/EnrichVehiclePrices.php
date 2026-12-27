<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Jobs\Game\Concerns\BuildsUexLinks;
use App\Jobs\Game\Concerns\FiltersUexVersions;
use App\Jobs\Game\Concerns\MapsUexPrices;
use App\Jobs\Game\Concerns\UexPriceJobDefaults;
use App\Models\Game\Vehicle;
use App\Models\Game\VehicleData;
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

class EnrichVehiclePrices implements ShouldQueue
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
     * @param  array<int, string>  $vehicleUuids
     * @param  array<string, string>  $uuidToUexUuidMap
     * @param  array<string, int>  $uuidToUexIdMap
     */
    public function __construct(
        private readonly int $gameVersionId,
        private readonly array $vehicleUuids,
        private readonly array $uuidToUexUuidMap = [],
        private readonly array $uuidToUexIdMap = [],
        private readonly ?string $previousVersionCode = null,
    ) {}

    public function handle(): void
    {
        if (! $this->prepareVersionFilter()) {
            return;
        }

        $uuidMap = collect($this->uuidToUexUuidMap);
        $idMap = collect($this->uuidToUexIdMap);

        $vehicles = Vehicle::query()
            ->whereIn('uuid', $this->vehicleUuids)
            ->pluck('id', 'uuid');

        $vehicleDataCollection = VehicleData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('vehicle_id', $vehicles->values())
            ->where(fn ($q) => $q->whereNotNull('uex_purchase_prices')->orWhereNotNull('uex_rental_prices'))
            ->get()
            ->keyBy('vehicle_id');

        $mapper = new TerminalLocationMapper($this->gameVersionId);

        $locationDataLookup = $this->locationDataLookup();

        $apiUrl = config('uexcorp.api_url');
        $updatedCount = 0;

        foreach ($this->vehicleUuids as $wikiUuid) {
            $vehicleId = $vehicles->get($wikiUuid);

            if ($vehicleId === null) {
                continue;
            }

            $vehicleData = $vehicleDataCollection->get($vehicleId);

            if ($vehicleData === null) {
                continue;
            }

            [$uexUuid, $uexId] = $this->resolveUexApiId($wikiUuid, $uuidMap, $idMap);

            if ($uexUuid === '' && $uexId === null) {
                continue;
            }

            $enriched = $this->enrichVehicle($apiUrl, $uexUuid, $uexId, $vehicleData, $mapper, $locationDataLookup);

            if ($enriched) {
                $updatedCount++;
            }

            usleep(self::THROTTLE_MICROSECONDS);
        }

        Log::info('UEX vehicle prices enrichment chunk completed', [
            'count' => $updatedCount,
            'chunk_size' => count($this->vehicleUuids),
            'game_version_id' => $this->gameVersionId,
        ]);
    }

    /**
     * @param  Collection<string, int>  $locationDataLookup
     */
    private function enrichVehicle(
        string $apiUrl,
        string $uexUuid,
        ?int $uexId,
        VehicleData $vehicleData,
        TerminalLocationMapper $mapper,
        Collection $locationDataLookup,
    ): bool {
        $query = ($uexUuid !== '')
            ? ['uuid' => $uexUuid]
            : ['id_vehicle' => $uexId];

        $purchaseResponse = Http::timeout(30)->get("{$apiUrl}/vehicles_purchases_prices", $query);
        $rentalResponse = Http::timeout(30)->get("{$apiUrl}/vehicles_rentals_prices", $query);

        if (! $purchaseResponse->successful()) {
            Log::warning('UEX vehicle purchase price API failed', [
                'uuid' => $uexUuid,
                'uex_id' => $uexId,
                'status' => $purchaseResponse->status(),
            ]);
        }

        if (! $rentalResponse->successful()) {
            Log::warning('UEX vehicle rental price API failed', [
                'uuid' => $uexUuid,
                'uex_id' => $uexId,
                'status' => $rentalResponse->status(),
            ]);
        }

        $vehicle = $uexUuid !== '' ? $uexUuid : $uexId;
        $purchaseData = $purchaseResponse->successful() ? $this->decodeUexRows($purchaseResponse, "vehicle {$vehicle} purchase prices") : [];
        $rentalData = $rentalResponse->successful() ? $this->decodeUexRows($rentalResponse, "vehicle {$vehicle} rental prices") : [];

        if ($purchaseData === [] && $rentalData === []) {
            return false;
        }

        $jsonValues = [];
        $requestedId = $query['id_vehicle'] ?? null;

        if ($purchaseData !== []) {
            $mapped = $this->mapEnrichedPrices(
                collect($purchaseData),
                $mapper,
                $locationDataLookup,
                'price_buy',
                $vehicleData->uex_purchase_prices,
                $requestedId,
            );

            if ($mapped === []) {
                Log::warning('UEX vehicle purchase prices enrichment rejected every row', [
                    'uuid' => $uexUuid,
                    'uex_id' => $uexId,
                ]);
            } elseif ($this->coversStoredTerminals($purchaseData, $vehicleData->uex_purchase_prices)) {
                $jsonValues['uex_purchase_prices'] = $mapped;
            }
        }

        if ($rentalData !== []) {
            $mapped = $this->mapEnrichedPrices(
                collect($rentalData),
                $mapper,
                $locationDataLookup,
                'price_rent',
                $vehicleData->uex_rental_prices,
                $requestedId,
            );

            if ($mapped === []) {
                Log::warning('UEX vehicle rental prices enrichment rejected every row', [
                    'uuid' => $uexUuid,
                    'uex_id' => $uexId,
                ]);
            } elseif ($this->coversStoredTerminals($rentalData, $vehicleData->uex_rental_prices)) {
                $jsonValues['uex_rental_prices'] = $mapped;
            }
        }

        if ($jsonValues !== []) {
            $vehicleData->update($jsonValues);
        }

        return true;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $apiPrices
     * @param  Collection<string, int>  $locationDataLookup
     * @param  array<int, array<string, mixed>>|null  $storedPrices
     * @return list<array<string, mixed>>
     */
    private function mapEnrichedPrices(
        Collection $apiPrices,
        TerminalLocationMapper $mapper,
        Collection $locationDataLookup,
        string $priceField,
        ?array $storedPrices,
        ?int $requestedId,
    ): array {
        return $this->mapTerminalPrices(
            $apiPrices->map(fn (array $price): array => [...$price, 'id_vehicle' => $price['id_vehicle'] ?? $requestedId]),
            $mapper,
            $locationDataLookup,
            [$priceField],
            uexIdField: 'id_vehicle',
            trailingFields: fn (array $p, int $terminalId): array => [
                'uex_link' => self::buildVehicleLink($terminalId, $priceField),
                'uex_vehicle_id' => self::positiveUexId($p['id_vehicle']),
            ],
            enrichment: true,
            storedPrices: $storedPrices,
        );
    }

    /**
     * @param  Collection<string, string>  $uuidToUexUuidMap
     * @param  Collection<string, int>  $uuidToUexIdMap
     * @return array{0: string, 1: int|null}
     */
    private function resolveUexApiId(string $uuid, Collection $uuidToUexUuidMap, Collection $uuidToUexIdMap): array
    {
        $uexUuid = $uuidToUexUuidMap->get($uuid, $uuid);
        $uexId = $uuidToUexIdMap->get($uuid);

        if ($uexUuid === '' || ($uexUuid === $uuid && $uuidToUexIdMap->has($uuid))) {
            $uexUuid = '';
        }

        return [$uexUuid, $uexId];
    }

    protected function failedLogMessage(): string
    {
        return 'UEX vehicle prices enrichment job failed';
    }

    /**
     * @return array<string, mixed>
     */
    protected function failedLogContext(): array
    {
        return ['chunk_size' => count($this->vehicleUuids)];
    }
}

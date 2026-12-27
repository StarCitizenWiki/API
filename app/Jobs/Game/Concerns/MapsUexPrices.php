<?php

declare(strict_types=1);

namespace App\Jobs\Game\Concerns;

use App\Models\Game\StarmapLocationData;
use App\Support\UEXcorp\TerminalLocationMapper;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

trait MapsUexPrices
{
    private const array UEX_PRICE_IDS = [
        'id_item' => 'uex_item_id',
        'id_commodity' => 'uex_commodity_id',
        'id_vehicle' => 'uex_vehicle_id',
    ];

    /**
     * @return Collection<string, int>
     */
    private function locationDataLookup(): Collection
    {
        return StarmapLocationData::query()
            ->join('game_starmap_locations', 'game_starmap_location_data.starmap_location_id', '=', 'game_starmap_locations.id')
            ->where('game_starmap_location_data.game_version_id', $this->gameVersionId)
            ->pluck('game_starmap_location_data.id', 'game_starmap_locations.uuid');
    }

    /**
     * @param  array<int, array<string, mixed>>  $apiPrices
     * @param  array<int, array<string, mixed>>|null  $storedPrices
     */
    private function coversStoredTerminals(array $apiPrices, ?array $storedPrices): bool
    {
        return collect($apiPrices)
            ->filter(self::hasValidTerminalId(...))
            ->unique('id_terminal')
            ->count() >= count($storedPrices ?? []);
    }

    private static function hasValidTerminalId(array $price): bool
    {
        return self::positiveUexId($price['id_terminal'] ?? null) !== null;
    }

    private static function positiveUexId(mixed $value): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id > 0 ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $price
     * @param  array<string, mixed>|null  $stored
     * @param  list<string>  $priceFields
     * @param  key-of<self::UEX_PRICE_IDS>  $uexIdField
     */
    private function storedVersion(array $price, ?array $stored, array $priceFields, string $uexIdField): ?string
    {
        $version = $stored['game_version'] ?? null;
        if ($version === null || ! $this->matchesDatedPrice($price, $stored, $priceFields, $uexIdField)) {
            return null;
        }

        if (($stored['game_version_source'] ?? null) !== 'uex' && ! preg_match('/^\d+(\.\d+)+$/', $version)) {
            return null;
        }

        return $version;
    }

    /**
     * @param  array<string, mixed>  $price
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $priceFields
     * @param  key-of<self::UEX_PRICE_IDS>  $uexIdField
     */
    private function matchesDatedPrice(array $price, array $stored, array $priceFields, string $uexIdField): bool
    {
        $incomingId = $price[$uexIdField] ?? null;
        $storedId = $stored[self::UEX_PRICE_IDS[$uexIdField]] ?? null;
        $id = self::positiveUexId($incomingId);

        $matchesId = $id !== null
            ? $id === self::positiveUexId($storedId)
            : $uexIdField === 'id_item' && $incomingId === null && $storedId === null;

        return $matchesId
            && filter_var($price['date_modified'] ?? null, FILTER_VALIDATE_INT) > 0
            && ($stored['date_updated'] ?? null) === $price['date_updated']
            && array_all($priceFields, fn (string $field): bool => array_key_exists($field, $price)
                && array_key_exists($field, $stored)
                && self::normalizePriceAmount($stored[$field]) === self::normalizePriceAmount($price[$field]));
    }

    private static function normalizePriceAmount(mixed $amount): mixed
    {
        if (! is_numeric($amount)) {
            return $amount;
        }

        $number = $amount + 0;
        $integer = (int) $number;

        return (float) $integer === $number ? $integer : $number;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $prices
     * @param  Collection<string, int>  $locationDataLookup
     * @param  list<string>  $priceFields
     * @param  key-of<self::UEX_PRICE_IDS>  $uexIdField
     * @param  Closure(array<string, mixed>, int): array<string, mixed>  $trailingFields
     * @param  array<int, string>  $optionalFields
     * @param  array<int, array<string, mixed>>|null  $storedPrices
     * @return list<array<string, mixed>>
     */
    private function mapTerminalPrices(
        Collection $prices,
        TerminalLocationMapper $mapper,
        Collection $locationDataLookup,
        array $priceFields,
        string $uexIdField,
        Closure $trailingFields,
        array $optionalFields = [],
        bool $enrichment = false,
        ?array $storedPrices = null,
        bool $requireVersion = false,
    ): array {
        $storedByTerminal = collect($storedPrices)->keyBy('terminal_id');
        $eligible = collect();

        foreach ($prices->filter(self::hasValidTerminalId(...)) as $price) {
            $terminalId = (int) $price['id_terminal'];
            $price['id_terminal'] = $terminalId;
            $price['date_updated'] = Carbon::createFromTimestamp((int) ($price['date_modified'] ?? 0))->toIso8601String();
            $reportedVersion = $price['game_version'] ?? null;
            $price['game_version'] = $reportedVersion ?? $this->storedVersion($price, $storedByTerminal->get($terminalId), $priceFields, $uexIdField);

            $version = $enrichment ? $price['game_version'] : $reportedVersion;
            if ($requireVersion ? $this->isRecentVersion($version) : $this->isRecentOrUnversioned($version)) {
                $eligible->push($price);
            }
        }

        $selected = $eligible->groupBy('id_terminal')->map(function (Collection $rows): array {
            return $rows->reduce(function (?array $selected, array $row): array {
                if ($selected === null) {
                    return $row;
                }

                $date = $row['date_modified'] ?? null;
                $selectedDate = $selected['date_modified'] ?? null;

                return is_numeric($date) && (! is_numeric($selectedDate) || $date > $selectedDate) ? $row : $selected;
            });
        });

        return $selected
            ->sortByDesc('date_modified')
            ->map(function (array $p) use ($mapper, $locationDataLookup, $priceFields, $trailingFields, $optionalFields, $enrichment): array {
                $terminalId = (int) $p['id_terminal'];
                $locationUuid = $mapper->mapping->get($terminalId);

                $row = [
                    'terminal_id' => $terminalId,
                    'terminal_code' => $enrichment
                        ? ($p['terminal_code'] ?? $mapper->terminalCodes()->get($terminalId))
                        : $mapper->terminalCodes()->get($terminalId),
                    'terminal_name' => $p['terminal_name'],
                    'starmap_location_uuid' => $locationUuid,
                    'starmap_location_data_id' => $locationUuid !== null
                        ? $locationDataLookup->get($locationUuid)
                        : null,
                ];

                foreach ($priceFields as $priceField) {
                    $row[$priceField] = $p[$priceField];
                }

                foreach ($optionalFields as $optionalField) {
                    $row[$optionalField] = $p[$optionalField] ?? null;
                }

                $row['game_version'] = $p['game_version'];
                if ($row['game_version'] !== null) {
                    $row['game_version_source'] = 'uex';
                }
                $row['date_updated'] = $p['date_updated'];

                return [...$row, ...$trailingFields($p, $terminalId)];
            })
            ->values()
            ->all();
    }
}

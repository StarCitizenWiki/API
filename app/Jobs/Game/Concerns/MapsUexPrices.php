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
    /**
     * @return Collection<string, int> starmap location uuid => starmap_location_data id
     */
    private function locationDataLookup(): Collection
    {
        return StarmapLocationData::query()
            ->join('game_starmap_locations', 'game_starmap_location_data.starmap_location_id', '=', 'game_starmap_locations.id')
            ->where('game_starmap_location_data.game_version_id', $this->gameVersionId)
            ->pluck('game_starmap_location_data.id', 'game_starmap_locations.uuid');
    }

    /**
     * Guards against partial responses. Counts rows before version filtering, so outdated rows cannot block an update.
     *
     * @param  array<int, array<string, mixed>>  $apiPrices
     * @param  array<int, array<string, mixed>>|null  $storedPrices
     */
    private function coversStoredTerminals(array $apiPrices, ?array $storedPrices): bool
    {
        return collect($apiPrices)->unique('id_terminal')->count() >= count($storedPrices ?? []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $storedPrices
     * @return array<string, string> "terminal id|date updated" => version UEX reported
     */
    private function storedVersions(array $storedPrices): array
    {
        $versions = [];

        foreach ($storedPrices as $price) {
            $version = $price['game_version'] ?? '';

            // Prices stored by older imports carry this API's version codes, e.g. 4.10.3-LIVE.13165946.
            if (isset($price['terminal_id'], $price['date_updated']) && preg_match('/^\d+(\.\d+)+$/', $version)) {
                $versions["{$price['terminal_id']}|{$price['date_updated']}"] = $version;
            }
        }

        return $versions;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $prices
     * @param  Collection<string, int>  $locationDataLookup
     * @param  array<int, string>  $priceFields  price keys copied verbatim from the API row
     * @param  Closure(array<string, mixed>, int): array<string, mixed>  $trailingFields  row tail appended after date_updated; receives the API row and the terminal id
     * @param  array<int, string>  $optionalFields  keys copied with a null fallback, inserted after the price fields
     * @param  array<int, array<string, mixed>>|null  $storedPrices  supplies the version of unchanged prices, for bulk endpoints that do not report one
     * @param  bool  $rowsCarryTerminalCode  per-entity endpoints include terminal_code, bulk endpoints do not
     * @return array<int, array<string, mixed>>
     */
    private function mapTerminalPrices(
        Collection $prices,
        TerminalLocationMapper $mapper,
        Collection $locationDataLookup,
        array $priceFields,
        Closure $trailingFields,
        array $optionalFields = [],
        bool $rowsCarryTerminalCode = false,
        ?array $storedPrices = null,
    ): array {
        $locationMapping = $mapper->mapping;
        $storedVersions = $this->storedVersions($storedPrices ?? []);

        $selected = $prices->groupBy('id_terminal')->map(function (Collection $rows): array {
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
            ->map(function (array $p) use ($locationMapping, $mapper, $locationDataLookup, $priceFields, $trailingFields, $optionalFields, $rowsCarryTerminalCode, $storedVersions): array {
                $terminalId = (int) $p['id_terminal'];
                $locationUuid = $locationMapping->get($terminalId);

                $row = [
                    'terminal_id' => $terminalId,
                    'terminal_code' => $rowsCarryTerminalCode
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

                $dateUpdated = Carbon::createFromTimestamp((int) ($p['date_modified'] ?? 0))->toIso8601String();
                $row['game_version'] = $p['game_version'] ?? $storedVersions["{$terminalId}|{$dateUpdated}"] ?? null;
                $row['date_updated'] = $dateUpdated;

                return [...$row, ...$trailingFields($p, $terminalId)];
            })
            ->values()
            ->toArray();
    }
}

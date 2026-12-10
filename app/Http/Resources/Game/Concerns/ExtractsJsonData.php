<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\Concerns;

use App\Models\Game\ItemData;
use App\Models\Game\VehicleData;
use Closure;
use Illuminate\Http\Resources\MergeValue;
use Illuminate\Http\Resources\MissingValue;
use Illuminate\Support\Arr;

trait ExtractsJsonData
{
    /**
     * @param  string  $path  Dot notation path (e.g., 'Ports', 'HeatConnection.ThermalEnergyBase')
     */
    protected function extractFromStdItem(ItemData $itemData, string $path, mixed $default = null): mixed
    {
        $stdItem = $itemData->data['stdItem'] ?? null;

        if (! is_array($stdItem)) {
            return $default;
        }

        return Arr::get($stdItem, $path, $default);
    }

    /**
     * @param  string  $path  Dot notation path
     */
    protected function extractFromVehicleJson(VehicleData $vehicleData, string $path, mixed $default = null): mixed
    {
        return Arr::get($vehicleData->data, $path, $default);
    }

    protected function normalizeArray(mixed $value): ?array
    {
        if ($value === null || ! is_array($value)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  string  $type  Specification type (e.g., 'Shield', 'Weapon', 'PowerPlant')
     */
    protected function extractSpecification(ItemData $itemData, string $type): ?array
    {
        $spec = $itemData->data['stdItem'][$type] ?? null;

        if (! is_array($spec) || $spec === []) {
            return null;
        }

        return $spec;
    }

    protected function extractEntityTags(ItemData $itemData): array
    {
        $tags = $itemData->data['entity_tags'] ?? [];

        return is_array($tags) ? $tags : [];
    }

    protected function extractPorts(ItemData $itemData): array
    {
        $ports = $itemData->data['stdItem']['Ports'] ?? [];

        return is_array($ports) ? $ports : [];
    }

    protected function extractNumeric(ItemData $itemData, string $path, ?float $default = null): ?float
    {
        $value = $this->extractFromStdItem($itemData, $path, $default);

        if ($value === null) {
            return null;
        }

        return is_numeric($value) ? (float) $value : $default;
    }

    protected function extractInteger(ItemData $itemData, string $path, ?int $default = null): ?int
    {
        $value = $this->extractFromStdItem($itemData, $path, $default);

        if ($value === null) {
            return null;
        }

        return is_numeric($value) ? (int) $value : $default;
    }

    protected function extractString(ItemData $itemData, string $path, ?string $default = null): ?string
    {
        $value = $this->extractFromStdItem($itemData, $path, $default);

        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : $default;
    }

    protected function extractBoolean(ItemData $itemData, string $path, ?bool $default = null): ?bool
    {
        $value = $this->extractFromStdItem($itemData, $path, $default);

        if ($value === null) {
            return null;
        }

        return is_bool($value) ? $value : $default;
    }

    /**
     * @param  string  $path  Path within Raw structure
     */
    protected function extractFromRaw(ItemData $itemData, string $path, mixed $default = null): mixed
    {
        $raw = $itemData->data['Raw'] ?? null;

        if (! is_array($raw)) {
            return $default;
        }

        return Arr::get($raw, $path, $default);
    }

    protected function hasInStdItem(ItemData $itemData, string $path): bool
    {
        $stdItem = $itemData->data['stdItem'] ?? null;

        return is_array($stdItem) && Arr::has($stdItem, $path);
    }

    /**
     * @param  callable(mixed): array  $builder  Receives the value at $path; returns the array to merge.
     * @param  callable(mixed): bool|null  $predicate
     */
    protected function mergeFromStdItem(
        ItemData $itemData,
        string $path,
        Closure $builder,
        ?Closure $predicate = null,
    ): MergeValue|MissingValue {
        $value = $itemData->data['stdItem'] ?? null;

        if (is_array($value)) {
            foreach (explode('.', $path) as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    return new MissingValue;
                }
                $value = $value[$segment];
            }

            if ($predicate === null || $predicate($value)) {
                return new MergeValue($builder($value));
            }
        }

        return new MissingValue;
    }

    protected function extractArray(ItemData $itemData, string $path, bool $filterNulls = false): array
    {
        $value = $this->extractFromStdItem($itemData, $path, []);

        if (! is_array($value)) {
            return [];
        }

        if ($filterNulls) {
            return array_filter($value, static fn ($item) => $item !== null);
        }

        return $value;
    }
}

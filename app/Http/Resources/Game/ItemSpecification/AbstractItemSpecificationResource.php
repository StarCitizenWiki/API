<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\ItemSpecification;

use App\Http\Resources\AbstractBaseResource;
use App\Http\Resources\Game\Concerns\ExtractsJsonData;
use App\Support\Game\DamageTypes;
use Illuminate\Support\Arr;

abstract class AbstractItemSpecificationResource extends AbstractBaseResource
{
    use ExtractsJsonData;

    protected function specificationData(): array
    {
        return $this->parseSpecificationData($this->resource['data'] ?? $this->resource->data ?? null);
    }

    protected function parseSpecificationData(mixed $data): array
    {
        if ($data === null) {
            return [];
        }

        if (is_array($data)) {
            return $data;
        }

        if (is_object($data) && method_exists($data, 'toArray')) {
            return $data->toArray();
        }

        return [];
    }

    protected function extractStdItem(array $data): array
    {
        $stdItem = Arr::get($data, 'stdItem', []);

        if ($stdItem === [] && Arr::has($data, 'Item.stdItem')) {
            $stdItem = Arr::get($data, 'Item.stdItem', []);
        }

        return is_array($stdItem) ? $stdItem : [];
    }

    protected static function booleanFlag(mixed $value): ?bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => null,
        };
    }

    protected function buildDamageArray(array $damageData, ?string $typePrefix = null): array
    {
        $damages = [];
        $damageTypes = DamageTypes::ALL;

        foreach ($damageTypes as $type) {
            $damageValue = Arr::get($damageData, $type, 0);
            if ($damageValue > 0) {
                $damages[] = [
                    'type' => str_starts_with($typePrefix ?? $type, 'Impact') ? 'impact' : 'detonation',
                    'name' => $type,
                    'damage' => $damageValue,
                ];
            }
        }

        return $damages;
    }

    protected function calculateTotalDamage(array $damageData): float
    {
        $total = 0;
        $damageTypes = DamageTypes::ALL;

        foreach ($damageTypes as $type) {
            $total += Arr::get($damageData, $type, 0);
        }

        return $total;
    }
}

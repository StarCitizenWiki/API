<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\Item;

use App\Http\Resources\AbstractBaseResource;
use App\Models\Game\ItemData;
use App\Support\LegacyScuBox;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'item_inventory',
    title: 'Item Inventory',
    description: 'Container (Inventory) of an item, resolved from SCItemInventoryContainerComponentParams',
    properties: [
        new OA\Property(property: 'uuid', description: 'Unique identifier of the referenced InventoryContainer.', type: 'string', nullable: true),
        new OA\Property(property: 'width', description: 'Interior width in meters (interiorDimensions.x).', type: 'double', nullable: true, x: ['suffix' => ' m']),
        new OA\Property(property: 'height', description: 'Interior height in meters (interiorDimensions.z).', type: 'double', nullable: true, x: ['suffix' => ' m']),
        new OA\Property(property: 'length', description: 'Interior depth in meters (interiorDimensions.y).', type: 'double', nullable: true, x: ['suffix' => ' m']),
        new OA\Property(property: 'volume', description: 'Interior volume in cubic meters (width * height * length).', type: 'double', nullable: true, x: ['suffix' => ' m³']),
        new OA\Property(
            property: 'scu',
            description: 'Raw SCU capacity as set in game data.',
            type: 'double',
            example: 0.002,
            nullable: true,
            x: ['suffix' => ' SCU']
        ),
        new OA\Property(
            property: 'scu_converted',
            description: 'SCU capacity converted to the unit specified in the unit field (e.g. µSCU, cSCU, or SCU).',
            type: 'double',
            nullable: true,
            x: ['tabulator-formatter' => 'volumeWithUnit', 'formatter-params' => ['unitField' => 'inventory.unit']]
        ),
        new OA\Property(property: 'unit', description: 'Unit label displayed in the UI, e.g. "µSCU" or "SCU".', type: 'string', nullable: true),
        new OA\Property(
            property: 'micro_scu',
            description: 'Capacity in µSCU. Only present when unit exponent is 0 (standard SCU).',
            type: 'double',
            nullable: true,
            x: ['suffix' => ' µSCU']
        ),
        new OA\Property(property: 'open', description: 'Whether this is an open container (e.g. a cargo grid).', type: 'boolean', nullable: true),
        new OA\Property(property: 'external', description: 'Whether this container is externally accessible (e.g. a cargo pod).', type: 'boolean', nullable: true),
        new OA\Property(property: 'closed', description: 'Whether this is a closed container (e.g. a locker or personal storage).', type: 'boolean', nullable: true),
        new OA\Property(property: 'min_size', description: 'Minimum item dimensions accepted by this container in meters.', properties: [
            new OA\Property(property: 'x', description: 'Width in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
            new OA\Property(property: 'y', description: 'Depth in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
            new OA\Property(property: 'z', description: 'Height in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'max_size', description: 'Maximum item dimensions accepted by this container in meters.', properties: [
            new OA\Property(property: 'x', description: 'Width in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
            new OA\Property(property: 'y', description: 'Depth in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
            new OA\Property(property: 'z', description: 'Height in meters.', type: 'number', nullable: true, x: ['suffix' => ' m']),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'min_scu_box', description: 'Smallest standard box that satisfies the minimum item dimensions. Box sizes in SCU: 0.125, 1, 2, 4, 8, 16, 24, 32. Omitted when the minimum is 1 SCU.', type: 'number', example: 0.125, nullable: true, x: ['suffix' => ' SCU']),
        new OA\Property(property: 'max_scu_box', description: 'Largest standard box that fits in this container. Box sizes in SCU: 0.125, 1, 2, 4, 8, 16, 24, 32.', type: 'number', example: 24, nullable: true, x: ['suffix' => ' SCU']),
    ],
    type: 'object'
)]
/** @param array|ItemData $resource Raw inventory container data or an ItemData model */
class ItemInventoryResource extends AbstractBaseResource
{
    public function toArray(Request $request): array
    {
        if ($this->resource instanceof ItemData) {
            $data = $this->resource->data;
            $stdItem = $data['Item']['stdItem'] ?? $data['stdItem'] ?? [];
            $container = $stdItem['InventoryContainer'] ?? [];

            return $this->formatContainer($container);
        }

        return $this->formatContainer($this->resource instanceof \ArrayAccess
            ? $this->resource->toArray()
            : (array) $this->resource);
    }

    private function formatContainer(array $container): array
    {
        $x = $container['X'] ?? null;
        $y = $container['Y'] ?? null;
        $z = $container['Z'] ?? null;
        $scu = $container['SCU'] ?? null;
        $unit = $container['Unit'] ?? null;
        $hasInterior = array_key_exists('X', $container) && array_key_exists('Y', $container) && array_key_exists('Z', $container);
        $minSize = $this->formatSizeBlock($container['MinSize'] ?? null);
        $maxSize = $this->formatSizeBlock($container['MaxSize'] ?? null);
        $minScuBox = $container['MinScuBox'] ?? null;
        $maxScuBox = $container['MaxScuBox'] ?? null;

        if (! LegacyScuBox::hasExportedLimits($container)) {
            $minScuBox = $minSize === null ? null : LegacyScuBox::smallestThatFits($minSize);
            $maxScuBox = $maxSize === null ? null : LegacyScuBox::largestThatFits($maxSize, $hasInterior ? ['x' => $x, 'y' => $y, 'z' => $z] : null);
        }

        return [
            'uuid' => $container['UUID'] ?? null,
            'width' => $x,
            'height' => $z,
            'length' => $y,
            'volume' => $hasInterior ? round($x * $z * $y, 4) : null,
            'scu' => $scu,
            'scu_converted' => (array_key_exists('SCU', $container) && array_key_exists('Unit', $container))
                ? $scu * (10 ** $unit)
                : null,
            'unit' => $container['UnitName'] ?? null,
            $this->mergeWhen($unit === 0, fn () => [
                'micro_scu' => $scu * (10 ** 6),
            ]),
            'open' => $container['IsOpenContainer'] ?? null,
            'external' => $container['IsExternalContainer'] ?? null,
            'closed' => $container['IsClosedContainer'] ?? null,
            $this->mergeWhen(array_key_exists('MinSize', $container), [
                'min_size' => $minSize,
                ...($minScuBox !== null && $minScuBox !== 1 ? ['min_scu_box' => $minScuBox] : []),
            ]),
            $this->mergeWhen(array_key_exists('MaxSize', $container), [
                'max_size' => $maxSize,
                'max_scu_box' => $maxScuBox,
            ]),
        ];
    }

    /**
     * @return array{x: float|int, y: float|int, z: float|int}|null
     */
    private function formatSizeBlock(mixed $block): ?array
    {
        if (! is_array($block)) {
            return null;
        }

        $x = $block['X'] ?? ($block['x'] ?? null);
        $y = $block['Y'] ?? ($block['y'] ?? null);
        $z = $block['Z'] ?? ($block['z'] ?? null);

        if ($x === null || $y === null || $z === null) {
            return null;
        }

        return ['x' => $x, 'y' => $y, 'z' => $z];
    }
}

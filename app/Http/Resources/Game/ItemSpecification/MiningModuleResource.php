<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\ItemSpecification;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'mining_module',
    title: 'Mining Module',
    description: 'Deprecated: Use mining_modifier instead.',
    properties: [
        new OA\Property(property: 'type', type: 'string', example: 'Mining Module (Active)', nullable: true),
        new OA\Property(property: 'module_type', type: 'string', example: 'Active', nullable: true),
        new OA\Property(
            property: 'usage',
            description: 'Usability details sourced from Item.stdItem.MiningModule (charges/lifetime) and Item.stdItem.DescriptionData (uses/duration).',
            properties: [
                new OA\Property(property: 'charges', description: 'Total activations provided by the module.', type: 'integer', example: 6, nullable: true),
                new OA\Property(property: 'lifetime_seconds', description: 'Lifetime in seconds a module remains effective once installed.', type: 'double', example: 60, nullable: true),
                new OA\Property(property: 'uses', description: 'Number of activations before a consumable expires. Observed range: 3-10.', type: 'integer', example: 6, nullable: true),
                new OA\Property(property: 'duration_seconds', description: 'Active duration per use in seconds. Observed range: 15-60.', type: 'double', example: 30, nullable: true),
            ],
            type: 'object',
            nullable: true
        ),
        new OA\Property(
            property: 'charges',
            description: 'Deprecated: use usage.charges.',
            type: 'integer',
            example: 5,
            nullable: true,
            deprecated: true
        ),
        new OA\Property(
            property: 'lifetime_seconds',
            description: 'Deprecated: use usage.lifetime_seconds.',
            type: 'double',
            example: 3600,
            nullable: true,
            deprecated: true
        ),
        new OA\Property(
            property: 'uses',
            description: 'Deprecated: use usage.uses. Legacy values may be formatted strings.',
            oneOf: [
                new OA\Schema(type: 'integer', nullable: true),
                new OA\Schema(type: 'string'),
            ],
            example: '5',
            deprecated: true
        ),
        new OA\Property(
            property: 'duration_seconds',
            description: 'Deprecated: use usage.duration_seconds.',
            type: 'double',
            example: 60,
            nullable: true,
            deprecated: true
        ),
        new OA\Property(
            property: 'modifiers',
            description: 'Legacy display rows with raw numeric or formatted game values.',
            type: 'array',
            items: new OA\Items(
                properties: [
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'display_name', type: 'string'),
                    new OA\Property(property: 'value', ref: '#/components/schemas/mining_modifier_value'),
                ],
                type: 'object'
            ),
        ),
    ],
    type: 'object',
    deprecated: true
)]
/**
 * @deprecated
 */
class MiningModuleResource extends AbstractItemSpecificationResource
{
    public function toArray(Request $request): array
    {
        $data = $this->specificationData();

        $stdItem = $this->extractStdItem($data);
        $description = Arr::get($stdItem, 'DescriptionData', []);
        $miningModule = Arr::get($stdItem, 'MiningModule', []);
        $modifiers = is_array($miningModule) ? Arr::get($miningModule, 'Modifiers', []) : [];

        $legacyModifiers = [
            [
                'name' => 'all_charge_rates',
                'display_name' => 'All Charge Rates',
                'value' => Arr::get($description, 'All Charge Rates', Arr::get($modifiers, 'AllChargeRates')),
            ],
            [
                'name' => 'collection_point_radius',
                'display_name' => 'Collection Point Radius',
                'value' => Arr::get($description, 'Collection Point Radius', Arr::get($modifiers, 'CollectionPointRadius')),
            ],
            [
                'name' => 'instability',
                'display_name' => 'Instability',
                'value' => Arr::get($description, 'Instability', Arr::get($modifiers, 'Instability')),
            ],
            [
                'name' => 'optimal_charge_rate',
                'display_name' => 'Optimal Charge Rate',
                'value' => Arr::get($description, 'Optimal Charge Rate', Arr::get($modifiers, 'OptimalChargeRate')),
            ],
            [
                'name' => 'optimal_charge_window',
                'display_name' => 'Optimal Charge Window',
                'value' => Arr::get($description, 'Optimal Charge Window', Arr::get($description, 'Optimal Charge Window Size', Arr::get($modifiers, 'OptimalChargeWindow'))),
            ],
            [
                'name' => 'overcharge_rate',
                'display_name' => 'Overcharge Rate',
                'value' => Arr::get($description, 'Overcharge Rate', Arr::get($description, 'Catastrophic Charge Rate', Arr::get($modifiers, 'OverchargeRate'))),
            ],
            [
                'name' => 'resistance',
                'display_name' => 'Resistance',
                'value' => Arr::get($description, 'Resistance', Arr::get($modifiers, 'Resistance')),
            ],
            [
                'name' => 'shatter_damage',
                'display_name' => 'Shatter Damage',
                'value' => Arr::get($description, 'Shatter Damage', Arr::get($modifiers, 'ShatterDamage')),
            ],
            [
                'name' => 'extraction_rate',
                'display_name' => 'Extraction Rate',
                'value' => Arr::get($description, 'Extraction Rate', Arr::get($modifiers, 'ExtractionRate')),
            ],
            [
                'name' => 'inert_materials',
                'display_name' => 'Inert Materials',
                'value' => Arr::get($description, 'Inert Materials', Arr::get($modifiers, 'InertMaterials')),
            ],
        ];

        return [
            'type' => Arr::get($description, 'Item Type'),
            'uses' => Arr::get($description, 'Uses'),
            'duration' => Arr::get($description, 'Duration'),
            'modifiers' => array_filter($legacyModifiers, static fn ($value) => $value['value'] !== null),
        ];
    }
}

<?php

declare(strict_types=1);

use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\Manufacturer;
use App\Models\Game\VariantGroup;
use App\Models\Game\Vehicle;
use App\Models\Game\VehicleData;

describe('show', function (): void {
    it('returns the equipped item with specifications for the default game version', function (): void {
        $version = GameVersion::factory()->create([
            'code' => '4.4.0-LIVE',
            'channel' => 'live',
            'is_default' => true,
        ]);

        $manufacturer = Manufacturer::factory()->create([
            'name' => 'Test Manufacturer',
            'code' => 'TEST',
        ]);

        $item = Item::factory()->create();

        ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $version->id,
            'manufacturer_id' => $manufacturer->id,
            'name' => 'Test Power Plant',
            'class_name' => 'TEST_PowerPlant',
            'type' => 'PowerPlant',
            'classification' => 'Ship.PowerPlant',
            'size' => 1,
            'grade' => 1,
            'data' => [
                'stdItem' => [
                    'PowerConnection' => [
                        'PowerDraw' => 500,
                    ],
                ],
            ],
        ]);

        $vehicle = Vehicle::factory()->create();

        VehicleData::factory()->create([
            'vehicle_id' => $vehicle->id,
            'game_version_id' => $version->id,
            'manufacturer_id' => $manufacturer->id,
            'class_name' => 'Test_Ship',
            'name' => 'Test Ship',
            'data' => [
                'Loadout' => [
                    [
                        'HardpointName' => 'powerport',
                        'Type' => 'PowerPlant.UNDEFINED',
                        'UUID' => $item->uuid,
                    ],
                ],
            ],
        ]);

        $response = $this->getJson(route('vehicles.show', ['vehicle' => $vehicle->uuid]));

        $response->assertOk()
            ->assertJsonPath('data.ports.0.equipped_item.uuid', $item->uuid)
            ->assertJsonPath('data.ports.0.equipped_item.power_plant.power_output', 500);
    });

    it('keeps the requested equipped item variant when the item is linked', function (?string $variantName, bool $linkOtherVersion): void {
        $defaultVersion = GameVersion::factory()->create([
            'code' => '4.5.0-LIVE',
            'channel' => 'live',
            'is_default' => true,
        ]);

        $requestedVersion = GameVersion::factory()->create([
            'code' => '4.4.0-PTU',
            'channel' => 'ptu',
            'is_default' => false,
        ]);

        $manufacturer = Manufacturer::factory()->create([
            'name' => 'Alt Manufacturer',
            'code' => 'ALTM',
        ]);

        $item = Item::factory()->create();

        $itemDataFactory = ItemData::factory()->for($item)->for($manufacturer)->state([
            'name' => 'Alt Power Plant',
            'class_name' => 'ALT_PowerPlant',
            'type' => 'PowerPlant',
            'classification' => 'Ship.PowerPlant',
            'size' => 2,
            'grade' => 2,
            'data' => [
                'stdItem' => [
                    'PowerConnection' => [
                        'PowerDraw' => 250,
                    ],
                ],
            ],
        ]);

        $requestedItemData = $itemDataFactory->for($requestedVersion, 'gameVersion')->create();
        $defaultItemData = $itemDataFactory->for($defaultVersion, 'gameVersion')->create();

        foreach ([[$requestedItemData, $variantName], [$defaultItemData, 'Solar']] as [$itemData, $name]) {
            VariantGroup::query()->create([
                'game_version_id' => $itemData->game_version_id,
                'set_name' => 'Alt Power Plant',
            ])->items()->create([
                'item_data_id' => $itemData->id,
                'variant_name' => $name,
            ]);
        }

        $vehicle = Vehicle::factory()->create();

        $vehicleData = VehicleData::factory()->create([
            'vehicle_id' => $vehicle->id,
            'game_version_id' => $requestedVersion->id,
            'manufacturer_id' => $manufacturer->id,
            'class_name' => 'Alt_Ship',
            'name' => 'Alt Ship',
            'data' => [
                'Loadout' => [
                    [
                        'HardpointName' => 'powerport',
                        'Type' => 'PowerPlant.UNDEFINED',
                        'UUID' => $item->uuid,
                    ],
                ],
            ],
        ]);

        $url = route('vehicles.show', ['vehicle' => $vehicle->uuid, 'version' => $requestedVersion->code]);
        $equippedItemPath = 'data.ports.0.equipped_item';

        $beforeLink = $this->getJson($url)->assertOk()
            ->assertJsonStructure(['data' => ['ports' => [['equipped_item' => ['variant_name']]]]])
            ->assertJsonPath("$equippedItemPath.uuid", $item->uuid)
            ->assertJsonPath("$equippedItemPath.variant_name", $variantName)
            ->assertJsonPath("$equippedItemPath.version", $requestedVersion->code)
            ->assertJsonPath("$equippedItemPath.power_plant.power_output", 250);

        $linkedItemData = $linkOtherVersion ? $defaultItemData : $requestedItemData;
        $vehicleData->installedItems()->attach($linkedItemData->id);

        $this->getJson($url)->assertOk()
            ->assertJsonPath($equippedItemPath, $beforeLink->json($equippedItemPath));
    })->with([
        'named variant' => ['Lunar', false],
        'unnamed variant' => [null, false],
        'link from another version' => ['Lunar', true],
    ]);

    it('leaves equipment unresolved without data for the selected version', function (): void {
        $version = GameVersion::factory()->create([
            'code' => '4.4.1-LIVE',
            'channel' => 'live',
            'is_default' => true,
        ]);

        $manufacturer = Manufacturer::factory()->create([
            'name' => 'Missing Manufacturer',
            'code' => 'MISS',
        ]);

        $otherVersion = GameVersion::factory()->create(['is_default' => false]);
        $otherItemData = ItemData::factory()->for($otherVersion, 'gameVersion')->for($manufacturer)->create();
        $vehicle = Vehicle::factory()->create();

        $vehicleData = VehicleData::factory()->create([
            'vehicle_id' => $vehicle->id,
            'game_version_id' => $version->id,
            'manufacturer_id' => $manufacturer->id,
            'class_name' => 'Missing_Ship',
            'name' => 'Missing Ship',
            'data' => [
                'Loadout' => [
                    [
                        'HardpointName' => 'powerport',
                        'Type' => 'PowerPlant.UNDEFINED',
                        'UUID' => fake()->uuid(),
                    ],
                    [
                        'HardpointName' => 'other_version_port',
                        'Type' => 'PowerPlant.UNDEFINED',
                        'UUID' => $otherItemData->item->uuid,
                    ],
                ],
            ],
        ]);
        $vehicleData->installedItems()->attach($otherItemData->id);

        $response = $this->getJson(route('vehicles.show', ['vehicle' => $vehicle->uuid]));

        $response->assertOk()
            ->assertJsonPath('data.ports.0.equipped_item', null)
            ->assertJsonPath('data.ports.1.equipped_item_uuid', $otherItemData->item->uuid)
            ->assertJsonMissingPath('data.ports.1.equipped_item.uuid');
    });
});

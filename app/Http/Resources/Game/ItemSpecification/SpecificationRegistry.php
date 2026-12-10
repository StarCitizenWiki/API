<?php

declare(strict_types=1);

namespace App\Http\Resources\Game\ItemSpecification;

use App\Http\Resources\Game\Item\ItemInventoryResource;
use App\Models\Game\ItemData;
use Illuminate\Support\Arr;

final class SpecificationRegistry
{
    /** @var array<int, array{predicate: callable, handler: callable, deprecated: array}> */
    private array $handlers = [];

    private static ?self $instance = null;

    public static function make(): self
    {
        return self::$instance ??= self::create();
    }

    /**
     * @param  callable(ItemData): bool  $predicate
     * @param  class-string  $resourceClass
     */
    public function register(
        callable $predicate,
        string $specKey,
        string $resourceClass,
        array $deprecated = [],
    ): void {
        $this->handlers[] = [
            'predicate' => $predicate,
            'handler' => fn (ItemData $d): array => [$specKey => static fn (): object => new $resourceClass($d)],
            'deprecated' => $deprecated,
        ];
    }

    /**
     * @param  callable(ItemData): bool  $predicate
     * @param  array<string, class-string>  $specs  specKey => resourceClass
     */
    public function registerMulti(
        callable $predicate,
        array $specs,
        array $deprecated = [],
    ): void {
        $this->handlers[] = [
            'predicate' => $predicate,
            'handler' => function (ItemData $d) use ($specs): array {
                $result = [];
                foreach ($specs as $key => $class) {
                    $result[$key] = static fn (): object => new $class($d);
                }

                return $result;
            },
            'deprecated' => $deprecated,
        ];
    }

    /**
     * @param  callable(ItemData): bool  $predicate
     * @param  callable(ItemData): array<string, callable>  $handler  Returns specKey => callable pairs
     */
    public function registerCustom(
        callable $predicate,
        callable $handler,
        array $deprecated = [],
    ): void {
        $this->handlers[] = [
            'predicate' => $predicate,
            'handler' => $handler,
            'deprecated' => $deprecated,
        ];
    }

    /**
     * @return array{has_match: bool, specifications: array<string, callable>, deprecated: array}
     */
    public function resolve(ItemData $itemData): array
    {
        $specifications = [];
        $deprecated = [];

        foreach ($this->handlers as $entry) {
            if (! ($entry['predicate'])($itemData)) {
                continue;
            }

            foreach (($entry['handler'])($itemData) as $key => $value) {
                $specifications[$key] = $value;
            }

            if ($entry['deprecated'] !== []) {
                $deprecated[] = $entry['deprecated'];
            }
        }

        return [
            'has_match' => $specifications !== [],
            'specifications' => $specifications,
            'deprecated' => $deprecated,
        ];
    }

    private static function create(): self
    {
        $registry = new self;

        $registry->register(
            predicate: fn (ItemData $d): bool => str_starts_with($d->classification ?? '', 'FPS.Clothing.'),
            specKey: 'clothing',
            resourceClass: ClothingResource::class,
            deprecated: [
                'clothing' => [
                    'clothing_type' => 'Use type instead.',
                    'temp_resistance_min' => 'Use temperature_resistance from root.',
                    'temp_resistance_max' => 'Use temperature_resistance from root.',
                ],
            ],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => str_starts_with($d->classification ?? '', 'FPS.Clothing.'),
            specKey: 'suit_armor',
            resourceClass: SuitArmorResource::class,
        );

        $registry->registerMulti(
            predicate: fn (ItemData $d): bool => str_starts_with($d->classification ?? '', 'FPS.Armor.'),
            specs: ['clothing' => SuitArmorResource::class, 'suit_armor' => SuitArmorResource::class],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => str_starts_with($d->classification ?? '', 'Ship.Armor.'),
            specKey: 'armor',
            resourceClass: ArmorResource::class,
            deprecated: [
                'armor' => [
                    'signal_infrared' => 'Use signal_multiplier.infrared instead.',
                    'signal_electromagnetic' => 'Use signal_multiplier.electromagnetic instead.',
                    'signal_cross_section' => 'Use signal_multiplier.cross_section instead.',
                    'damage_physical' => 'Use damage_multiplier.physical instead.',
                    'damage_energy' => 'Use damage_multiplier.energy instead.',
                    'damage_distortion' => 'Use damage_multiplier.distortion instead.',
                    'damage_thermal' => 'Use damage_multiplier.thermal instead.',
                    'damage_biochemical' => 'Use damage_multiplier.biochemical instead.',
                    'damage_stun' => 'Use damage_multiplier.stun instead.',
                ],
            ],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => str_starts_with($d->classification ?? '', 'Ship.MainThruster')
                || str_starts_with($d->classification ?? '', 'Ship.ManneuverThruster'),
            specKey: 'thruster',
            resourceClass: ThrusterResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'FlightController',
            specKey: 'flight_controller',
            resourceClass: FlightControllerResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => in_array($d->type, ['FuelTank', 'QuantumFuelTank', 'ExternalFuelTank'], true),
            specKey: 'fuel_tank',
            resourceClass: FuelTankResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->sub_type === 'Hacking',
            specKey: 'hacking_chip',
            resourceClass: HackingChipResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'WeaponMining',
            specKey: 'mining_laser',
            resourceClass: MiningLaserResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'MiningModifier',
            specKey: 'mining_module',
            resourceClass: MiningModuleResource::class,
            deprecated: ['mining_module' => 'Use mining_modifier instead.'],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Gadget' && Arr::has($d->data, 'stdItem.MiningModule'),
            specKey: 'mining_gadget',
            resourceClass: MiningModuleResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'QuantumDrive',
            specKey: 'quantum_drive',
            resourceClass: QuantumDriveResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'QuantumInterdictionGenerator',
            specKey: 'quantum_interdiction_generator',
            resourceClass: QuantumInterdictionGeneratorResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'SelfDestruct',
            specKey: 'self_destruct',
            resourceClass: SelfDestructResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Bomb',
            specKey: 'bomb',
            resourceClass: BombResource::class,
            deprecated: [
                'bomb' => [
                    'explosion_safety_distance' => 'Use explosion.safety_distance instead.',
                    'explosion_radius_min' => 'Use explosion.radius_min instead.',
                    'explosion_radius_max' => 'Use explosion.radius_max instead.',
                    'damage' => 'Use damage_total instead.',
                    'damages' => 'Use damage_map instead.',
                ],
            ],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => in_array($d->type, ['Torpedo', 'Missile'], true),
            specKey: 'missile',
            resourceClass: MissileResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'EMP',
            specKey: 'emp',
            resourceClass: EmpResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Cooler',
            specKey: 'cooler',
            resourceClass: CoolerResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Turret',
            specKey: 'turret',
            resourceClass: TurretResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => in_array($d->type, ['TractorBeam', 'TowingBeam'], true)
                || Arr::has($d->data, 'stdItem.TractorBeam'),
            specKey: 'tractor_beam',
            resourceClass: TractorBeamResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Shield',
            specKey: 'shield',
            resourceClass: ShieldResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'ShieldController',
            specKey: 'shield_controller',
            resourceClass: ShieldControllerResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'JumpDrive',
            specKey: 'jump_drive',
            resourceClass: JumpDriveResource::class,
        );

        $registry->registerMulti(
            predicate: fn (ItemData $d): bool => $d->type === 'WeaponPersonal' && $d->sub_type === 'Grenade',
            specs: ['grenade' => GrenadeResource::class, 'personal_weapon' => PersonalWeaponResource::class],
        );

        $registry->registerMulti(
            predicate: fn (ItemData $d): bool => $d->type === 'WeaponPersonal' && $d->sub_type === 'Knife',
            specs: ['melee_weapon' => MeleeWeaponResource::class, 'knife' => MeleeWeaponResource::class],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => ($d->type === 'WeaponPersonal' || str_starts_with($d->classification ?? '', 'FPS.Weapon.'))
                && ($d->type !== 'WeaponPersonal' || ! in_array($d->sub_type, ['Grenade', 'Knife'], true)),
            specKey: 'personal_weapon',
            resourceClass: PersonalWeaponResource::class,
            deprecated: [
                'personal_weapon' => [
                    'rof' => 'Use rpm instead',
                    'effective_range' => 'Use range instead',
                    'magazine_size' => 'Use capacity instead',
                    'damage_per_shot' => 'Use damage.alpha_total instead',
                ],
            ],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.SalvageModifier') && ! Arr::has($d->data, 'stdItem.WeaponModifier'),
            specKey: 'weapon_modifier',
            resourceClass: SalvageModifierResource::class,
            deprecated: [
                'salvage_modifier' => [
                    'salvage_speed_multiplier' => 'Use weapon_modifier.salvage.salvage_speed_multiplier instead.',
                    'radius_multiplier' => 'Use weapon_modifier.salvage.radius_multiplier instead.',
                    'extraction_efficiency' => 'Use weapon_modifier.salvage.extraction_efficiency instead.',
                ],
            ],
        );

        $registry->registerCustom(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.WeaponModifier'),
            handler: function (ItemData $d): array {
                $result = new WeaponModifierResource($d)->resolve();

                if (Arr::has($d->data, 'stdItem.SalvageModifier')) {
                    $salvage = new SalvageModifierResource($d)->resolve()['salvage'] ?? [];

                    if ($salvage !== []) {
                        $result['salvage'] = $salvage;
                    }
                }

                return ['weapon_modifier' => static fn () => $result];
            },
            deprecated: [
                'weapon_modifier' => [
                    'fire_rate_multiplier' => 'use `base.fire_rate_multiplier` instead.',
                    'damage_multiplier' => 'use `base.damage_multiplier` instead.',
                    'damage_over_time_multiplier' => 'use `base.damage_over_time_multiplier` instead.',
                    'projectile_speed_multiplier' => 'use `base.projectile_speed_multiplier` instead.',
                    'ammo_cost_multiplier' => 'use `base.ammo_cost_multiplier` instead.',
                    'heat_generation_multiplier' => 'use `base.heat_generation_multiplier` instead.',
                    'sound_radius_multiplier' => 'use `base.sound_radius_multiplier` instead.',
                    'charge_time_multiplier' => 'use `base.charge_time_multiplier` instead.',
                ],
            ],
        );

        $registry->registerCustom(
            predicate: fn (ItemData $d): bool => $d->type === 'WeaponAttachment' || Arr::has($d->data, 'stdItem.WeaponAttachment'),
            handler: function (ItemData $d): array {
                $resolved = new WeaponAttachmentResource($d)->resolve();

                return array_map(static function ($data) {
                    return static fn () => $data;
                }, $resolved);
            },
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => in_array($d->type, ['Food', 'Bottle', 'Drink'], true) || Arr::has($d->data, 'stdItem.Food'),
            specKey: 'food',
            resourceClass: FoodResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.Medical'),
            specKey: 'medical',
            resourceClass: MedicineResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'WeaponDefensive' || str_contains($d->classification ?? '', 'WeaponDefensive'),
            specKey: 'counter_measure',
            resourceClass: CounterMeasureResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => ($d->type === 'MissileLauncher' && $d->sub_type === 'MissileRack')
                || str_contains($d->classification ?? '', 'MissileRack'),
            specKey: 'missile_rack',
            resourceClass: MissileRackResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'FuelIntake' || Arr::has($d->data, 'stdItem.FuelIntake'),
            specKey: 'fuel_intake',
            resourceClass: FuelIntakeResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'PowerPlant' || str_contains($d->classification ?? '', 'PowerPlant'),
            specKey: 'power_plant',
            resourceClass: PowerPlantResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'Radar' || str_contains($d->classification ?? '', 'Radar'),
            specKey: 'radar',
            resourceClass: RadarResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type === 'CargoGrid' || str_contains($d->classification ?? '', 'CargoGrid'),
            specKey: 'cargo_grid',
            resourceClass: ItemInventoryResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => $d->type !== 'WeaponPersonal'
                && ! str_starts_with($d->classification ?? '', 'FPS.Weapon.')
                && Arr::has($d->data, 'stdItem.Weapon'),
            specKey: 'vehicle_weapon',
            resourceClass: VehicleWeaponResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.Seat'),
            specKey: 'seat',
            resourceClass: SeatResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.Ammunition'),
            specKey: 'ammunition',
            resourceClass: AmmunitionResource::class,
            deprecated: [
                'ammunition' => [
                    'impact_damage' => 'Use impact_damage_map instead.',
                    'detonation_damage' => 'Use detonation_damage_map instead.',
                ],
            ],
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => Arr::has($d->data, 'stdItem.MiningModule'),
            specKey: 'mining_modifier',
            resourceClass: MiningModifierResource::class,
        );

        $registry->register(
            predicate: fn (ItemData $d): bool => str_starts_with($d->class_name, 'Weapon_Rack_'),
            specKey: 'weapon_rack',
            resourceClass: WeaponRackResource::class,
        );

        return $registry;
    }
}

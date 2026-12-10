<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Models\Game\ItemData;
use App\Models\Game\VehicleData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ComputeBespokeItems implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    private const int MAX_FAMILIES_UNEDITABLE = 3;

    private const int MAX_VEHICLES_NAME_MATCH = 2;

    /**
     * @var list<string>
     */
    private const array BESPOKE_CLASS_NAME_TOKENS = [
        '_Colonial_',
        '_PDC_',
        '_NoSafety',
    ];

    public function __construct(
        private readonly int $gameVersionId,
    ) {}

    public function handle(): void
    {
        $installations = $this->collectInstallations();

        $vehicleNameSet = $this->buildVehicleNameSet();

        $bespokeItems = $this->classifyItems($installations, $vehicleNameSet);

        $orphanBespoke = $this->classifyOrphanItems($installations, $vehicleNameSet);
        $bespokeItems = array_merge($bespokeItems, $orphanBespoke);

        $this->persist($bespokeItems);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Compute bespoke items job failed', [
            'game_version_id' => $this->gameVersionId,
            'message' => $exception->getMessage(),
        ]);
    }

    /**
     * @return array<string, array<int, array{vehicle: string, editable: bool}>>
     */
    private function collectInstallations(): array
    {
        $installations = [];

        VehicleData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->select(['id', 'class_name'])
            ->addSelect(DB::raw("data->'Loadout' as loadout"))
            ->chunkById(100, function ($vehicles) use (&$installations): void {
                foreach ($vehicles as $vehicle) {
                    $loadout = json_decode($vehicle->loadout ?? 'null', true) ?? [];

                    $this->walkLoadout(
                        is_array($loadout) ? $loadout : $loadout->toArray(),
                        $installations,
                        $vehicle->class_name,
                    );
                }
            });

        return $installations;
    }

    /**
     * @param  array<int, array<string, mixed>>  $loadout
     * @param  array<string, array<int, array{vehicle: string, editable: bool}>>  $installations
     */
    private function walkLoadout(array $loadout, array &$installations, string $vehicleClassName): void
    {
        foreach ($loadout as $port) {
            $className = $port['ClassName'] ?? '';
            $editable = $port['Editable'] ?? true;

            if ($className !== '' && $className !== 'None') {
                if (! isset($installations[$className])) {
                    $installations[$className] = [];
                }

                $installations[$className][] = [
                    'vehicle' => $vehicleClassName,
                    'editable' => (bool) $editable,
                ];
            }

            $children = $port['Loadout'] ?? [];
            if (is_array($children) && $children !== []) {
                $this->walkLoadout($children, $installations, $vehicleClassName);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function buildVehicleNameSet(): array
    {
        $vehicleClassNames = VehicleData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->pluck('class_name')
            ->unique()
            ->values()
            ->all();

        $names = [];
        foreach ($vehicleClassNames as $className) {
            $names[] = $className;

            $family = $this->extractFamily($className);
            if ($family !== $className) {
                $names[] = $family;
            }
        }

        $names = array_unique(array_filter($names, static fn (string $n): bool => strlen($n) > 4));

        usort($names, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $names;
    }

    private function extractFamily(string $vehicleClassName): string
    {
        $parts = explode('_', $vehicleClassName);

        if (count($parts) >= 2) {
            return $parts[0].'_'.$parts[1];
        }

        return $vehicleClassName;
    }

    /**
     * @param  array<string, array<int, array{vehicle: string, editable: bool}>>  $installations
     * @param  list<string>  $vehicleNameSet
     * @return array<string, array{is_bespoke: bool, bespoke_vehicle_tags: list<string>}>
     */
    private function classifyItems(array $installations, array $vehicleNameSet): array
    {
        $lastRequiredTagsByClass = [];
        foreach (array_chunk(array_keys($installations), 100) as $classNames) {
            $chunk = ItemData::query()
                ->where('game_version_id', $this->gameVersionId)
                ->whereIn('class_name', $classNames)
                ->orderBy('id')
                ->get(['class_name', DB::raw("data->'stdItem'->'RequiredTags' as required_tags")]);

            foreach ($chunk as $item) {
                $lastRequiredTagsByClass[$item->class_name] = json_decode($item->required_tags ?? 'null', true);
            }
        }

        $results = [];

        foreach ($installations as $className => $installs) {
            if (! array_key_exists($className, $lastRequiredTagsByClass)) {
                continue;
            }

            $requiredTags = $lastRequiredTagsByClass[$className] ?? [];
            $hasRequiredTags = is_array($requiredTags) && $requiredTags !== [];

            $vehicles = array_unique(array_column($installs, 'vehicle'));
            $families = array_unique(array_map($this->extractFamily(...), $vehicles));
            $allUneditable = ! in_array(true, array_column($installs, 'editable'), true);

            $isBespoke = false;

            if ($this->classNameMatchesBespokeToken($className)) {
                $isBespoke = true;
            }

            if (! $isBespoke && $hasRequiredTags) {
                $isBespoke = true;
            }

            if (! $isBespoke && $allUneditable && count($families) <= self::MAX_FAMILIES_UNEDITABLE) {
                $isBespoke = true;
            }

            if (! $isBespoke && count($vehicles) <= self::MAX_VEHICLES_NAME_MATCH) {
                $isBespoke = Str::contains($className, $vehicleNameSet);

                if (! $isBespoke) {
                    $classNameTokens = explode('_', $className);

                    foreach ($vehicles as $vehicleClassName) {
                        $parts = explode('_', $vehicleClassName);

                        if (count($parts) >= 2 && strlen($parts[1]) >= 5 && in_array($parts[1], $classNameTokens, true)) {
                            $isBespoke = true;

                            break;
                        }
                    }
                }
            }

            $bespokeVehicleTags = $isBespoke ? $this->deriveVehicleTags($vehicles) : [];

            $results[$className] = [
                'is_bespoke' => $isBespoke,
                'bespoke_vehicle_tags' => $bespokeVehicleTags,
            ];
        }

        return $results;
    }

    /**
     * @param  list<string>  $vehicleClassNames
     * @return list<string>
     */
    private function deriveVehicleTags(array $vehicleClassNames): array
    {
        $tags = [];

        foreach ($vehicleClassNames as $className) {
            $parts = explode('_', $className);

            for ($i = 1, $iMax = count($parts); $i <= $iMax; $i++) {
                $prefix = implode('_', array_slice($parts, 0, $i));

                if (strlen($prefix) > 4) {
                    $tags[] = $prefix;
                }
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @param  array<string, array<int, array{vehicle: string, editable: bool}>>  $installations
     * @param  list<string>  $vehicleNameSet
     * @return array<string, array{is_bespoke: bool, bespoke_vehicle_tags: list<string>}>
     */
    private function classifyOrphanItems(array $installations, array $vehicleNameSet): array
    {
        $allItemClassNames = ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->where('is_player_relevant', true)
            ->pluck('class_name');

        $orderedVehiclesByModelToken = [];
        $vehicleClassNames = VehicleData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->pluck('class_name')
            ->unique()
            ->values()
            ->all();

        foreach ($vehicleClassNames as $vcn) {
            $parts = explode('_', $vcn);

            if (count($parts) >= 2 && strlen($parts[1]) >= 4) {
                $model = $parts[1];

                $orderedVehiclesByModelToken[$model][] = $vcn;
            }
        }

        $vehiclesByName = [];
        $results = [];

        foreach ($allItemClassNames as $className) {
            if (isset($installations[$className])) {
                continue;
            }

            if ($this->classNameMatchesBespokeToken($className)) {
                $results[$className] = [
                    'is_bespoke' => true,
                    'bespoke_vehicle_tags' => [],
                ];

                continue;
            }

            $matchedVehicles = [];

            foreach ($vehicleNameSet as $vehicleName) {
                if (! str_contains($className, $vehicleName)) {
                    continue;
                }

                $vehiclesByName[$vehicleName] ??= array_filter(
                    $vehicleClassNames,
                    static fn (string $name): bool => str_contains($name, $vehicleName),
                );
                foreach ($vehiclesByName[$vehicleName] as $name) {
                    $matchedVehicles[$name] = true;
                }
            }

            $tokens = array_fill_keys(explode('_', $className), true);
            foreach (array_intersect_key($orderedVehiclesByModelToken, $tokens) as $modelToken => $vehiclesForToken) {
                if (! is_string($modelToken)) {
                    continue;
                }

                foreach ($vehiclesForToken as $vcn) {
                    $matchedVehicles[$vcn] = true;
                }
            }

            if ($matchedVehicles !== []) {
                $vehicleNames = array_keys($matchedVehicles);
                $results[$className] = [
                    'is_bespoke' => true,
                    'bespoke_vehicle_tags' => $this->deriveVehicleTags($vehicleNames),
                ];
            }
        }

        return $results;
    }

    private function classNameMatchesBespokeToken(string $className): bool
    {
        return array_any(self::BESPOKE_CLASS_NAME_TOKENS, fn ($token) => str_contains($className, $token));
    }

    private function persist(array $bespokeItems): void
    {
        $desired = array_filter($bespokeItems, static fn (array $item): bool => $item['is_bespoke']);
        $now = now();
        DB::transaction(function () use ($desired, $now): void {
            ItemData::query()->where('game_version_id', $this->gameVersionId)
                ->select(['id', 'class_name', 'is_bespoke', 'bespoke_vehicle_tags'])
                ->chunkById(1000, static function (Collection $items) use ($desired, $now): void {
                    $changed = $byTags = [];
                    foreach ($items as $item) {
                        $tags = $item->class_name === null ? null : ($desired[$item->class_name]['bespoke_vehicle_tags'] ?? null);
                        if ($item->is_bespoke === ($tags !== null) && $item->bespoke_vehicle_tags === $tags) {
                            continue;
                        }

                        $changed[] = $item->id;
                        $byTags[json_encode($tags, JSON_THROW_ON_ERROR)][] = $item->id;
                    }

                    if ($changed !== []) {
                        ItemData::query()->whereKey($changed)->lockForDerivedUpdate()->pluck('id');
                    }
                    foreach ($byTags as $tags => $ids) {
                        ItemData::query()->whereKey($ids)->update([
                            'is_bespoke' => $tags !== 'null',
                            'bespoke_vehicle_tags' => $tags === 'null' ? null : $tags,
                            'updated_at' => $now,
                        ]);
                    }
                });
        });

        Log::info('Computed bespoke items', [
            'game_version_id' => $this->gameVersionId,
            'total_installed' => count($bespokeItems),
            'bespoke_count' => count($desired),
        ]);
    }
}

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
        $classNames = array_keys($installations);

        $items = [];
        ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn('class_name', $classNames)
            ->select(['id', 'class_name'])
            ->addSelect(DB::raw("data->'stdItem'->'RequiredTags' as required_tags"))
            ->chunkById(100, function ($chunk) use (&$items): void {
                foreach ($chunk as $item) {
                    $items[$item->class_name] = json_decode($item->required_tags ?? 'null', true);
                }
            });

        $results = [];

        foreach ($installations as $className => $installs) {
            if (! array_key_exists($className, $items)) {
                continue;
            }

            $requiredTags = $items[$className] ?? [];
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
                foreach ($vehicleNameSet as $vehicleName) {
                    if (Str::contains($className, $vehicleName)) {
                        $isBespoke = true;

                        break;
                    }
                }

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
        $installedClassNames = array_keys($installations);

        $allItemClassNames = ItemData::query()
            ->where('game_version_id', $this->gameVersionId)
            ->where('is_player_relevant', true)
            ->whereNotIn('class_name', $installedClassNames)
            ->pluck('class_name')
            ->values()
            ->all();

        $modelTokenToVehicles = [];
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

                if (! isset($modelTokenToVehicles[$model])) {
                    $modelTokenToVehicles[$model] = [];
                }

                $modelTokenToVehicles[$model][] = $vcn;
            }
        }

        $results = [];

        foreach ($allItemClassNames as $className) {
            if ($this->classNameMatchesBespokeToken($className)) {
                $results[$className] = [
                    'is_bespoke' => true,
                    'bespoke_vehicle_tags' => [],
                ];

                continue;
            }

            $matchedVehicles = [];

            foreach ($vehicleNameSet as $vehicleName) {
                if (Str::contains($className, $vehicleName)) {
                    foreach ($vehicleClassNames as $vcn) {
                        if (Str::contains($vcn, $vehicleName) && Str::contains($className, $vehicleName)) {
                            $matchedVehicles[$vcn] = true;
                        }
                    }
                }
            }

            $tokens = explode('_', $className);
            foreach ($modelTokenToVehicles as $model => $vcns) {
                if (in_array($model, $tokens, true)) {
                    foreach ($vcns as $vcn) {
                        $matchedVehicles[$vcn] = true;
                    }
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
        $bespokeEntries = array_filter($bespokeItems, static fn (array $item): bool => $item['is_bespoke']);
        $bespokeClassNames = array_keys($bespokeEntries);

        DB::transaction(function () use ($bespokeEntries, $bespokeClassNames): void {
            ItemData::query()
                ->where('game_version_id', $this->gameVersionId)
                ->where(function ($query): void {
                    $query->where('is_bespoke', true)
                        ->orWhereNotNull('bespoke_vehicle_tags');
                })
                ->when($bespokeClassNames !== [], fn ($query) => $query->whereNotIn('class_name', $bespokeClassNames))
                ->update([
                    'is_bespoke' => false,
                    'bespoke_vehicle_tags' => null,
                ]);

            $byTags = [];

            foreach ($bespokeEntries as $className => $data) {
                $key = json_encode($data['bespoke_vehicle_tags'], JSON_THROW_ON_ERROR);
                $byTags[$key][] = $className;
            }

            foreach ($byTags as $tagJson => $classNames) {
                $tags = json_decode($tagJson, true, 512, JSON_THROW_ON_ERROR);

                foreach (array_chunk($classNames, 500) as $chunk) {
                    $staleIds = ItemData::query()
                        ->where('game_version_id', $this->gameVersionId)
                        ->whereIn('class_name', $chunk)
                        ->get(['id', 'is_bespoke', 'bespoke_vehicle_tags'])
                        ->reject(fn (ItemData $row): bool => $row->is_bespoke === true && $row->bespoke_vehicle_tags === $tags)
                        ->pluck('id');

                    if ($staleIds->isNotEmpty()) {
                        ItemData::query()
                            ->where('game_version_id', $this->gameVersionId)
                            ->whereIn('id', $staleIds)
                            ->update([
                                'is_bespoke' => true,
                                'bespoke_vehicle_tags' => $tags,
                            ]);
                    }
                }
            }
        });

        $bespokeCount = count($bespokeEntries);

        Log::info('Computed bespoke items', [
            'game_version_id' => $this->gameVersionId,
            'total_installed' => count($bespokeItems),
            'bespoke_count' => $bespokeCount,
        ]);
    }
}

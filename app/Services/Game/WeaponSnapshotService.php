<?php

declare(strict_types=1);

namespace App\Services\Game;

use Illuminate\Support\Str;

class WeaponSnapshotService
{
    /**
     * @param  array<int, array<string, mixed>>  $loadout
     * @return array{
     *     pilot_guns_count: int,
     *     turrets_manned_count: int,
     *     turrets_remote_count: int,
     *     turret_weapon_guns_count: int,
     *     missile_rack_count: int,
     *     missile_count: int,
     *     countermeasures_count: int
     * }
     */
    public function compute(array $loadout): array
    {
        $counts = [
            'pilot_guns_count' => 0,
            'turrets_manned_count' => 0,
            'turrets_remote_count' => 0,
            'turret_weapon_guns_count' => 0,
            'missile_rack_count' => 0,
            'missile_count' => 0,
            'countermeasures_count' => 0,
        ];

        $this->traversePorts($loadout, [], $counts);

        return $counts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $ports
     * @param  array<int, array<string, mixed>>  $turretAncestors
     * @param  array<string, int>  $counts
     */
    private function traversePorts(array $ports, array $turretAncestors, array &$counts): void
    {
        foreach ($ports as $port) {
            $type = $this->extractType($port);
            $subtype = $this->extractSubtype($port);
            $isGimbal = $this->isGimbal($port);

            $currentAncestors = $turretAncestors;
            if ($this->isMannedTurret($port) && ! $isGimbal) {
                $counts['turrets_manned_count']++;
                $currentAncestors[] = $port;
            } elseif ($this->isRemoteTurret($port) && ! $isGimbal) {
                $counts['turrets_remote_count']++;
                $currentAncestors[] = $port;
            }

            if ($type === 'WeaponGun') {
                if ($this->hasNonGimbalTurretAncestor($currentAncestors)) {
                    $counts['turret_weapon_guns_count']++;
                } else {
                    $counts['pilot_guns_count']++;
                }
            }

            if ($type === 'MissileLauncher') {
                $counts['missile_rack_count']++;
            }

            if ($type === 'Missile') {
                $counts['missile_count']++;
            }

            if ($type === 'WeaponDefensive' && $subtype === 'CountermeasureLauncher') {
                $counts['countermeasures_count']++;
            }

            $childLoadout = $port['Loadout'] ?? [];
            if (is_array($childLoadout) && count($childLoadout) > 0) {
                $this->traversePorts($childLoadout, $currentAncestors, $counts);
            }
        }
    }

    private function isGimbal(array $port): bool
    {
        $hardpointName = $port['HardpointName'] ?? '';
        $className = $port['ClassName'] ?? '';
        $subtype = $this->extractSubtype($port);

        return Str::contains(Str::lower($hardpointName), ['gimbal', 'mount_gimbal'])
            || Str::contains(Str::lower($className), ['gimbal', 'mount_gimbal'])
            || Str::contains(Str::lower($subtype), ['gimbal', 'mount_gimbal']);
    }

    private function isMannedTurret(array $port): bool
    {
        $type = $this->extractType($port);
        $className = $port['ClassName'] ?? '';
        $subtype = $this->extractSubtype($port);

        $isTurretType = in_array($type, ['Turret', 'TurretBase', 'UtilityTurret'], true);

        return $isTurretType && (
            Str::contains($className, 'Manned')
            || Str::contains($subtype, 'Manned')
        );
    }

    private function isRemoteTurret(array $port): bool
    {
        $type = $this->extractType($port);
        $className = $port['ClassName'] ?? '';

        $isTurretType = in_array($type, ['Turret', 'TurretBase', 'UtilityTurret'], true);

        if (! $isTurretType) {
            return false;
        }

        if (Str::contains($className, 'Remote')) {
            return true;
        }

        return ! $this->isMannedTurret($port);
    }

    /**
     * @param  array<int, array<string, mixed>>  $ancestors
     */
    private function hasNonGimbalTurretAncestor(array $ancestors): bool
    {
        return count($ancestors) > 0;
    }

    private function extractType(array $port): string
    {
        $typeField = $port['Type'] ?? '';
        if (! is_string($typeField)) {
            return '';
        }

        $parts = explode('.', $typeField, 2);

        return $parts[0] ?? '';
    }

    private function extractSubtype(array $port): string
    {
        $typeField = $port['Type'] ?? '';
        if (! is_string($typeField)) {
            return '';
        }

        $parts = explode('.', $typeField, 2);

        return $parts[1] ?? '';
    }
}

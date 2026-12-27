<?php

declare(strict_types=1);

namespace App\Jobs\Game\Concerns;

use App\Models\Game\GameVersion;

trait FiltersUexVersions
{
    private ?string $oldestVersionFamily = null;

    private function resolveOldestVersionFamily(string $currentVersionCode): ?string
    {
        $current = GameVersion::versionFamily($currentVersionCode);
        $previous = $this->previousVersionCode !== null
            ? GameVersion::versionFamily($this->previousVersionCode)
            : null;

        if ($current === null || $previous === null) {
            return $current;
        }

        return version_compare($previous, $current, '<') ? $previous : $current;
    }

    private function isRecentVersion(?string $uexVersion): bool
    {
        $family = GameVersion::versionFamily($uexVersion ?? '');

        return $family !== null
            && $this->oldestVersionFamily !== null
            && version_compare($family, $this->oldestVersionFamily, '>=');
    }

    private function isRecentOrUnversioned(?string $uexVersion): bool
    {
        return $uexVersion === null || $this->isRecentVersion($uexVersion);
    }
}

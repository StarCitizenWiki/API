<?php

declare(strict_types=1);

namespace App\Support;

/**
 * For ScDataDumps pre 5.0.0
 */
final class LegacyScuBox
{
    private const array BOXES = [
        ['scu' => 32, 'dims' => [2.5, 5.0, 5.0]],
        ['scu' => 16, 'dims' => [2.5, 2.5, 5.0]],
        ['scu' => 8, 'dims' => [2.5, 2.5, 2.5]],
        ['scu' => 4, 'dims' => [1.25, 2.5, 2.5]],
        ['scu' => 2, 'dims' => [1.25, 1.25, 2.5]],
        ['scu' => 1, 'dims' => [1.25, 1.25, 1.25]],
        ['scu' => 0.125, 'dims' => [0.625, 0.625, 0.625]],
    ];

    public static function hasExportedLimits(array $record): bool
    {
        return array_key_exists('MinScuBox', $record) || array_key_exists('MaxScuBox', $record);
    }

    /**
     * @param  array{x: float|int, y: float|int, z: float|int}  $maxSize
     * @param  array{x: float|int|null, y: float|int|null, z: float|int|null}|null  $interior
     */
    public static function largestThatFits(array $maxSize, ?array $interior = null): int|float|null
    {
        $max = array_values($maxSize);
        sort($max);

        if ($interior !== null) {
            $interiorDims = array_values($interior);
            sort($interiorDims);

            $max = array_map(min(...), $max, $interiorDims);
        }

        $box = array_find(self::BOXES, fn (array $box) => $box['dims'][0] <= $max[0] && $box['dims'][1] <= $max[1] && $box['dims'][2] <= $max[2]);

        return $box['scu'] ?? null;
    }

    /**
     * @param  array{x: float|int, y: float|int, z: float|int}  $minSize
     */
    public static function smallestThatFits(array $minSize): int|float|null
    {
        $min = array_values($minSize);
        sort($min);

        $box = array_find(array_reverse(self::BOXES), fn (array $box) => $box['dims'][0] >= $min[0] && $box['dims'][1] >= $min[1] && $box['dims'][2] >= $min[2]);

        return $box['scu'] ?? null;
    }
}

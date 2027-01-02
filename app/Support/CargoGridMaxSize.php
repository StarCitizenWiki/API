<?php

declare(strict_types=1);

namespace App\Support;

class CargoGridMaxSize
{
    /**
     * Inventory containers whose max item size is wrong in the game data, keyed by container UUID.
     *
     * Only add containers whose real limit is confirmed. `wrong` is the value the correction
     * replaces, so a correction stops applying once the game data changes.
     *
     * @var array<string, array{wrong: array{x: float, y: float, z: float}, correct: array{x: float, y: float, z: float}}>
     */
    private const array CORRECTIONS = [
        // RSI Hermes (rsi_hermes_cargoinventory_main): set to 1 SCU, but the ship is designed for 32 SCU containers.
        '54e1e16b-4c06-43d5-b957-8ccd42d3c851' => [
            'wrong' => ['x' => 1.25, 'y' => 1.25, 'z' => 1.25],
            'correct' => ['x' => 2.5, 'y' => 10.0, 'z' => 2.5],
        ],
    ];

    /**
     * @param  array{x: float|int, y: float|int, z: float|int}|null  $maxSize  Max item dimensions from the game data.
     * @return array{x: float|int, y: float|int, z: float|int}|null
     */
    public static function correct(?string $containerUuid, ?array $maxSize): ?array
    {
        $correction = self::CORRECTIONS[$containerUuid ?? ''] ?? null;

        // Loose comparison on purpose: decoded JSON can hold integers or floats.
        return $correction !== null && $maxSize == $correction['wrong'] ? $correction['correct'] : $maxSize;
    }
}

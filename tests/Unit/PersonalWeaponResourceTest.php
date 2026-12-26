<?php

declare(strict_types=1);

use App\Http\Resources\Game\ItemSpecification\PersonalWeaponResource;
use App\Models\Game\ItemData;
use Illuminate\Http\Request;

function personalWeaponRange(array $descriptionData, ?float $effectiveRange = 1200.0): array
{
    $itemData = (new ItemData)->forceFill([
        'data' => [
            'stdItem' => [
                'DescriptionData' => $descriptionData,
                'Weapon' => ['EffectiveRange' => $effectiveRange],
            ],
        ],
    ]);

    return (new PersonalWeaponResource($itemData))->resolve(Request::create('/'));
}

it('uses the advertised effective range', function (string $advertised, float $expected): void {
    $data = personalWeaponRange(['Effective Range' => $advertised]);

    expect($data['range'])->toBe($expected)
        ->and($data['effective_range'])->toBe($expected);
})->with([
    'spaced unit' => ['30 m', 30.0],
    'unspaced unit' => ['50m', 50.0],
    'decimal' => ['0.5 m', 0.5],
    'span' => ['15-20 m', 20.0],
    'open ended' => ['150m+', 150.0],
    'kilometers' => ['2 km', 2000.0],
    'thousands separator' => ['1,200 m', 1200.0],
    'variable' => ['Variable (80m)', 80.0],
    'multiple distances' => ['15 m / 35 m', 35.0],
    'charged distance is shorter' => ['80 m / 10 m (Charged)', 80.0],
    'charged distance is longer' => ['10 m / 80 m (Charged)', 10.0],
    'only a charged distance' => ['80 m (Charged)', 80.0],
]);

it('falls back to the game data range without a usable advertised range', function (array $descriptionData): void {
    $data = personalWeaponRange($descriptionData, 2.5);

    expect($data['range'])->toBe(2.5)
        ->and($data['effective_range'])->toBe(2.5);
})->with([
    'missing' => [[]],
    'empty' => [['Effective Range' => '']],
    'no number' => [['Effective Range' => 'N/A']],
    'zero' => [['Effective Range' => '0 m']],
]);

it('returns null when no range is known', function (): void {
    expect(personalWeaponRange([], null)['range'])->toBeNull();
});

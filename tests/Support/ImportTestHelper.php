<?php

declare(strict_types=1);

use App\Models\Game\Manufacturer;
use Illuminate\Console\Command;

if (! function_exists('createManufacturer')) {
    function createManufacturer(string $name, string $code, ?string $uuid = null): Manufacturer
    {
        return Manufacturer::factory()->create([
            'uuid' => $uuid ?? fake()->uuid(),
            'name' => $name,
            'code' => $code,
        ]);
    }
}

if (! function_exists('assertFailsOnMissingVersion')) {
    function assertFailsOnMissingVersion(string $command): void
    {
        test()->artisan($command, ['version' => 'missing'])
            ->assertExitCode(Command::FAILURE)
            ->expectsOutput('Game version "missing" does not exist. Please create it first.');
    }
}

if (! function_exists('baseVehiclePayload')) {
    function baseVehiclePayload(string $uuid, string $manufacturerUuid, array $extra = []): array
    {
        return array_merge([
            'UUID' => $uuid,
            'ClassName' => 'TEST_SHIP',
            'Name' => 'Test Ship',
            'Career' => 'Combat',
            'Role' => 'Fighter',
            'IsVehicle' => false,
            'IsGravlev' => false,
            'IsSpaceship' => true,
            'Size' => 2,
            'Manufacturer' => [
                'UUID' => $manufacturerUuid,
                'Name' => 'Test Manufacturer',
            ],
        ], $extra);
    }
}

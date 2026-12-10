<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\StarCitizen\ShipMatrix\Vehicle\GroundVehicle;
use App\Models\StarCitizen\ShipMatrix\Vehicle\Ship;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasVehicleRelationsTrait
{
    public function ships(): HasMany
    {
        return $this->hasMany(Ship::class);
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(GroundVehicle::class);
    }
}

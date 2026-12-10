<?php

declare(strict_types=1);

namespace App\Services\Parser\ShipMatrix;

use Illuminate\Support\Collection;

abstract class AbstractBaseElement
{
    protected Collection $rawData;

    public function __construct(Collection $rawData)
    {
        $this->rawData = $rawData;
    }

    protected function normalizeString(?string $string): string
    {
        return trim(html_entity_decode($string ?? ''));
    }
}

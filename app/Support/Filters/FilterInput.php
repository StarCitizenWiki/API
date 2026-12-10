<?php

declare(strict_types=1);

namespace App\Support\Filters;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FilterInput
{
    /**
     * @param  array<string, mixed>  $rules
     */
    public static function validate(Request $request, array $rules): void
    {
        $data = $request->all();

        if (is_array($data['filter'] ?? null)) {
            $undotted = Arr::undot($data['filter']);

            if (self::leafCount($data['filter']) !== self::leafCount($undotted)) {
                throw ValidationException::withMessages([
                    'filter' => 'The filter parameters are ambiguous.',
                ]);
            }

            $data['filter'] = $undotted;
        }

        Validator::make($data, $rules)->validate();
    }

    /**
     * @param  array<mixed, mixed>  $array
     */
    private static function leafCount(array $array): int
    {
        $count = 0;

        foreach ($array as $value) {
            $count += is_array($value) ? self::leafCount($value) : 1;
        }

        return $count;
    }
}

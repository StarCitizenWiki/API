<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class BooleanFilterValue implements ValidationRule
{
    public function __construct(private readonly bool $scalarPhpBoolean = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $delimiter = (string) config('query-builder.delimiter', ',');

        if ($this->scalarPhpBoolean) {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_scalar($value) || ($delimiter !== '' && str_contains((string) $value, $delimiter))) {
                $fail('The :attribute filter must be true or false.');

                return;
            }
        }

        $entries = is_array($value) ? array_values($value) : [$value];

        foreach ($entries as $entry) {
            if (is_bool($entry)) {
                continue;
            }

            if (! is_scalar($entry)) {
                $fail('The :attribute filter must be true or false.');

                return;
            }

            $items = $delimiter === '' ? [(string) $entry] : explode($delimiter, (string) $entry);

            foreach ($items as $item) {
                $valid = $this->scalarPhpBoolean
                    ? trim($item) !== '' && filter_var($item, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null
                    : in_array(strtolower($item), ['true', 'false', '1', '0'], true);

                if (! $valid) {
                    $fail('The :attribute filter must be true or false.');

                    return;
                }
            }
        }
    }
}

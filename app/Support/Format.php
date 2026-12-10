<?php

declare(strict_types=1);

namespace App\Support;

class Format
{
    private const THOUSANDS_SEP = "\u{00A0}";

    public static function colorClass(float|int|null $value, ?bool $invert = false): string
    {
        if (empty($value)) {
            return '';
        }

        if ($invert) {
            return $value < 0 ? 'text-error' : 'text-success';
        }

        return match ($value <=> 0) {
            1 => 'text-error',
            0 => '',
            -1 => 'text-success',
        };
    }

    public static function number(float|int $value, int $decimals = 0): string
    {
        return number_format($value, $decimals, '.', self::THOUSANDS_SEP);
    }

    public static function numberOrDash(float|int|null $value, int $decimals = 0): string
    {
        if ($value === null) {
            return '-';
        }

        return self::number($value, $decimals);
    }

    public static function percentOrDash(float|int|null $value, int $decimals = 1): string
    {
        if ($value === null) {
            return '-';
        }

        return number_format((float) $value * 100, $decimals, '.', self::THOUSANDS_SEP).'%';
    }

    public static function compact(float|int $value, int $maxDecimals = 2): string
    {
        $v = (float) $value;

        if (! is_finite($v)) {
            return is_nan($v) ? 'NAN' : ($v > 0 ? 'INF' : '-INF');
        }

        if ($v == 0.0) {
            return '0';
        }

        $sign = $v < 0 ? '-' : '';
        $abs = abs($v);

        $micro = "\u{03BC}";

        $large = [
            ['threshold' => 1_000_000_000_000, 'div' => 1_000_000_000_000, 'suffix' => 'T'],
            ['threshold' => 1_000_000_000, 'div' => 1_000_000_000, 'suffix' => 'B'],
            ['threshold' => 1_000_000, 'div' => 1_000_000, 'suffix' => 'M'],
            ['threshold' => 1_000, 'div' => 1_000, 'suffix' => 'k'],
        ];

        $small = [
            ['mult' => 1_000, 'suffix' => 'm'],
            ['mult' => 1_000_000, 'suffix' => $micro],
            ['mult' => 1_000_000_000, 'suffix' => 'n'],
        ];

        $mode = 'none';
        $suffix = '';
        $div = 1.0;
        $mult = 1.0;

        foreach ($large as $opt) {
            if ($abs >= $opt['threshold']) {
                $mode = 'large';
                $suffix = $opt['suffix'];
                $div = (float) $opt['div'];

                break;
            }
        }

        $pickSmall = static function (float $x) use ($small): array {
            foreach ($small as $opt) {
                $scaled = $x * $opt['mult'];
                if ($scaled >= 1.0 && $scaled < 1000.0) {
                    return [$opt['suffix'], (float) $opt['mult']];
                }
            }

            $last = $small[array_key_last($small)];

            return [$last['suffix'], (float) $last['mult']];
        };

        if ($mode === 'none' && $abs > 0.0 && $abs < 0.001) {
            $mode = 'small';
            [$suffix, $mult] = $pickSmall($abs);
        }

        $roundSig = static function (float $x, int $sigDigits, int $maxDecimals): array {
            if ($x == 0.0) {
                return [0.0, 0];
            }

            $digits = (int) floor(log10($x));
            $decimals = $sigDigits - $digits - 1;

            if ($decimals < 0) {
                $decimals = 0;
            } elseif ($decimals > $maxDecimals) {
                $decimals = $maxDecimals;
            }

            $rounded = round($x, $decimals);

            if ($rounded == 0.0) {
                $rounded = 0.0;
            }

            return [$rounded, $decimals];
        };

        $formatNumber = static function (float $x, int $decimals): string {
            $s = number_format($x, $decimals, '.', '');

            if ($decimals > 0) {
                $s = rtrim($s, '0');
                $s = rtrim($s, '.');
            }

            return $s;
        };

        for ($i = 0; $i < 5; $i++) {
            $scaled = match ($mode) {
                'large' => $abs / $div,
                'small' => $abs * $mult,
                default => $abs,
            };

            [$rounded, $decimals] = $roundSig($scaled, 3, $maxDecimals);

            if ($mode === 'none' && $abs > 0.0 && $rounded == 0.0) {
                $mode = 'small';
                [$suffix, $mult] = $pickSmall($abs);

                continue;
            }

            if ($mode === 'large' && $rounded >= 1000.0) {
                if ($suffix === 'k') {
                    $suffix = 'M';
                    $div = 1_000_000.0;

                    continue;
                }
                if ($suffix === 'M') {
                    $suffix = 'B';
                    $div = 1_000_000_000.0;

                    continue;
                }
            }

            if ($mode === 'small' && $rounded >= 1000.0) {
                if ($suffix === 'n') {
                    $suffix = $micro;
                    $mult = 1_000_000.0;

                    continue;
                }
                if ($suffix === $micro) {
                    $suffix = 'm';
                    $mult = 1_000.0;

                    continue;
                }
                if ($suffix === 'm') {
                    $mode = 'none';
                    $suffix = '';
                    $mult = 1.0;

                    continue;
                }
            }

            $num = $formatNumber($rounded, $decimals);
            if ($num === '0') {
                return '0';
            }

            return $sign.$num.$suffix;
        }

        return $sign.(string) $abs.$suffix;
    }

    public static function valueWithUnit(float|int|null $value, string $unit, int $decimals, bool $compact = false, ?bool $sign = false): string
    {
        if ($value === null) {
            return '-';
        }

        $num = $compact ? self::compact($value) : self::number($value, $decimals);

        $prefix = '';
        if ($sign && $value > 0) {
            $prefix = '+';
        }

        if ($unit === '/s' || $unit === '%' || $unit === '') {
            return $prefix.$num.$unit;
        }

        return $prefix.$num.' '.$unit;
    }

    public static function range(?float $min, ?float $max, string $unit, int $decimals = 0, bool $compact = false): string
    {
        if (abs($min - $max) < 0.000001) {
            return self::valueWithUnit($min, $unit, $decimals, $compact);
        }

        if ($min !== null && $max !== null) {
            $a = $compact ? self::compact($min) : self::number($min, $decimals);
            $b = $compact ? self::compact($max) : self::number($max, $decimals);

            if ($unit === '/s' || $unit === '%') {
                return $a.' - '.$b.$unit;
            }

            return $a.' - '.$b.' '.$unit;
        }

        if ($min !== null) {
            $a = $compact ? self::compact($min) : self::number($min, $decimals);

            if ($unit === '/s' || $unit === '%' || $unit === '') {
                return '≥ '.$a.$unit;
            }

            return '≥ '.$a.' '.$unit;
        }

        if ($max !== null) {
            $b = $compact ? self::compact($max) : self::number($max, $decimals);

            if ($unit === '/s' || $unit === '%' || $unit === '') {
                return '≤ '.$b.$unit;
            }

            return '≤ '.$b.' '.$unit;
        }

        return '-';
    }

    public static function containerSize(?float $value): string
    {
        if ($value === null) {
            return '-';
        }

        if ($value < 0) {
            return 'Unlimited';
        }

        return (string) (int) $value;
    }

    private static function formatScaled(float $value, int|float $divisor, int $decimals): string
    {
        $formatted = self::number($value / $divisor, $decimals);

        if ($decimals === 0) {
            return $formatted;
        }

        return self::stripTrailingZeros($formatted);
    }

    public static function stripTrailingZeros(string $formatted): string
    {
        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function gigameters(float|int|null $meters, int $decimals = 1): ?string
    {
        if ($meters === null) {
            return null;
        }

        $gm = (float) $meters / 1_000_000_000;

        if ($gm > 1_000_000_000) {
            return 'Unlimited';
        }

        if ($gm >= 0.05) {
            return '~'.self::formatScaled((float) $meters, 1_000_000_000, $decimals).' GM';
        }

        $km = (float) $meters / 1000;
        if ($km >= 1) {
            return self::number((int) round($km)).' km';
        }

        return self::number((int) round($meters)).' m';
    }

    private static function formatScaledVelocity(float $value, int $decimals, string $suffix, bool $isNull): ?string
    {
        if ($isNull) {
            return null;
        }

        if ($value >= 1_000_000) {
            return self::formatScaled($value, 1_000_000, $decimals).' Mm'.$suffix;
        }

        if ($value >= 1_000) {
            return self::formatScaled($value, 1_000, $decimals).' km'.$suffix;
        }

        return self::number($value, 0).' m'.$suffix;
    }

    public static function velocity(float|int|null $metersPerSecond, int $decimals = 1): ?string
    {
        return self::formatScaledVelocity((float) $metersPerSecond, $decimals, '/s', $metersPerSecond === null);
    }

    public static function acceleration(float|int|null $metersPerSecondSquared, int $decimals = 1): ?string
    {
        return self::formatScaledVelocity((float) $metersPerSecondSquared, $decimals, '/s²', $metersPerSecondSquared === null);
    }

    public static function signedPercent(mixed $value, bool $showPlus = true): string
    {
        if ($value === null) {
            return '-';
        }

        $pct = ((float) $value - 1) * 100;

        if ($pct > 0) {
            return ($showPlus ? '+' : '').number_format($pct, 0, '.', self::THOUSANDS_SEP).'%';
        }

        if ($pct < 0) {
            return number_format($pct, 0, '.', self::THOUSANDS_SEP).'%';
        }

        return '0%';
    }
}

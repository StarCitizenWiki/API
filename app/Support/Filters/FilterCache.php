<?php

declare(strict_types=1);

namespace App\Support\Filters;

use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class FilterCache
{
    public const string NAMESPACE_ITEMS = 'items';

    public const string NAMESPACE_COMM_LINKS = 'comm-links';

    public const string NAMESPACE_GALACTAPEDIA = 'galactapedia';

    public const string NAMESPACE_STARSYSTEMS = 'starsystems';

    public const string NAMESPACE_STARMAP_LOCATIONS = 'starmap-locations';

    public const string NAMESPACE_SHIPMATRIX = 'shipmatrix';

    public const string NAMESPACE_VEHICLES = 'vehicles';

    public const string NAMESPACE_COMMODITIES = 'commodities';

    public const string NAMESPACE_BLUEPRINTS = 'blueprints';

    public const string NAMESPACE_MISSIONS = 'missions';

    public static function rememberForever(string $namespace, string $key, Closure $resolver, ?int $versionId = null): mixed
    {
        self::trackKey($namespace, $key);

        return self::rememberValue($namespace, $key, $resolver, $versionId, null);
    }

    public static function remember(string $namespace, string $key, int $ttl, Closure $resolver, ?int $versionId = null): mixed
    {
        return self::rememberValue($namespace, $key, $resolver, $versionId, $ttl);
    }

    private static function rememberValue(string $namespace, string $key, Closure $resolver, ?int $versionId, ?int $ttl): mixed
    {
        if (! app()->environment('production')) {
            return $resolver();
        }

        $generation = self::generation($namespace);
        if ($versionId !== null) {
            $generation .= ':'.self::generation($namespace, $versionId);
        }
        $cached = Cache::get($key);

        if (is_array($cached) && ($cached['generation'] ?? null) === $generation && array_key_exists('value', $cached) && $cached['value'] !== null) {
            return $cached['value'];
        }

        $value = $resolver();
        Cache::put($key, ['generation' => $generation, 'value' => $value], $ttl);

        return $value;
    }

    /**
     * @param  array<int, string>  $ignored
     */
    public static function hasEffectiveFilters(mixed $filters, array $ignored = []): bool
    {
        if (! is_array($filters) || $filters === []) {
            return false;
        }

        foreach ($filters as $field => $value) {
            if (is_string($field) && in_array($field, $ignored, true)) {
                continue;
            }

            if (is_array($value)) {
                if (self::hasEffectiveFilters($value)) {
                    return true;
                }

                continue;
            }

            if ($value !== null && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    public static function advanceGeneration(string $namespace, ?int $versionId = null): void
    {
        $key = self::generationKey($namespace, $versionId);
        if (! Cache::forever($key, bin2hex(random_bytes(16)))) {
            throw new RuntimeException("Failed to advance filter cache generation [{$key}].");
        }
    }

    public static function bust(string $namespace): void
    {
        self::advanceGeneration($namespace);

        $indexKey = self::indexKey($namespace);
        $keys = Cache::get($indexKey, []);

        if (! is_array($keys)) {
            Cache::forget($indexKey);

            return;
        }

        foreach ($keys as $key) {
            Cache::forget((string) $key);
        }

        Cache::forget($indexKey);
    }

    public static function itemsKey(int $versionId, string $category): string
    {
        return sprintf('filters:items:%d:%s', $versionId, $category);
    }

    public static function vehiclesKey(int $versionId, string $vehicleType): string
    {
        return sprintf('filters:vehicles:%d:%s', $versionId, $vehicleType);
    }

    public static function starmapLocationsKey(?string $versionCode): string
    {
        return sprintf('filters:starmap-locations:%s', self::normalizeVersion($versionCode));
    }

    public static function commLinksKey(bool $isAuthenticated): string
    {
        return sprintf('filters:comm-links:%s', $isAuthenticated ? 'auth' : 'guest');
    }

    public static function galactapediaKey(): string
    {
        return 'filters:galactapedia';
    }

    public static function starsystemsKey(): string
    {
        return 'filters:starsystems';
    }

    public static function commoditiesKey(?string $versionCode): string
    {
        return sprintf('filters:commodities:%s', self::normalizeVersion($versionCode));
    }

    public static function shipMatrixKey(): string
    {
        return 'filters:shipmatrix';
    }

    public static function blueprintsKey(?string $versionCode): string
    {
        return sprintf('filters:blueprints:%s', self::normalizeVersion($versionCode));
    }

    public static function missionsKey(?string $versionCode): string
    {
        return sprintf('filters:missions:%s', self::normalizeVersion($versionCode));
    }

    private static function generation(string $namespace, ?int $versionId = null): string
    {
        $key = self::generationKey($namespace, $versionId);
        $generation = Cache::get($key);

        if (! is_string($generation)) {
            $generation = bin2hex(random_bytes(16));
            Cache::add($key, $generation, 31536000);
            $generation = Cache::get($key, $generation);
        }

        return $generation;
    }

    private static function generationKey(string $namespace, ?int $versionId): string
    {
        $key = 'filters:generation:'.$namespace;

        return $versionId === null ? $key : $key.':'.$versionId;
    }

    private static function normalizeVersion(?string $versionCode): string
    {
        return $versionCode === null || $versionCode === '' ? 'default' : strtolower($versionCode);
    }

    private static function trackKey(string $namespace, string $key): void
    {
        $indexKey = self::indexKey($namespace);
        $keys = Cache::get($indexKey, []);

        if (! is_array($keys)) {
            $keys = [];
        }

        if (in_array($key, $keys, true)) {
            return;
        }

        $keys[] = $key;

        Cache::forever($indexKey, $keys);
    }

    private static function indexKey(string $namespace): string
    {
        return sprintf('filters:index:%s', $namespace);
    }
}

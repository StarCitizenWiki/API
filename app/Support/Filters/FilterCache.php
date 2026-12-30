<?php

declare(strict_types=1);

namespace App\Support\Filters;

use Closure;
use Illuminate\Support\Facades\Cache;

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

    public const string NAMESPACE_SEARCH = 'search';

    private const array NAMESPACES_BY_TAG = [
        'items' => [self::NAMESPACE_ITEMS, self::NAMESPACE_SEARCH],
        'vehicles' => [self::NAMESPACE_VEHICLES, self::NAMESPACE_SHIPMATRIX, self::NAMESPACE_SEARCH],
        'starmap' => [self::NAMESPACE_STARMAP_LOCATIONS, self::NAMESPACE_STARSYSTEMS, self::NAMESPACE_SEARCH],
        'commodities' => [self::NAMESPACE_COMMODITIES, self::NAMESPACE_SEARCH],
        'blueprints' => [self::NAMESPACE_BLUEPRINTS, self::NAMESPACE_SEARCH],
        'missions' => [self::NAMESPACE_MISSIONS, self::NAMESPACE_SEARCH],
        'comm-links' => [self::NAMESPACE_COMM_LINKS],
        'galactapedia' => [self::NAMESPACE_GALACTAPEDIA],
    ];

    /**
     * Limits how long a value computed during an import lasts when no purge clears it.
     */
    private const int TTL_SECONDS = 3600;

    public static function remember(string $namespace, string $key, Closure $resolver): mixed
    {
        self::trackKey($namespace, $key);

        if (! app()->environment('production')) {
            return $resolver();
        }

        $generation = self::generation($namespace);
        $cached = Cache::get($key);

        if (is_array($cached) && ($cached['generation'] ?? null) === $generation && array_key_exists('value', $cached) && $cached['value'] !== null) {
            return $cached['value'];
        }

        $value = $resolver();
        Cache::put($key, ['generation' => $generation, 'value' => $value], self::TTL_SECONDS);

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

    public static function bust(string $namespace): void
    {
        Cache::forever(self::generationKey($namespace), bin2hex(random_bytes(16)));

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

    /**
     * @param  list<string>  $tags  Cache tags without their scope, `*` for all
     */
    public static function bustTags(array $tags): void
    {
        $affected = in_array('*', $tags, true)
            ? self::NAMESPACES_BY_TAG
            : array_intersect_key(self::NAMESPACES_BY_TAG, array_flip($tags));

        array_map(self::bust(...), array_unique(array_merge(...array_values($affected))));
    }

    public static function itemsKey(?string $versionCode, string $category): string
    {
        return sprintf('filters:items:%s:%s', self::normalizeVersion($versionCode), $category);
    }

    public static function vehiclesKey(?string $versionCode, string $vehicleType): string
    {
        return sprintf('filters:vehicles:%s:%s', self::normalizeVersion($versionCode), $vehicleType);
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

    public static function generation(string $namespace): string
    {
        $key = self::generationKey($namespace);
        $generation = Cache::get($key);

        if (! is_string($generation)) {
            $generation = bin2hex(random_bytes(16));
            Cache::add($key, $generation, 31536000);
            $generation = Cache::get($key, $generation);
        }

        return $generation;
    }

    private static function generationKey(string $namespace): string
    {
        return sprintf('filters:generation:%s', $namespace);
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

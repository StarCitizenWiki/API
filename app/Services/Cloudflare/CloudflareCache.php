<?php

declare(strict_types=1);

namespace App\Services\Cloudflare;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

final class CloudflareCache
{
    private const string API_URL = 'https://api.cloudflare.com/client/v4';

    /**
     * Cache tags of the responses that show data from a table. The first matching table prefix applies.
     * The first tag is the resource that the table belongs to.
     *
     * @var array<string, list<string>>
     */
    private const array TAGS_BY_TABLE_PREFIX = [
        'comm_link' => ['comm-links'],
        'galactapedia_' => ['galactapedia'],
        'stats' => ['stats'],
        'starmap_' => ['starmap'],
        'shipmatrix_' => ['vehicles'],
        'pledge_store_' => ['vehicles'],
        'game_version_diffs' => ['gameversions'],
        // Every page contains the version selector, and most responses depend on the default version.
        'game_version' => ['*'],
        'languages' => ['*'],
        'game_vehicle' => ['vehicles', 'items', 'missions', 'gameversions'],
        'game_item' => ['items', 'vehicles', 'commodities', 'missions', 'gameversions'],
        'game_entity_tags' => ['items', 'missions'],
        'game_manufacturers' => ['manufacturers', 'items', 'vehicles', 'missions', 'gameversions'],
        'game_mission' => ['missions', 'blueprints', 'items', 'starmap', 'gameversions'],
        'game_faction' => ['factions', 'missions', 'starmap'],
        'game_blueprint' => ['blueprints', 'commodities', 'items', 'missions', 'gameversions'],
        'game_commodities' => ['commodities', 'blueprints', 'items', 'starmap'],
        'game_resource' => ['commodities', 'starmap'],
        'game_starmap' => ['starmap', 'commodities', 'missions', 'vehicles', 'items', 'gameversions'],
    ];

    public static function canPurge(): bool
    {
        return filled(config('services.cloudflare.zone_id')) && filled(config('services.cloudflare.api_token'));
    }

    /**
     * @return list<string> Tags without their scope, or an empty list if the query does not change shown data
     */
    public static function tagsChangedBy(string $sql): array
    {
        if (preg_match('/^\s*(?:insert into|update|delete from|truncate(?: table)?)\s+"?(\w+)/i', $sql, $matches) !== 1) {
            return [];
        }

        $table = $matches[1];

        $tags = array_find(
            self::TAGS_BY_TABLE_PREFIX,
            static fn (array $tags, string $prefix): bool => str_starts_with($table, $prefix),
        ) ?? [];

        return self::changesOnlyOwnResource($sql) ? array_slice($tags, 0, 1) : $tags;
    }

    /**
     * Prices and images are refreshed daily and only shown by the resource that they belong to.
     */
    private static function changesOnlyOwnResource(string $sql): bool
    {
        return preg_match('/^\s*update\s+"\w+"\s+set\s+(?:"(?:uex_\w+|images|updated_at)" = \?(?:, )?)+\s+where\s/i', $sql) === 1;
    }

    /**
     * @param  list<string>  $tags  Tags without their scope. `*` purges every tagged response.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public static function purge(array $tags): void
    {
        $scopedTags = in_array('*', $tags, true)
            ? ['api', 'web']
            : array_merge(...array_map(static fn (string $tag): array => ["api-{$tag}", "web-{$tag}"], $tags));

        Http::withToken(config('services.cloudflare.api_token'))
            ->acceptJson()
            ->timeout(15)
            ->post(sprintf('%s/zones/%s/purge_cache', self::API_URL, config('services.cloudflare.zone_id')), [
                'tags' => $scopedTags,
            ])
            ->throw();
    }
}

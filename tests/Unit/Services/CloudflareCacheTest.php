<?php

declare(strict_types=1);

use App\Services\Cloudflare\CloudflareCache;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

it('finds the tags that show a changed table', function (string $sql, array $tags): void {
    expect(CloudflareCache::tagsChangedBy($sql))->toBe($tags);
})->with([
    'insert' => ['insert into "stats" ("funds") values (?)', ['stats']],
    'upsert' => ['insert into "comm_links" ("cig_id") values (?) on conflict ("cig_id") do update set "title" = "excluded"."title"', ['comm-links']],
    'update' => ['update "game_vehicle_data" set "name" = ?, "updated_at" = ? where "id" = ?', ['vehicles', 'items', 'missions', 'gameversions']],
    'prices' => ['update "game_item_data" set "uex_prices" = ?, "updated_at" = ? where "id" = ?', ['items']],
    'images' => ['update "game_items" set "images" = ?, "updated_at" = ? where "uuid" = ?', ['items']],
    'prices with other data' => ['update "game_item_data" set "uex_prices" = ?, "name" = ? where "id" = ?', ['items', 'vehicles', 'commodities', 'missions', 'gameversions']],
    'delete' => ['delete from "game_faction_standings" where "id" = ?', ['factions', 'missions', 'starmap']],
    'pivot table' => ['insert into "shipmatrix_vehicle_loaners" ("vehicle_id") values (?)', ['vehicles']],
    'game version' => ['update "game_versions" set "is_default" = ?', ['*']],
    'version diff' => ['insert into "game_version_diffs" ("changes") values (?)', ['gameversions']],
    'select' => ['select * from "game_items"', []],
    'unrelated table' => ['insert into "jobs" ("queue") values (?)', []],
    'session' => ['update "sessions" set "payload" = ?', []],
]);

it('purges api and web responses of a tag', function (array $tags, array $purged): void {
    config(['services.cloudflare' => ['zone_id' => 'zone-id', 'api_token' => 'token']]);
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);

    CloudflareCache::purge($tags);

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone-id/purge_cache'
        && $request->hasHeader('Authorization', 'Bearer token')
        && $request->data() === ['tags' => $purged]);
})->with([
    'some' => [['vehicles', 'items'], ['api-vehicles', 'web-vehicles', 'api-items', 'web-items']],
    'all' => [['*'], ['api', 'web']],
]);

<?php

declare(strict_types=1);

use App\Jobs\Game\EnrichItemPrices;
use App\Jobs\Game\ImportItemPrices;
use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('enriches item prices from per-item API', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.7.1']);

    $locationUuid = 'b1e1e1e1-2222-4333-8444-555566667781';
    $starmapLocation = StarmapLocation::factory()->create(['uuid' => $locationUuid]);
    $starmapLocationData = StarmapLocationData::factory()->create([
        'starmap_location_id' => $starmapLocation->id,
        'game_version_id' => $version->id,
        'name' => 'Area18',
    ]);

    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'uex_item_id' => 1,
                'terminal_code' => null,
                'terminal_name' => 'CenterMass - Area18',
                'starmap_location_uuid' => $locationUuid,
                'starmap_location_data_id' => $starmapLocationData->id,
                'price_buy' => 10000,
                'price_sell' => 0,
                'game_version' => '4.7.1',
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices?')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'id_terminal' => 107,
                        'terminal_name' => 'CenterMass - IO North Tower - Area 18',
                        'terminal_code' => 'CMA18',
                        'price_buy' => 15461,
                        'price_sell' => 0,
                        'game_version' => '4.7.1',
                        'date_modified' => 1700000000,
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 107,
                        'displayname' => 'Area18',
                        'name' => 'CenterMass - Area 18',
                        'code' => 'CMA18',
                        'star_system_name' => 'Stanton',
                    ],
                ],
            ]);
        }

        return Http::response(status: 404);
    });

    $job = new EnrichItemPrices($version->id, [$item->uuid], null);
    $job->handle();

    $itemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'terminal_id' => 107,
            'terminal_code' => 'CMA18',
            'terminal_name' => 'CenterMass - IO North Tower - Area 18',
            'starmap_location_uuid' => $locationUuid,
            'starmap_location_data_id' => $starmapLocationData->id,
            'price_buy' => 15461,
            'price_sell' => 0,
            'game_version' => '4.7.1',
            'date_updated' => '2023-11-14T22:13:20+00:00',
        ]);

    Log::shouldHaveReceived('info')->with('UEX item prices enrichment chunk completed', [
        'count' => 1,
        'chunk_size' => 1,
        'game_version_id' => $version->id,
    ]);
});

it('stores the UEX version of current-family and previous-family prices', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.8.0-LIVE.11875683']);
    $previousVersionCode = '4.7.2-LIVE.11674325';

    $locationUuid = 'b1e1e1e1-2222-4333-8444-555566667782';
    $starmapLocation = StarmapLocation::factory()->create(['uuid' => $locationUuid]);
    $starmapLocationData = StarmapLocationData::factory()->create([
        'starmap_location_id' => $starmapLocation->id,
        'game_version_id' => $version->id,
        'name' => 'Area18',
    ]);

    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'uex_item_id' => 1,
                'terminal_code' => null,
                'terminal_name' => 'CenterMass - Area18',
                'starmap_location_uuid' => $locationUuid,
                'starmap_location_data_id' => $starmapLocationData->id,
                'price_buy' => 10000,
                'price_sell' => 0,
                'game_version' => $version->code,
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices?')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'id_terminal' => 107,
                        'terminal_name' => 'CenterMass - IO North Tower - Area 18',
                        'terminal_code' => 'CMA18',
                        'price_buy' => 15461,
                        'price_sell' => 0,
                        'game_version' => '4.8.0',
                        'date_modified' => 1700000000,
                    ],
                    [
                        'id' => 2,
                        'id_terminal' => 108,
                        'terminal_name' => 'CenterMass - New Babbage',
                        'terminal_code' => 'CMNEW',
                        'price_buy' => 14000,
                        'price_sell' => 0,
                        'game_version' => '4.7.2',
                        'date_modified' => 1700001000,
                    ],
                    [
                        'id' => 3,
                        'id_terminal' => 109,
                        'terminal_name' => 'Grim HEX Weapons',
                        'terminal_code' => 'GHWEAP',
                        'price_buy' => 13000,
                        'price_sell' => 0,
                        'game_version' => '4.7.1',
                        'date_modified' => 1700002000,
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 107,
                        'displayname' => 'Area18',
                        'name' => 'CenterMass - Area 18',
                        'code' => 'CMA18',
                        'star_system_name' => 'Stanton',
                    ],
                ],
            ]);
        }

        return Http::response(status: 404);
    });

    $job = new EnrichItemPrices($version->id, [$item->uuid], $previousVersionCode);
    $job->handle();

    $itemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(3)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'price_buy' => 13000,
            'game_version' => '4.7.1',
        ])
        ->and($itemData->uex_prices[1])->toMatchArray([
            'price_buy' => 14000,
            'game_version' => '4.7.2',
        ])
        ->and($itemData->uex_prices[2])->toMatchArray([
            'price_buy' => 15461,
            'game_version' => '4.8.0',
        ]);
});

it('keeps previous-family prices reported as x.y when the current version has no UEX data yet', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.10.0-LIVE.12519617']);
    $previousVersionCode = '4.9.0-LIVE.12232306';

    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'uex_item_id' => 1,
                'terminal_name' => 'CenterMass - Area18',
                'price_buy' => 10000,
                'price_sell' => 0,
                'game_version' => $previousVersionCode,
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices?')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'id_terminal' => 107,
                        'terminal_name' => 'CenterMass - IO North Tower - Area 18',
                        'terminal_code' => 'CMA18',
                        'price_buy' => 15461,
                        'price_sell' => 0,
                        'game_version' => '4.9',
                        'date_modified' => 1700000000,
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    $job = new EnrichItemPrices($version->id, [$item->uuid], $previousVersionCode);
    $job->handle();

    $itemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'price_buy' => 15461,
            'game_version' => '4.9',
        ]);
});

it('skips items without existing prices', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $item = Item::factory()->create();
    ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => null,
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response(['data' => []]),
    ]);

    $job = new EnrichItemPrices($version->id, [$item->uuid], null);
    $job->handle();

    Log::shouldHaveReceived('info')->with('UEX item prices enrichment chunk completed', [
        'count' => 0,
        'chunk_size' => 1,
        'game_version_id' => $version->id,
    ]);
});

it('handles API failures gracefully', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $item = Item::factory()->create();
    ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'uex_item_id' => 1,
                'terminal_code' => 'OLD',
                'terminal_name' => 'Old Terminal',
                'starmap_location_uuid' => null,
                'starmap_location_data_id' => null,
                'price_buy' => 500,
                'price_sell' => 250,
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response(status: 500),
    ]);

    $job = new EnrichItemPrices($version->id, [$item->uuid], null);
    $job->handle();

    Log::shouldHaveReceived('warning')->with('UEX per-item price API failed', [
        'uuid' => $item->uuid,
        'uex_id' => 1,
        'status' => 500,
    ]);
});

it('processes multiple UUIDs in a single chunk', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.7.1']);

    StarmapLocation::factory()->create(['uuid' => 'b1e1e1e1-2222-4333-8444-555566667782']);
    StarmapLocationData::factory()->create([
        'starmap_location_id' => StarmapLocation::factory()->create(['uuid' => 'b1e1e1e1-2222-4333-8444-555566667783'])->id,
        'game_version_id' => $version->id,
        'name' => 'Multi Terminal',
    ]);

    $item1 = Item::factory()->create();
    $item2 = Item::factory()->create();

    ItemData::factory()->create([
        'item_id' => $item1->id,
        'game_version_id' => $version->id,
        'uex_prices' => [['uex_item_id' => 1, 'terminal_code' => null, 'terminal_name' => 'T1', 'starmap_location_uuid' => null, 'starmap_location_data_id' => null, 'price_buy' => 100, 'price_sell' => 50, 'game_version' => '4.7.1', 'date_updated' => '2024-01-01T00:00:00+00:00']],
    ]);

    ItemData::factory()->create([
        'item_id' => $item2->id,
        'game_version_id' => $version->id,
        'uex_prices' => [['uex_item_id' => 2, 'terminal_code' => null, 'terminal_name' => 'T2', 'starmap_location_uuid' => null, 'starmap_location_data_id' => null, 'price_buy' => 200, 'price_sell' => 100, 'game_version' => '4.7.1', 'date_updated' => '2024-01-01T00:00:00+00:00']],
    ]);

    $callCount = 0;

    Http::fake(function ($request) use (&$callCount) {
        if (str_contains($request->url(), 'items_prices?')) {
            $callCount++;

            $uexId = (int) $request['id_item'];

            $data = [];
            if ($uexId === 1) {
                $data = [[
                    'id' => 1,
                    'id_terminal' => 10,
                    'terminal_name' => 'Terminal A',
                    'terminal_code' => 'TA',
                    'price_buy' => 111,
                    'price_sell' => 11,
                    'game_version' => '4.7.1',
                    'date_modified' => 1700000000,
                ]];
            } elseif ($uexId === 2) {
                $data = [[
                    'id' => 2,
                    'id_terminal' => 20,
                    'terminal_name' => 'Terminal B',
                    'terminal_code' => 'TB',
                    'price_buy' => 222,
                    'price_sell' => 22,
                    'game_version' => '4.7.1',
                    'date_modified' => 1700000100,
                ]];
            }

            return Http::response(['data' => $data]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 10,
                        'displayname' => 'Multi Terminal',
                        'name' => 'Terminal A',
                        'code' => 'TA',
                        'star_system_name' => 'Stanton',
                    ],
                    [
                        'id' => 20,
                        'displayname' => 'Multi Terminal',
                        'name' => 'Terminal B',
                        'code' => 'TB',
                        'star_system_name' => 'Stanton',
                    ],
                ],
            ]);
        }

        return Http::response(status: 404);
    });

    $job = new EnrichItemPrices($version->id, [$item1->uuid, $item2->uuid], null);
    $job->handle();

    expect($callCount)->toBe(2);

    Log::shouldHaveReceived('info')->with('UEX item prices enrichment chunk completed', [
        'count' => 2,
        'chunk_size' => 2,
        'game_version_id' => $version->id,
    ]);
});

it('requests item prices by UEX item id', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.7.1']);

    $wikiUuid = 'b616b3ad-123c-40f2-80bd-b8f4109633aa';
    $uexId = 987;
    $item = Item::factory()->create(['uuid' => $wikiUuid]);
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'uex_item_id' => $uexId,
                'terminal_id' => 149,
                'terminal_code' => 'NDLOR',
                'terminal_name' => 'New Deal Lorville',
                'starmap_location_uuid' => null,
                'starmap_location_data_id' => null,
                'price_buy' => 1005480,
                'price_sell' => 0,
                'game_version' => '4.7.1',
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    $capturedQueryParams = [];

    Http::fake(function ($request) use (&$capturedQueryParams) {
        $url = $request->url();

        if (str_contains($url, 'items_prices')) {
            parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $params);
            $capturedQueryParams = $params;

            return Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'id_terminal' => 149,
                        'terminal_name' => 'New Deal - Teasa Spaceport - Lorville',
                        'terminal_code' => 'NDLOR',
                        'price_buy' => 1005480,
                        'price_sell' => 0,
                        'game_version' => '4.7.1',
                        'date_modified' => 1700000000,
                    ],
                ],
            ]);
        }

        if (str_ends_with($request->url(), '/terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    $job = new EnrichItemPrices($version->id, [$wikiUuid]);
    $job->handle();

    expect($capturedQueryParams)->toHaveKey('id_item')
        ->and($capturedQueryParams['id_item'])->toBe('987')
        ->and($capturedQueryParams)->not->toHaveKey('uuid');

    $itemData->refresh();

    expect($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0]['price_buy'])->toBe(1005480);

    Log::shouldHaveReceived('info')->with('UEX item prices enrichment chunk completed', [
        'count' => 1,
        'chunk_size' => 1,
        'game_version_id' => $version->id,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('updates item prices when the enriched source data changes', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true, 'code' => '4.7.1']);

    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            ['uex_item_id' => 1, 'terminal_code' => 'OLD', 'terminal_name' => 'Old Terminal', 'price_buy' => 1, 'price_sell' => 1, 'game_version' => '4.7.1', 'date_updated' => '2024-01-01T00:00:00+00:00'],
        ],
    ]);

    $priceBuy = 15461;

    Http::fake(function ($request) use (&$priceBuy) {
        if (str_contains($request->url(), 'items_prices?')) {
            return Http::response(['data' => [
                ['id' => 1, 'id_terminal' => 107, 'terminal_name' => 'CenterMass', 'terminal_code' => 'CM', 'price_buy' => $priceBuy, 'price_sell' => 0, 'game_version' => '4.7.1', 'date_modified' => 1700000000],
            ]]);
        }

        if (str_ends_with($request->url(), '/terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    Carbon::setTestNow('2024-01-01 10:00:00');
    new EnrichItemPrices($version->id, [$item->uuid])->handle();

    $firstUpdatedAt = $itemData->refresh()->updated_at;

    $priceBuy = 99999;

    Carbon::setTestNow('2024-01-01 11:00:00');
    new EnrichItemPrices($version->id, [$item->uuid])->handle();

    $itemData->refresh();

    expect($itemData->updated_at->getTimestamp())->toBeGreaterThan($firstUpdatedAt->getTimestamp())
        ->and($itemData->uex_prices[0]['price_buy'])->toBe(99999);
});

it('preserves stored prices on empty, failed, and fully rejected enrichment', function (string $case): void {
    Log::spy();

    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $seed = [['price_buy' => 999, 'uex_item_id' => 1]];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => $seed]);
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices?')
        ? match ($case) {
            'unknown' => Http::response(['data' => [['id_terminal' => 1, 'game_version' => 'unknown']]]),
            'error' => Http::response(status: 500),
            'absent' => Http::response([]),
            default => Http::response(['data' => []]),
        }
        : Http::response(['data' => []]));
    $job = new EnrichItemPrices($version->id, [$item->uuid]);
    if ($case === 'absent') {
        expect(fn () => $job->handle())->toThrow(UnexpectedValueException::class);
    } else {
        $job->handle();
    }

    expect($data->refresh()->uex_prices)->toBe($seed);

    if ($case === 'unknown') {
        Log::shouldHaveReceived('warning')->with('UEX item prices enrichment rejected every row', [
            'uuid' => $item->uuid,
            'uex_ids' => [1],
        ]);
    }
})->with(['unknown', 'empty', 'absent', 'error']);

it('selects newest eligible item rows and keeps input order for ties and missing dates', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => [['price_buy' => 999, 'uex_item_id' => 1]]]);
    $rows = [];
    foreach ([[1, '4.7.0', 10, 1], [1, '4.6.9', 20, 2], [1, '4.5.0', 30, 3], [2, '4.6.1', 20, 4], [2, '4.7.0', 10, 5], [3, null, 20, 6], [3, '4.7.0', 20, 7], [4, '4.7.0', null, 8], [4, '4.7.0', 10, 13], [4, '4.7.0', 20, 9], [5, '4.7.0', 20, 10], [5, '4.7.0', null, 11], [6, 'missing', 10, 12]] as [$terminal, $apiVersion, $date, $price]) {
        $row = ['id_terminal' => $terminal, 'terminal_name' => 'T', 'price_buy' => $price, 'price_sell' => 0, 'date_modified' => $date];
        if ($apiVersion !== 'missing') {
            $row['game_version'] = $apiVersion;
        }
        $rows[] = $row;
    }
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices?') ? Http::response(['data' => $rows]) : Http::response(['data' => []]));
    (new EnrichItemPrices($version->id, [$item->uuid], '4.6.3-LIVE'))->handle();
    $prices = collect($data->refresh()->uex_prices)->keyBy('terminal_id');
    foreach ([1 => [2, '4.6.9'], 2 => [4, '4.6.1'], 3 => [6, null], 4 => [9, '4.7.0'], 5 => [10, '4.7.0'], 6 => [12, null]] as $id => [$price, $code]) {
        expect($prices[$id])->toMatchArray(['price_buy' => $price, 'game_version' => $code]);
    }
});

it('keeps stored item prices only when the response covers fewer terminals', function (int $storedCount, array $expected): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $stored = array_map(fn (int $id) => ['uex_item_id' => 1, 'terminal_id' => $id, 'price_buy' => 100], range(1, $storedCount));
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => $stored]);
    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices?')) {
            $row = fn (int $id, string $version, int $date) => ['id_terminal' => $id, 'terminal_name' => 'T', 'price_buy' => 200, 'price_sell' => 0, 'game_version' => $version, 'date_modified' => $date];

            return Http::response(['data' => [
                $row(10, '4.7.1', 10),
                $row(11, '4.7.1', 10),
                $row(11, '4.7.1', 20),
                $row(12, '4.5.0', 10),
                ['game_version' => '4.5.0'],
                $row(0, '4.7.1', 10),
            ]]);
        }

        return Http::response(['data' => []]);
    });
    (new EnrichItemPrices($version->id, [$item->uuid]))->handle();
    expect(collect($data->refresh()->uex_prices)->pluck('terminal_id')->sort()->values()->all())->toBe($expected);
})->with([
    'smaller response preserves stored' => [4, [1, 2, 3, 4]],
    'outdated rows do not block enrichment' => [3, [10, 11]],
    'larger enrichment replaces' => [1, [10, 11]],
]);

it('preserves freshly imported bulk prices when enrichment rejects every row', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => [['price_buy' => 999, 'uex_item_id' => 1]]]);

    Http::fake(function ($request) use ($item) {
        $url = $request->url();

        if (str_contains($url, 'items_prices_all')) {
            return Http::response(['data' => [
                ['item_uuid' => $item->uuid, 'id_item' => 1, 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => 10, 'game_version' => '4.7.1'],
                ['item_uuid' => $item->uuid, 'id_item' => 1, 'id_terminal' => 2, 'terminal_name' => 'T', 'price_buy' => 20, 'price_sell' => 0, 'date_modified' => 20, 'game_version' => '4.7.0'],
            ]]);
        }

        if (str_contains($url, 'items_prices?')) {
            return Http::response(['data' => [
                ['id_terminal' => 30, 'terminal_name' => 'T', 'price_buy' => 30, 'price_sell' => 0, 'game_version' => '3.24.0', 'date_modified' => 30],
            ]]);
        }

        return Http::response(['data' => []]);
    });

    (new ImportItemPrices($version->id))->handle();
    (new EnrichItemPrices($version->id, [$item->uuid]))->handle();

    $prices = collect($data->refresh()->uex_prices)->keyBy('terminal_id');
    expect($prices->keys()->sort()->values()->all())->toBe([1, 2])
        ->and($prices[1])->toMatchArray(['price_buy' => 10, 'game_version' => '4.7.1'])
        ->and($prices[2])->toMatchArray(['price_buy' => 20, 'game_version' => '4.7.0']);

    Log::shouldHaveReceived('warning')->with('UEX item prices enrichment rejected every row', [
        'uuid' => $item->uuid,
        'uex_ids' => [1],
    ]);
});

it('replaces unversioned bulk prices with the versions UEX reports, including newer ones', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.10.3-LIVE.13165946']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $versions = [1 => '5.0.0', 2 => '4.10.0', 3 => '4.9.0', 4 => '4.8.2'];

    Http::fake(function ($request) use ($item, $versions) {
        $bulk = str_contains($request->url(), 'items_prices_all');

        if (! $bulk && ! str_contains($request->url(), 'items_prices?')) {
            return Http::response(['data' => []]);
        }

        return Http::response(['data' => array_map(fn (int $terminal, string $uexVersion): array => [
            'id_terminal' => $terminal, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => 10,
            ...($bulk ? ['item_uuid' => $item->uuid, 'id_item' => 1] : ['game_version' => $uexVersion]),
        ], array_keys($versions), $versions)]);
    });

    (new ImportItemPrices($version->id, '4.9.0-LIVE.12232306'))->handle();
    expect(array_column($data->refresh()->uex_prices, 'game_version', 'terminal_id'))->toBe([1 => null, 2 => null, 3 => null, 4 => null]);

    (new EnrichItemPrices($version->id, [$item->uuid], '4.9.0-LIVE.12232306'))->handle();
    expect(array_column($data->refresh()->uex_prices, 'game_version', 'terminal_id'))->toBe([1 => '5.0.0', 2 => '4.10.0', 3 => '4.9.0']);
});

it('merges the prices of every UEX item assigned to one wiki item', function (string $secondResponse, array $expected): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => [['terminal_id' => 1, 'uex_item_id' => 4], ['terminal_id' => 2, 'uex_item_id' => 5]]]);
    $row = fn (int $terminal): array => ['id_terminal' => $terminal, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'game_version' => '4.7.0', 'date_modified' => 10];

    Http::fake(fn ($request) => match (true) {
        ! str_contains($request->url(), 'items_prices?') => Http::response(['data' => []]),
        (int) $request['id_item'] === 4 => Http::response(['data' => [$row(1), $row(3)]]),
        $secondResponse === 'error' => Http::response(status: 500),
        $secondResponse === 'empty' => Http::response(['data' => []]),
        default => Http::response(['data' => [$row(2)]]),
    });

    (new EnrichItemPrices($version->id, [$item->uuid]))->handle();

    expect(array_map(fn (array $price): array => [$price['terminal_id'], $price['game_version'] ?? null], $data->refresh()->uex_prices))->toBe($expected);
})->with([
    'both respond' => ['ok', [[1, '4.7.0'], [3, '4.7.0'], [2, '4.7.0']]],
    'one fails' => ['error', [[1, null], [2, null]]],
    'one is empty' => ['empty', [[1, null], [2, null]]],
]);

it('rejects invalid data for one UEX item before replacing any prices', function (string $body, string $exception): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $stored = [['terminal_id' => 1, 'uex_item_id' => 4], ['terminal_id' => 2, 'uex_item_id' => 5]];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => $stored]);
    $row = ['terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => 10];

    Http::fake([
        '*/items_prices?id_item=4' => Http::response(['data' => [
            ['id_terminal' => 1, ...$row],
            ['id_terminal' => 3, ...$row],
        ]]),
        '*/items_prices?id_item=5' => Http::response($body),
        '*/terminals' => Http::response(['data' => []]),
    ]);

    $job = new EnrichItemPrices($version->id, [$item->uuid]);
    expect(fn () => $job->handle())->toThrow($exception)
        ->and($data->refresh()->uex_prices)->toEqual($stored);
})->with([
    'malformed JSON' => ['{"data":', JsonException::class],
    'missing data' => ['{}', UnexpectedValueException::class],
    'not a list' => ['{"data":{}}', UnexpectedValueException::class],
    'invalid row' => ['{"data":[null]}', UnexpectedValueException::class],
    'row without a terminal' => ['{"data":[{}]}', UnexpectedValueException::class],
    'invalid terminals' => ['{"data":[{"id_terminal":0},{"id_terminal":true}]}', UnexpectedValueException::class],
]);

it('keeps the bulk snapshot when enrichment only returns a stale version for the same price', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $row = ['id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => 20];

    Http::preventStrayRequests();
    Http::fake([
        '*/items_prices_all' => Http::response(['data' => [[...$row, 'id_item' => 4, 'item_uuid' => $item->uuid]]]),
        '*/items_prices?id_item=4' => Http::response(['data' => [[...$row, 'game_version' => '4.6.0']]]),
        '*/terminals' => Http::response(['data' => []]),
        '*/vehicles' => Http::response(['data' => []]),
    ]);

    $import = new ImportItemPrices($version->id);
    $import->handle();
    $stored = $data->refresh()->uex_prices;

    (new EnrichItemPrices($version->id, [$item->uuid]))->handle();
    expect($data->refresh()->uex_prices)->toBe($stored);

    $import->handle();
    expect($data->refresh()->uex_prices)->toBe($stored);
});

it('keeps the version of unchanged prices when the bulk import runs again', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $stored = fn (int $terminal, string $uexVersion): array => ['terminal_id' => $terminal, 'price_buy' => 10, 'price_sell' => 0, 'game_version' => $uexVersion, 'date_updated' => '2023-11-14T22:13:20+00:00'];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => [$stored(1, '4.7.0'), $stored(2, '4.7.0'), $stored(3, '4.7.1-LIVE')]]);
    $row = fn (int $terminal, int $date): array => ['item_uuid' => $item->uuid, 'id_terminal' => $terminal, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => $date];

    Http::fake(fn ($request) => Http::response(['data' => str_contains($request->url(), 'items_prices_all') ? [$row(1, 1700000000), $row(2, 1700000001), $row(3, 1700000000)] : []]));
    (new ImportItemPrices($version->id))->handle();

    expect(collect($data->refresh()->uex_prices)->pluck('game_version', 'terminal_id')->sortKeys()->all())->toBe([1 => '4.7.0', 2 => null, 3 => null]);
});

it('does not reuse a version without a matching dated price', function (array $changes, ?int $timestamp): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $row = ['item_uuid' => $item->uuid, 'id_item' => 1, 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => $timestamp];

    Http::fake([
        '*/items_prices_all' => Http::sequence()
            ->push(['data' => [[...$row, 'game_version' => '4.7.0']]])
            ->push(['data' => [[...$row, ...$changes]]]),
        '*/terminals' => Http::response(['data' => []]),
        '*/vehicles' => Http::response(['data' => []]),
    ]);

    $job = new ImportItemPrices($version->id);
    $job->handle();
    $job->handle();

    expect($data->refresh()->uex_prices[0]['game_version'])->toBeNull();
})->with([
    'changed buy price' => [['price_buy' => 20], 10],
    'changed sell price' => [['price_sell' => 5], 10],
    'different UEX item' => [['id_item' => 2], 10],
    'missing timestamps' => [[], null],
]);

it('keeps the version of unchanged prices when enrichment returns none', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $stored = fn (int $terminal): array => ['uex_item_id' => 1, 'terminal_id' => $terminal, 'price_buy' => 10, 'price_sell' => 0, 'game_version' => '4.7.0', 'date_updated' => '2023-11-14T22:13:20+00:00'];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => [$stored(1), $stored(2)]]);
    $row = fn (int $terminal, int $date): array => ['id_terminal' => $terminal, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'game_version' => null, 'date_modified' => $date];

    Http::fake(fn ($request) => Http::response(['data' => str_contains($request->url(), 'items_prices?') ? [$row(1, 1700000000), $row(2, 1700000001)] : []]));
    (new EnrichItemPrices($version->id, [$item->uuid]))->handle();

    expect(collect($data->refresh()->uex_prices)->pluck('game_version', 'terminal_id')->sortKeys()->all())->toBe([1 => '4.7.0', 2 => null]);
});

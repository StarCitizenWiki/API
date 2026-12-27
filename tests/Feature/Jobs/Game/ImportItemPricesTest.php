<?php

declare(strict_types=1);

use App\Jobs\Game\ImportItemPrices;
use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\StarmapLocation;
use App\Models\Game\StarmapLocationData;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('imports prices for existing items only', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $existingItem = Item::factory()->create();
    $existingItemData = ItemData::factory()->create([
        'item_id' => $existingItem->id,
        'game_version_id' => $version->id,
    ]);

    $unknownItem = Item::factory()->create();
    $unknownItemData = ItemData::factory()->create([
        'item_id' => $unknownItem->id,
        'game_version_id' => $version->id,
    ]);

    $starmapLocation = StarmapLocation::factory()->create(['uuid' => 'aaa11111-2222-3333-4444-555566667777']);
    $starmapLocationData = StarmapLocationData::factory()->create([
        'starmap_location_id' => $starmapLocation->id,
        'game_version_id' => $version->id,
        'name' => 'Test Terminal Station',
    ]);

    Http::fake(function ($request) use ($existingItem) {
        if (str_contains($request->url(), 'items_prices_all')) {
            return Http::response([
                'data' => [
                    [
                        'item_uuid' => $existingItem->uuid,
                        'id_terminal' => 1,
                        'terminal_name' => 'Test Terminal',
                        'price_buy' => 100,
                        'price_sell' => 50,
                        'date_modified' => 1700000000,
                    ],
                    [
                        'item_uuid' => '00000000-0000-0000-0000-000000000000',
                        'id_terminal' => 2,
                        'terminal_name' => 'Unknown Terminal',
                        'price_buy' => 200,
                        'price_sell' => 100,
                        'date_modified' => 1700000000,
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 1,
                        'displayname' => 'Test Terminal Station',
                        'name' => 'Admin - Test Terminal',
                        'code' => 'TEST1',
                        'star_system_name' => 'Stanton',
                    ],
                ],
            ]);
        }

        return Http::response(status: 404);
    });

    $job = new ImportItemPrices($version->id);
    $job->handle();

    $itemData = $existingItemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'terminal_id' => 1,
            'terminal_code' => 'TEST1',
            'terminal_name' => 'Test Terminal',
            'starmap_location_uuid' => 'aaa11111-2222-3333-4444-555566667777',
            'starmap_location_data_id' => $starmapLocationData->id,
            'price_buy' => 100,
            'price_sell' => 50,
            'game_version' => null,
            'date_updated' => '2023-11-14T22:13:20+00:00',
        ])
        ->and($unknownItemData->refresh()->uex_prices)->toBeNull();

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 0,
    ]);
});

it('updates only the specified game version', function (): void {
    Log::spy();

    $targetVersion = GameVersion::factory()->create(['is_default' => true, 'code' => '4.0.0']);
    $otherVersion = GameVersion::factory()->create(['is_default' => false, 'code' => '3.22.0']);

    $item = Item::factory()->create();
    $targetItemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $targetVersion->id,
    ]);
    $otherItemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $otherVersion->id,
    ]);

    StarmapLocation::factory()->create(['uuid' => 'c1c1c1c1-2222-4333-8444-555566667781']);
    StarmapLocationData::factory()->create([
        'starmap_location_id' => StarmapLocation::factory()->create()->id,
        'game_version_id' => $targetVersion->id,
        'name' => 'Some Station',
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response([
            'data' => [
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => 100,
                    'price_sell' => 50,
                    'date_modified' => 1700000000,
                ],
            ],
        ]),
    ]);

    $job = new ImportItemPrices($targetVersion->id);
    $job->handle();

    expect($targetItemData->refresh()->uex_prices)->toBeArray()->toHaveCount(1)
        ->and($targetItemData->refresh()->uex_prices[0]['game_version'])->toBeNull()
        ->and($otherItemData->refresh()->uex_prices)->toBeNull();

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $targetVersion->id,
        'slug_matched_empty_uuid' => 0,
    ]);
});

it('applies item UUID overrides from config', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $wikiItem = Item::factory()->create(['uuid' => '02d4cd2e-fa98-4086-aee1-6b2dfce8ea27']);
    $wikiItemData = ItemData::factory()->create([
        'item_id' => $wikiItem->id,
        'game_version_id' => $version->id,
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response([
            'data' => [
                [
                    'item_uuid' => '5d6c1c28-1589-4c72-8cc3-ff90f998dca3',
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => 45000,
                    'price_sell' => 22000,
                    'date_modified' => 1700000000,
                ],
            ],
        ]),
    ]);

    config(['uexcorp.item_uuid_overrides' => [
        '5d6c1c28-1589-4c72-8cc3-ff90f998dca3' => '02d4cd2e-fa98-4086-aee1-6b2dfce8ea27',
    ]]);

    $job = new ImportItemPrices($version->id);
    $job->handle();

    $itemData = $wikiItemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'terminal_name' => 'Test Terminal',
            'price_buy' => 45000,
            'price_sell' => 22000,
            'game_version' => null,
        ]);

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 0,
    ]);
});

it('logs api failures and leaves existing prices untouched', function (): void {
    Log::spy();

    Http::fake([
        'api.uexcorp.uk/*' => Http::response(status: 500),
    ]);

    $version = GameVersion::factory()->create(['is_default' => true]);
    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => [
            [
                'terminal_id' => 1,
                'terminal_code' => 'EXIST',
                'terminal_name' => 'Existing Terminal',
                'starmap_location_uuid' => null,
                'starmap_location_data_id' => null,
                'price_buy' => 900,
                'price_sell' => 450,
                'date_updated' => '2024-01-01T00:00:00+00:00',
            ],
        ],
    ]);

    $job = new ImportItemPrices($version->id);

    expect(fn () => $job->handle())->toThrow(RequestException::class);

    $prices = $itemData->refresh()->uex_prices;

    expect($prices)->toBeArray()
        ->and($prices)->toHaveCount(1)
        ->and($prices[0])->toMatchArray([
            'terminal_code' => 'EXIST',
            'terminal_name' => 'Existing Terminal',
            'starmap_location_uuid' => null,
            'starmap_location_data_id' => null,
            'price_buy' => 900,
            'price_sell' => 450,
            'date_updated' => '2024-01-01T00:00:00+00:00',
        ]);

    Log::shouldHaveReceived('error')->with('UEX API request failed', [
        'status' => 500,
        'game_version_id' => $version->id,
    ]);
});

it('logs when item data is missing for the requested game version', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);
    $item = Item::factory()->create();
    ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => GameVersion::factory()->create(['is_default' => false])->id,
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response([
            'data' => [
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => 100,
                    'price_sell' => 50,
                    'date_modified' => 1700000000,
                ],
            ],
        ]),
    ]);

    $job = new ImportItemPrices($version->id);
    $job->handle();

    expect(ItemData::query()
        ->where('item_id', $item->id)
        ->where('game_version_id', $version->id)
        ->exists())->toBeFalse();

    Log::shouldHaveReceived('debug')->with('ItemData not found for item', [
        'item_id' => $item->id,
        'game_version_id' => $version->id,
    ]);

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 0,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 0,
    ]);
});

it('deduplicates prices by terminal_id', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
    ]);

    Http::fake([
        'api.uexcorp.uk/*' => Http::response([
            'data' => [
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => 100,
                    'price_sell' => 50,
                    'date_modified' => 1700000000,
                ],
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal Duplicate',
                    'price_buy' => 200,
                    'price_sell' => 100,
                    'date_modified' => 1700000100,
                ],
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 2,
                    'terminal_name' => 'Another Terminal',
                    'price_buy' => 300,
                    'price_sell' => 150,
                    'date_modified' => 1700000200,
                ],
            ],
        ]),
    ]);

    $job = new ImportItemPrices($version->id);
    $job->handle();

    expect($itemData->refresh()->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(2)
        ->and($itemData->uex_prices[0]['terminal_code'])->toBeNull()
        ->and($itemData->uex_prices[0]['game_version'])->toBeNull()
        ->and($itemData->uex_prices[1]['terminal_code'])->toBeNull()
        ->and($itemData->uex_prices[1]['game_version'])->toBeNull();

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 0,
    ]);
});

it('imports prices for items with empty UUID via slug matching', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $item = Item::factory()->create(['slug' => 'test-empty-uuid-item']);
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
    ]);

    StarmapLocation::factory()->create(['uuid' => 'ddd11111-2222-3333-4444-555566667777']);
    StarmapLocationData::factory()->create([
        'starmap_location_id' => StarmapLocation::factory()->create()->id,
        'game_version_id' => $version->id,
        'name' => 'Ship Parts Station',
    ]);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices_all')) {
            return Http::response([
                'data' => [
                    [
                        'item_uuid' => '',
                        'id_item' => 5139,
                        'id_terminal' => 42,
                        'terminal_name' => 'Ship Parts Stanton',
                        'price_buy' => 45760,
                        'price_sell' => 22880,
                        'date_modified' => 1700000000,
                        'item_name' => 'Test Empty UUID Item',
                    ],
                    [
                        'item_uuid' => '',
                        'id_item' => 5139,
                        'id_terminal' => 43,
                        'terminal_name' => 'Ship Parts Pyro',
                        'price_buy' => 46000,
                        'price_sell' => 23000,
                        'date_modified' => 1700000000,
                        'item_name' => 'Test Empty UUID Item',
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    $job = new ImportItemPrices($version->id);
    $job->handle();

    $itemData = $itemData->refresh();

    expect($itemData->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(2)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'terminal_id' => 42,
            'price_buy' => 45760,
            'price_sell' => 22880,
            'game_version' => null,
        ])
        ->and($itemData->uex_prices[1])->toMatchArray([
            'terminal_id' => 43,
            'price_buy' => 46000,
            'price_sell' => 23000,
        ]);

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 1,
    ]);
});

it('prefers name override over slug match for empty-UUID items', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);

    $slugItem = Item::factory()->create(['slug' => 'test-weapon-variant']);
    ItemData::factory()->create([
        'item_id' => $slugItem->id,
        'game_version_id' => $version->id,
    ]);

    $overrideItem = Item::factory()->create([
        'slug' => 'test-turret-variant',
        'uuid' => 'dead0000-0000-0000-0000-000000000001',
    ]);
    $overrideItemData = ItemData::factory()->create([
        'item_id' => $overrideItem->id,
        'game_version_id' => $version->id,
    ]);

    config(['uexcorp.item_name_to_uuid_overrides' => [
        'Test Override Item' => 'dead0000-0000-0000-0000-000000000001',
    ]]);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'items_prices_all')) {
            return Http::response([
                'data' => [
                    [
                        'item_uuid' => '',
                        'id_item' => 99999,
                        'id_terminal' => 42,
                        'terminal_name' => 'Ship Parts',
                        'price_buy' => 45760,
                        'price_sell' => 22880,
                        'date_modified' => 1700000000,
                        'item_name' => 'Test Override Item',
                    ],
                ],
            ]);
        }

        if (str_contains($request->url(), 'terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    $job = new ImportItemPrices($version->id);
    $job->handle();

    expect($overrideItemData->refresh()->uex_prices)->toBeArray()
        ->and($overrideItemData->uex_prices)->toHaveCount(1)
        ->and($overrideItemData->uex_prices[0])->toMatchArray([
            'terminal_id' => 42,
            'price_buy' => 45760,
            'game_version' => null,
        ]);

    Log::shouldHaveReceived('info')->with('UEX prices imported', [
        'count' => 1,
        'game_version_id' => $version->id,
        'slug_matched_empty_uuid' => 1,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('updates item prices when the UEX source data changes', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);
    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
    ]);

    $priceBuy = 100;

    Http::fake(function ($request) use ($item, &$priceBuy) {
        if (str_contains($request->url(), 'items_prices_all')) {
            return Http::response(['data' => [
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => $priceBuy,
                    'price_sell' => 50,
                    'date_modified' => 1700000000,
                ],
            ]]);
        }

        if (str_ends_with($request->url(), '/terminals')) {
            return Http::response(['data' => []]);
        }

        return Http::response(status: 404);
    });

    Carbon::setTestNow('2024-01-01 10:00:00');
    (new ImportItemPrices($version->id))->handle();

    $firstUpdatedAt = $itemData->refresh()->updated_at;

    $priceBuy = 999;

    Carbon::setTestNow('2024-01-01 11:00:00');
    (new ImportItemPrices($version->id))->handle();

    $itemData->refresh();

    expect($itemData->updated_at->getTimestamp())->toBeGreaterThan($firstUpdatedAt->getTimestamp())
        ->and($itemData->uex_prices[0]['price_buy'])->toBe(999);
});

it('imports prices on the retry after a failed api request', function (): void {
    Log::spy();

    $version = GameVersion::factory()->create(['is_default' => true]);
    $item = Item::factory()->create();
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
    ]);

    $failedOnce = false;

    Http::fake(function ($request) use ($item, &$failedOnce) {
        if (str_contains($request->url(), 'items_prices_all')) {
            if (! $failedOnce) {
                $failedOnce = true;

                return Http::response(status: 500);
            }

            return Http::response(['data' => [
                [
                    'item_uuid' => $item->uuid,
                    'id_terminal' => 1,
                    'terminal_name' => 'Test Terminal',
                    'price_buy' => 100,
                    'price_sell' => 50,
                    'date_modified' => 1700000000,
                ],
            ]]);
        }

        return Http::response(['data' => []]);
    });

    $job = new ImportItemPrices($version->id);

    expect(fn () => $job->handle())->toThrow(RequestException::class)
        ->and($itemData->refresh()->uex_prices)->toBeNull();

    $job->handle();

    expect($itemData->refresh()->uex_prices)->toBeArray()
        ->and($itemData->uex_prices)->toHaveCount(1)
        ->and($itemData->uex_prices[0])->toMatchArray([
            'terminal_id' => 1,
            'terminal_name' => 'Test Terminal',
            'price_buy' => 100,
            'price_sell' => 50,
            'game_version' => null,
        ]);
});

describe('mapped row shape', function (): void {
    it('maps an item price row with the exact full field set', function (): void {
        Log::spy();

        $version = GameVersion::factory()->create(['is_default' => true]);

        $item = Item::factory()->create();
        $itemData = ItemData::factory()->create([
            'item_id' => $item->id,
            'game_version_id' => $version->id,
        ]);

        $locationUuid = 'b1b11111-2222-3333-4444-555566667787';
        $starmapLocation = StarmapLocation::factory()->create(['uuid' => $locationUuid]);
        $starmapLocationData = StarmapLocationData::factory()->create([
            'starmap_location_id' => $starmapLocation->id,
            'game_version_id' => $version->id,
            'name' => 'Shape Test Station',
        ]);

        Http::fake(function ($request) use ($item) {
            if (str_contains($request->url(), 'items_prices_all')) {
                return Http::response(['data' => [
                    [
                        'item_uuid' => $item->uuid,
                        'item_name' => 'Shape Test Item',
                        'id_item' => 321,
                        'id_terminal' => 7,
                        'terminal_name' => 'Shape Terminal',
                        'price_buy' => 1234,
                        'price_sell' => 617,
                        'date_modified' => 1700000000,
                    ],
                ]]);
            }

            if (str_contains($request->url(), 'terminals')) {
                return Http::response(['data' => [
                    [
                        'id' => 7,
                        'displayname' => 'Shape Test Station',
                        'name' => 'Admin - Shape Terminal',
                        'code' => 'SHAPE7',
                        'star_system_name' => 'Stanton',
                    ],
                ]]);
            }

            return Http::response(status: 404);
        });

        (new ImportItemPrices($version->id))->handle();

        $row = $itemData->refresh()->uex_prices[0];

        expect($row)->toBeArray()
            ->and(array_keys($row))->toHaveCount(11)
            ->and($row)->toMatchArray([
                'terminal_id' => 7,
                'terminal_code' => 'SHAPE7',
                'terminal_name' => 'Shape Terminal',
                'starmap_location_uuid' => $locationUuid,
                'starmap_location_data_id' => $starmapLocationData->id,
                'price_buy' => 1234,
                'price_sell' => 617,
                'game_version' => null,
                'date_updated' => '2023-11-14T22:13:20+00:00',
                'uex_link' => 'https://uexcorp.space/items/info?name=shape-test-item&tab=about',
                'uex_item_id' => 321,
            ]);
    });
});

it('preserves matched item prices when the terminal request fails', function (): void {
    $version = GameVersion::factory()->create(['is_default' => true]);
    $item = Item::factory()->create();
    $prices = [[
        'terminal_id' => 1,
        'terminal_code' => 'EXIST',
        'terminal_name' => 'Existing Terminal',
        'starmap_location_uuid' => 'aaa11111-2222-3333-4444-555566667777',
        'starmap_location_data_id' => 123,
        'price_buy' => 900,
    ]];
    $itemData = ItemData::factory()->create([
        'item_id' => $item->id,
        'game_version_id' => $version->id,
        'uex_prices' => $prices,
    ]);

    $prices = $itemData->refresh()->uex_prices;

    Http::fake(function ($request) use ($item) {
        if (str_contains($request->url(), 'items_prices_all')) {
            return Http::response(['data' => [[
                'item_uuid' => $item->uuid,
                'id_terminal' => 1,
                'terminal_name' => 'Existing Terminal',
                'price_buy' => 100,
                'price_sell' => 50,
                'date_modified' => 1700000000,
            ]]]);
        }

        return str_contains($request->url(), 'terminals')
            ? Http::response(status: 500)
            : Http::response(['data' => []]);
    });

    $exception = null;
    try {
        (new ImportItemPrices($version->id))->handle();
    } catch (RequestException $e) {
        $exception = $e;
    }

    expect($itemData->refresh()->uex_prices)->toBe($prices)
        ->and($exception)->toBeInstanceOf(RequestException::class)
        ->and($exception->response->status())->toBe(500);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'terminals'));
});

it('filters item versions before keeping the latest row per terminal', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $rows = [];
    foreach ([[1, '4.6.1', 100, 10], [1, '4.7.0', 200, 20], [1, '3.24.0', 999, 99], [2, '4.6.0', 300, 30], [3, 'unknown', 400, 40], [4, null, 500, 50]] as [$terminal, $apiVersion, $date, $price]) {
        $rows[] = ['item_uuid' => $item->uuid, 'id_terminal' => $terminal, 'terminal_name' => 'Terminal', 'price_buy' => $price, 'price_sell' => 0, 'date_modified' => $date, 'game_version' => $apiVersion];
    }
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices_all') ? Http::response(['data' => $rows]) : Http::response(['data' => []]));
    (new ImportItemPrices($version->id, '4.6.3-LIVE'))->handle();
    $prices = collect($data->refresh()->uex_prices)->keyBy('terminal_id');
    expect($prices->keys()->sort()->values()->all())->toBe([1, 2, 4])
        ->and($prices[1]['price_buy'])->toBe(20)
        ->and($prices[1]['game_version'])->toBe('4.7.0')
        ->and($prices[2]['game_version'])->toBe('4.6.0')
        ->and($prices[4]['game_version'])->toBeNull();
});

it('restores an item price version only when the numeric amount is unchanged', function (float|string $nextAmount, ?string $expectedVersion): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $row = ['item_uuid' => $item->uuid, 'id_item' => 4, 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 10.0, 'price_sell' => 0, 'date_modified' => 20];

    Http::preventStrayRequests();
    Http::fake([
        '*/items_prices_all' => Http::sequence()
            ->push(json_encode(['data' => [[...$row, 'game_version' => '4.7.0']]], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR))
            ->push(json_encode(['data' => [[...$row, 'price_buy' => $nextAmount]]], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
        '*/terminals' => Http::response(['data' => []]),
        '*/vehicles' => Http::response(['data' => []]),
    ]);

    $job = new ImportItemPrices($version->id);
    $job->handle();
    expect($data->refresh()->uex_prices[0]['price_buy'])->toBe(10);

    $job->handle();
    expect($data->refresh()->uex_prices[0]['game_version'])->toBe($expectedVersion);
})->with([
    'same amount as a float' => [10.0, '4.7.0'],
    'same amount as a numeric string' => ['10.00', '4.7.0'],
    'changed fractional amount' => [10.01, null],
]);

it('clears represented rejected item prices without clearing absent items', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create();
    $absent = Item::factory()->create();
    $seed = [['price_buy' => 999]];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => $seed]);
    $other = ItemData::factory()->create(['item_id' => $absent->id, 'game_version_id' => $version->id, 'uex_prices' => $seed]);
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices_all') ? Http::response(['data' => [['item_uuid' => $item->uuid, 'game_version' => '3.24.0']]]) : Http::response(['data' => []]));
    (new ImportItemPrices($version->id))->handle();
    expect($data->refresh()->uex_prices)->toBe([])->and($other->refresh()->uex_prices)->toBe($seed);
});

it('keeps source order for equal dates across item aliases', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create(['slug' => 'test-item']);
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id]);
    $rows = [
        ['item_uuid' => '', 'id_item' => 11, 'item_name' => 'Test Item', 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 11, 'price_sell' => 0, 'date_modified' => 10],
        ['item_uuid' => $item->uuid, 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 10, 'price_sell' => 0, 'date_modified' => 10],
    ];
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices_all') ? Http::response(['data' => $rows]) : Http::response(['data' => []]));
    (new ImportItemPrices($version->id))->handle();
    expect($data->refresh()->uex_prices[0]['price_buy'])->toBe(11);
});

it('keeps missing item ids separate when resolving names', function (): void {
    $version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);
    $item = Item::factory()->create(['slug' => 'known-item']);
    $seed = [['price_buy' => 999]];
    $data = ItemData::factory()->create(['item_id' => $item->id, 'game_version_id' => $version->id, 'uex_prices' => $seed]);
    $rows = [
        ['item_uuid' => '', 'item_name' => 'Unknown Item', 'game_version' => '3.24.0'],
        ['item_uuid' => '', 'id_item' => null, 'item_name' => 'Known Item', 'id_terminal' => 1, 'terminal_name' => 'T', 'price_buy' => 12, 'price_sell' => 0, 'date_modified' => 10],
        ['item_uuid' => '', 'item_name' => 'Another Unknown', 'game_version' => '3.24.0'],
    ];
    Http::fake(fn ($request) => str_contains($request->url(), 'items_prices_all') ? Http::response(['data' => $rows]) : Http::response(['data' => []]));
    (new ImportItemPrices($version->id))->handle();
    expect($data->refresh()->uex_prices[0]['price_buy'])->toBe(12);
});

describe('unreliable UEX UUIDs', function (): void {
    beforeEach(function (): void {
        $this->version = GameVersion::factory()->create(['code' => '4.7.1-LIVE']);

        $this->makeItem = fn (string $name, array $attributes = []): ItemData => ItemData::factory()->create([
            'item_id' => Item::factory()->create()->id,
            'game_version_id' => $this->version->id,
            'name' => $name,
            ...$attributes,
        ]);

        $this->import = function (array $rows): void {
            $rows = array_map(static fn (array $row, int $i): array => [
                'item_uuid' => $row[0], 'item_name' => $row[1], 'price_buy' => $row[2], 'price_sell' => 0,
                'id_item' => $i + 1, 'id_terminal' => $i + 1, 'terminal_name' => 'T', 'date_modified' => 10,
            ], $rows, array_keys($rows));

            Http::fake(fn ($request) => Http::response(['data' => str_contains($request->url(), 'items_prices_all') ? $rows : []]));
            (new ImportItemPrices($this->version->id))->handle();
        };
    });

    it('assigns prices to the named item and clears those stored on the UUID item', function (): void {
        Log::spy();
        $core = ($this->makeItem)('Morozov-SH Core');
        $vesper = ($this->makeItem)('Morozov-SH Core Vesper', ['uex_prices' => [['price_buy' => 999]]]);

        ($this->import)([[$vesper->item->uuid, 'Morozov-SH Core', 9587]]);

        expect(array_column($core->refresh()->uex_prices, 'price_buy'))->toBe([9587])
            ->and($vesper->refresh()->uex_prices)->toBeNull();

        Log::shouldHaveReceived('warning')->with('UEX item UUIDs contradict item names', [
            'count' => 1,
            'items' => [['name' => 'Morozov-SH Core', 'uex_uuid' => $vesper->item->uuid, 'wiki_uuid' => $core->item->uuid]],
        ]);
    });

    it('untangles swapped UUIDs', function (): void {
        $desert = ($this->makeItem)('Helmet Desert');
        $tactical = ($this->makeItem)('Helmet Tactical');

        ($this->import)([[$tactical->item->uuid, 'Helmet Desert', 1], [$desert->item->uuid, 'Helmet Tactical', 2]]);

        expect(array_column($desert->refresh()->uex_prices, 'price_buy'))->toBe([1])
            ->and(array_column($tactical->refresh()->uex_prices, 'price_buy'))->toBe([2]);
    });

    it('separates items that share one UUID', function (): void {
        $atvs = ($this->makeItem)('ATVS Repeater');
        $axiom = ($this->makeItem)('Axiom L-22 Repeater');

        ($this->import)([[$atvs->item->uuid, 'ATVS Repeater', 1], [$atvs->item->uuid, 'Axiom L-22 Repeater', 2]]);

        expect(array_column($atvs->refresh()->uex_prices, 'price_buy', 'uex_item_id'))->toBe([1 => 1])
            ->and(array_column($axiom->refresh()->uex_prices, 'price_buy', 'uex_item_id'))->toBe([2 => 2]);
    });

    it('keeps unrelated prices when the shared UUID owner is absent from the next import', function (): void {
        $atvs = ($this->makeItem)('ATVS Repeater', ['uex_prices' => [
            ['uex_item_id' => 1, 'price_buy' => 99],
            ['uex_item_id' => 2, 'price_buy' => 42],
        ]]);
        $axiom = ($this->makeItem)('Axiom L-22 Repeater');

        ($this->import)([[$atvs->item->uuid, 'Axiom L-22 Repeater', 100]]);

        expect($atvs->refresh()->uex_prices)->toEqual([['uex_item_id' => 2, 'price_buy' => 42]])
            ->and(array_column($axiom->refresh()->uex_prices, 'price_buy', 'uex_item_id'))->toBe([1 => 100]);
    });

    it('matches uppercase UUIDs without reporting a mismatch', function (): void {
        Log::spy();
        $item = ($this->makeItem)('ATVS Repeater');
        $uuid = strtoupper($item->item->uuid);

        ($this->import)([[$uuid, 'ATVS Repeater', 10], [$uuid, 'Unknown Name', 20]]);

        expect(array_column($item->refresh()->uex_prices, 'price_buy', 'uex_item_id'))->toBe([1 => 10, 2 => 20]);
        Log::shouldNotHaveReceived('warning', [Mockery::any(), Mockery::hasKey('items')]);
    });

    it('trusts the UUID when the name is unknown or ambiguous', function (string $uexName): void {
        ($this->makeItem)('Shared Name');
        ($this->makeItem)('Shared Name');
        $item = ($this->makeItem)('SW16BR1 "Buzzsaw" Repeater');

        ($this->import)([[$item->item->uuid, $uexName, 1]]);

        expect(array_column($item->refresh()->uex_prices, 'price_buy'))->toBe([1]);
    })->with(['SW16BR1', 'Shared Name']);

    it('ignores items that are not player relevant when matching names', function (): void {
        $item = ($this->makeItem)('Lynx Core');
        ($this->makeItem)('Lynx Core', ['is_player_relevant' => false]);
        $embark = ($this->makeItem)('Lynx Core Embark');

        ($this->import)([[$embark->item->uuid, 'Lynx Core', 1]]);

        expect(array_column($item->refresh()->uex_prices, 'price_buy'))->toBe([1])
            ->and($embark->refresh()->uex_prices)->toBeNull();
    });

    it('keeps prices on an item that is not player relevant when UUID and name agree', function (): void {
        ($this->makeItem)('Lynx Core');
        $hidden = ($this->makeItem)('Lynx Core', ['is_player_relevant' => false]);

        ($this->import)([[$hidden->item->uuid, 'Lynx Core', 1]]);

        expect(array_column($hidden->refresh()->uex_prices, 'price_buy'))->toBe([1]);
    });
});

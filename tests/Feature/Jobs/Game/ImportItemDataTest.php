<?php

declare(strict_types=1);

use App\Jobs\Game\ImportItemData;
use App\Models\Game\EntityTag;
use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\ItemDescriptionData;
use App\Models\Game\Manufacturer;
use App\Models\System\Language;
use App\Services\Parser\SC\Labels;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('scunpacked');

    $this->version = GameVersion::factory()->create();
    $this->manufacturer = Manufacturer::factory()->create([
        'uuid' => fake()->uuid(),
        'name' => 'Test Manufacturer',
        'code' => 'TST',
    ]);
});

function dispatchItemImport(int $versionId, array $payload, string $file = 'items/test.json'): void
{
    Storage::disk('scunpacked')->put($file, json_encode($payload, JSON_THROW_ON_ERROR));

    (new ImportItemData($versionId, $file))->handle();
}

it('does not create item data when its batch is cancelled', function (): void {
    $payload = itemPayload($this->manufacturer->uuid);
    Storage::disk('scunpacked')->put('items/test.json', json_encode($payload, JSON_THROW_ON_ERROR));
    $job = new ImportItemData($this->version->id, 'items/test.json');
    [$job] = $job->withFakeBatch(cancelledAt: now()->toImmutable());

    $job->handle();

    expect(ItemData::query()->count())->toBe(0);
});

it('removes stale links without affecting other items', function (): void {
    $tag = EntityTag::factory()->create(['name' => 'Shared tag']);
    $payloads = [];
    foreach (['first', 'second'] as $name) {
        $payload = itemPayload($this->manufacturer->uuid);
        $payload['Item']['reference'] = fake()->uuid();
        $payload['Item']['entity_tag_map'] = [['tag' => $tag->uuid, 'name' => $tag->name]];
        $payloads[$name] = $payload;
        dispatchItemImport($this->version->id, $payload, "items/{$name}.json");
    }
    expect(DB::table('game_item_data_entity_tag')->count())->toBe(2);

    unset($payloads['first']['Item']['entity_tag_map']);
    dispatchItemImport($this->version->id, $payloads['first'], 'items/first.json');

    $linkedItems = DB::table('game_item_data_entity_tag')
        ->join('game_item_data', 'game_item_data.id', '=', 'item_data_id')
        ->join('game_items', 'game_items.id', '=', 'item_id')
        ->pluck('game_items.uuid')->all();
    expect($linkedItems)->toBe([$payloads['second']['Item']['reference']]);
});

it('resolves slug collisions and keeps existing slugs', function (): void {
    $existing = Item::factory()->create(['slug' => 'tool']);
    $uuids = [];
    foreach (['Tool', 'Tool-2', 'Placeholder', 'New Tool Name'] as $index => $name) {
        $payload = itemPayload($this->manufacturer->uuid);
        $payload['Item']['reference'] = $uuids[$name] = $index === 3 ? $existing->uuid : fake()->uuid();
        $payload['Item']['name'] = $name;
        $payload['Item']['stdItem']['DescriptionText'] = 'Description without a label';
        dispatchItemImport($this->version->id, $payload, "items/{$index}.json");
    }

    $items = Item::query()->whereIn('uuid', array_values($uuids))->get()->keyBy('uuid');
    $placeholder = $items[$uuids['Placeholder']];
    expect($items[$uuids['Tool']]->slug)->toBe('tool-2')
        ->and($items[$uuids['Tool-2']]->slug)->toBe('tool-2-2')
        ->and($placeholder->slug)->toBe("item-{$placeholder->id}")
        ->and($placeholder->getTranslations('translation'))->toBe([])
        ->and($existing->refresh()->slug)->toBe('tool');
});

it('runs the import writes inside a transaction', function (): void {
    $baseline = DB::transactionLevel();
    $writes = [];
    $events = [];
    Event::listen(TransactionBeginning::class, function () use (&$events): void {
        $events[] = 'begin';
    });
    Event::listen(TransactionCommitted::class, function () use (&$events): void {
        $events[] = 'commit';
    });
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)\b/i', $query->sql)) {
            $writes[] = [$query->sql, $query->connection->transactionLevel()];
        }
    });

    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['reference'] = fake()->uuid();
    dispatchItemImport($this->version->id, $payload);

    expect($events)->toContain('begin', 'commit');
    $matching = array_values(array_filter($writes, fn ($write) => str_contains($write[0], 'game_items')));
    expect($matching)->not->toBeEmpty();
    foreach ($matching as $write) {
        expect($write[1])->toBeGreaterThan($baseline);
    }
    $matching = array_values(array_filter($writes, fn ($write) => str_contains($write[0], 'game_item_data')));
    expect($matching)->not->toBeEmpty();
    foreach ($matching as $write) {
        expect($write[1])->toBeGreaterThan($baseline);
    }
});

it('creates item data on first import', function (): void {
    $payload = itemPayload($this->manufacturer->uuid);

    dispatchItemImport($this->version->id, $payload);

    $item = Item::query()->where('uuid', $payload['Item']['reference'])->first();
    expect($item)->not->toBeNull();

    $itemData = ItemData::query()
        ->where('item_id', $item->id)
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($itemData)->not->toBeNull()
        ->and($itemData->name)->toBe('Test Weapon')
        ->and($itemData->type)->toBe('WeaponPersonal')
        ->and($itemData->class_name)->toBe('TEST_WEAPON')
        ->and($itemData->data)->toBeArray();
});

it('writes item tags and description fields in bulk', function (): void {
    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['reference'] = fake()->uuid();
    $payload['Item']['entity_tag_map'] = [
        ['tag' => $first = fake()->uuid(), 'name' => 'First'],
        ['tag' => $second = fake()->uuid(), 'name' => 'Second'],
        ['tag' => $second, 'name' => 'Second'],
    ];
    EntityTag::factory()->create(['uuid' => $first, 'name' => 'First']);
    EntityTag::factory()->create(['uuid' => $second, 'name' => 'Second']);
    $payload['Item']['stdItem']['DescriptionData'] = ['Field A' => 1, 'Field B' => 2];

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        dispatchItemImport($this->version->id, $payload);
        $inserts = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with($query['query'], 'insert into "game_item_data_entity_tag"')
            || str_starts_with($query['query'], 'insert into "game_item_description_data"'));
    } finally {
        DB::disableQueryLog();
    }
    expect($inserts)->toHaveCount(2);

    $payload['Item']['entity_tag_map'] = [$payload['Item']['entity_tag_map'][1]];
    $payload['Item']['stdItem']['DescriptionData'] = ['Field B' => 3];
    dispatchItemImport($this->version->id, $payload);
    $item = ItemData::query()->where('game_version_id', $this->version->id)->sole();
    expect($item->entityTags()->pluck('uuid')->all())->toBe([$second])
        ->and($item->descriptionData()->pluck('value', 'name')->all())->toBe(['Field A' => '1', 'Field B' => '3']);
});

it('does not rewrite an unchanged description field on reimport', function (): void {
    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['reference'] = fake()->uuid();
    $payload['Item']['stdItem']['DescriptionData'] = ['Field A' => 1];

    dispatchItemImport($this->version->id, $payload);
    $attribute = ItemDescriptionData::query()->sole();
    $this->travel(1)->hour();

    dispatchItemImport($this->version->id, $payload);

    expect($attribute->refresh()->updated_at->getTimestamp())->toBe($attribute->created_at->getTimestamp());
});

it('fails after commit when the cache rejects invalidation and refreshes filters on retry', function (): void {
    $store = new class extends ArrayStore
    {
        public bool $rejectWrites = false;

        public function forever(mixed $key, mixed $value): bool
        {
            return ! $this->rejectWrites && parent::forever($key, $value);
        }
    };
    Cache::setStore($store);
    app()->detectEnvironment(fn () => 'production');
    $url = route('items.filters', ['version' => $this->version->code]);
    $this->getJson($url)->assertOk()->assertJsonPath('filters.type', []);
    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['className'] = 'PULSE_RIFLE';

    $store->rejectWrites = true;
    expect(fn () => dispatchItemImport($this->version->id, $payload))->toThrow(RuntimeException::class);
    expect(ItemData::query()->where('game_version_id', $this->version->id)->sole()->name)->toBe('Test Weapon');

    $store->rejectWrites = false;
    dispatchItemImport($this->version->id, $payload);
    $this->getJson($url)->assertOk()->assertJsonPath('filters.type.0.value', 'WeaponPersonal');
});

it('refreshes PTU item filters and totals without recounting LIVE items or PTU vehicles', function (): void {
    $ptu = GameVersion::factory()->create(['channel' => 'PTU']);
    $liveParams = ['version' => $this->version->code];
    $ptuParams = ['version' => $ptu->code];
    app()->detectEnvironment(fn () => 'production');

    $this->getJson(route('items.filters', $liveParams))->assertOk()->assertJsonPath('filters.type', []);
    $this->getJson(route('items.index', $liveParams))->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson(route('vehicles.filters', $ptuParams))->assertOk()->assertJsonPath('filters.role', []);
    $this->getJson(route('items.filters', $ptuParams))->assertOk()->assertJsonPath('filters.type', []);
    $this->getJson(route('items.index', $ptuParams))->assertOk()->assertJsonPath('meta.total', 0);

    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['className'] = 'PULSE_RIFLE';
    dispatchItemImport($ptu->id, $payload);

    $this->getJson(route('items.filters', $ptuParams))->assertOk()->assertJsonPath('filters.type.0.value', 'WeaponPersonal');
    $this->getJson(route('items.index', $ptuParams))->assertOk()->assertJsonPath('meta.total', 1);

    DB::enableQueryLog();
    $this->getJson(route('items.filters', $liveParams))->assertOk()->assertJsonPath('filters.type', []);
    $this->getJson(route('items.index', $liveParams))->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson(route('vehicles.filters', $ptuParams))->assertOk()->assertJsonPath('filters.role', []);

    $recalculations = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'GROUPING SETS') || preg_match('/count\(\*\) as "?aggregate"?/i', $sql) === 1);
    expect($recalculations)->toBeEmpty();
    DB::disableQueryLog();
});

it('fails the item import when reading translations fails', function (): void {
    Labels::flushCache();
    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Raw'] = [
        'Entity' => ['Components' => ['SAttachableComponentParams' => ['AttachDef' => ['Localization' => ['__Description' => '@items_Weapon_desc']]]]],
    ];
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'select "key", "translation" from "game_labels"')) {
            throw new RuntimeException('Injected translation lookup failure', 1);
        }
    });

    expect(fn () => dispatchItemImport($this->version->id, $payload))
        ->toThrow(static fn (RuntimeException $error) => expect($error->getCode())->toBe(1));

    expect(Item::query()->where('uuid', $payload['Item']['reference'])->exists())->toBeFalse()
        ->and(ItemData::query()->where('game_version_id', $this->version->id)->exists())->toBeFalse();
});

it('persists the row when source data changes', function (): void {
    $payload = itemPayload($this->manufacturer->uuid);

    dispatchItemImport($this->version->id, $payload);

    $payload['Item']['name'] = 'Updated Weapon Name';
    dispatchItemImport($this->version->id, $payload);

    $itemData = ItemData::query()
        ->where('game_version_id', $this->version->id)
        ->first();

    expect($itemData->name)->toBe('Updated Weapon Name');
});

function itemImportCacheHas(string $uuid): bool
{
    $cache = new ReflectionProperty(ImportItemData::class, 'itemCache');

    return array_key_exists($uuid, $cache->getValue());
}

function failItemImportAtWrite(string $table, ?string $column = null): void
{
    $armed = true;

    DB::listen(function ($query) use ($table, $column, &$armed): void {
        if (! $armed) {
            return;
        }
        if (preg_match('/^(insert|update|delete)\b/i', $query->sql) !== 1 || ! str_contains($query->sql, "\"{$table}\"")) {
            return;
        }
        if ($column !== null && ! str_contains($query->sql, "\"{$column}\"")) {
            return;
        }
        $armed = false;

        throw new RuntimeException("injected {$table} write failure");
    });
}

it('recreates a new parent item on a same-process retry after a rolled-back import', function (): void {
    $itemUuid = '12121212-1212-1212-1212-121212121212';
    $payload = itemPayload('99999999-9999-9999-9999-999999999999');
    $payload['Item']['reference'] = $itemUuid;

    expect(fn () => dispatchItemImport($this->version->id, $payload, 'items/retry-new.json'))
        ->toThrow(RuntimeException::class);

    expect(Item::query()->count())->toBe(0)
        ->and(ItemData::query()->count())->toBe(0)
        ->and(itemImportCacheHas($itemUuid))->toBeFalse();

    Manufacturer::factory()->create([
        'uuid' => '99999999-9999-9999-9999-999999999999',
        'name' => 'Retry Manufacturer',
        'code' => 'RTR',
    ]);

    dispatchItemImport($this->version->id, $payload, 'items/retry-new.json');

    $item = Item::query()->where('uuid', $itemUuid)->firstOrFail();
    expect($item->slug)->not->toBeNull()
        ->and(ItemData::query()
            ->where('item_id', $item->id)
            ->where('game_version_id', $this->version->id)
            ->exists())->toBeTrue();
});

it('drops uncommitted slug, translation, and description writes from the item cache when a late stage fails', function (): void {
    $itemUuid = '13131313-1313-1313-1313-131313131313';
    $item = Item::factory()->create(['uuid' => $itemUuid, 'slug' => null]);

    $payload = itemPayload($this->manufacturer->uuid);
    $payload['Item']['reference'] = $itemUuid;
    $payload['Item']['name'] = 'Cached Weapon';
    $payload['Item']['stdItem']['DescriptionData'] = ['Damage' => '10'];
    $payload['Item']['stdItem']['DescriptionText'] = 'English description';
    $payload['Raw'] = [
        'Entity' => ['Components' => ['SAttachableComponentParams' => ['AttachDef' => ['Localization' => ['__Description' => '@items_Test_Weapon_desc']]]]],
    ];

    failItemImportAtWrite('game_items', 'translation');

    Storage::disk('scunpacked')->put('items/retry-existing.json', json_encode($payload, JSON_THROW_ON_ERROR));

    dispatchItemImportShouldFail($this->version->id, $payload, 'items/retry-existing.json', 'injected game_items write failure');

    expect($item->refresh()->slug)->toBeNull()
        ->and($item->getTranslation('translation', Language::ENGLISH, false))->toBeEmpty()
        ->and(ItemDescriptionData::query()->count())->toBe(0)
        ->and(ItemData::query()->count())->toBe(0)
        ->and(itemImportCacheHas($itemUuid))->toBeFalse();

    dispatchItemImport($this->version->id, $payload, 'items/retry-existing.json');

    expect($item->refresh()->slug)->toBe('cached-weapon')
        ->and($item->getTranslation('translation', Language::ENGLISH, false))->toBe('English description')
        ->and(ItemDescriptionData::query()->where('item_id', $item->id)->count())->toBe(1)
        ->and(ItemData::query()->where('item_id', $item->id)->count())->toBe(1);
});

function dispatchItemImportShouldFail(int $versionId, array $payload, string $file, string $message): void
{
    Storage::disk('scunpacked')->put($file, json_encode($payload, JSON_THROW_ON_ERROR));

    expect(fn () => (new ImportItemData($versionId, $file))->handle())->toThrow(RuntimeException::class, $message);
}

it('invalidates the entity tag lookup so a later import does not sync a rolled-back tag', function (): void {
    $tagUuid = '14141414-1414-1414-1414-141414141414';

    $payloadA = itemPayload($this->manufacturer->uuid);
    $payloadA['Item']['reference'] = '15151515-1515-1515-1515-151515151515';
    $payloadA['Item']['entity_tag_map'] = [
        ['tag' => $tagUuid, 'name' => 'RollbackTag'],
    ];

    failItemImportAtWrite('game_item_data_entity_tag');

    dispatchItemImportShouldFail($this->version->id, $payloadA, 'items/tag-rollback.json', 'injected game_item_data_entity_tag write failure');

    $lookup = new ReflectionProperty(ImportItemData::class, 'entityTagsLookup');
    expect(EntityTag::query()->count())->toBe(0)
        ->and($lookup->getValue())->toBeNull();

    $payloadB = itemPayload($this->manufacturer->uuid);
    $payloadB['Item']['reference'] = '16161616-1616-1616-1616-161616161616';
    $payloadB['Item']['entity_tag_map'] = [
        ['tag' => $tagUuid, 'name' => 'RollbackTag'],
    ];

    dispatchItemImport($this->version->id, $payloadB, 'items/tag-retry.json');
    $itemDataB = ItemData::query()
        ->whereHas('item', fn ($query) => $query->where('uuid', '16161616-1616-1616-1616-161616161616'))
        ->firstOrFail();

    expect($itemDataB->entityTags->pluck('uuid'))->toContain($tagUuid);
});

function itemPayload(string $manufacturerUuid): array
{
    return [
        'Item' => [
            'reference' => fake()->uuid(),
            'className' => 'TEST_WEAPON',
            'type' => 'WeaponPersonal',
            'subType' => 'Medium',
            'classification' => 'FPS.Weapon',
            'size' => 2,
            'grade' => 1,
            'name' => 'Test Weapon',
            'stdItem' => [
                'Manufacturer' => ['UUID' => $manufacturerUuid],
                'Mass' => 1.5,
                'Rarity' => 'Common',
            ],
        ],
    ];
}

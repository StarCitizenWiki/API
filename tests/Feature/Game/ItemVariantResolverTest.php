<?php

declare(strict_types=1);

use App\Models\Game\GameVersion;
use App\Models\Game\ItemData;
use App\Services\ItemVariantResolver;
use Illuminate\Support\Facades\DB;

it('matches database variant groups without repeating candidate queries', function (?string $tag, string $classification, int $groupSize): void {
    $version = GameVersion::factory()->create();
    $prefix = $tag === null ? 'tool_base_01' : 'tool_base';
    $fixtureTag = $tag ?? 'tool';
    $subject = ItemData::factory()->create([
        'game_version_id' => $version->id,
        'class_name' => "{$prefix}_primary",
        'classification' => $classification,
        'data' => ['stdItem' => ['Tags' => $tag === null ? [] : [$tag]]],
    ]);

    foreach ([
        ["{$prefix}_scalar", $classification, $fixtureTag],
        ["{$prefix}_nested", $classification, [[$fixtureTag]]],
        ["{$prefix}_object", $classification, (object) ['0' => $fixtureTag]],
        ["{$prefix}_case", $classification, [strtoupper($fixtureTag)]],
        ["{$prefix}line", $classification, [$fixtureTag]],
        ["{$prefix}_elsewhere", 'Other', [$fixtureTag]],
    ] as [$className, $candidateClassification, $tags]) {
        ItemData::factory()->create([
            'game_version_id' => $version->id,
            'class_name' => $className,
            'classification' => $candidateClassification,
            'data' => ['stdItem' => ['Tags' => $tags]],
        ]);
    }

    $ids = static fn (array $items): array => array_map(static fn (ItemData $item): int => $item->id, $items);
    $databaseIds = $ids(new ItemVariantResolver($version->id)->resolveGroup($subject));
    $resolver = new ItemVariantResolver($version->id);
    expect($resolver->indexCandidates())->not->toBeNull();

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $indexedIds = $ids($resolver->resolveGroup($subject));
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($databaseIds)->toHaveCount($groupSize)
        ->and($indexedIds)->toBe($databaseIds)
        ->and($queries)->toBeEmpty();
})->with([
    'tag' => ['tool', 'Tools', 2],
    'class prefix' => [null, 'Tools', 5],
    'paint tag' => ['Paint_Tool', 'Ship.Paints', 3],
]);

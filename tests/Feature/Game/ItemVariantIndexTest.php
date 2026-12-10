<?php

declare(strict_types=1);

use App\Models\Game\GameVersion;
use App\Models\Game\ItemData;
use App\Services\Game\ItemVariantIndex;
use App\Services\ItemVariantResolver;

it('matches database tag and class-prefix queries in database order', function (): void {
    $version = GameVersion::factory()->create();
    $subject = ItemData::factory()->create([
        'game_version_id' => $version->id,
        'class_name' => 'tool_base',
        'classification' => 'Tools',
        'data' => ['stdItem' => ['Tags' => ['tool']]],
    ]);

    foreach ([
        ['tool_base_scalar', 'Tools', 'tool'],
        ['tool_base_nested', 'Tools', [['tool']]],
        ['tool_base_object', 'Tools', (object) ['0' => 'tool']],
        ['tool_base_case', 'Tools', ['TOOL']],
        ['tool_baseline', 'Tools', ['tool']],
        ['tool_base_elsewhere', 'Other', ['tool']],
    ] as [$className, $classification, $tags]) {
        ItemData::factory()->create([
            'game_version_id' => $version->id,
            'class_name' => $className,
            'classification' => $classification,
            'data' => ['stdItem' => ['Tags' => $tags]],
        ]);
    }

    $query = (new ItemVariantResolver($version->id))->candidates()->orderBy('class_name')->orderBy('id');
    $index = new ItemVariantIndex((clone $query)->get()->all());
    $query->where('classification', 'Tools');
    $tagIds = (clone $query)->whereJsonContains('data->stdItem->Tags', 'tool')->get()->modelKeys();
    $classIds = (clone $query)->where(fn ($query) => $query->where('class_name', 'tool_base')
        ->orWhereRaw("class_name LIKE ? ESCAPE '!'", ['tool!_base!_%']))->get()->modelKeys();

    $ids = static fn (array $items): array => array_map(static fn (ItemData $item): int => $item->id, $items);
    expect($ids($index->forTags(['tool'], $subject)))->toBe($tagIds)
        ->and($ids($index->forClassPrefix('tool_base', $subject)))->toBe($classIds);
});

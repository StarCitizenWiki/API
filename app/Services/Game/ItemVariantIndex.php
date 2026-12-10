<?php

declare(strict_types=1);

namespace App\Services\Game;

use App\Models\Game\ItemData;

final class ItemVariantIndex
{
    /** @var array<string, array<int, ItemData>> */
    private array $classPrefixes = [];

    /** @var array<string, array<int, ItemData>> */
    private array $tags = [];

    /** @param list<ItemData> $orderedItems */
    public function __construct(array $orderedItems)
    {
        foreach ($orderedItems as $item) {
            $name = $item->class_name;
            if ($name !== null && $name !== '') {
                $this->classPrefixes[$name][$item->id] = $item;
                $offset = 0;
                while (($split = strpos($name, '_', $offset)) !== false) {
                    $this->classPrefixes[substr($name, 0, $split)][$item->id] = $item;
                    $offset = $split + 1;
                }
            }

            $data = json_decode($item->getRawOriginal('data') ?? 'null', associative: false);
            $tags = $data->stdItem->Tags ?? null;
            foreach (is_array($tags) ? $tags : [$tags] as $tag) {
                if (is_string($tag)) {
                    $this->tags[$tag][$item->id] = $item;
                }
            }
        }
    }

    /** @return list<ItemData> */
    public function forClassPrefix(string $prefix, ItemData $subject): array
    {
        return $this->filterTypes($this->classPrefixes[$prefix] ?? [], $subject);
    }

    /**
     * @param  list<string>  $tags
     * @return list<ItemData>
     */
    public function forTags(array $tags, ItemData $subject): array
    {
        $members = $this->tags[$tags[0]] ?? [];
        foreach (array_slice($tags, 1) as $tag) {
            $members = array_intersect_key($members, $this->tags[$tag] ?? []);
        }

        return $this->filterTypes($members, $subject);
    }

    /**
     * @param  array<int, ItemData>  $members
     * @return list<ItemData>
     */
    private function filterTypes(array $members, ItemData $subject): array
    {
        return array_values(array_filter($members, static function (ItemData $candidate) use ($subject): bool {
            if ($subject->classification !== null) {
                return $candidate->classification === $subject->classification;
            }

            return ($subject->type === null || $subject->type === $candidate->type)
                && ($subject->sub_type === null || $subject->sub_type === $candidate->sub_type);
        }));
    }
}

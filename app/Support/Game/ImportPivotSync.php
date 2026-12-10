<?php

declare(strict_types=1);

namespace App\Support\Game;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class ImportPivotSync
{
    /** @param list<int> $ids */
    public static function syncIdsForLockedParent(BelongsToMany $relation, array $ids): void
    {
        self::syncPlainForLockedParent($relation, array_fill_keys($ids, []));
    }

    /** @param array<int, list<int>> $desired */
    public static function syncIdsForLockedParents(BelongsToMany $relation, array $desired): void
    {
        $parentKey = $relation->getForeignPivotKeyName();
        $relatedKey = $relation->getRelatedPivotKeyName();
        $pivotModel = $relation->newPivot();
        $current = [];
        foreach ($pivotModel->newQuery()->whereIn($parentKey, array_keys($desired))->get([$parentKey, $relatedKey]) as $pivot) {
            $current[$pivot->$parentKey][$pivot->$relatedKey] = true;
        }

        $inserts = [];
        foreach ($desired as $parentId => $ids) {
            $links = array_fill_keys($ids, true);
            $previous = $current[$parentId] ?? [];
            $remove = array_keys(array_diff_key($previous, $links));
            if ($remove !== []) {
                $pivotModel->newQuery()->where($parentKey, $parentId)->whereIn($relatedKey, $remove)->delete();
            }

            foreach (array_keys(array_diff_key($links, $previous)) as $relatedId) {
                $inserts[] = [$parentKey => $parentId, $relatedKey => $relatedId];
            }
        }

        foreach (array_chunk($inserts, 1000) as $chunk) {
            $pivotModel->newQuery()->insert($chunk);
        }
    }

    /** @param list<int> $parentIds */
    public static function replaceForParents(BelongsToMany $relation, array $parentIds, array $rows): void
    {
        $pivot = $relation->newPivot();
        $pivot->newQuery()->whereIn($relation->getForeignPivotKeyName(), $parentIds)->delete();

        foreach (array_chunk($rows, 1000) as $chunk) {
            $pivot->newQuery()->insert($chunk);
        }
    }

    /** @param array<int, array<string, mixed>> $desired */
    public static function syncPlainForLockedParent(BelongsToMany $relation, array $desired): void
    {
        $current = $relation->newPivotQuery()->get()->keyBy($relation->getRelatedPivotKeyName())->all();
        $remove = array_keys(array_diff_key($current, $desired));

        if ($remove !== []) {
            $relation->detach($remove, touch: false);
        }

        $changed = $remove !== [];
        foreach (array_chunk(array_diff_key($desired, $current), 1000, preserve_keys: true) as $chunk) {
            $relation->attach($chunk, touch: false);
            $changed = true;
        }

        foreach (array_intersect_key($desired, $current) as $id => $attributes) {
            $previous = $current[$id];
            if (array_any($attributes, static fn (mixed $value, string $key): bool => ($previous->$key ?? null) !== $value)) {
                $relation->updateExistingPivot($id, $attributes, touch: false);
                $changed = true;
            }
        }

        if ($changed) {
            $relation->touchIfTouching();
        }
    }
}

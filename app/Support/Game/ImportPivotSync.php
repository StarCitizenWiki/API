<?php

declare(strict_types=1);

namespace App\Support\Game;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class ImportPivotSync
{
    /** @param list<int> $ids */
    public static function syncIdsForLockedParent(BelongsToMany $relation, array $ids): void
    {
        $current = $relation->newPivotQuery()->get()->keyBy($relation->getRelatedPivotKeyName())->all();
        $desired = array_fill_keys($ids, []);
        $remove = array_keys(array_diff_key($current, $desired));
        $add = array_diff_key($desired, $current);

        if ($remove !== []) {
            $relation->detach($remove, touch: false);
        }

        foreach (array_chunk($add, 1000, preserve_keys: true) as $chunk) {
            $relation->attach($chunk, touch: false);
        }

        if ($remove !== [] || $add !== []) {
            $relation->touchIfTouching();
        }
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
}

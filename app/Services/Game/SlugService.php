<?php

declare(strict_types=1);

namespace App\Services\Game;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class SlugService
{
    private const int MAX_RETRIES = 10;

    public function assignUniqueSlug(Model $model, string $baseName, string $fallback, string $slugColumn = 'slug'): string
    {
        $baseSlug = Str::slug($baseName);

        if ($baseSlug === '') {
            $baseSlug = $fallback;
        }

        for ($counter = 1; $counter <= self::MAX_RETRIES + 1;) {
            $slug = $counter === 1 ? $baseSlug : $baseSlug.'-'.$counter;

            $model->$slugColumn = $slug;

            try {
                DB::transaction(static fn () => $model->save());

                return $slug;
            } catch (UniqueConstraintViolationException) {
                $counter = $this->nextSlugSuffix($model, $slugColumn, $baseSlug, $counter);
            }
        }

        $model->$slugColumn = $fallback;

        try {
            DB::transaction(static fn () => $model->save());

            return $fallback;
        } catch (UniqueConstraintViolationException $e) {
        }

        throw new RuntimeException(sprintf(
            'Could not generate a unique slug for %s after %d attempts.',
            $model::class,
            self::MAX_RETRIES
        ));
    }

    private function nextSlugSuffix(Model $model, string $slugColumn, string $baseSlug, int $failed): int
    {
        $limit = self::MAX_RETRIES + 1;
        if ($failed === $limit) {
            return $limit + 1;
        }

        $candidates = [];
        for ($suffix = $failed + 1; $suffix <= $limit; $suffix++) {
            $candidates[$suffix] = $baseSlug.'-'.$suffix;
        }

        $query = $model->newQuery()->whereIn($slugColumn, array_values($candidates));
        if ($model->exists) {
            $query->where($model->getKeyName(), '!=', $model->getKey());
        }

        return array_key_first(array_diff($candidates, $query->pluck($slugColumn)->all())) ?? $limit + 1;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<string>  $localMap  Slugs already claimed in this batch (passed by reference)
     * @param  array<string, list<string>>  $ignoredValuesByColumn  Existing rows to ignore while checking database conflicts
     */
    public function generateUniqueSlugForBatch(
        string $baseSlug,
        array &$localMap,
        string $modelClass,
        string $slugColumn = 'slug',
        array $ignoredValuesByColumn = [],
    ): string {
        $slug = $baseSlug;
        $counter = 2;

        while (in_array($slug, $localMap, true) || $this->slugExists($modelClass, $slugColumn, $slug, $ignoredValuesByColumn)) {
            $slug = $baseSlug.'-'.$counter;
            $counter++;
        }

        $localMap[] = $slug;

        return $slug;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, list<string>>  $ignoredValuesByColumn
     */
    private function slugExists(string $modelClass, string $slugColumn, string $slug, array $ignoredValuesByColumn): bool
    {
        $query = $modelClass::query()->where($slugColumn, $slug);

        foreach ($ignoredValuesByColumn as $column => $values) {
            if ($values !== []) {
                $query->whereNotIn($column, $values);
            }
        }

        return $query->exists();
    }
}

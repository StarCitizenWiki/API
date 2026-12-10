<?php

declare(strict_types=1);

namespace App\Jobs\Game\Concerns;

use App\Models\Game\Manufacturer;
use App\Models\Game\Mission\Mission;
use App\Models\Game\Vehicle;
use App\Models\System\Language;
use App\Services\Parser\SC\Labels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

trait ImportsScUnpackedPayload
{
    private static ?Labels $labels = null;

    private static ?Collection $manufacturerLookup = null;

    private function readPayload(): array
    {
        $contents = Storage::disk($this->diskName)->get($this->path);

        if (! is_string($contents) || trim($contents) === '') {
            return [];
        }

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }

    private function resolveManufacturerId(array $payload, string $uuidPath, string $entityLabel): int
    {
        $manufacturerUuid = Arr::get($payload, $uuidPath, '00000000-0000-0000-0000-000000000000');

        if (self::$manufacturerLookup === null) {
            self::$manufacturerLookup = Manufacturer::query()->get(['id', 'uuid'])->keyBy('uuid');
        }

        $manufacturer = self::$manufacturerLookup->get($manufacturerUuid);

        if ($manufacturer === null) {
            self::$manufacturerLookup = Manufacturer::query()->get(['id', 'uuid'])->keyBy('uuid');
            $manufacturer = self::$manufacturerLookup->get($manufacturerUuid);
        }

        if ($manufacturer === null) {
            throw new RuntimeException(sprintf('Manufacturer with uuid %s does not exist for %s.', $manufacturerUuid, $entityLabel));
        }

        return $manufacturer->id;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $modelClass
     * @param  list<string>  $columns
     * @return T
     */
    private function upsertVersionedRow(string $modelClass, string $fkColumn, int $fkId, array $values, array $columns = ['id']): Model
    {
        return $this->upsertVersionedRows($modelClass, $fkColumn, [$fkId => $values], $columns)[$fkId];
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $modelClass
     * @param  array<int, array<string, mixed>>  $valuesById
     * @param  list<string>  $columns
     * @return array<int, T>
     */
    private function upsertVersionedRows(string $modelClass, string $fkColumn, array $valuesById, array $columns = ['id']): array
    {
        if ($valuesById === []) {
            return [];
        }

        $rows = [];
        foreach ($valuesById as $fkId => $values) {
            $rows[] = array_map(
                static fn (mixed $value): mixed => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value,
                $values,
            ) + [
                $fkColumn => $fkId,
                'game_version_id' => $this->gameVersionId,
            ];
        }

        $updateColumns = array_diff(array_keys($rows[0]), [$fkColumn, 'game_version_id']);
        $modelClass::query()->upsert($rows, [$fkColumn, 'game_version_id'], array_values($updateColumns));

        return $modelClass::query()
            ->where('game_version_id', $this->gameVersionId)
            ->whereIn($fkColumn, array_keys($valuesById))
            ->get([$fkColumn, ...$columns])
            ->keyBy($fkColumn)
            ->all();
    }

    private function getLabels(): Labels
    {
        if (self::$labels === null) {
            self::$labels = new Labels;
        }

        return self::$labels;
    }

    private function applyDescriptionTranslations(Mission|Vehicle $model, ?string $english, ?string $labelKey, ?Labels $labels = null): bool
    {
        if ($labelKey === null || trim($labelKey) === '') {
            return false;
        }

        $updated = false;
        if ($english !== null && trim($english) !== '') {
            $model->setTranslation('translation', Language::ENGLISH, trim($english));
            $updated = true;
        }

        foreach (config('translations.locales', []) as $locale) {
            $translation = ($labels ?? $this->getLabels())->getTranslation($locale, $labelKey);
            if ($translation !== null && $translation !== '') {
                $model->setTranslation('translation', $locale, str_replace('\n', "\n", $translation));
                $updated = true;
            }
        }

        return $updated;
    }
}

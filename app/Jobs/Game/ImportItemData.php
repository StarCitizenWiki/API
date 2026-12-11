<?php

declare(strict_types=1);

namespace App\Jobs\Game;

use App\Jobs\Game\Concerns\ImportsScUnpackedPayload;
use App\Models\Game\Commodity\Commodity;
use App\Models\Game\EntityTag;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\Game\ItemDescriptionData;
use App\Models\System\Language;
use App\Services\Game\SlugService;
use App\Services\ItemRelevanceChecker;
use App\Services\Parser\SC\Labels;
use App\Support\Game\ImportPivotSync;
use Exception;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

class ImportItemData implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use ImportsScUnpackedPayload;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** @var array<string, int>|null */
    private static ?array $entityTagsLookup = null;

    private static array $itemCache = [];

    private static ?array $commodityUuidCache = null;

    public function __construct(
        private readonly int $gameVersionId,
        private readonly string $path,
        ?Labels $labels = null,
        private readonly string $diskName = 'scunpacked',
    ) {
        if ($labels !== null) {
            self::$labels = $labels;
        }
    }

    /**
     * @throws JsonException
     */
    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $payload = $this->readPayload();

        $itemPayload = $payload['Item'] ?? null;

        if (! is_array($itemPayload)) {
            return;
        }
        $uuid = $this->extractUuid($itemPayload);

        if ($uuid === null) {
            return;
        }

        try {
            DB::transaction(function () use ($uuid, $itemPayload, $payload): void {
                $item = self::$itemCache[$uuid] ??= Item::query()->firstOrCreate(
                    ['uuid' => $uuid],
                    ['uuid' => $uuid]
                );

                $manufacturerId = $this->resolveManufacturerId($itemPayload, 'stdItem.Manufacturer.UUID', 'item '.$uuid);

                $name = $this->extractName($itemPayload);

                $key = ['item_id' => $item->id, 'game_version_id' => $this->gameVersionId];
                $values = $this->mapItemData($itemPayload, $manufacturerId, $name);
                ItemData::query()->upsert([$key + self::encodeArrayValues($values)], array_keys($key), array_keys($values));
                $itemData = ItemData::query()->where($key)->firstOrFail(['id']);

                $this->updateSlug($item, $name);

                self::syncDescriptions($item->id, $this->descriptionValues($itemPayload));
                $this->syncTranslations($item, $itemPayload, $this->extractDescriptionLabel($payload['Raw'] ?? []));
                ImportPivotSync::syncIdsForLockedParent($itemData->entityTags(), $this->resolveEntityTagIds($itemPayload));
                ImportPivotSync::syncIdsForLockedParent($itemData->commodities(), $this->resolveItemCommodityIds($itemPayload));
            });
        } catch (Throwable $e) {
            unset(self::$itemCache[$uuid]);
            self::$entityTagsLookup = null;

            throw $e;
        }
    }

    private function extractUuid(array $itemPayload): ?string
    {
        $uuid = $itemPayload['reference'] ?? $itemPayload['uuid'] ?? null;

        if (! is_string($uuid)) {
            return null;
        }

        $uuid = trim($uuid);

        return $uuid === '' ? null : $uuid;
    }

    private function mapItemData(array $itemPayload, int $manufacturerId, string $name): array
    {
        unset($itemPayload['name'], $itemPayload['itemName']);

        $itemClass = Arr::get($itemPayload, 'stdItem.DescriptionData.Class');

        if (! in_array($itemClass, ['Industrial', 'Civilian', 'Military', 'Stealth', 'Competition'], true)) {
            $itemClass = null;
        }

        return [
            'manufacturer_id' => $manufacturerId,
            'name' => $name,
            'class_name' => $itemPayload['className'] ?? null,
            'type' => $itemPayload['type'] ?? null,
            'sub_type' => $itemPayload['subType'] ?? null,
            'classification' => $itemPayload['classification'] ?? null,
            'size' => $this->nullableInt($itemPayload['size'] ?? null),
            'grade' => $this->nullableInt($itemPayload['grade'] ?? null),
            'class' => $itemClass,
            'rarity' => Arr::get($itemPayload, 'stdItem.Rarity'),
            'is_player_relevant' => ItemRelevanceChecker::isPlayerRelevant($name, $itemPayload['className'] ?? null),
            'base_id' => null,

            'mass' => Arr::get($itemPayload, 'stdItem.Mass') !== null
                ? (float) Arr::get($itemPayload, 'stdItem.Mass') : null,
            'event_source' => Arr::get($itemPayload, 'event_source') ?? null,
            'is_lootable' => $this->computeIsLootable($itemPayload),

            'has_required_tags' => ! empty($itemPayload['stdItem']['RequiredTags']),

            'data' => $itemPayload,
        ];
    }

    private function extractName(array $itemPayload): string
    {
        $candidates = [
            $itemPayload['name'] ?? null,
            $itemPayload['itemName'] ?? null,
            $itemPayload['className'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return 'Unknown Item';
    }

    private function descriptionValues(array $payload): array
    {
        $source = Arr::get($payload, 'stdItem.DescriptionData', []);
        $values = [];
        foreach (is_array($source) ? $source : [] as $name => $value) {
            if (is_string($name) && $name !== '') {
                $values[$name] = is_scalar($value) ? (string) $value : json_encode($value);
            }
        }

        return $values;
    }

    private static function syncDescriptions(int $itemId, array $values): void
    {
        if ($values === []) {
            return;
        }

        $stored = ItemDescriptionData::query()->where('item_id', $itemId)->get(['name', 'value'])->keyBy('name');
        $changed = [];
        foreach ($values as $name => $value) {
            $field = $stored->get($name);
            if ($field === null || $field->value !== $value) {
                $changed[] = ['item_id' => $itemId, 'name' => $name, 'value' => $value];
            }
        }

        foreach (array_chunk($changed, 1000) as $chunk) {
            ItemDescriptionData::query()->upsert($chunk, ['item_id', 'name'], ['value']);
        }
    }

    private function syncTranslations(Item $item, array $itemPayload, ?string $descriptionLabel): void
    {
        $updated = $this->syncEnglishTranslation($item, $itemPayload);

        if ($descriptionLabel === null) {
            return;
        }

        foreach (config('translations.locales', []) as $language) {
            try {
                $updated = $this->syncLanguageTranslation($item, $descriptionLabel, $language) || $updated;
            } catch (Exception $e) {
                Log::warning("Failed to sync {$language} translation", [
                    'item_id' => $item->id,
                    'label' => $descriptionLabel,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($updated) {
            $item->save();
        }
    }

    private function syncEnglishTranslation(Item $item, array $itemPayload): bool
    {
        $english = $this->extractEnglishDescription($itemPayload);

        if ($english === null || $english === '') {
            return false;
        }

        $item->setTranslation('translation', Language::ENGLISH, $english);

        return true;
    }

    private function syncLanguageTranslation(Item $item, string $label, string $localeCode): bool
    {
        $translation = $this->getLabels()->getTranslation($localeCode, $label);

        if ($translation === null || $translation === '') {
            return false;
        }

        $item->setTranslation('translation', $localeCode, $this->getDescriptionText($translation));

        return true;
    }

    private function extractDescriptionLabel(array $raw): ?string
    {
        $label = Arr::get($raw, 'Entity.Components.SAttachableComponentParams.AttachDef.Localization.__Description');

        if (! is_string($label) || trim($label) === '' || mb_strtolower($label) === '@loc_empty') {
            return null;
        }

        return ltrim($label, '@');
    }

    private function extractEnglishDescription(array $itemPayload): ?string
    {
        $candidates = [
            Arr::get($itemPayload, 'stdItem.DescriptionText'),
            Arr::get($itemPayload, 'stdItem.Description'),
        ];

        return array_find($candidates, fn ($candidate) => is_string($candidate) && trim($candidate) !== '');
    }

    /** @return array<string, int> */
    private function getEntityTagsLookup(): array
    {
        return self::$entityTagsLookup ??= EntityTag::query()->pluck('id', 'uuid')->all();
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    private function getDescriptionText(string $description): string
    {
        $description = str_replace('\\n \\n', '\\n\\n', $description);

        $description = trim(str_replace('\n', "\n", $description));

        $description = preg_replace('/\n[ \t\x{00A0}]+\n/u', "\n\n", $description);

        $description = str_replace(['‘', '’', '`', '´', ' '], ['\'', '\'', '\'', '\'', ' '], $description);
        $exploded = explode("\n\n", $description);

        if (count($exploded) === 1) {
            $exploded = explode('\n\n', $exploded[0]);
        }

        $cleaned = [];
        $hadDataSection = false;

        foreach ($exploded as $part) {
            $lines = array_values(array_filter(explode("\n", $part), static fn (string $l) => trim($l) !== ''));

            if (empty($lines)) {
                continue;
            }

            $allData = array_reduce($lines, static function (bool $carry, string $line) {
                return $carry && self::isDataLine($line);
            }, true);

            if ($allData && (count($lines) >= 2 || count($exploded) > 1)) {
                $hadDataSection = true;

                continue;
            }

            $cleaned[] = $part;
        }

        if ($hadDataSection || count($cleaned) === 1) {
            $finalCleaned = [];
            foreach ($cleaned as $part) {
                $lines = explode("\n", $part);
                $proseLines = [];
                $foundProse = false;
                foreach ($lines as $line) {
                    if (! $foundProse && self::isDataLine($line)) {
                        continue;
                    }
                    $foundProse = true;
                    $proseLines[] = $line;
                }

                $proseText = implode("\n", $proseLines);
                if (trim($proseText) !== '') {
                    $finalCleaned[] = $proseText;
                }
            }
            $cleaned = $finalCleaned;
        }

        return trim(implode("\n\n", $cleaned));
    }

    private static function isDataLine(string $line): bool
    {
        if (! preg_match('/^[A-Z\d][A-Za-z\s.\-]{0,33}[\xef\xbc\x9a:]\s*\S/m', $line)) {
            return false;
        }

        $colonPos = mb_strpos($line, ':');
        $fullWidthPos = mb_strpos($line, '：');
        if ($fullWidthPos !== false && ($colonPos === false || $fullWidthPos < $colonPos)) {
            $colonPos = $fullWidthPos;
        }
        if ($colonPos === false) {
            return false;
        }

        $label = trim(mb_substr($line, 0, $colonPos));

        $minorWords = ['of', 'the', 'a', 'an', 'in', 'for', 'to', 'and', 'or', 'de', 'la', 'le'];
        $words = preg_split('/[\s.\-]+/u', $label);

        foreach ($words as $word) {
            if ($word === '' || in_array(mb_strtolower($word), $minorWords, true)) {
                continue;
            }
            $firstChar = mb_substr($word, 0, 1);
            if ($firstChar !== mb_strtoupper($firstChar) || ! preg_match('/\p{L}/u', $firstChar)) {
                return false;
            }
        }

        return true;
    }

    private function resolveEntityTagIds(array $itemPayload): array
    {
        $entityTagMap = $itemPayload['entity_tag_map'] ?? [];

        if (! is_array($entityTagMap) || $entityTagMap === []) {
            return [];
        }

        $lookup = null;
        $uuids = $missingTags = [];
        foreach ($entityTagMap as $tag) {
            if (! is_array($tag) || ! is_string($tag['tag'] ?? null) || ! is_string($tag['name'] ?? null)) {
                continue;
            }

            $lookup ??= $this->getEntityTagsLookup();
            $uuid = $tag['tag'];
            $uuids[] = $uuid;
            if (! isset($lookup[$uuid])) {
                $missingTags[$uuid] = ['uuid' => $uuid, 'name' => $tag['name']];
            }
        }

        if ($missingTags !== []) {
            foreach (array_chunk($missingTags, 500) as $chunk) {
                EntityTag::query()->upsert($chunk, ['uuid'], ['name', 'updated_at']);
            }

            self::$entityTagsLookup = null;
        }

        if ($uuids === []) {
            return [];
        }

        $lookup = $this->getEntityTagsLookup();
        $ids = [];
        foreach ($uuids as $uuid) {
            if (isset($lookup[$uuid])) {
                $ids[] = $lookup[$uuid];
            }
        }

        return $ids;
    }

    private function resolveItemCommodityIds(array $itemPayload): array
    {
        $defaultComposition = Arr::get($itemPayload, 'stdItem.ResourceContainer.DefaultComposition', []);

        if (! is_array($defaultComposition) || $defaultComposition === []) {
            return [];
        }

        $commodityUuids = collect($defaultComposition)
            ->filter(fn (mixed $entry): bool => is_array($entry) && is_string($entry['Entry'] ?? null))
            ->map(fn (array $entry): string => $entry['Entry'])
            ->unique()
            ->values()
            ->all();

        return $commodityUuids === [] ? [] : $this->resolveCommodityIds($commodityUuids);
    }

    private function resolveCommodityIds(array $uuids): array
    {
        if (self::$commodityUuidCache === null) {
            self::$commodityUuidCache = Commodity::query()
                ->pluck('id', 'uuid')
                ->mapWithKeys(fn ($id, $uuid) => [(string) $uuid => (int) $id])
                ->all();
        }

        $missingUuids = array_values(array_unique(array_filter(
            $uuids,
            fn (string $uuid): bool => ! isset(self::$commodityUuidCache[$uuid]),
        )));

        if ($missingUuids !== []) {
            $found = Commodity::query()->whereIn('uuid', $missingUuids)->pluck('id', 'uuid');
            foreach ($found as $uuid => $id) {
                self::$commodityUuidCache[(string) $uuid] = (int) $id;
            }

            $droppedUuids = array_values(array_filter(
                $missingUuids,
                fn (string $uuid): bool => ! isset(self::$commodityUuidCache[$uuid]),
            ));
            if ($droppedUuids !== []) {
                Log::warning('Dropping unknown commodity UUIDs from item import.', [
                    'path' => $this->path,
                    'commodity_uuids' => $droppedUuids,
                ]);
            }
        }

        $ids = [];
        foreach ($uuids as $uuid) {
            $id = self::$commodityUuidCache[$uuid] ?? null;
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function computeIsLootable(array $itemPayload): bool
    {
        $entityTagMap = $itemPayload['entity_tag_map'] ?? [];

        if (! is_array($entityTagMap) || $entityTagMap === []) {
            return false;
        }

        $hasLoot = false;

        foreach ($entityTagMap as $tag) {
            $name = $tag['name'] ?? null;

            if ($name === 'CannotGenerateAsLoot') {
                return false;
            }

            if ($name === 'CanGenerateAsLoot') {
                $hasLoot = true;
            }
        }

        return $hasLoot;
    }

    private function updateSlug(Item $item, string $name): void
    {
        if ($item->slug !== null && $item->slug !== '') {
            return;
        }

        app(SlugService::class)->assignUniqueSlug($item, $this->baseSlug($item, $name), "item-{$item->id}");
    }

    private function baseSlug(Item $item, string $name): string
    {
        $slug = Str::slug($name);

        return $slug === '' || $slug === 'placeholder' ? "item-{$item->id}" : $slug;
    }
}

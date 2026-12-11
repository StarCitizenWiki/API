<?php

declare(strict_types=1);

namespace App\Services\Parser\SC;

use App\Models\Game\GameLabel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

final class Labels
{
    /** @var array<string, Collection> */
    private static array $localeCaches = [];

    /** @var array<string, array<string, mixed>|null>|null */
    private ?array $selectedLabels = null;

    /** @param list<string> $keys */
    public static function forKeys(array $keys): self
    {
        $labels = new self;
        $labels->selectedLabels = [];
        if ($keys !== []) {
            $keys = array_unique(array_map(static fn (string $key): string => ltrim($key, '@'), $keys));
            $labels->selectedLabels = GameLabel::query()->whereIn('key', $keys)
                ->get(['key', 'translation'])
                ->mapWithKeys(static fn (GameLabel $label): array => [$label->key => self::decodeTranslations($label)])
                ->all();
        }

        return $labels;
    }

    public function getTranslation(string $localeCode, string $key): ?string
    {
        $normalized = ltrim($key, '@');
        if ($this->selectedLabels !== null) {
            $locale = $this->normalizeLocale($localeCode);
            if (! in_array($locale, config('translations.locales'), true)) {
                return null;
            }

            return ($this->selectedLabels[$normalized][$locale] ?? null) ?: null;
        }

        return $this->getLocaleData($localeCode)?->get($normalized);
    }

    public static function flushCache(): void
    {
        self::$localeCaches = [];
    }

    private function getLocaleData(string $localeCode): ?Collection
    {
        $locale = $this->normalizeLocale($localeCode);

        if (! in_array($locale, config('translations.locales'), true)) {
            return null;
        }

        return self::$localeCaches[$locale] ??= collect(Cache::remember("labels:{$locale}", now()->addHours(24), function () use ($locale): array {
            return GameLabel::query()->select(['key', 'translation'])->cursor()
                ->mapWithKeys(static fn (GameLabel $label): array => [$label->key => self::decodeTranslations($label)[$locale] ?? null])
                ->filter()
                ->all();
        }));
    }

    private static function decodeTranslations(GameLabel $label): mixed
    {
        return json_decode($label->getRawOriginal('translation') ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    }

    private function normalizeLocale(string $localeCode): string
    {
        return substr($localeCode, 0, 2);
    }
}

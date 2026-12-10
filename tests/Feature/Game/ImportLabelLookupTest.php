<?php

declare(strict_types=1);

use App\Models\Game\GameLabel;
use App\Services\Parser\SC\Labels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

it('replaces label translations without changing their IDs', function (): void {
    $disk = Storage::fake('labels-import');
    $disk->put('labels.json', json_encode(['greeting' => 'Hello', 'english-only' => 'Welcome'], JSON_THROW_ON_ERROR));
    $disk->put('de.ini', "greeting=Grüße\nenglish-only=0\n");
    config([
        'translations.labels_json' => $disk->path('labels.json'),
        'translations.locales' => ['de'],
        'translations.sources' => ['de_DE' => $disk->path('de.ini')],
    ]);
    $label = GameLabel::factory()->create(['key' => 'greeting', 'translation' => ['en' => 'Old', 'fr' => 'Salut']]);
    Cache::put('labels:de', ['greeting' => 'Old']);

    $this->artisan('game:import-labels')->assertSuccessful();

    expect($label->refresh()->getTranslations('translation'))->toBe(['en' => 'Hello', 'de' => 'Grüße'])
        ->and(GameLabel::query()->where('key', 'english-only')->sole()->getTranslations('translation'))->toBe(['en' => 'Welcome'])
        ->and(Cache::has('labels:de'))->toBeFalse();
});

it('loads only the requested label locale without an English fallback', function (): void {
    Labels::flushCache();
    Cache::forget('labels:de');

    GameLabel::factory()->create(['key' => 'greeting', 'translation' => ['de' => 'Grüße', 'en' => 'Hello']]);
    GameLabel::factory()->create(['key' => 'english-only', 'translation' => ['en' => 'Hello']]);
    GameLabel::factory()->create(['key' => 'zero', 'translation' => ['de' => '0']]);

    $labels = new Labels;
    try {
        expect($labels->getTranslation('de_DE', '@greeting'))->toBe('Grüße')
            ->and($labels->getTranslation('de', 'english-only'))->toBeNull()
            ->and($labels->getTranslation('de', 'zero'))->toBeNull()
            ->and(Cache::get('labels:de'))->toBe(['greeting' => 'Grüße']);
    } finally {
        Labels::flushCache();
        Cache::forget('labels:de');
    }
});

it('reads selected label keys without populating the locale cache', function (): void {
    config(['translations.locales' => ['de']]);
    GameLabel::factory()->create(['key' => 'greeting', 'translation' => ['de' => 'Grüße', 'en' => 'Hello']]);
    GameLabel::factory()->create(['key' => 'zero', 'translation' => ['de' => '0']]);
    GameLabel::factory()->create(['key' => 'other', 'translation' => ['de' => 'Anderes']]);

    $labels = Labels::forKeys(['@greeting', 'zero', 'missing']);

    expect($labels->getTranslation('de_DE', 'greeting'))->toBe('Grüße')
        ->and($labels->getTranslation('en', 'greeting'))->toBeNull()
        ->and($labels->getTranslation('de', 'zero'))->toBeNull()
        ->and($labels->getTranslation('de', 'other'))->toBeNull()
        ->and($labels->getTranslation('de', 'missing'))->toBeNull()
        ->and(Cache::has('labels:de'))->toBeFalse();
});

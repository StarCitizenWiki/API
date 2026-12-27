<?php

declare(strict_types=1);

use App\Jobs\Rsi\CommLink\Image\CreateImageMetadata;
use App\Jobs\Rsi\CommLink\Image\DispatchImageHashes;
use App\Jobs\Rsi\CommLink\Import\ImportCommLink;
use App\Jobs\Rsi\CommLink\Translate\TranslateCommLinks;
use App\Models\Rsi\CommLink\Category;
use App\Models\Rsi\CommLink\Channel;
use App\Models\Rsi\CommLink\CommLink;
use App\Models\Rsi\CommLink\Image\Image;
use App\Models\Rsi\CommLink\Link;
use App\Models\Rsi\CommLink\Series;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$storeCommLinkHtml = function (
    string $path,
    string $title = 'Test Comm-Link',
    string $publishedAt = 'January 1, 2020',
    string $seriesName = 'Series Name',
): void {
    $html = strtr(<<<'HTML'
<html>
<head>
    <title>:title - Roberts Space Industries | Follow the development of Star Citizen and Squadron 42</title>
    <meta property="og:url" content="https://robertsspaceindustries.com/comm-link/SCW/12663-API">
</head>
<body>
<div class="title-bar">
    <div class="title">
        <h1>Transmission</h1>
        <h2>General</h2>
    </div>
</div>
<div class="presented-by"></div><div></div><h1>:seriesName</h1>
<div class="title-section">
    <div class="details">
        <div></div><div></div><div><p>:publishedAt</p></div>
    </div>
</div>
<span class="comment-count">5</span>
<div id="post">
    <div class="segment"><p>Hello world</p></div>
    <img src="https://media.robertsspaceindustries.com/abcdef1234567890/source.jpg" alt="Test">
    <a href="https://example.com">Example</a>
</div>
</body>
</html>
HTML, [
        ':title' => $title,
        ':publishedAt' => $publishedAt,
        ':seriesName' => $seriesName,
    ]);

    Storage::disk('comm_links')->put($path, $html);
};

$importCommLinks = function (): CommLink {
    $files = Storage::disk('comm_links')->files('12663');
    sort($files);
    $latestFile = Str::afterLast(end($files), '/');

    (new ImportCommLink(12663, $latestFile))->handle();

    CreateImageMetadata::dispatch([12663]);
    DispatchImageHashes::dispatch([12663]);

    if ((bool) config('services.comm_links.auto_translate_after_import', false) && filled(config('services.deepl.auth_key'))) {
        TranslateCommLinks::dispatch([12663]);
    }

    return CommLink::query()
        ->where('cig_id', 12663)
        ->firstOrFail();
};

$storeAlexandriaShellHtml = function (
    string $path,
    string $title = 'Alexandria Shell',
): void {
    $html = strtr(<<<'HTML'
<html>
<head>
    <title>:title - Roberts Space Industries | Follow the development of Star Citizen and Squadron 42</title>
    <meta property="og:url" content="https://robertsspaceindustries.com/comm-link/SCW/12663-API">
</head>
<body>
<div class="title-bar">
    <div class="title">
        <h1>Transmission</h1>
        <h2>General</h2>
    </div>
</div>
<div class="presented-by"></div><div></div><h1>Series Name</h1>
<div class="title-section">
    <div class="details">
        <div></div><div></div><div><p>January 1, 2020</p></div>
    </div>
</div>
<span class="comment-count">5</span>
<div id="layout-system"></div>
<script>
    window.__ALEXANDRIA__ = "https://robertsspaceindustries.com/alexandria/html/12663/en-us";
</script>
</body>
</html>
HTML, [':title' => $title]);

    Storage::disk('comm_links')->put($path, $html);
};

it('imports the latest comm-link file and skips translation when auto translation is disabled', function () use ($storeCommLinkHtml, $importCommLinks): void {
    Storage::fake('comm_links');
    Queue::fake([CreateImageMetadata::class, DispatchImageHashes::class, TranslateCommLinks::class]);

    config()->set('services.comm_links.auto_translate_after_import', false);
    config()->set('services.deepl.auth_key', 'test-key');

    $storeCommLinkHtml('12663/2020-01-01_000000.html', 'Older Comm-Link');
    $storeCommLinkHtml('12663/2020-01-02_000000.html', 'Latest Comm-Link', 'January 2, 2020');

    $commLink = $importCommLinks();

    Queue::assertPushed(CreateImageMetadata::class, function (CreateImageMetadata $job): bool {
        return $job->commLinkIds === [12663];
    });
    Queue::assertPushed(DispatchImageHashes::class, function (DispatchImageHashes $job): bool {
        return $job->commLinkIds === [12663];
    });
    Queue::assertNotPushed(TranslateCommLinks::class);

    expect($commLink->title)->toBe('Latest Comm-Link')
        ->and($commLink->file)->toBe('2020-01-02_000000.html');
});

it('dispatches comm-link translation for imported ids when auto translation is enabled', function () use ($storeCommLinkHtml, $importCommLinks): void {
    Storage::fake('comm_links');
    Queue::fake([CreateImageMetadata::class, DispatchImageHashes::class, TranslateCommLinks::class]);

    config()->set('services.comm_links.auto_translate_after_import', true);
    config()->set('services.deepl.auth_key', 'test-key');

    $storeCommLinkHtml('12663/2020-01-01_000000.html');

    $commLink = $importCommLinks();

    Queue::assertPushed(TranslateCommLinks::class, function (TranslateCommLinks $job): bool {
        return $job->commLinkIds === [12663];
    });

    expect($commLink->title)->toBe('Test Comm-Link');
});

describe('series resolution', function () use ($storeCommLinkHtml, $importCommLinks): void {
    it('reuses an existing series when the page name only differs in casing', function () use ($storeCommLinkHtml, $importCommLinks): void {
        Storage::fake('comm_links');
        Queue::fake([CreateImageMetadata::class, DispatchImageHashes::class, TranslateCommLinks::class]);

        $series = Series::factory()->create([
            'name' => 'Star Citizen LIVE',
            'slug' => 'star-citizen-live',
        ]);

        $storeCommLinkHtml('12663/2020-01-01_000000.html', seriesName: 'Star Citizen Live');

        $commLink = $importCommLinks();

        expect($commLink->series_id)->toBe($series->id)
            ->and(Series::query()->count())->toBe(1)
            ->and($series->fresh()->name)->toBe('Star Citizen LIVE');
    });

    it('creates a new series with slug and name from the page', function () use ($storeCommLinkHtml, $importCommLinks): void {
        Storage::fake('comm_links');
        Queue::fake([CreateImageMetadata::class, DispatchImageHashes::class, TranslateCommLinks::class]);

        $storeCommLinkHtml('12663/2020-01-01_000000.html', seriesName: 'Jump Point');

        $commLink = $importCommLinks();

        $series = Series::query()->where('slug', 'jump-point')->firstOrFail();

        expect($commLink->series_id)->toBe($series->id)
            ->and($series->name)->toBe('Jump Point');
    });
});

describe('dynamic content', function () use ($storeAlexandriaShellHtml): void {
    it('does not persist a comm link when the alexandria fetch fails', function () use ($storeAlexandriaShellHtml): void {
        Storage::fake('comm_links');

        $storeAlexandriaShellHtml('12663/2020-01-01_000000.html');

        Http::fake([
            'robertsspaceindustries.com/alexandria/*' => Http::response('', 500),
        ]);

        expect(fn () => (new ImportCommLink(12663, '2020-01-01_000000.html'))->handle())
            ->toThrow(RequestException::class);

        expect(CommLink::query()->where('cig_id', 12663)->exists())->toBeFalse();

        Http::assertSentCount(3);
    });

    it('fetches and splices alexandria content successfully', function () use ($storeAlexandriaShellHtml): void {
        Storage::fake('comm_links');

        $storeAlexandriaShellHtml('12663/2020-01-01_000000.html');

        Http::fake([
            'robertsspaceindustries.com/alexandria/*' => Http::response(
                '<g-banner-advanced :content=\'{"text":{"title":"Alexandria Title","paragraph":"Alexandria paragraph"}}\'></g-banner-advanced>'
            ),
        ]);

        (new ImportCommLink(12663, '2020-01-01_000000.html'))->handle();

        $commLink = CommLink::query()->where('cig_id', 12663)->firstOrFail();

        expect($commLink->title)->toBe('Alexandria Shell')
            ->and($commLink->getTranslation('translation', 'en'))->toContain('Alexandria Title')
            ->and(Storage::disk('comm_links')->get('12663/2020-01-01_000000.html'))->toContain('Alexandria Title');

        Http::assertSentCount(1);
    });

    it('retries failed alexandria fetches before failing the job', function (): void {
        $job = new ImportCommLink(12663, '2020-01-01_000000.html');

        expect($job->tries)->toBe(3)
            ->and($job->backoff)->toBe([60, 300]);
    });
});

describe('platform client pages', function (): void {
    beforeEach(function (): void {
        Storage::fake('comm_links');

        // The parser falls back to ID 1, which is "Undefined" in a seeded database.
        foreach (['comm_link_channels', 'comm_link_categories', 'comm_link_series'] as $table) {
            DB::table($table)->insert(['id' => 1, 'name' => 'Undefined', 'slug' => 'undefined']);
            DB::select("select nextval(pg_get_serial_sequence('{$table}', 'id'))");
        }

        $this->import = function (string $content = ''): void {
            $page = file_get_contents(base_path('tests/Fixtures/CommLink/platform-client-page.html'));

            if ($content !== '') {
                $page = str_replace('</body>', '<div id="layout-system">'.$content.'</div></body>', $page);
            }

            Storage::disk('comm_links')->put('21460/2026-12-27_000000.html', $page);

            (new ImportCommLink(21460, '2026-12-27_000000.html'))->handle();
        };

        $this->createStoredCommLink = function (): CommLink {
            $commLink = CommLink::factory()->create([
                'cig_id' => 21460,
                'comment_count' => 42,
                'channel_id' => Channel::factory()->create(['name' => 'Engineering', 'slug' => 'engineering']),
                'category_id' => Category::factory()->create(['name' => 'Lore', 'slug' => 'lore']),
                'series_id' => Series::factory()->create(['name' => 'Jump Point', 'slug' => 'jump-point']),
                'created_at' => '2020-05-05 12:00:00',
                'translation' => ['en' => 'Stored text'],
            ]);
            $commLink->images()->attach(Image::factory()->count(2)->create());
            $commLink->links()->attach(Link::factory()->create());
            $commLink->update(['images_count' => 2, 'links_count' => 1]);

            return $commLink;
        };
    });

    it('imports title, url, channel and content', function (): void {
        ($this->import)('<g-introduction :info="{&quot;title&quot;:&quot;New lands, new hope&quot;,&quot;contents&quot;:[&quot;Rivers now run&quot;]}"></g-introduction>');

        $this->getJson('/api/comm-links/21460')
            ->assertOk()
            ->assertJsonPath('data.title', 'Alpha 5.0: New Horizons')
            ->assertJsonPath('data.rsi_url', 'https://robertsspaceindustries.com/en/comm-link/transmission/21460-Alpha-50-New-Horizons')
            ->assertJsonPath('data.channel', 'Transmission')
            ->assertJsonPath('data.images_count', 1);

        expect(CommLink::query()->where('cig_id', 21460)->firstOrFail()->getTranslation('translation', 'en'))
            ->toContain('New lands, new hope')
            ->toContain('Rivers now run');
    });

    it('imports a page without content', function (): void {
        ($this->import)();

        $this->getJson('/api/comm-links/21460')
            ->assertOk()
            ->assertJsonPath('data.title', 'Alpha 5.0: New Horizons')
            ->assertJsonPath('data.channel', 'Transmission');
    });

    it('keeps the stored content when the page has none', function (): void {
        $commLink = ($this->createStoredCommLink)();

        ($this->import)();

        $commLink->refresh();

        expect($commLink->title)->toBe('Alpha 5.0: New Horizons')
            ->and($commLink->getTranslation('translation', 'en'))->toBe('Stored text')
            ->and($commLink->images()->count())->toBe(2)
            ->and($commLink->images_count)->toBe(2)
            ->and($commLink->links()->count())->toBe(1)
            ->and($commLink->links_count)->toBe(1);
    });

    it('updates links from a page without text and keeps the rest', function (): void {
        $commLink = ($this->createStoredCommLink)();

        ($this->import)('<g-trailer video-id="abc123"></g-trailer>');

        $commLink->refresh();

        expect($commLink->links()->pluck('href')->all())->toBe(['https://www.youtube.com/watch?v=abc123'])
            ->and($commLink->file)->toBe('2026-12-27_000000.html')
            ->and($commLink->getTranslation('translation', 'en'))->toBe('Stored text')
            ->and($commLink->images()->count())->toBe(2);
    });

    it('updates images when the page has more than a preview image', function (): void {
        $commLink = ($this->createStoredCommLink)();

        ($this->import)('<p>Updated text</p><img src="https://media.robertsspaceindustries.com/abcdef1234567890/source.jpg">');

        $commLink->refresh();

        expect($commLink->images()->pluck('src')->all())->toContain('/abcdef1234567890/source.jpg')
            ->and($commLink->images_count)->toBe(2)
            ->and($commLink->links()->count())->toBe(1);
    });

    it('updates the content but keeps stored metadata the page lacks', function (): void {
        $commLink = ($this->createStoredCommLink)();

        ($this->import)('<p>Updated text</p>');

        $commLink->refresh();

        expect($commLink->getTranslation('translation', 'en'))->toBe('Updated text')
            ->and($commLink->file)->toBe('2026-12-27_000000.html')
            ->and($commLink->created_at->toDateTimeString())->toBe('2020-05-05 12:00:00')
            ->and($commLink->comment_count)->toBe(42)
            ->and($commLink->channel->name)->toBe('Transmission')
            ->and($commLink->category->name)->toBe('Lore')
            ->and($commLink->series->name)->toBe('Jump Point');
    });
});

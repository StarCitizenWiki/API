<?php

declare(strict_types=1);

use App\Jobs\Rsi\CommLink\Download\DownloadCommLink;
use App\Jobs\Rsi\CommLink\Download\DownloadMissingCommLinks;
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

/**
 * @param  array<string, string>  $replacements
 */
function importPlatformPage(string $content = '', int $id = 21460, array $replacements = []): void
{
    $page = file_get_contents(base_path('tests/Fixtures/CommLink/platform-client-page.html'));
    $page = strtr($page, $replacements + ['21460' => (string) $id]);

    if ($content !== '') {
        $page = str_replace('</body>', '<div id="layout-system">'.$content.'</div></body>', $page);
    }

    Storage::disk('comm_links')->put($id.'/2026-12-27_000000.html', $page);

    (new ImportCommLink($id, '2026-12-27_000000.html'))->handle();
}

function createArchivedCommLink(int $id = 21460, string $title = 'Stored title'): CommLink
{
    $commLink = CommLink::factory()->create([
        'cig_id' => $id,
        'title' => $title,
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
}

describe('platform client pages', function (): void {
    beforeEach(function (): void {
        Storage::fake('comm_links');

        // The parser falls back to ID 1, which is "Undefined" in a seeded database.
        foreach (['comm_link_channels', 'comm_link_categories', 'comm_link_series'] as $table) {
            DB::table($table)->insert(['id' => 1, 'name' => 'Undefined', 'slug' => 'undefined']);
            DB::select("select nextval(pg_get_serial_sequence('{$table}', 'id'))");
        }
    });

    it('keeps the full editorial title and reports the current page title', function (
        int $id,
        string $stored,
        string $raw,
        string $breadcrumb,
        string $expected,
    ): void {
        createArchivedCommLink($id, $stored);

        importPlatformPage('<p>Latest content</p>', $id, [
            'Alpha 5.0: New Horizons | Star Citizen' => $raw,
            'Alpha 5.0: New Horizons' => $breadcrumb,
        ]);

        $this->getJson('/api/comm-links/'.$id)
            ->assertOk()
            ->assertJsonPath('data.title', $expected)
            ->assertJsonPath('data.raw_title', $raw);
    })->with([
        '20974: the breadcrumb omits the episode' => [
            20974, 'Inside Star Citizen', 'Inside Star Citizen | Alpha 4.6 Patch Report',
            'Inside Star Citizen', 'Inside Star Citizen | Alpha 4.6 Patch Report',
        ],
        'the preview omits the episode shown in the breadcrumb' => [
            20974, 'Inside Star Citizen', 'Inside Star Citizen',
            'Inside Star Citizen | Alpha 4.6 Patch Report', 'Inside Star Citizen | Alpha 4.6 Patch Report',
        ],
        'RSI drops the episode number' => [
            14050, 'Around the Verse Episode 8', 'Around the Verse',
            'Around the Verse', 'Around the Verse Episode 8',
        ],
        '21381: RSI now gives only the series name' => [
            21381, 'Star Citizen | Behind the Ships: RSI Constellation Mk V Centaurus : Video', 'Behind the Ships',
            'Behind the Ships', 'Star Citizen | Behind the Ships: RSI Constellation Mk V Centaurus : Video',
        ],
        '21347: site branding around the ship name' => [
            21347, 'Skylark', 'Star Citizen | RSI Skylark | Ships and Vehicles', 'RSI Skylark', 'RSI Skylark',
        ],
        'a shorter correction is not a series name' => [
            21460, 'Alpha 5.0: New Horizons', 'Alpha 5.1 | Star Citizen', 'Alpha 5.1', 'Alpha 5.1',
        ],
    ]);

    it('serves downloaded patch notes under the channel from the active navigation node', function (): void {
        Http::fake([
            '*/comm-link/SCW/21429-IMPORT' => Http::response(file_get_contents(base_path('tests/Fixtures/CommLink/platform-patch-notes.html'))),
            '*/alexandria/html/21429/en' => Http::response('<p>Patch details</p><a href="https://example.com/fixes">Fixes</a>'),
        ]);

        DownloadCommLink::dispatchSync(21429);
        $file = Storage::disk('comm_links')->files('21429')[0];
        ImportCommLink::dispatchSync(21429, basename($file));

        $this->getJson('/api/comm-links/21429?locale=en&include=links')
            ->assertOk()
            ->assertJsonPath('data.channel', 'Patch Notes')
            ->assertJsonPath('data.title', 'Star Citizen Alpha 4.10.3')
            ->assertJsonPath('data.raw_title', 'Star Citizen Alpha 4.10.3')
            ->assertJsonPath('data.links.0.href', 'https://example.com/fixes')
            ->assertJsonPath('data.translations', fn (string $text): bool => str_contains($text, 'Patch details'));
    });

    it('imports title, url, channel and content', function (): void {
        importPlatformPage('<g-introduction :info="{&quot;title&quot;:&quot;New lands, new hope&quot;,&quot;contents&quot;:[&quot;Rivers now run&quot;]}"></g-introduction>');

        $this->getJson('/api/comm-links/21460')
            ->assertOk()
            ->assertJsonPath('data.title', 'Alpha 5.0: New Horizons')
            ->assertJsonPath('data.raw_title', 'Alpha 5.0: New Horizons | Star Citizen')
            ->assertJsonPath('data.rsi_url', 'https://robertsspaceindustries.com/en/comm-link/transmission/21460-Alpha-50-New-Horizons')
            ->assertJsonPath('data.channel', 'Transmission')
            ->assertJsonPath('data.images_count', 1);

        expect(CommLink::query()->where('cig_id', 21460)->firstOrFail()->getTranslation('translation', 'en'))
            ->toContain('New lands, new hope')
            ->toContain('Rivers now run');
    });

    it('imports a page without content', function (): void {
        importPlatformPage();

        $this->getJson('/api/comm-links/21460')
            ->assertOk()
            ->assertJsonPath('data.title', 'Alpha 5.0: New Horizons')
            ->assertJsonPath('data.channel', 'Transmission');
    });

    it('imports recovered content after an explicit re-download of a metadata-only page', function (): void {
        $this->travelTo(now()->setDate(2026, 12, 27)->startOfDay());
        importPlatformPage();
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response(file_get_contents(base_path('tests/Fixtures/CommLink/platform-client-page.html'))),
            '*/alexandria/html/*' => Http::response('<p>Published later</p>'),
        ]);

        $this->travel(1)->day();
        DownloadCommLink::dispatchSync(21460, skipExisting: false);
        $files = Storage::disk('comm_links')->files('21460');
        expect($files)->toHaveCount(2);
        ImportCommLink::dispatchSync(21460, basename(last($files)));

        $this->getJson('/api/comm-links/21460?locale=en')
            ->assertOk()
            ->assertJsonPath('data.translations', 'Published later')
            ->assertJsonPath('data.created_at', '2026-12-27T00:00:00+00:00');
    });

    it('skips known metadata-only entries during the regular missing download scan', function (): void {
        importPlatformPage();
        Queue::fake([DownloadCommLink::class]);
        Http::fake([
            '*/api/hub/getCommlinkItems' => Http::response([
                'success' => 1,
                'data' => '<a href="/comm-link/transmission/21460-Alpha-50-New-Horizons"></a>',
            ]),
        ]);

        $this->travel(2)->days();
        DownloadMissingCommLinks::dispatchSync();

        Queue::assertNotPushed(DownloadCommLink::class);
    });

    it('does not retry a media-only page as missing content', function (): void {
        importPlatformPage('<g-trailer video-id="abc123"></g-trailer>');
        Http::fake([
            '*/api/hub/getCommlinkItems' => Http::response([
                'success' => 1,
                'data' => '<a href="/comm-link/transmission/21460-Trailer"></a>',
            ]),
        ]);

        $this->travel(2)->days();
        DownloadMissingCommLinks::dispatchSync();

        Http::assertSentCount(1);
        $this->getJson('/api/comm-links/21460?include=links')
            ->assertOk()
            ->assertJsonPath('data.links.0.href', 'https://www.youtube.com/watch?v=abc123');
    });

    it('keeps the stored content when the page has none', function (): void {
        $commLink = createArchivedCommLink();

        importPlatformPage();

        $commLink->refresh();

        expect($commLink->title)->toBe('Alpha 5.0: New Horizons')
            ->and($commLink->getTranslation('translation', 'en'))->toBe('Stored text')
            ->and($commLink->images()->count())->toBe(2)
            ->and($commLink->images_count)->toBe(2)
            ->and($commLink->links()->count())->toBe(1)
            ->and($commLink->links_count)->toBe(1);
    });

    it('updates links from a page without text and keeps the rest', function (): void {
        $commLink = createArchivedCommLink();

        importPlatformPage('<g-trailer video-id="abc123"></g-trailer>');

        $commLink->refresh();

        expect($commLink->links()->pluck('href')->all())->toBe(['https://www.youtube.com/watch?v=abc123'])
            ->and($commLink->file)->toBe('2026-12-27_000000.html')
            ->and($commLink->getTranslation('translation', 'en'))->toBe('Stored text')
            ->and($commLink->images()->count())->toBe(2);
    });

    it('updates images when the page has more than a preview image', function (): void {
        $commLink = createArchivedCommLink();

        importPlatformPage('<p>Updated text</p><img src="https://media.robertsspaceindustries.com/abcdef1234567890/source.jpg">');

        $commLink->refresh();

        expect($commLink->images()->pluck('src')->all())->toContain('/abcdef1234567890/source.jpg')
            ->and($commLink->images_count)->toBe(2)
            ->and($commLink->links()->count())->toBe(1);
    });

    it('fills an undefined archived channel from the source URL when navigation lacks a channel', function (): void {
        $transmission = Channel::factory()->create(['name' => 'Transmission', 'slug' => 'transmission']);
        $commLink = createArchivedCommLink();
        $commLink->update(['channel_id' => 1]);

        importPlatformPage('<p>Latest content</p>', replacements: ['"name":"Transmission"' => '"name":""']);

        expect($commLink->fresh()->channel_id)->toBe($transmission->id);
    });

    it('keeps a known archived channel when navigation lacks a channel', function (): void {
        Channel::factory()->create(['name' => 'Transmission', 'slug' => 'transmission']);
        $commLink = createArchivedCommLink();

        importPlatformPage('<p>Latest content</p>', replacements: ['"name":"Transmission"' => '"name":""']);

        expect($commLink->fresh()->channel_id)->toBe($commLink->channel_id);
    });

    it('does not replace archived taxonomy with guesses from a Q&A title', function (): void {
        createArchivedCommLink(21483);

        importPlatformPage('<p>Latest content</p>', 21483, [
            'Alpha 5.0: New Horizons' => 'Q&amp;A: Alpha 5.0 New Features &amp; Content',
        ]);

        $this->getJson('/api/comm-links/21483')
            ->assertOk()
            ->assertJsonPath('data.title', 'Q&A: Alpha 5.0 New Features & Content')
            ->assertJsonPath('data.channel', 'Transmission')
            ->assertJsonPath('data.category', 'Lore')
            ->assertJsonPath('data.series', 'Jump Point')
            ->assertJsonPath('data.comment_count', 42);
    });

    it('updates the content but keeps stored metadata the page lacks', function (): void {
        $commLink = createArchivedCommLink();

        importPlatformPage('<p>Updated text</p>');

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

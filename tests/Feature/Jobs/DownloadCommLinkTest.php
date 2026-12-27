<?php

declare(strict_types=1);

use App\Jobs\Rsi\CommLink\Download\DownloadCommLink;
use App\Services\RsiDownloadClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

it('downloads and stores a comm-link html file', function () {
    Storage::fake('comm_links');

    $html = "<html><body id=\"post\">'token' : 'abc123'</body></html>";

    Http::fake([
        '*' => Http::response($html, 200),
    ]);

    (new DownloadCommLink(12663, false))->handle(app(RsiDownloadClient::class));

    $files = Storage::disk('comm_links')->allFiles('12663');

    expect($files)->toHaveCount(1);

    $stored = Storage::disk('comm_links')->get($files[0]);

    expect($stored)->not->toContain('abc123');
});

it('keeps only the oldest and newest comm-link files per folder', function () {
    $disk = Storage::fake('comm_links');

    Storage::disk('comm_links')->put('12663/2020-01-01_000000.html', 'oldest');
    Storage::disk('comm_links')->put('12663/2020-01-02_000000.html', 'middle-1');
    Storage::disk('comm_links')->put('12663/2020-01-03_000000.html', 'middle-2');

    Carbon::setTestNow(Carbon::parse('2020-01-04 00:00:00'));

    Http::fake([
        '*' => Http::response('<html><body id="post">new</body></html>', 200),
    ]);

    (new DownloadCommLink(12663, false))->handle(app(RsiDownloadClient::class));

    $disk->assertExists('12663/2020-01-01_000000.html');
    $disk->assertExists('12663/2020-01-04_000000.html');
    $disk->assertMissing('12663/2020-01-02_000000.html');
    $disk->assertMissing('12663/2020-01-03_000000.html');

    Carbon::setTestNow();
});

describe('connection errors', function () {
    it('skips storing and does not throw when the request hits a redirect loop', function () {
        Storage::fake('comm_links');

        Http::fake([
            '*' => static fn () => throw new ConnectionException('Will not follow more than 5 redirects'),
        ]);

        (new DownloadCommLink(17758, false))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('17758'))->toBeEmpty();
    });
});

function platformClientHtml(): string
{
    return file_get_contents(base_path('tests/Fixtures/CommLink/platform-client-page.html'));
}

function downloadWithoutContent(?int $status, int $attempt, bool $skipExisting = true): DownloadCommLink
{
    $page = platformClientHtml();
    if ($status === null) {
        $page = str_replace('&quot;htmlUrl&quot;', '&quot;unpublished&quot;', $page);
    }

    Http::fake([
        '*/comm-link/SCW/21460-IMPORT' => Http::response($page),
        '*/alexandria/html/*' => Http::response('', $status ?? 200),
    ]);

    $job = (new DownloadCommLink(21460, $skipExisting))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle(app(RsiDownloadClient::class));

    return $job;
}

describe('platform client pages', function () {
    beforeEach(function (): void {
        Storage::fake('comm_links');
    });

    it('stores the page together with its separately loaded content', function () {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response(platformClientHtml()),
            'https://robertsspaceindustries.com/alexandria/html/6aff0036/6b2a9ac5/bUozwSfH-en' => Http::response('<p>New lands</p>'),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        $files = Storage::disk('comm_links')->allFiles('21460');

        expect($files)->toHaveCount(1)
            ->and(Storage::disk('comm_links')->get($files[0]))->toContain('<div id="layout-system"><p>New lands</p></div>');
    });

    it('stores content that is part of the page', function () {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response(str_replace('&quot;html&quot;:null', '&quot;html&quot;:&quot;&lt;p&gt;New lands&lt;/p&gt;&quot;', platformClientHtml())),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        $files = Storage::disk('comm_links')->allFiles('21460');

        expect(Storage::disk('comm_links')->get($files[0]))->toContain('<div id="layout-system"><p>New lands</p></div>');
        Http::assertSentCount(1);
    });

    it('tries again later when the content fails to load', function (?int $status, int $attempt) {
        downloadWithoutContent($status, $attempt)->assertReleased(300);

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBeEmpty();
    })->with([
        'server error on the last try' => [500, 3],
        'rate limit on the last try' => [429, 3],
        'missing' => [404, 2],
        'empty' => [200, 2],
        'no content address yet' => [null, 1],
        'still no content address' => [null, 2],
    ]);

    it('stores the page without content when RSI still has none on the last try', function (?int $status) {
        downloadWithoutContent($status, 3)->assertNotReleased();

        expect(Storage::disk('comm_links')->allFiles('21460'))->toHaveCount(1);
    })->with([200, 403, 404, null]);

    it('keeps the stored files when the new page has no content', function () {
        Storage::disk('comm_links')->put('21460/2020-01-01_000000.html', 'oldest');
        Storage::disk('comm_links')->put('21460/2020-01-02_000000.html', 'newest');

        downloadWithoutContent(404, 3, skipExisting: false);

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBe([
            '21460/2020-01-01_000000.html',
            '21460/2020-01-02_000000.html',
        ]);
    });

    it('skips an ID that redirects to another page', function () {
        Http::fake([
            '*/comm-link/SCW/21461-IMPORT' => Http::response(platformClientHtml()),
            '*/alexandria/html/*' => Http::response('<p>New lands</p>'),
        ]);

        (new DownloadCommLink(21461))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21461'))->toBeEmpty();
    });

    it('skips pages without content markers or a platform client component', function () {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response('<html><body><script data-platform-client-props="{&quot;lang&quot;:&quot;en&quot;}"></script></body></html>'),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBeEmpty();
    });
});

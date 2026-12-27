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
    Storage::fake('comm_links');

    Storage::disk('comm_links')->put('12663/2020-01-01_000000.html', 'oldest');
    Storage::disk('comm_links')->put('12663/2020-01-02_000000.html', 'middle-1');
    Storage::disk('comm_links')->put('12663/2020-01-03_000000.html', 'middle-2');

    Carbon::setTestNow(Carbon::parse('2020-01-04 00:00:00'));

    Http::fake([
        '*' => Http::response('<html><body id="post">new</body></html>', 200),
    ]);

    (new DownloadCommLink(12663, false))->handle(app(RsiDownloadClient::class));

    Storage::disk('comm_links')->assertExists('12663/2020-01-01_000000.html');
    Storage::disk('comm_links')->assertExists('12663/2020-01-04_000000.html');
    Storage::disk('comm_links')->assertMissing('12663/2020-01-02_000000.html');
    Storage::disk('comm_links')->assertMissing('12663/2020-01-03_000000.html');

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

describe('platform client pages', function () {
    beforeEach(function () {
        Storage::fake('comm_links');

        $this->page = file_get_contents(base_path('tests/Fixtures/CommLink/platform-client-page.html'));
    });

    it('stores the page together with its separately loaded content', function () {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response($this->page),
            'https://robertsspaceindustries.com/alexandria/html/6aff0036/6b2a9ac5/bUozwSfH-en' => Http::response('<p>New lands</p>'),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        $files = Storage::disk('comm_links')->allFiles('21460');

        expect($files)->toHaveCount(1)
            ->and(Storage::disk('comm_links')->get($files[0]))->toContain('<div id="layout-system"><p>New lands</p></div>');
    });

    it('stores nothing when the content fails to load, so that a later download can', function (int $status) {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response($this->page),
            '*/alexandria/html/*' => Http::response('', $status),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBeEmpty();
    })->with([500, 429]);

    it('stores the page without content when RSI has none', function (string $body, int $status) {
        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response($this->page),
            '*/alexandria/html/*' => Http::response($body, $status),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21460'))->toHaveCount(1);
    })->with([
        'missing' => ['', 404],
        'empty' => [' ', 200],
    ]);

    it('keeps the stored files when the new page has no content', function () {
        Storage::disk('comm_links')->put('21460/2020-01-01_000000.html', 'oldest');
        Storage::disk('comm_links')->put('21460/2020-01-02_000000.html', 'newest');

        Http::fake([
            '*/comm-link/SCW/21460-IMPORT' => Http::response($this->page),
            '*/alexandria/html/*' => Http::response('', 404),
        ]);

        (new DownloadCommLink(21460, false))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBe([
            '21460/2020-01-01_000000.html',
            '21460/2020-01-02_000000.html',
        ]);
    });

    it('skips pages without content markers or a platform client component', function () {
        Http::fake([
            '*' => Http::response('<html><body><script data-platform-client-props="{&quot;lang&quot;:&quot;en&quot;}"></script></body></html>'),
        ]);

        (new DownloadCommLink(21460))->handle(app(RsiDownloadClient::class));

        expect(Storage::disk('comm_links')->allFiles('21460'))->toBeEmpty();
    });
});

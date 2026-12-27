<?php

declare(strict_types=1);

namespace App\Jobs\Rsi\CommLink\Download;

use App\Services\Parser\CommLink\PlatformClientPage;
use App\Services\RsiDownloadClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DownloadCommLink implements ShouldQueue
{
    use Queueable;

    private const COMM_LINK_PATH = '/comm-link/SCW/%d-IMPORT';

    private const TOKEN_PATTERN = "/'token'\\s?\\:\\s?'[A-Za-z0-9\\+\\:\\-_\\/]+'/";

    private const CONTENT_MARKERS = [
        'id="post"',
        'id="subscribers"',
        'id="layout-system"',
    ];

    public int $timeout = 120;

    public int $tries = 3;

    public function __construct(
        public readonly int $commLinkId,
        public readonly bool $skipExisting = true,
    ) {}

    public function handle(RsiDownloadClient $client): void
    {
        if ($this->skipExisting && Storage::disk('comm_links')->exists((string) $this->commLinkId)) {
            Log::debug('Skipping existing Comm-Link download.', ['id' => $this->commLinkId]);

            return;
        }

        try {
            $response = $client->base()->get($this->buildUrl());
        } catch (ConnectionException $e) {
            Log::info('Comm-Link download skipped due to connection error.', [
                'id' => $this->commLinkId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($response->serverError()) {
            Log::warning('Comm-Link download failed with server error.', [
                'id' => $this->commLinkId,
                'status' => $response->status(),
            ]);

            $this->release(300);

            return;
        }

        if ($response->clientError()) {
            Log::info('Comm-Link download failed with client error.', [
                'id' => $this->commLinkId,
                'status' => $response->status(),
            ]);

            return;
        }

        $content = $this->sanitizeContent($response->body());

        if (! Str::contains($content, self::CONTENT_MARKERS)) {
            $page = PlatformClientPage::fromHtml($content);

            if ($page === null || ! $page->isCommLink($this->commLinkId)) {
                Log::info('Comm-Link download skipped due to missing content markers.', [
                    'id' => $this->commLinkId,
                ]);

                return;
            }

            $content = $this->addPageContent($client, $page, $content);

            if ($content === null) {
                return;
            }
        }

        Storage::disk('comm_links')->put($this->filePath(), $content);
        $this->pruneStoredFiles();
    }

    /**
     * Put the page's content where the parsers expect it.
     *
     * Returns null if the page should not be stored.
     */
    private function addPageContent(RsiDownloadClient $client, PlatformClientPage $page, string $html): ?string
    {
        $response = null;
        $url = $page->contentUrl();
        $pageContent = $this->sanitizeContent($page->content() ?? '');

        if ($pageContent === '' && $url !== null) {
            try {
                $response = $client->base()->get($url);
            } catch (ConnectionException $e) {
                return $this->retryPageContent(['error' => $e->getMessage()]);
            }

            if ($response->serverError() || $response->tooManyRequests()) {
                return $this->retryPageContent(['status' => $response->status()]);
            }

            $pageContent = $response->successful() ? trim($this->sanitizeContent($response->body())) : '';
        }

        if ($pageContent !== '') {
            return Str::replaceLast('</body>', sprintf('<div id="layout-system">%s</div></body>', $pageContent), $html);
        }

        // The shell can be published before either the HTML or its address.
        if ($this->attempts() < $this->tries) {
            return $this->retryPageContent(['status' => $response?->status()]);
        }

        if (Storage::disk('comm_links')->exists((string) $this->commLinkId)) {
            Log::warning('Comm-Link page has no content, keeping the stored files.', ['id' => $this->commLinkId]);

            return null;
        }

        Log::warning('Comm-Link page has no content, storing its metadata only.', ['id' => $this->commLinkId]);

        return $html;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function retryPageContent(array $context): null
    {
        Log::warning('Comm-Link content download failed.', ['id' => $this->commLinkId, ...$context]);

        $this->release(300);

        return null;
    }

    private function buildUrl(): string
    {
        return rtrim((string) config('services.rsi_url'), '/').sprintf(self::COMM_LINK_PATH, $this->commLinkId);
    }

    private function sanitizeContent(string $content): string
    {
        return preg_replace(self::TOKEN_PATTERN, "'token' : ''", $content) ?? $content;
    }

    private function filePath(): string
    {
        $filename = Carbon::now()->format('Y-m-d_His');

        return sprintf('%d/%s.html', $this->commLinkId, $filename);
    }

    private function pruneStoredFiles(): void
    {
        $files = Storage::disk('comm_links')->files((string) $this->commLinkId);

        if (count($files) <= 2) {
            return;
        }

        sort($files);

        $filesToDelete = array_slice($files, 1, -1);

        Storage::disk('comm_links')->delete($filesToDelete);
    }
}

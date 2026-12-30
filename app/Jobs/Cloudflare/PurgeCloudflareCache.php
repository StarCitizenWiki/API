<?php

declare(strict_types=1);

namespace App\Jobs\Cloudflare;

use App\Services\Cloudflare\CloudflareCache;
use App\Support\Filters\FilterCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Collects the changes of an import into few purges. The lock is released before the purge starts,
 * so a change made during the purge queues another one.
 */
class PurgeCloudflareCache implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const int DELAY_SECONDS = 300;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public int $uniqueFor = 3600;

    /**
     * @param  list<string>  $tags
     */
    public function __construct(public readonly array $tags)
    {
        $this->delay(self::DELAY_SECONDS);
    }

    public function uniqueId(): string
    {
        return implode(',', $this->tags);
    }

    /**
     * The database already took the write, so the lock does not add another service that can fail.
     */
    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    public function handle(): void
    {
        FilterCache::bustTags($this->tags);
        CloudflareCache::purge($this->tags);
    }
}

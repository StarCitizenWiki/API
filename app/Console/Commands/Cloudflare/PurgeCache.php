<?php

declare(strict_types=1);

namespace App\Console\Commands\Cloudflare;

use App\Jobs\Cloudflare\PurgeCloudflareCache;
use App\Services\Cloudflare\CloudflareCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PurgeCache extends Command
{
    private const string PURGED_BUILD_KEY = 'cloudflare:purged-build';

    /**
     * @var string
     */
    protected $signature = 'cloudflare:purge
                            {tags?* : Cache tags without their scope, e.g. vehicles. Purges everything when omitted}
                            {--build= : Purge only if this build was not purged before, and queue a retry if the purge fails}';

    /**
     * @var string
     */
    protected $description = 'Purge API and web responses from the Cloudflare cache.';

    public function handle(): int
    {
        if (! CloudflareCache::canPurge()) {
            $this->info('Cloudflare purging is not configured.');

            return self::SUCCESS;
        }

        $build = $this->option('build');

        if (filled($build) && Cache::store('database')->get(self::PURGED_BUILD_KEY) === $build) {
            $this->info('This build was already purged.');

            return self::SUCCESS;
        }

        try {
            (new PurgeCloudflareCache($this->argument('tags') ?: ['*']))->handle();
        } catch (Throwable $exception) {
            $this->error("Cloudflare purge failed: {$exception->getMessage()}");

            if (blank($build)) {
                return self::FAILURE;
            }

            PurgeCloudflareCache::dispatch(['*']);
            $this->warn('Queued another purge.');
        }

        if (filled($build)) {
            Cache::store('database')->forever(self::PURGED_BUILD_KEY, $build);
        }

        $this->info('Done.');

        return self::SUCCESS;
    }
}

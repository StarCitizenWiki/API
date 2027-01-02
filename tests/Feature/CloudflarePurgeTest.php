<?php

declare(strict_types=1);

use App\Attributes\CacheTag;
use App\Jobs\Cloudflare\PurgeCloudflareCache;
use App\Models\Game\GameVersion;
use App\Models\StarCitizen\Stat;
use App\Providers\AppServiceProvider;
use App\Services\Cloudflare\CloudflareCache;
use App\Support\Filters\FilterCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;

function setCloudflareCredentials(): void
{
    config(['services.cloudflare' => ['zone_id' => 'zone-id', 'api_token' => 'token']]);
}

function configureCloudflarePurge(): void
{
    // Runs the pending migrations first, because some of them change data.
    DB::select('select 1');
    setCloudflareCredentials();
    (new AppServiceProvider(app()))->boot();
}

function createStat(): Stat
{
    return Stat::query()->create(['funds' => '1.00', 'fans' => 1, 'fleet' => 1]);
}

describe('purging changed data', function (): void {
    it('queues one delayed purge for many changes', function (): void {
        Queue::fake();
        configureCloudflarePurge();

        createStat();
        createStat();

        Queue::assertPushedTimes(PurgeCloudflareCache::class, 1);
        Queue::assertPushed(
            PurgeCloudflareCache::class,
            static fn (PurgeCloudflareCache $job): bool => $job->tags === ['stats'] && $job->delay === PurgeCloudflareCache::DELAY_SECONDS,
        );
    });

    it('does not purge when a save changes nothing', function (): void {
        $stat = createStat();
        Queue::fake();
        configureCloudflarePurge();

        $stat->update(['fans' => 1]);

        Queue::assertNothingPushed();
    });

    it('does not purge changes that were rolled back', function (): void {
        Queue::fake();
        configureCloudflarePurge();

        DB::beginTransaction();
        createStat();
        DB::rollBack();

        Queue::assertNothingPushed();
    });

    it('purges everything when the default version changes', function (): void {
        $version = GameVersion::factory()->create(['is_default' => false]);
        Queue::fake();
        configureCloudflarePurge();

        $version->update(['is_default' => true]);

        Queue::assertPushed(PurgeCloudflareCache::class, static fn (PurgeCloudflareCache $job): bool => $job->tags === ['*']);
    });

    it('does nothing without Cloudflare credentials', function (): void {
        Queue::fake();

        createStat();

        Queue::assertNothingPushed();
    });
});

it('clears computed filters and search results before the purge', function (): void {
    setCloudflareCredentials();
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
    $namespaces = [FilterCache::NAMESPACE_ITEMS, FilterCache::NAMESPACE_SEARCH, FilterCache::NAMESPACE_COMM_LINKS];
    $before = array_map(FilterCache::generation(...), $namespaces);

    (new PurgeCloudflareCache(['items']))->handle();

    $after = array_map(FilterCache::generation(...), $namespaces);
    expect($after[0])->not->toBe($before[0])
        ->and($after[1])->not->toBe($before[1])
        ->and($after[2])->toBe($before[2]);
});

it('caches longer when changed data is purged', function (): void {
    GameVersion::factory()->create(['is_default' => true]);
    setCloudflareCredentials();

    $this->get('/api/comm-links')->assertHeader('Cache-Control', 'max-age=3600, public, s-maxage=2592000');
    $this->get('/')->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=2592000');
});

it('only purges tags that a controller uses', function (): void {
    $used = collect(Route::getRoutes())
        ->map(static fn ($route): ?string => $route->getControllerClass())
        ->filter()
        ->unique()
        ->flatMap(static fn (string $class): array => Reflector::getClassAttribute($class, CacheTag::class)?->tags ?? [])
        ->unique();

    $purged = collect((new ReflectionClassConstant(CloudflareCache::class, 'TAGS_BY_TABLE_PREFIX'))->getValue())->flatten()->unique()->reject('*');

    expect($purged->diff($used)->all())->toBe([])
        ->and($used->diff($purged)->sort()->values()->all())->toBe(['openapi', 'pages']);
});

it('clears every computed value when everything is purged', function (): void {
    $filterCache = new ReflectionClass(FilterCache::class);
    $namespacesByTag = $filterCache->getConstant('NAMESPACES_BY_TAG');
    $namespaces = array_filter(
        $filterCache->getConstants(),
        static fn (string $name): bool => str_starts_with($name, 'NAMESPACE_'),
        ARRAY_FILTER_USE_KEY,
    );
    $purgedTags = collect((new ReflectionClassConstant(CloudflareCache::class, 'TAGS_BY_TABLE_PREFIX'))->getValue())->flatten();

    expect(array_diff($namespaces, array_merge(...array_values($namespacesByTag))))->toBe([])
        ->and(array_diff(array_keys($namespacesByTag), $purgedTags->all()))->toBe([]);
});

describe('cloudflare:purge', function (): void {
    it('purges a build once', function (): void {
        setCloudflareCredentials();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);

        $this->artisan('cloudflare:purge', ['--build' => 'build-1'])->assertSuccessful();
        $this->artisan('cloudflare:purge', ['--build' => 'build-1'])->assertSuccessful();
        Http::assertSentCount(1);

        $this->artisan('cloudflare:purge', ['--build' => 'build-2'])->assertSuccessful();
        Http::assertSentCount(2);
    });

    it('queues a retry when the purge of a build fails', function (): void {
        Queue::fake();
        setCloudflareCredentials();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false], 503)]);

        $this->artisan('cloudflare:purge', ['--build' => 'build-1'])->assertSuccessful();

        Queue::assertPushed(PurgeCloudflareCache::class, static fn (PurgeCloudflareCache $job): bool => $job->tags === ['*']);
    });

    it('fails when a manual purge fails', function (): void {
        setCloudflareCredentials();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false], 403)]);

        $this->artisan('cloudflare:purge', ['tags' => ['vehicles']])->assertFailed();
    });

    it('does nothing without credentials', function (): void {
        Http::fake();

        $this->artisan('cloudflare:purge')->assertSuccessful();

        Http::assertNothingSent();
    });
});

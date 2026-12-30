<?php

declare(strict_types=1);

use App\Models\Game\GameVersion;
use App\Models\Game\Item;
use App\Models\Game\ItemData;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

const API_CACHE_POLICY = 'max-age=3600, public, s-maxage=86400';
const WEB_CACHE_POLICY = 'max-age=0, public, s-maxage=86400';
const UNCACHED_POLICY = 'no-store, private';

function assertShared(TestResponse $response, string $policy): void
{
    $response->assertSuccessful()->assertHeader('Cache-Control', $policy);

    expect($response->headers->getCookies())->toBe([]);
}

function createSearchableItem(GameVersion $version): Item
{
    $item = Item::factory()->create();
    ItemData::factory()->for($item)->for($version, 'gameVersion')->create();

    return $item;
}

beforeEach(function (): void {
    $this->version = GameVersion::factory()->create([
        'code' => '4.7.0-LIVE.1',
        'is_default' => true,
    ]);
});

describe('shared responses', function (): void {
    it('lets Cloudflare keep api responses longer than browsers', function (string $path): void {
        assertShared($this->get($path), API_CACHE_POLICY);
    })->with([
        '/api/vehicles',
        '/api/v2/vehicles',
        '/api/comm-links',
        '/api/game-versions',
        '/api/search?filter[query]=carrack',
        '/api/openapi',
        '/api/v2/openapi',
        '/api/v3/openapi',
    ]);

    it('shares guest pages without cookies and makes browsers revalidate', function (string $path): void {
        assertShared($this->get($path), WEB_CACHE_POLICY);
    })->with([
        '/',
        '/developers',
        '/vehicles',
        '/vehicles?version=4.7.0-LIVE.1',
        '/tools/route-planner',
    ]);

    it('ignores the session cookie on api routes', function (): void {
        $response = $this->withCookie(config('session.cookie'), 'session-id')->get('/api/vehicles');

        assertShared($response, API_CACHE_POLICY);
    });

    it('does not share the rate limit of one client', function (): void {
        $response = $this->get('/api/search?filter[query]=carrack');

        assertShared($response, API_CACHE_POLICY);
        $response->assertHeaderMissing('X-RateLimit-Remaining')->assertHeaderMissing('X-RateLimit-Limit');
    });

    it('keeps a policy set by the controller and drops the cookies', function (): void {
        assertShared($this->get('/.well-known/api-catalog'), 'max-age=3600, public');
    });
});

it('shares search redirects without cookies and purges them with the data', function (string $prefix, string $policy, string $tag): void {
    $item = createSearchableItem($this->version);

    $response = $this->get("{$prefix}/{$item->uuid}");

    $response->assertStatus(302)->assertHeader('Cache-Control', $policy);
    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Tag'))->toContain($tag);
})->with([
    'web' => ['/search', WEB_CACHE_POLICY, 'web-items'],
    'api' => ['/api/search', API_CACHE_POLICY, 'api-items'],
]);

describe('responses that are never stored', function (): void {
    it('does not store pages for a visitor with a session', function (): void {
        $response = $this->withCookie(config('session.cookie'), 'session-id')->get('/vehicles');

        $response->assertSuccessful()->assertHeader('Cache-Control', UNCACHED_POLICY);
        expect($response->headers->getCookies())->not->toBe([]);
    });

    it('does not store pages for a logged in user', function (string $path): void {
        $this->actingAs(User::factory()->create())
            ->get($path)
            ->assertSuccessful()
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    })->with(['/', '/vehicles', '/comm-links', '/profile']);

    it('keeps the session cookie on the login page', function (): void {
        $response = $this->get('/login');

        $response->assertSuccessful()
            ->assertHeader('Cache-Control', UNCACHED_POLICY)
            ->assertCookie(config('session.cookie'));
    });

    it('does not store errors', function (string $path, int $status): void {
        $this->get($path)
            ->assertStatus($status)
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    })->with([
        'api record that does not exist' => ['/api/vehicles/not-imported-yet', 404],
        'web record that does not exist' => ['/vehicles/not-imported-yet', 404],
        'unmatched web path' => ['/definitely-not-a-route', 404],
        'search without a match' => ['/search/2a8a3554-b2f2-489d-a50c-5adff46cbf1b', 404],
        'validation error' => ['/api/items?version=not-a-version', 422],
    ]);

    it('does not store pages that render although their data failed to load', function (string $path, string $table): void {
        DB::connection()->beforeExecuting(static function (string $query) use ($table): void {
            if (str_contains($query, "from \"{$table}\"")) {
                throw new RuntimeException('Database unavailable');
            }
        });

        $this->get($path)
            ->assertSuccessful()
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    })->with([
        'layout data' => ['/developers', 'game_versions'],
        'page data' => ['/stats', 'stats'],
    ]);

    it('does not store rate limited responses', function (string $path): void {
        RateLimiter::increment(md5('search'.'127.0.0.1'), amount: 60);

        $this->get($path)
            ->assertStatus(429)
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    })->with(['/api/search?filter[query]=carrack', '/search/carrack']);

    it('does not store a search redirect for a visitor with a session', function (): void {
        $item = createSearchableItem($this->version);

        $this->withCookie(config('session.cookie'), 'session-id')
            ->get("/search/{$item->uuid}")
            ->assertStatus(302)
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    });

    it('keeps the session of a guest who is sent to the login page', function (): void {
        $url = route('web.comm-links.images.similar', ['image' => 1]);

        $this->get($url)
            ->assertRedirectToRoute('login')
            ->assertHeader('Cache-Control', UNCACHED_POLICY)
            ->assertCookie(config('session.cookie'))
            ->assertSessionHas('url.intended', $url);
    });

    it('does not store untagged responses', function (string $path, int $status): void {
        $this->get($path)
            ->assertStatus($status)
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    })->with([
        'health check' => ['/up', 200],
        'legacy api redirect' => ['/api/v2/items', 308],
        'legacy web redirect' => ['/rsi/comm-links', 301],
        'random images' => ['/api/comm-link-images/random', 200],
    ]);

    it('lets the browser return to a page that a form rendered', function (): void {
        $this->postJson('/api/vehicles/search', ['query' => 'carrack'])
            ->assertSuccessful()
            ->assertHeader('Cache-Control', 'no-cache, private');
    });

    it('does not store a response to a request with a body', function (): void {
        $this->call('GET', '/api/vehicles', server: ['CONTENT_TYPE' => 'application/json'], content: '{"filter":{"name":"none"}}')
            ->assertSuccessful()
            ->assertHeader('Cache-Control', UNCACHED_POLICY);
    });

    it('keeps the session of a guest who opens a link to another version', function (): void {
        $version = GameVersion::factory()->create(['code' => '4.8.0-PTU.1', 'is_default' => false]);

        $this->get("/vehicles?version={$version->code}")
            ->assertSuccessful()
            ->assertHeader('Cache-Control', UNCACHED_POLICY)
            ->assertCookie(config('session.cookie'));
    });
});

it('accepts the forms of a shared guest page from a browser without Sec-Fetch-Site', function (string $url, int $status): void {
    // Laravel does not check CSRF tokens in the testing environment.
    $this->app->detectEnvironment(static fn (): string => 'local');

    expect($this->post($url)->status())->toBe($status);
})->with([
    'version selector' => ['/game-version', 302],
    'reverse image search' => ['/comm-links/images/reverse-search', 302],
    'other forms' => ['/logout', 419],
]);

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Attributes\CacheRedirects;
use App\Attributes\CacheTag;
use App\Models\Game\GameVersion;
use App\Services\Cloudflare\CloudflareCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Reflector;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

readonly class AddCloudflareCacheTags
{
    /**
     * Set on the request when a page still renders although some of its data failed to load.
     */
    public const string INCOMPLETE_PAGE = 'cache_incomplete_page';

    private const int EDGE_SECONDS = 86400;

    /**
     * Applies when the app purges changed data. It only limits how long a missed purge lasts.
     */
    private const int EDGE_SECONDS_WITH_PURGE = 2592000;

    /**
     * A purge clears Cloudflare but not browsers, so the browser lifetimes stay short.
     */
    private const int API_BROWSER_SECONDS = 3600;

    /**
     * Browsers revalidate pages because the layout changes after login or a version switch.
     */
    private const int WEB_BROWSER_SECONDS = 0;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodSafe()) {
            return $response;
        }

        $controller = $request->route()?->getController();

        if ($controller === null) {
            return $response;
        }

        $attributes = (new ReflectionClass($controller))->getAttributes(CacheTag::class);

        if ($attributes === []) {
            return $response;
        }

        if ($request->attributes->get('session_game_version') !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $cacheTag = $attributes[0]->newInstance();
        $scope = $request->is('api/*') ? 'api' : 'web';

        $tags = [$scope, ...array_map(
            static fn (string $tag): string => "{$scope}-{$tag}",
            $cacheTag->tags,
        )];

        $versionTag = $this->resolveVersionTag($request, $scope);

        if ($versionTag !== null) {
            $tags[] = $versionTag;
        }

        $response->headers->set('Cache-Tag', implode(', ', $tags));

        $isCacheableStatus = $response->isSuccessful()
            || ($response->isRedirect() && Reflector::getClassAttribute($controller, CacheRedirects::class) !== null);

        // Laravel reads input from a request body, but Cloudflare's cache key contains only the URL.
        $dependsOnlyOnUrl = $request->getContent() === '';

        $isStorable = $isCacheableStatus
            && $dependsOnlyOnUrl
            && $this->isGuestRequest($request)
            && ! $response->headers->hasCacheControlDirective('no-store')
            && $request->attributes->get(self::INCOMPLETE_PAGE) !== true;

        if ($isStorable) {
            $response->headers->set('Cache-Control', sprintf(
                'public, max-age=%d, s-maxage=%d',
                $scope === 'api' ? self::API_BROWSER_SECONDS : self::WEB_BROWSER_SECONDS,
                CloudflareCache::canPurge() ? self::EDGE_SECONDS_WITH_PURGE : self::EDGE_SECONDS,
            ));
        }

        return $response;
    }

    /**
     * API routes have no session. Web pages contain the login state and CSRF token of the visitor's session.
     * A version from the URL is kept in the session for the next pages, so that visitor needs the cookie.
     */
    private function isGuestRequest(Request $request): bool
    {
        if (! $request->hasSession()) {
            return true;
        }

        return ! $request->cookies->has(config('session.cookie'))
            && ! $request->session()->has('game_version_code')
            && $request->user() === null;
    }

    private function resolveVersionTag(Request $request, string $scope): ?string
    {
        $gameVersion = $request->attributes->get('game_version');

        if (! ($gameVersion instanceof GameVersion)) {
            return null;
        }

        if ($gameVersion->is_default) {
            return "{$scope}-default";
        }

        $patch = GameVersion::patchFamily($gameVersion->code);

        if ($patch === null) {
            return null;
        }

        return "{$scope}-v{$patch}";
    }
}

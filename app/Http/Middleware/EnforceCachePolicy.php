<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes every response state its cache policy. Responses not marked public are never shared, and public ones
 * carry nothing about one client. Cloudflare also does not cache a response that sets a cookie when it
 * respects the origin headers.
 */
class EnforceCachePolicy
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->headers->hasCacheControlDirective('public')) {
            $response->headers->remove('Set-Cookie');
            $response->headers->remove('X-RateLimit-Limit');
            $response->headers->remove('X-RateLimit-Remaining');
        } elseif ($request->isMethod('POST') && $response->isSuccessful()) {
            // With no-store, the browser could not return to a result page that a form rendered.
            $response->headers->set('Cache-Control', 'no-cache, private');
        } else {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}

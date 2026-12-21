<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Http\ResponseHeaders;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells Craft Cloud's CDN how long it may cache a response, with `CDN-Cache-Control` (RFC 9213).
 *
 * On the way in, it queues Cloud's default lifetime with `ResponseHeaders::cacheControl(default: true)`, which Craft
 * applies on its routes to successful responses that set no `Cache-Control` or `Expires` of their own, and not to
 * `Authorization` requests. Craft then caps the lifetime at the earliest collected expiry.
 *
 * On the way out, the lifetime comes from a `CDN-Cache-Control` header the page set itself, capped the same way, or
 * else from the response's `s-maxage`, `max-age` or `Expires`. Responses that {@see ResponseCacheability::isCacheable()}
 * rejects, or that have no lifetime, get `no-store`, so the CDN doesn't fall back to a public `Cache-Control` meant for
 * browsers. Other unsuccessful responses get no header.
 */
readonly class SendCdnCacheControl
{
    private const string HEADER = 'CDN-Cache-Control';

    private const array RESTRICTIONS = ['no-store', 'no-cache', 'private'];

    private const array DIRECTIVES = ['stale-while-revalidate', 'stale-if-error'];

    public function __construct(
        private ResponseCacheability $cacheability,
        private ResponseHeaders $headers,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $this->headers->cacheControl(default: true)
            ->setPublic()
            ->setSharedMaxAge((int) config('cloud.static_cache.max_age'))
            ->setStaleWhileRevalidate((int) config('cloud.static_cache.stale_while_revalidate'));

        $response = $next($request);

        if (! $response instanceof Response) {
            return $response;
        }

        $policy = $this->policy($response);

        if ($policy === null || ! $this->cacheability->isCacheable($policy)) {
            $response->headers->set(self::HEADER, 'no-store');
        } elseif ($response->isSuccessful()) {
            $response->headers->set(self::HEADER, $this->directives($policy));
        }

        return $response;
    }

    /**
     * The response as the CDN would store it, or null if it may not store it: a copy with the page's own
     * `CDN-Cache-Control` as its `Cache-Control`, or the response itself if it has a lifetime.
     */
    private function policy(Response $response): ?Response
    {
        // Symfony reports `no-cache, private` for responses without a policy. Adding `public` to a copy leaves only the
        // directives the response set itself.
        $explicit = clone $response->headers;
        $explicit->addCacheControlDirective('public');

        if (array_any(self::RESTRICTIONS, $explicit->hasCacheControlDirective(...))) {
            return null;
        }

        $own = $response->headers->get(self::HEADER);

        if ($own === null) {
            return $response->getMaxAge() === null ? null : $response;
        }

        // It's for shared caches, so Symfony's `private` default doesn't apply.
        $directives = new HeaderBag(['Cache-Control' => $own]);

        if (! $directives->hasCacheControlDirective('private')) {
            $directives->addCacheControlDirective('public');
        }

        $policy = clone $response;
        $policy->headers->set('Cache-Control', $directives->get('Cache-Control'));

        return $policy;
    }

    private function directives(Response $policy): string
    {
        $maxAge = (int) $policy->getMaxAge();
        $expiry = $this->cacheability->getExpiryDate();

        // Craft caps `Cache-Control`, but not a `CDN-Cache-Control` header the page set itself.
        if ($expiry !== null) {
            $maxAge = min($maxAge, $expiry->getTimestamp() - now()->getTimestamp());
        }

        $directives = new HeaderBag;
        $directives->addCacheControlDirective('public');
        $directives->addCacheControlDirective('max-age', (string) max(0, $maxAge));

        foreach (self::DIRECTIVES as $directive) {
            $value = $policy->headers->getCacheControlDirective($directive);

            if ($value !== null) {
                $directives->addCacheControlDirective($directive, (string) $value);
            }
        }

        return (string) $directives->get('Cache-Control');
    }
}

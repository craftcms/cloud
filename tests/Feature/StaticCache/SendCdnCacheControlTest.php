<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config(['cloud.environment_id' => '12345678-abcd', 'cloud.signing_key' => 'test-key']);
    $this->registerCloud(onCloud: true);
    Carbon::setTestNow('2026-12-15 12:00:00 UTC');

    // Serves `/page` with the given response, after expiring the page's dependencies, if asked to.
    $this->page = function (Closure $response, ?int $expiry = null): void {
        Route::middleware([AddQueuedCookiesToResponse::class, CollectCacheDependencies::class, SetHeaders::class])
            ->match(['GET', 'HEAD', 'POST'], '/page', function () use ($response, $expiry) {
                if ($expiry !== null) {
                    CacheDependencyCollector::addExpiryDate(now()->addSeconds($expiry));
                }

                return $response(new Response('page'));
            });
    };
});

afterEach(fn () => Carbon::setTestNow());

it('gives pages without a policy Cloud’s default, capped at the earliest expiry', function (?int $expiry) {
    ($this->page)(fn (Response $r) => $r, $expiry);

    $this->get('/page')
        ->assertHeader('CDN-Cache-Control', 'max-age='.($expiry ?? 31_536_000).', public, stale-while-revalidate=3600');
})->with([null, 90]);

it('uses the configured default', function () {
    config(['cloud.static_cache' => ['max_age' => 456, 'stale_while_revalidate' => 19]]);
    ($this->page)(fn (Response $r) => $r);

    $this->get('/page')->assertHeader('CDN-Cache-Control', 'max-age=456, public, stale-while-revalidate=19');
});

it('uses the page’s own lifetime, capped at the earliest expiry', function (Closure $response, ?int $expiry, string $expected) {
    ($this->page)($response, $expiry);

    $this->get('/page')->assertHeader('CDN-Cache-Control', $expected);
})->with([
    'max-age' => [fn () => new Response('page', headers: ['Cache-Control' => 'public, max-age=600']), 900, 'max-age=600, public'],
    'max-age capped' => [fn () => new Response('page', headers: ['Cache-Control' => 'public, max-age=600']), 90, 'max-age=90, public'],
    's-maxage' => [
        fn () => new Response('page', headers: ['Cache-Control' => 'public, max-age=60, s-maxage=600, stale-if-error=30']),
        null,
        'max-age=600, public, stale-if-error=30',
    ],
    'own CDN-Cache-Control' => [fn () => new Response('page', headers: ['CDN-Cache-Control' => 'max-age=600']), null, 'max-age=600, public'],
    'own CDN-Cache-Control capped' => [fn () => new Response('page', headers: ['CDN-Cache-Control' => 'max-age=600']), 90, 'max-age=90, public'],
]);

it('sends no-store for responses the CDN mustn’t store', function (Closure $policy) {
    ($this->page)(function (Response $r) use ($policy) {
        $r->headers->set('CDN-Cache-Control', 'public, max-age=600');
        $policy($r);

        return $r;
    });

    $this->get('/page')->assertHeader('CDN-Cache-Control', 'no-store');
})->with([
    // The CDN mustn't fall back to the `Cache-Control` the page sent browsers.
    'own no-store' => fn (Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'no-store'),
    'own private' => fn (Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'private'),
    'no-store' => fn (Response $r) => $r->headers->set('Cache-Control', 'public, no-store, max-age=60'),
    'no-cache' => fn (Response $r) => $r->headers->set('Cache-Control', 'public, no-cache, max-age=60'),
    'private' => fn (Response $r) => $r->setPrivate()->setMaxAge(60),
    'Set-Cookie' => fn (Response $r) => $r->headers->setCookie(new Cookie('preference', 'dark')),
    'queued cookie' => fn () => cookie()->queue('preference', 'dark'),
    'expireNow() dependency' => fn () => CacheDependencyCollector::expireNow(),
]);

it('doesn’t give the default to Authorization requests or routes outside Craft’s', function (array $middleware, array $headers) {
    Route::middleware($middleware)->get('/page', fn () => response('page'));

    $this->get('/page', $headers)->assertHeader('CDN-Cache-Control', 'no-store');
})->with([
    'Authorization' => [[CollectCacheDependencies::class, SetHeaders::class], ['Authorization' => 'Bearer x']],
    'no SetHeaders' => [[CollectCacheDependencies::class], []],
]);

it('keeps the lifetime a route outside Craft’s sets itself', function () {
    Route::get('/feed', fn () => response('feed')->setPublic()->setMaxAge(60));

    $this->get('/feed')->assertHeader('CDN-Cache-Control', 'max-age=60, public');
});

it('sends no-store for unsafe methods and error pages without a lifetime', function (string $method, int $status, ?string $expected) {
    ($this->page)(fn (Response $r) => $r->setStatusCode($status));

    expect($this->call($method, '/page')->headers->get('CDN-Cache-Control'))->toBe($expected);
})->with([['POST', 200, 'no-store'], ['GET', 404, 'no-store']]);

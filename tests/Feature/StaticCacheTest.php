<?php

declare(strict_types=1);

use CraftCms\Cloud\Console\StaticCacheCommand;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\CacheInvalidator;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\HttpCache\Http\Middleware\SendTagHeader;
use HttpMessageSignatures\Algorithm\HmacSha256;
use HttpMessageSignatures\Verifier;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'cloud' => ['environment_id' => '12345678-abcd', 'signing_key' => 'test-key'],
    ]);
    $this->router = $this->app->make(Router::class);
    $this->kernel = $this->app->make(KernelContract::class);
    $this->kernel->setGlobalMiddleware([SendTagHeader::class]);
    $this->router->middlewareGroup('web', [EncryptCookies::class, AddQueuedCookiesToResponse::class]);
    $this->router->middlewareGroup('craft', [CollectCacheDependencies::class, SetHeaders::class]);
    $this->router->middlewareGroup('craft.web', []);
    $this->registerCloud(onCloud: true);
    Carbon::setTestNow('2026-11-10 12:00:00 UTC');

    // Runs a site request through the global middleware, then the route's, as Laravel's kernel and router do.
    $this->respond = function (Closure $handler, ?Request $request = null): Response {
        $this->app->forgetScopedInstances();
        $request ??= Request::create('/news');
        $this->app->instance('request', $request);
        $route = $this->router->get('/news', $handler)->middleware(['web', 'craft', 'craft.web']);
        $request->setRouteResolver(fn () => $route);

        return new Pipeline($this->app)
            ->send($request)
            ->through([...$this->kernel->getGlobalMiddleware(), ...$this->router->gatherRouteMiddleware($route)])
            ->then(fn () => $handler());
    };

    $this->expire = fn (int $seconds) => CacheDependencyCollector::addExpiryDate(now()->addSeconds($seconds));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function entry(string $uri, bool $homepage = false, bool $draft = false): Entry
{
    $entry = test()->createStub(Entry::class);
    $entry->id = 42;
    $entry->uri = $uri;
    $entry->method('getIsHomepage')->willReturn($homepage);
    $entry->method('getIsDraft')->willReturn($draft);
    $entry->method('getUrl')->willReturn('https://example.com/'.($homepage ? '' : $uri));

    return $entry;
}

function purges(): array
{
    $payloads = [];

    Http::assertSent(function (ClientRequest $request) use (&$payloads): bool {
        $payloads[] = [$request->url(), $request->data()];

        return true;
    });

    return $payloads;
}

it('skips the CDN default when a dependency expires during rendering', function (): void {
    $response = ($this->respond)(function (): Response {
        CacheDependencyCollector::noCache();

        return new Response('page');
    });

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->get('CDN-Cache-Control'))->toBe('no-store');
});

it('gives pages without a cache policy Cloud’s default, capped at element expiry', function (?int $expiry): void {
    $response = ($this->respond)(function () use ($expiry): Response {
        if ($expiry !== null) {
            ($this->expire)($expiry);
        }

        return new Response('page');
    });

    expect($response->headers->get('CDN-Cache-Control'))
        ->toBe('max-age='.($expiry ?? 31_536_000).', public, stale-while-revalidate=3600')
        ->and($response->headers->get('Cache-Control'))
        ->toBe('no-cache, private');
})->with([null, 90]);

it('uses configured defaults', function (): void {
    config()->set('cloud.static_cache_duration', 456);
    config()->set('cloud.static_cache_stale_while_revalidate_duration', 19);

    $response = ($this->respond)(fn () => new Response('page'), Request::create('/news', 'HEAD'));

    expect($response->headers->get('CDN-Cache-Control'))->toBe('max-age=456, public, stale-while-revalidate=19');
});

it('copies the page’s own lifetime, preferring s-maxage, after Craft caps it at element expiry', function (
    Closure $policy,
    ?int $expiry,
    string $expected,
): void {
    $response = ($this->respond)(function () use ($policy, $expiry): Response {
        if ($expiry !== null) {
            ($this->expire)($expiry);
        }

        $response = new Response('page');
        $policy($this->app, $response);

        return $response;
    });

    expect($response->headers->get('CDN-Cache-Control'))->toBe($expected);
})->with([
    'setCache()' => [fn ($app) => $app->make(ResponseHeaders::class)->setCache(600), 900, 'max-age=600, public'],
    'setCache() capped' => [fn ($app) => $app->make(ResponseHeaders::class)->setCache(600), 90, 'max-age=90, public'],
    's-maxage' => [
        fn ($app, Response $r) => $r->headers->set(
            'Cache-Control',
            'public, max-age=60, s-maxage=600, stale-if-error=30',
        ),
        null,
        'max-age=600, public, stale-if-error=30',
    ],
    's-maxage capped' => [
        fn ($app, Response $r) => $r->setPublic()->setMaxAge(60)->setSharedMaxAge(600),
        90,
        'max-age=90, public',
    ],
    'expires' => [
        // Symfony works out the response's age from the real clock, not Carbon's.
        function ($app, Response $r): void {
            $now = new DateTimeImmutable;
            $r->setPublic()->setDate($now)->setExpires($now->modify('+5 minutes'));
        },
        null,
        'max-age=300, public',
    ],
]);

it('uses a CDN-Cache-Control header the page set, capped at element expiry', function (?int $expiry, string $expected): void {
    $response = ($this->respond)(function () use ($expiry): Response {
        if ($expiry !== null) {
            ($this->expire)($expiry);
        }

        return new Response('page', headers: ['CDN-Cache-Control' => 'max-age=600']);
    });

    expect($response->headers->get('CDN-Cache-Control'))->toBe($expected);
})->with([[null, 'max-age=600, public'], [90, 'max-age=90, public']]);

it('sends CDN-Cache-Control: no-store for responses a cache mustn’t store', function (Closure $policy): void {
    $response = ($this->respond)(function () use ($policy): Response {
        // A CDN header the page set is replaced too.
        $response = new Response('page', headers: ['CDN-Cache-Control' => 'public, max-age=600']);
        $policy($this->app, $response);

        return $response;
    });

    expect($response->headers->get('CDN-Cache-Control'))->toBe('no-store');
})->with([
    // The CDN mustn't fall back to the `Cache-Control` the page sent browsers.
    'CDN-Cache-Control: no-store' => fn ($app, Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'no-store'),
    'CDN-Cache-Control: private' => fn ($app, Response $r) => $r->setPublic()->setMaxAge(600)->headers->set('CDN-Cache-Control', 'private'),
    'noCache()' => fn ($app) => $app->make(ResponseHeaders::class)->noCache(),
    'no-store' => fn ($app, Response $r) => $r->headers->set('Cache-Control', 'public, no-store, max-age=60'),
    'no-cache' => fn ($app, Response $r) => $r->headers->set('Cache-Control', 'public, no-cache, max-age=60'),
    'private' => fn ($app, Response $r) => $r->setPrivate()->setMaxAge(60),
    'Set-Cookie' => fn ($app, Response $r) => $r->headers->setCookie(new Cookie('preference', 'dark')),
    'queued cookie' => fn ($app) => $app->make('cookie')->queue('preference', 'dark'),
    'Set-Cookie with a lifetime' => function ($app, Response $r): void {
        $app->make(ResponseHeaders::class)->setCache(600);
        $r->headers->setCookie(new Cookie('preference', 'dark'));
    },
]);

it('doesn’t give action responses or responses to Authorization requests the default', function (Closure $request): void {
    $response = ($this->respond)(fn () => new Response('page'), $request());

    expect($response->headers->get('CDN-Cache-Control'))->toBe('no-store');
})->with([
    'Authorization' => fn () => Request::create('/news', server: ['HTTP_AUTHORIZATION' => 'Bearer x']),
    'action' => fn () => Request::create('/news', parameters: ['action' => 'users/session-info']),
]);

it('keeps the lifetime an action response sets itself', function (): void {
    $request = Request::create('/news', parameters: ['action' => 'users/session-info']);

    $response = ($this->respond)(fn () => new Response('page')
        ->setPublic()
        ->setMaxAge(60), $request);

    expect($response->headers->get('CDN-Cache-Control'))->toBe('max-age=60, public');
});

it('doesn’t cache or tag unsafe methods and error responses', function (string $method, int $status, ?string $expected): void {
    $response = ($this->respond)(
        function () use ($status): Response {
            CacheDependencyCollector::addTags(['element::1']);

            return new Response('page', $status);
        },
        Request::create('/news', $method),
    );

    expect($response->headers->get('CDN-Cache-Control'))
        ->toBe($expected)
        ->and($response->headers->has('Cache-Tag'))
        ->toBeFalse();
})->with([['POST', 200, 'no-store'], ['GET', 404, null]]);

it('hashes tags the same way in the Cache-Tag header and in purges', function (): void {
    Http::fake();

    $response = ($this->respond)(function (): Response {
        CacheDependencyCollector::addTags(['element::42', 'custom tag']);

        return new Response('page');
    });

    CacheInvalidator::invalidateTags(['element::42', 'custom tag']);
    $this->app->terminate();

    // Short environment ID plus the CRC32 of each tag.
    $hashed = ['12345678fe708f7a', sprintf('12345678%x', crc32('custom tag'))];
    expect(explode(',', $response->headers->get('Cache-Tag')))
        ->toEqualCanonicalizing($hashed)
        ->and(purges())
        ->toBe([['https://gateway.craft.cloud/api/12345678-abcd/cache/purge', ['tags' => [...$hashed, '12345678-abcd:overflow']]]]);
});

it('bounds the Cache-Tag header by count and bytes with the overflow tag', function (int $count): void {
    $response = ($this->respond)(function () use ($count): Response {
        CacheDependencyCollector::addTags(array_map(strval(...), range(1, $count)));

        return new Response('page');
    });
    $tags = explode(',', $response->headers->get('Cache-Tag'));

    expect($tags[0])
        ->toBe('12345678-abcd:overflow')
        ->and(count($tags))
        ->toBeLessThanOrEqual(1000)
        ->and(strlen($response->headers->get('Cache-Tag')))
        ->toBeLessThanOrEqual(16_384);
})->with([1001, 2000]);

it('batches invalidations and URL purges into one signed gateway request', function (): void {
    Http::fake(['*' => Http::response('', 204)]);

    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    $this->app->make(ElementCaches::class)->invalidateAll();
    Event::dispatch(new ElementSaved(entry('news/hello/')));
    Event::dispatch(new ElementSaved(entry('__home__', homepage: true)));
    Event::dispatch(new ElementDeleted(entry('news/gone')));
    Event::dispatch(new ElementSaved(entry('news/draft', draft: true)));
    Event::dispatch(new CacheTagsInvalidated(['draft'], entry('news/draft', draft: true)));
    Http::assertNothingSent();

    $this->app->terminate();

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request): bool {
        expect($request->url())
            ->toBe('https://gateway.craft.cloud/api/12345678-abcd/cache/purge')
            ->and($request->data())
            ->toBe([
                'tags' => [
                    '12345678fe708f7a',
                    '1234567841405e39',
                    '12345678-abcd:overflow',
                    '12345678-abcd:uri:/news/hello',
                    '12345678-abcd:uri:/',
                    '12345678-abcd:uri:/news/gone',
                ],
                'fetchUrls' => ['https://example.com/news/hello/', 'https://example.com/'],
            ])
            ->and(new Verifier(new HmacSha256('test-key'))->verify($request->toPsrRequest()))
            ->toBeTrue();

        return true;
    });
});

it('soft purges tags when the client is configured to', function (): void {
    config()->set('http-cache.clients.cloud', ['soft_purge' => true]);
    Http::fake();

    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    Event::dispatch(new ElementDeleted(entry('news/gone')));
    $this->app->terminate();

    expect(purges())->toEqualCanonicalizing([
        ['https://gateway.craft.cloud/api/12345678-abcd/cache/invalidate', ['tags' => ['12345678fe708f7a', '12345678-abcd:overflow']]],
        ['https://gateway.craft.cloud/api/12345678-abcd/cache/purge', ['tags' => ['12345678-abcd:uri:/news/gone']]],
    ]);
});

it('doesn’t fail element saves without an environment ID', function (): void {
    config()->set('cloud.environment_id', null);
    Http::fake();

    Event::dispatch(new ElementSaved(entry('news/hello')));

    Http::assertNothingSent();
});

it('purges after each queue job', function (): void {
    Http::fake();

    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    $job = test()->createStub(Job::class);
    $job->method('payload')->willReturn([]);
    Event::dispatch(new JobProcessed('sync', $job));
    $this->app->terminate();

    Http::assertSentCount(1);
});

it('reports gateway failures without failing termination', function (): void {
    $handler = new TestHandler;
    $logger = new Logger('test', [$handler]);
    $this->app->instance('log', $logger);
    $this->app->instance(LoggerInterface::class, $logger);
    $this->app->singleton(
        ExceptionHandler::class,
        Handler::class,
    );
    Facade::clearResolvedInstance('log');
    Http::fake(['*' => Http::response('', 500)]);

    Event::dispatch(new CacheTagsInvalidated(['element']));
    $this->app->terminate();

    expect($handler->hasErrorThatContains('status code 500'))->toBeTrue();
    Http::assertSentCount(1);
});

it('adds a Clear Caches option that purges pages, assets and transforms', function (): void {
    Http::fake();
    $option = collect(ClearCaches::cacheOptions())->firstWhere('key', 'craft-cloud-static-cache');

    $option['action']();

    Http::assertSent(
        fn (ClientRequest $request): bool => $request->data() === [
            'tags' => ['12345678-abcd:uri', '12345678-abcd:cdn', '12345678-abcd:rasterize'],
        ],
    );
});

it('purges from the console', function (string $command, array $arguments, array $payload): void {
    Http::fake();
    $instance = collect(StaticCacheCommand::all())->first(fn (StaticCacheCommand $c) => $c->getName() === $command);
    $instance->setLaravel($this->app);

    expect($instance->run(new ArrayInput($arguments), new BufferedOutput))->toBe(0);
    Http::assertSent(fn (ClientRequest $request): bool => $request->data() === $payload);
})->with([
    [
        'cloud:static-cache:purge-all',
        [],
        ['tags' => ['12345678-abcd:uri', '12345678-abcd:cdn', '12345678-abcd:rasterize']],
    ],
    ['cloud:static-cache:purge-cdn', [], ['tags' => ['12345678-abcd:cdn', '12345678-abcd:rasterize']]],
    ['cloud:static-cache:purge-origin', [], ['tags' => ['12345678-abcd:uri']]],
    [
        'cloud:static-cache:purge-tags',
        ['tags' => ['a b', 'c']],
        ['tags' => [
            sprintf('12345678%x', crc32('a b')),
            sprintf('12345678%x', crc32('c')),
            '12345678-abcd:overflow',
        ]],
    ],
    ['cloud:static-cache:purge-prefixes', ['prefixes' => ['example.com/blog']], ['prefixes' => ['example.com/blog']]],
]);

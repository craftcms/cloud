<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\CollectCacheDependencies;
use CraftCms\Cms\Support\Facades\CacheDependencyCollector;
use CraftCms\Cms\Support\Facades\CacheInvalidator;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use HttpMessageSignatures\Algorithm\HmacSha256;
use HttpMessageSignatures\Verifier;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

const GATEWAY = 'https://gateway.craft.cloud/api/12345678-abcd/cache/';

beforeEach(function () {
    config(['cloud.environment_id' => '12345678-abcd', 'cloud.signing_key' => 'test-key']);
    $this->registerCloud(onCloud: true);
});

function entry(string $uri, bool $draft = false): Entry
{
    $entry = test()->createStub(Entry::class);
    $entry->id = 42;
    $entry->uri = $uri;
    $entry->method('getIsDraft')->willReturn($draft);
    $entry->method('getUrl')->willReturn("https://example.com/{$uri}");

    return $entry;
}

/**
 * @return list<array{string, array<string, mixed>}>
 */
function purges(): array
{
    return Http::recorded()->map(fn (array $pair): array => [$pair[0]->url(), $pair[0]->data()])->values()->all();
}

it('hashes tags the same way in the Cache-Tag header and in purges, and purges the overflow tag', function () {
    Http::fake();
    Route::middleware(CollectCacheDependencies::class)->get('/page', function () {
        CacheDependencyCollector::addTags(['element::42', 'custom tag']);

        return response('page');
    });

    $header = $this->get('/page')->headers->get('Cache-Tag');
    CacheInvalidator::invalidateTags(['element::42', 'custom tag']);
    $this->app->terminate();

    $hashed = ['12345678fe708f7a', sprintf('12345678%x', crc32('custom tag'))];
    expect(explode(',', (string) $header))->toEqualCanonicalizing($hashed)
        ->and(purges())->toBe([[GATEWAY.'purge', ['tags' => [...$hashed, '12345678-abcd:overflow']]]]);
});

it('bounds the Cache-Tag header by count and bytes, starting with the overflow tag', function (int $count) {
    Http::fake();
    Route::middleware(CollectCacheDependencies::class)->get('/page', function () use ($count) {
        CacheDependencyCollector::addTags(array_map(strval(...), range(1, $count)));

        return response('page');
    });

    $header = (string) $this->get('/page')->headers->get('Cache-Tag');
    $tags = explode(',', $header);

    expect($tags[0])->toBe('12345678-abcd:overflow')
        ->and(count($tags))->toBeLessThanOrEqual(1000)
        ->and(strlen($header))->toBeLessThanOrEqual(16_384);
})->with([1001, 2000]);

it('batches tag purges and refreshes of saved pages into one signed request', function () {
    Http::fake();
    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    Event::dispatch(new ElementSaved(entry('news/hello')));
    Event::dispatch(new ElementSaved(entry('news/draft', draft: true)));
    Http::assertNothingSent();

    $this->app->terminate();

    Http::assertSentCount(1);
    Http::assertSent(function (ClientRequest $request): bool {
        expect($request->url())->toBe(GATEWAY.'purge')
            ->and($request->data())->toBe([
                'tags' => ['12345678fe708f7a', '12345678-abcd:overflow', '12345678-abcd:uri:/news/hello'],
                'fetchUrls' => ['https://example.com/news/hello'],
            ])
            ->and(new Verifier(new HmacSha256('test-key'))->verify($request->toPsrRequest()))->toBeTrue();

        return true;
    });
});

it('doesn’t purge elements without a URI by URL', function () {
    Http::fake();
    $asset = test()->createStub(Asset::class);
    $asset->method('getUrl')->willReturn('https://cdn.example.com/photo.jpg');

    Event::dispatch(new ElementSaved($asset));
    $this->app->terminate();

    Http::assertNothingSent();
});

it('soft purges tags when the client is configured to', function () {
    Http::fake();
    config(['http-cache.clients.cloud' => ['soft_purge' => true]]);

    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    Event::dispatch(new ElementSaved(entry('news/hello')));
    $this->app->terminate();

    expect(purges())->toEqualCanonicalizing([
        [GATEWAY.'purge', ['tags' => ['12345678-abcd:uri:/news/hello'], 'fetchUrls' => ['https://example.com/news/hello']]],
        [GATEWAY.'invalidate', ['tags' => ['12345678fe708f7a', '12345678-abcd:overflow']]],
    ]);
});

it('reports a gateway failure without failing termination or dropping other requests', function () {
    Exceptions::fake();
    config(['http-cache.clients.cloud' => ['soft_purge' => true]]);
    Http::fake([GATEWAY.'purge' => Http::response('', 500), '*' => Http::response('', 204)]);

    Event::dispatch(new CacheTagsInvalidated(['element::42']));
    Event::dispatch(new ElementSaved(entry('news/hello')));
    $this->app->terminate();

    Http::assertSentCount(2);
    Exceptions::assertReported(RequestException::class);
});

it('reports a missing environment ID instead of failing element saves', function () {
    Http::fake();
    Exceptions::fake();
    config(['cloud.environment_id' => null]);

    Event::dispatch(new ElementSaved(entry('news/hello')));
    $this->app->terminate();

    Http::assertNothingSent();
    Exceptions::assertReported(RuntimeException::class);
});

it('adds a Clear Caches option that purges pages, assets and transforms', function () {
    Http::fake();
    collect(ClearCaches::cacheOptions())->firstWhere('key', 'craft-cloud-static-cache')['action']();

    expect(purges())->toBe([[GATEWAY.'purge', ['tags' => ['12345678-abcd:uri', '12345678-abcd:cdn', '12345678-abcd:rasterize']]]]);
});

it('purges from the console', function (array $options, array $requests) {
    Http::fake();
    $this->artisan('cloud:static-cache:purge', $options)->assertSuccessful();

    expect(purges())->toBe($requests);
})->with([
    'everything' => [[], [[GATEWAY.'purge', ['tags' => ['12345678-abcd:uri', '12345678-abcd:cdn', '12345678-abcd:rasterize']]]]],
    'pages' => [['--pages' => true], [[GATEWAY.'purge', ['tags' => ['12345678-abcd:uri']]]]],
    'assets' => [['--assets' => true], [[GATEWAY.'purge', ['tags' => ['12345678-abcd:cdn', '12345678-abcd:rasterize']]]]],
    'tags' => [['--tag' => ['a b', 'c']], [[GATEWAY.'purge', ['tags' => [
        sprintf('12345678%x', crc32('a b')),
        sprintf('12345678%x', crc32('c')),
        '12345678-abcd:overflow',
    ]]]]],
    'prefixes' => [['--prefix' => ['example.com/blog']], [[GATEWAY.'purge', ['prefixes' => ['example.com/blog']]]]],
]);

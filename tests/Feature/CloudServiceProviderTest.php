<?php

declare(strict_types=1);

use Bref\LaravelBridge\BrefServiceProvider;
use Bref\LaravelHealthCheck\BrefHealthCheckServiceProvider;
use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(fn () => config([
    'cache.default' => 'file',
    'logging.default' => 'daily',
    'session.driver' => 'file',
]));

it('leaves the project config alone off Craft Cloud', function (): void {
    $this->registerCloud(onCloud: false);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver']))->toBe([
        'cache.default' => 'file',
        'logging.default' => 'daily',
        'session.driver' => 'file',
    ]);
});

it('overrides the cache, logs and sessions on Craft Cloud', function (): void {
    $this->registerCloud(onCloud: true);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver']))->toBe([
        'cache.default' => 'failover',
        'logging.default' => 'stderr',
        'session.driver' => 'database',
    ]);
});

it('caches in memory when the database cache fails', function (): void {
    Event::fake([CacheFailedOver::class]);
    $this->registerCloud(onCloud: true);

    Cache::put('key', 'value');

    expect(Cache::get('key'))->toBe('value');
    Event::assertDispatched(CacheFailedOver::class, fn (CacheFailedOver $event) => $event->storeName === 'database');
});

it('loads Bref only on Craft Cloud', function (bool $onCloud): void {
    $this->registerCloud($onCloud);

    expect($this->app->getProvider(BrefServiceProvider::class) !== null)->toBe($onCloud)
        ->and($this->app->getProvider(BrefHealthCheckServiceProvider::class) !== null)->toBe($onCloud);
})->with(['on Craft Cloud' => true, 'off Craft Cloud' => false]);

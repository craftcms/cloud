<?php

declare(strict_types=1);

use CraftCms\Cloud\Transforms\CloudAssetTransformDriver;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Cms;
use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(fn () => config([
    'cache.default' => 'file',
    'logging.default' => 'daily',
    'session.driver' => 'file',
]));

it('leaves the project config alone outside Lambda', function (): void {
    $this->registerCloud(onLambda: false);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver']))->toBe([
        'cache.default' => 'file',
        'logging.default' => 'daily',
        'session.driver' => 'file',
    ]);
});

it('overrides the cache, logs and sessions on Lambda', function (): void {
    $this->registerCloud(onLambda: true);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver']))->toBe([
        'cache.default' => 'failover',
        'logging.default' => 'stderr',
        'session.driver' => 'database',
    ]);
});

it('caches in memory when the database cache fails', function (): void {
    Event::fake([CacheFailedOver::class]);
    $this->registerCloud(onLambda: true);

    Cache::put('key', 'value');

    expect(Cache::get('key'))->toBe('value');
    Event::assertDispatched(CacheFailedOver::class, fn (CacheFailedOver $event) => $event->storeName === 'database');
});

it('registers the craft-cloud asset transform driver, on Lambda or not', function (): void {
    Cms::config()->assets->addTransformer('cdn', ['driver' => 'craft-cloud']);

    expect(app(AssetTransformers::class)->transformer('cdn'))->toBeInstanceOf(CloudAssetTransformDriver::class);
});

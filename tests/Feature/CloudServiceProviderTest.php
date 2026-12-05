<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

beforeEach(fn () => config([
    'cache.default' => 'file',
    'logging.default' => 'daily',
    'session.driver' => 'file',
    'queue.connections.sqs' => ['driver' => 'sqs'],
]));

it('leaves the project config alone outside Lambda', function (): void {
    $this->registerCloud(onLambda: false);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver', 'queue.connections.sqs.retry_after']))->toBe([
        'cache.default' => 'file',
        'logging.default' => 'daily',
        'session.driver' => 'file',
        'queue.connections.sqs.retry_after' => null,
    ]);
});

it('overrides the cache, logs, sessions and SQS retry_after on Lambda', function (): void {
    $this->registerCloud(onLambda: true);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver', 'queue.connections.sqs.retry_after']))->toBe([
        'cache.default' => 'failover',
        'logging.default' => 'stderr',
        'session.driver' => 'database',
        'queue.connections.sqs.retry_after' => 960,
    ]);
});

it('caches in memory when the database cache fails', function (): void {
    Event::fake([CacheFailedOver::class]);
    $this->registerCloud(onLambda: true);

    Cache::put('key', 'value');

    expect(Cache::get('key'))->toBe('value');
    Event::assertDispatched(CacheFailedOver::class, fn (CacheFailedOver $event) => $event->storeName === 'database');
});

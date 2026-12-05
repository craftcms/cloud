<?php

declare(strict_types=1);

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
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
    ])->and(craftSettings())->toBe([
        'allowUpdates' => true,
        'ideHelperEnabled' => true,
        'backups.command' => null,
        'backups.restoreCommand' => null,
        'backups.onUpdate' => true,
        'queue.runAutomatically' => true,
        'projectConfig.writeYamlAutomatically' => true,
    ]);
});

it('overrides the cache, logs, sessions and Craft settings on Craft Cloud', function (): void {
    $this->registerCloud(onCloud: true);

    expect(config()->getMany(['cache.default', 'logging.default', 'session.driver']))->toBe([
        'cache.default' => 'failover',
        'logging.default' => 'stderr',
        'session.driver' => 'database',
    ])->and(craftSettings())->toBe([
        'allowUpdates' => false,
        'ideHelperEnabled' => false,
        'backups.command' => false,
        'backups.restoreCommand' => false,
        'backups.onUpdate' => false,
        'queue.runAutomatically' => false,
        'projectConfig.writeYamlAutomatically' => false,
    ]);
});

it('caches in memory when the database cache fails', function (): void {
    Event::fake([CacheFailedOver::class]);
    $this->registerCloud(onCloud: true);

    Cache::put('key', 'value');

    expect(Cache::get('key'))->toBe('value');
    Event::assertDispatched(CacheFailedOver::class, fn (CacheFailedOver $event) => $event->storeName === 'database');
});

it('loads the Bref bridge only on Craft Cloud, and never its health check', function (bool $onCloud): void {
    $this->registerCloud($onCloud);

    expect($this->app->getProvider(BrefServiceProvider::class) !== null)->toBe($onCloud)
        ->and($this->app->getProvider('Bref\\LaravelHealthCheck\\BrefHealthCheckServiceProvider'))->toBeNull();
})->with(['on Craft Cloud' => true, 'off Craft Cloud' => false]);

/**
 * @return array<string, mixed>
 */
function craftSettings(): array
{
    $config = Cms::config();

    return [
        'allowUpdates' => $config->allowUpdates,
        'ideHelperEnabled' => $config->ideHelperEnabled,
        'backups.command' => $config->backups->command,
        'backups.restoreCommand' => $config->backups->restoreCommand,
        'backups.onUpdate' => $config->backups->onUpdate,
        'queue.runAutomatically' => $config->queue->runAutomatically,
        'projectConfig.writeYamlAutomatically' => app(ProjectConfig::class)->writeYamlAutomatically,
    ];
}

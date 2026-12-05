<?php

declare(strict_types=1);

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;

it('changes nothing off Craft Cloud', function (): void {
    $before = cloudSettings();

    $this->registerCloud(onCloud: false);

    expect(cloudSettings())->toBe($before)
        ->and($this->app->getProvider(BrefServiceProvider::class))->toBeNull();
});

it('configures Laravel, Craft and Bref on Craft Cloud', function (): void {
    $this->registerCloud(onCloud: true);

    expect(cloudSettings())->toBe([
        'cache.default' => 'failover',
        'logging.default' => 'stderr',
        'session.driver' => 'database',
        'allowUpdates' => false,
        'ideHelperEnabled' => false,
        'backups.command' => false,
        'backups.restoreCommand' => false,
        'backups.onUpdate' => false,
        'queue.runAutomatically' => false,
        'projectConfig.writeYamlAutomatically' => false,
    ])->and($this->app->getProvider(BrefServiceProvider::class))->not->toBeNull();
});

/**
 * @return array<string, mixed>
 */
function cloudSettings(): array
{
    $config = Cms::config();

    return [
        ...config()->getMany(['cache.default', 'logging.default', 'session.driver']),
        'allowUpdates' => $config->allowUpdates,
        'ideHelperEnabled' => $config->ideHelperEnabled,
        'backups.command' => $config->backups->command,
        'backups.restoreCommand' => $config->backups->restoreCommand,
        'backups.onUpdate' => $config->backups->onUpdate,
        'queue.runAutomatically' => $config->queue->runAutomatically,
        'projectConfig.writeYamlAutomatically' => app(ProjectConfig::class)->writeYamlAutomatically,
    ];
}

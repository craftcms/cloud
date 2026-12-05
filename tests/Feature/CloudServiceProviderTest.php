<?php

declare(strict_types=1);

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cloud\Transforms\CloudAssetTransformDriver;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Cms;
use CraftCms\Cms\ProjectConfig\ProjectConfig;

it('changes nothing off Craft Cloud', function (): void {
    $before = cloudSettings();

    $this->registerCloud(onCloud: false);

    expect(cloudSettings())->toBe($before)
        ->and($this->app->getProvider(BrefServiceProvider::class))->toBeNull();
});

it('configures Laravel, Craft and Bref on Craft Cloud', function (): void {
    config(['cache.stores.failover.stores' => ['redis', 'array']]);

    $this->registerCloud(onCloud: true);

    expect(cloudSettings())->toBe([
        'cache.default' => 'failover',
        'cache.stores.failover.stores' => ['database', 'array'],
        'logging.default' => 'stderr',
        'session.driver' => 'database',
        'allowUpdates' => false,
        'ideHelperEnabled' => false,
        'backups.command' => false,
        'backups.restoreCommand' => false,
        'backups.onUpdate' => false,
        'queue.runAutomatically' => false,
        'projectConfig.writeYamlAutomatically' => false,
        'assets.defaultTransformer' => 'craft-cloud',
        'assets.transformers.craft-cloud' => ['driver' => 'craft-cloud'],
    ])->and($this->app->getProvider(BrefServiceProvider::class))->not->toBeNull();
});

it('keeps the project’s own default transformer on Craft Cloud', function (): void {
    Cms::config()->assets->defaultTransformer('imgix');
    Cms::config()->assets->addTransformer('craft-cloud', ['driver' => 'craft-cloud', 'custom' => true]);

    $this->registerCloud(onCloud: true);

    expect(Cms::config()->assets->defaultTransformer)->toBe('imgix')
        ->and(Cms::config()->assets->transformerConfig('craft-cloud'))->toBe(['driver' => 'craft-cloud', 'custom' => true]);
});

it('registers the craft-cloud transform driver off Craft Cloud too', function (): void {
    $this->registerCloud(onCloud: false);
    Cms::config()->assets->addTransformer('cdn', ['driver' => 'craft-cloud']);

    expect(app(AssetTransformers::class)->transformer('cdn'))->toBeInstanceOf(CloudAssetTransformDriver::class);
});

/**
 * @return array<string, mixed>
 */
function cloudSettings(): array
{
    $config = Cms::config();

    return [
        ...config()->getMany(['cache.default', 'cache.stores.failover.stores', 'logging.default', 'session.driver']),
        'allowUpdates' => $config->allowUpdates,
        'ideHelperEnabled' => $config->ideHelperEnabled,
        'backups.command' => $config->backups->command,
        'backups.restoreCommand' => $config->backups->restoreCommand,
        'backups.onUpdate' => $config->backups->onUpdate,
        'queue.runAutomatically' => $config->queue->runAutomatically,
        'projectConfig.writeYamlAutomatically' => app(ProjectConfig::class)->writeYamlAutomatically,
        'assets.defaultTransformer' => $config->assets->defaultTransformer,
        'assets.transformers.craft-cloud' => $config->assets->transformerConfig('craft-cloud'),
    ];
}

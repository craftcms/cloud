<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cloud\Transforms\AssetCdn;
use CraftCms\Cloud\Transforms\CloudAssetTransformDriver;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Off Cloud too: with debug mode on, a transformer whose driver isn't registered throws
        $this->callAfterResolving(AssetTransformers::class, fn (AssetTransformers $transformers) => $transformers->extend(
            CloudAssetTransformDriver::DRIVER,
            fn (Container $app) => new CloudAssetTransformDriver(
                $app->make(AssetTransformers::class),
                new AssetCdn($_SERVER['CRAFT_CLOUD_SIGNING_KEY'] ?? ''),
            ),
        ));

        if (! filter_var($_SERVER['CRAFT_CLOUD'] ?? false, FILTER_VALIDATE_BOOL)) {
            return;
        }

        // composer.json keeps the bridge out of package discovery, so it only loads on Craft Cloud
        $this->app->register(BrefServiceProvider::class);

        Config::set([
            'cache.default' => 'failover',
            'cache.stores.failover.stores' => ['database', 'array'],
            'logging.default' => 'stderr',
            'session.driver' => 'database',
        ]);

        $this->callAfterResolving(GeneralConfig::class, function (GeneralConfig $config): void {
            $config->allowUpdates(false);
            $config->ideHelperEnabled(false);
            $config->backups->command(false)->restoreCommand(false)->onUpdate(false);
            $config->queue->runAutomatically(false);

            if ($config->assets->transformerConfig(CloudAssetTransformDriver::DRIVER) === null) {
                $config->assets->addTransformer(CloudAssetTransformDriver::DRIVER, ['driver' => CloudAssetTransformDriver::DRIVER]);
            }

            $config->assets->defaultTransformer ??= CloudAssetTransformDriver::DRIVER;
        });

        $this->callAfterResolving(ProjectConfig::class, fn (ProjectConfig $projectConfig) => $projectConfig->writeYamlAutomatically(false));
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use CraftCms\Cloud\Transforms\AssetCdn;
use CraftCms\Cloud\Transforms\CloudAssetTransformDriver;
use CraftCms\Cms\Asset\AssetTransformers;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Same Lambda check as bref/laravel-bridge
        if (! isset($_SERVER['AWS_LAMBDA_RUNTIME_API'])) {
            return;
        }

        $this->configureCache();
        $this->configureLogging();
        $this->configureSession();
    }

    public function boot(): void
    {
        // Registered off Lambda too, so a disk that chooses `craft-cloud` works with the same config everywhere
        $this->callAfterResolving(AssetTransformers::class, function (AssetTransformers $transformers): void {
            $transformers->extend(CloudAssetTransformDriver::DRIVER, fn (Container $app) => new CloudAssetTransformDriver(
                $app->make(AssetTransformers::class),
                new AssetCdn($_SERVER['CRAFT_CLOUD_SIGNING_KEY'] ?? ''),
            ));
        });
    }

    private function configureCache(): void
    {
        // Laravel's own store: the database, then memory
        Config::set('cache.default', 'failover');
    }

    private function configureLogging(): void
    {
        Config::set('logging.default', 'stderr');
    }

    private function configureSession(): void
    {
        Config::set('session.driver', 'database');
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cloud\Gateway\GatewayServiceProvider;
use CraftCms\Cloud\StaticCache\StaticCacheServiceProvider;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/cloud.php', 'cloud');

        if (! filter_var($_SERVER['CRAFT_CLOUD'] ?? false, FILTER_VALIDATE_BOOL)) {
            return;
        }

        // composer.json keeps the bridge out of package discovery, so it only loads on Craft Cloud
        $this->app->register(BrefServiceProvider::class);
        $this->app->register(GatewayServiceProvider::class);
        $this->app->register(StaticCacheServiceProvider::class);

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
        });

        $this->callAfterResolving(ProjectConfig::class, fn (ProjectConfig $projectConfig) => $projectConfig->writeYamlAutomatically(false));
    }
}

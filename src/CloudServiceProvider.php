<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Bref\LaravelBridge\BrefServiceProvider;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Craft Cloud sets CRAFT_CLOUD on every function
        if (! filter_var($_SERVER['CRAFT_CLOUD'] ?? false, FILTER_VALIDATE_BOOL)) {
            return;
        }

        // composer.json keeps the bridge out of package discovery, so it only loads on Craft Cloud
        $this->app->register(BrefServiceProvider::class);

        $this->configureCache();
        $this->configureCraft();
        $this->configureLogging();
        $this->configureSession();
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

    /**
     * Settings that follow from how Craft Cloud runs Craft, whatever the project configures.
     */
    private function configureCraft(): void
    {
        $this->callAfterResolving(GeneralConfig::class, function (GeneralConfig $config): void {
            // Craft Cloud deploys updates and backs up databases itself
            $config->allowUpdates(false);

            // IDE helper files are for development, and the image is read-only
            $config->ideHelperEnabled(false);
            $config->backups->command(false)->restoreCommand(false)->onUpdate(false);

            // The worker function runs jobs as SQS delivers them, so control panel requests mustn't run `queue:work`
            $config->queue->runAutomatically(false);
        });

        // The image is read-only: project config YAML comes from the repository
        $this->callAfterResolving(ProjectConfig::class, fn (ProjectConfig $projectConfig) => $projectConfig->writeYamlAutomatically(false));
    }

    private function configureSession(): void
    {
        Config::set('session.driver', 'database');
    }
}

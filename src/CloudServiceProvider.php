<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Bref\LaravelBridge\BrefServiceProvider;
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

    private function configureSession(): void
    {
        Config::set('session.driver', 'database');
    }
}

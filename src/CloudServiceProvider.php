<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Disks::extend($this->app);

        // Same Lambda check as bref/laravel-bridge
        if (! isset($_SERVER['AWS_LAMBDA_RUNTIME_API'])) {
            return;
        }

        $this->configureCache();
        $this->configureLogging();
        $this->configureSession();
        Disks::stageUploads($this->app);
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

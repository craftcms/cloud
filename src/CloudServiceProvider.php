<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    private const CACHE_FAILOVER_STORE = 'craft-cloud-failover';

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

    private function configureCache(): void
    {
        Config::set('cache.default', self::CACHE_FAILOVER_STORE);
        Config::set('cache.stores.'.self::CACHE_FAILOVER_STORE, [
            'driver' => 'failover',
            'stores' => ['database', 'array'],
        ]);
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

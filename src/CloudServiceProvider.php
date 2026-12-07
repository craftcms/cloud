<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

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
        $this->configureQueue();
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

    private function configureQueue(): void
    {
        if (! Config::has('queue.connections.sqs')) {
            return;
        }

        // Craft counts a reserved job as running until `retry_after` passes. SQS redelivers
        // after the queue's visibility timeout instead, so this must match it.
        Config::set('queue.connections.sqs.retry_after', 960);
    }
}

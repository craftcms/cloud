<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;

class CloudServiceProvider extends ServiceProvider
{
    private const CACHE_FAILOVER_STORE = 'craft-cloud-failover';
    private const SQS_CONNECTION = 'craft-cloud-sqs';

    public function register(): void
    {
        if (!Cloud::isCraftCloud()) {
            return;
        }

        $this->configureQueue();
        $this->configureCache();
        $this->configureLogging();
        $this->configureSession();
    }

    /**
     * Lambda only collects stderr. bref/laravel-bridge switches the default channel only when it's `stack`, so a
     * project's `daily` or `single` channel would otherwise write to `/tmp` and be lost.
     */
    private function configureLogging(): void
    {
        Config::set('logging.default', 'stderr');
    }

    /**
     * Each Lambda container has its own `/tmp`, so `file` sessions don't work, and bref/laravel-bridge replaces them
     * with `cookie` sessions, which are capped at 4 KB. Craft creates the `sessions` table, so use it.
     */
    private function configureSession(): void
    {
        if (in_array(Config::get('session.driver'), ['file', 'cookie'], strict: true)) {
            Config::set('session.driver', 'database');
        }
    }

    private function configureQueue(): void
    {
        $queueUrl = Cloud::env('CRAFT_CLOUD_SQS_URL');

        if ($queueUrl === null) {
            return;
        }

        // The SQS client gets its region and credentials from the function's AWS environment.
        Config::set('queue.default', self::SQS_CONNECTION);
        Config::set('queue.connections.' . self::SQS_CONNECTION, [
            'driver' => 'sqs',
            'prefix' => '',
            'queue' => $queueUrl,
            'suffix' => '',
            'after_commit' => true,
        ]);
    }

    private function configureCache(): void
    {
        Config::set('cache.default', self::CACHE_FAILOVER_STORE);
        Config::set('cache.stores.' . self::CACHE_FAILOVER_STORE, [
            'driver' => 'failover',
            'stores' => ['database', 'array'],
        ]);
    }
}

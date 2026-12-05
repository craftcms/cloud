<?php

declare(strict_types=1);

namespace CraftCms\Cloud\Tests;

use CraftCms\Cloud\CloudServiceProvider;
use CraftCms\Cms\Providers\CraftServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Registers Cloud's provider again, on or off Lambda, over the config a test has set.
     */
    protected function registerCloud(bool $onLambda): void
    {
        if ($onLambda) {
            $_SERVER['AWS_LAMBDA_RUNTIME_API'] = '127.0.0.1:9001';
        }

        try {
            $this->app->register(CloudServiceProvider::class, force: true);
        } finally {
            unset($_SERVER['AWS_LAMBDA_RUNTIME_API']);
        }
    }

    protected function getPackageProviders($app): array
    {
        return [
            CraftServiceProvider::class,
            CloudServiceProvider::class,
        ];
    }
}

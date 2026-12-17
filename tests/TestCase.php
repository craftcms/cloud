<?php

declare(strict_types=1);

namespace CraftCms\Cloud\Tests;

use CraftCms\Cloud\CloudServiceProvider;
use CraftCms\Cms\Providers\CraftServiceProvider;
use CraftCms\HttpCache\HttpCacheServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Registers Cloud's provider again, on or off Craft Cloud, over the config a test has set.
     */
    protected function registerCloud(bool $onCloud): void
    {
        if ($onCloud) {
            $_SERVER['CRAFT_CLOUD'] = '1';
        }

        try {
            $this->app->register(CloudServiceProvider::class, force: true);
        } finally {
            unset($_SERVER['CRAFT_CLOUD']);
        }
    }

    protected function getPackageProviders($app): array
    {
        return [
            CraftServiceProvider::class,
            HttpCacheServiceProvider::class,
            CloudServiceProvider::class,
        ];
    }
}

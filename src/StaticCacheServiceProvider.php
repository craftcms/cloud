<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use CraftCms\Cloud\Console\StaticCacheCommand;
use CraftCms\Cloud\Http\Middleware\CacheResponse;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\HttpCache\HttpCacheManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class StaticCacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Null values, such as `env()` calls for unset variables, don't replace the environment's.
        Config::set('cloud', array_filter(Config::get('cloud', []), fn (mixed $value): bool => $value !== null) + [
            'environment_id' => $_SERVER['CRAFT_CLOUD_ENVIRONMENT_ID'] ?? null,
            'signing_key' => $_SERVER['CRAFT_CLOUD_SIGNING_KEY'] ?? null,
        ]);
    }

    public function boot(): void
    {
        // Cloud's gateway is the page cache, and its CDN reads `Cache-Tag`.
        Config::set('http-cache.default', StaticCache::CLIENT);
        Config::set('http-cache.tags.formatter', CacheTagHeaderFormatter::class);
        Config::set('http-cache.tags.formatter_options', []);
        $this->app->make(HttpCacheManager::class)->extend(
            'cloud',
            fn (Application $app, array $config) => new Gateway(
                $app->make(CacheTagEncoder::class),
                softPurge: (bool) ($config['soft_purge'] ?? false),
            ),
        );

        Event::listen(ElementSaved::class, [StaticCache::class, 'handleElementSaved']);
        Event::listen(ElementDeleted::class, [StaticCache::class, 'handleElementDeleted']);

        ClearCaches::add('craft-cloud-static-cache', [
            'label' => 'Craft Cloud static cache',
            'action' => fn () => $this->app
                ->make(HttpCacheManager::class)
                ->invalidator(StaticCache::CLIENT)
                ->clearCache()
                ->flush(),
        ]);

        $this->commands(StaticCacheCommand::all());

        // First, so it sees the final response, with its lifetimes capped and its cookies added.
        /** @var Kernel $kernel */
        $kernel = $this->app->make(KernelContract::class);
        $kernel->prependMiddleware(CacheResponse::class);
    }
}

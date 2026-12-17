<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache;

use CraftCms\Cloud\Gateway\GatewayClient;
use CraftCms\Cloud\StaticCache\Commands\PurgeCommand;
use CraftCms\Cloud\StaticCache\Http\Middleware\SendCdnCacheControl;
use CraftCms\Cloud\StaticCache\Listeners\RefreshSavedElement;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\HttpCache\HttpCacheManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * Caches site pages in Craft Cloud's gateway and CDN, on top of craftcms/http-cache.
 */
class StaticCacheServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->singleton(CacheTags::class, fn () => new CacheTags((string) config('cloud.environment_id')));

        // Cloud's gateway is the page cache, and its CDN reads `Cache-Tag`. These replace a project's own settings.
        Config::set([
            'http-cache.default' => CloudProxyClient::NAME,
            'http-cache.tags.formatter' => CacheTags::class,
            'http-cache.tags.formatter_options' => [],
        ]);
    }

    public function boot(): void
    {
        $this->callAfterResolving(HttpCacheManager::class, fn (HttpCacheManager $manager) => $manager->extend(
            CloudProxyClient::NAME,
            fn (Application $app, array $config) => new CloudProxyClient(
                $app->make(CacheTags::class),
                fn () => $app->make(GatewayClient::class),
                softPurge: (bool) ($config['soft_purge'] ?? false),
            ),
        ));

        Event::listen(ElementSaved::class, RefreshSavedElement::class);

        ClearCaches::add('craft-cloud-static-cache', [
            'label' => 'Craft Cloud static cache',
            'action' => fn () => $this->app->make(HttpCacheManager::class)
                ->invalidator(CloudProxyClient::NAME)
                ->clearCache()
                ->flush(),
        ]);

        $this->commands([PurgeCommand::class]);

        // First, so it sees the final response, with its cookies added.
        /** @var Kernel $kernel */
        $kernel = $this->app->make(KernelContract::class);
        $kernel->prependMiddleware(SendCdnCacheControl::class);
    }
}

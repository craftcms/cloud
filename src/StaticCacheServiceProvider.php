<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use CraftCms\Cloud\Http\Middleware\CacheResponse;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementDeleted;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\Utility\Utilities\ClearCaches;
use CraftCms\HttpCache\HttpCacheManager;
use FOS\HttpCache\CacheInvalidator;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use LogicException;

class StaticCacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Null values, such as `env()` calls for unset variables, don't replace the environment's or the defaults.
        Config::set('cloud', array_filter(Config::get('cloud', []), fn (mixed $value): bool => $value !== null) + [
            'environment_id' => $_SERVER['CRAFT_CLOUD_ENVIRONMENT_ID'] ?? null,
            'signing_key' => $_SERVER['CRAFT_CLOUD_SIGNING_KEY'] ?? null,
            'gateway_base_url' => 'https://gateway.craft.cloud',
            'static_cache_duration' => 31_536_000,
            'static_cache_stale_while_revalidate_duration' => 3600,
        ]);
    }

    public function boot(): void
    {
        // Cloud's gateway is the page cache, and its CDN reads `Cache-Tag`. These replace a project's own settings.
        Config::set('http-cache.default', Gateway::CLIENT);
        Config::set('http-cache.tags.formatter', CacheTags::class);
        Config::set('http-cache.tags.formatter_options', []);
        $this->callAfterResolving(HttpCacheManager::class, fn (HttpCacheManager $manager) => $manager->extend(
            Gateway::CLIENT,
            fn (Application $app, array $config) => new Gateway(
                $app->make(CacheTags::class),
                softPurge: (bool) ($config['soft_purge'] ?? false),
            ),
        ));

        // Saved pages are fetched again, so the next visitor gets a cached page.
        Event::listen(function (ElementSaved $event): void {
            if (($url = $this->pageUrl($event->element)) !== null) {
                $this->invalidator()->refreshPath($url);
            }
        });
        Event::listen(function (ElementDeleted $event): void {
            if (($url = $this->pageUrl($event->element)) !== null) {
                $this->invalidator()->invalidatePath($url);
            }
        });

        ClearCaches::add('craft-cloud-static-cache', [
            'label' => 'Craft Cloud static cache',
            'action' => fn () => $this->gateway()->clear()->flush(),
        ]);

        if ($this->app->runningInConsole()) {
            $this->registerCommands();
        }

        // First, so it sees the final response, with its lifetimes capped and its cookies added.
        /** @var Kernel $kernel */
        $kernel = $this->app->make(KernelContract::class);
        $kernel->prependMiddleware(CacheResponse::class);
    }

    private function registerCommands(): void
    {
        $gateway = $this->gateway(...);

        Artisan::command('cloud:static-cache:purge-all', function () use ($gateway): void {
            $gateway()->clear()->flush();
            $this->components->info('Purged the static cache.');
        })->purpose('Purges the static cache for pages, assets and transforms.');

        Artisan::command('cloud:static-cache:purge-origin', function () use ($gateway): void {
            $gateway()->clearPages()->flush();
            $this->components->info('Purged the static cache.');
        })->purpose('Purges the static cache for pages.');

        Artisan::command('cloud:static-cache:purge-cdn', function () use ($gateway): void {
            $gateway()->clearAssets()->flush();
            $this->components->info('Purged the static cache.');
        })->purpose('Purges the static cache for assets and transforms.');

        Artisan::command('cloud:static-cache:purge-tags {tags* : Cache tags}', function (array $tags) use ($gateway): void {
            $gateway()->invalidateTags($tags)->flush();
            $this->components->info('Purged the static cache.');
        })->purpose('Purges static cache tags.');

        Artisan::command(
            'cloud:static-cache:purge-prefixes {prefixes* : URL prefixes, such as example.com/blog}',
            function (array $prefixes) use ($gateway): void {
                $gateway()->invalidatePrefixes($prefixes)->flush();
                $this->components->info('Purged the static cache.');
            },
        )->purpose('Purges static cache URLs by prefix.');
    }

    private function gateway(): Gateway
    {
        $client = $this->app->make(HttpCacheManager::class)->client(Gateway::CLIENT);

        if (! $client instanceof Gateway) {
            throw new LogicException('The `cloud` HTTP cache client must be Craft Cloud’s gateway.');
        }

        return $client;
    }

    private function invalidator(): CacheInvalidator
    {
        return $this->app->make(HttpCacheManager::class)->invalidator(Gateway::CLIENT);
    }

    /**
     * The element's page URL, unless it has no page for the gateway to cache, as for assets, drafts and revisions.
     */
    private function pageUrl(ElementInterface $element): ?string
    {
        return $element->uri === null || ElementHelper::isDraftOrRevision($element) ? null : $element->getUrl();
    }
}

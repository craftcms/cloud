<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache\Commands;

use CraftCms\Cloud\StaticCache\CloudProxyClient;
use CraftCms\HttpCache\HttpCacheManager;
use Illuminate\Console\Command;
use LogicException;
use Override;

class PurgeCommand extends Command
{
    #[Override]
    protected $signature = 'cloud:static-cache:purge
        {--pages : Purge pages}
        {--assets : Purge assets and transforms}
        {--tag=* : Purge pages with a Craft cache tag}
        {--prefix=* : Purge URLs that start with a prefix, such as example.com/blog}';

    #[Override]
    protected $description = 'Purges Craft Cloud’s static cache: everything, or only what the options select.';

    public function handle(HttpCacheManager $httpCache): int
    {
        $client = $httpCache->client(CloudProxyClient::NAME);

        if (! $client instanceof CloudProxyClient) {
            throw new LogicException('The `cloud` HTTP cache client must be Craft Cloud’s.');
        }

        /** @var list<string> $tags */
        $tags = $this->option('tag');
        /** @var list<string> $prefixes */
        $prefixes = $this->option('prefix');
        $pages = (bool) $this->option('pages');
        $assets = (bool) $this->option('assets');
        $all = ! $pages && ! $assets && $tags === [] && $prefixes === [];

        if ($all || $pages) {
            $client->clearPages();
        }

        if ($all || $assets) {
            $client->clearAssets();
        }

        $client->invalidateTags($tags)->invalidatePrefixes($prefixes)->flush();
        $this->components->info('Purged Craft Cloud’s static cache.');

        return self::SUCCESS;
    }
}

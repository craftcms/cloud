<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache;

use Closure;
use CraftCms\Cloud\Gateway\GatewayClient;
use FOS\HttpCache\ProxyClient\Invalidation\ClearCapable;
use FOS\HttpCache\ProxyClient\Invalidation\PrefixCapable;
use FOS\HttpCache\ProxyClient\Invalidation\PurgeCapable;
use FOS\HttpCache\ProxyClient\Invalidation\RefreshCapable;
use FOS\HttpCache\ProxyClient\Invalidation\TagCapable;
use Throwable;

/**
 * The `cloud` client for craftcms/http-cache, which purges Craft Cloud's static cache through the gateway.
 *
 * Invalidations are queued until {@see flush()}, which the package calls after each request, command and queue job.
 * The gateway is only resolved then, so a missing setting is reported by the package instead of failing whatever queued
 * the invalidation. Every tag purge also purges the overflow tag, so pages whose tags didn't fit in the header aren't
 * left stale.
 *
 * With the client's `soft_purge` option, tagged pages are marked stale instead of removed.
 */
class CloudProxyClient implements ClearCapable, PrefixCapable, PurgeCapable, RefreshCapable, TagCapable
{
    public const string NAME = 'cloud';

    /** @var list<string> Craft's tags, hashed in {@see flush()} */
    private array $tags = [];

    /** @var list<string> Names of tags the gateway and CDN add, such as `uri:/news` */
    private array $gatewayTags = [];

    /** @var list<string> */
    private array $fetchUrls = [];

    /** @var list<string> */
    private array $prefixes = [];

    /**
     * @param  Closure(): GatewayClient  $gateway
     */
    public function __construct(
        private readonly CacheTags $cacheTags,
        private readonly Closure $gateway,
        private readonly bool $softPurge = false,
    ) {}

    public function invalidateTags(array $tags): static
    {
        array_push($this->tags, ...array_values($tags));

        return $this;
    }

    public function purge(string $url, array $headers = []): static
    {
        // The gateway tags each page with its path, such as `/news/hello`, or `/` for the homepage, with anything
        // outside printable ASCII, and the comma that separates tags, percent-encoded.
        $path = '/'.trim((string) parse_url($url, PHP_URL_PATH), '/');
        $path = (string) preg_replace_callback('/[^\x21-\x2B\x2D-\x7E]/', fn (array $match): string => rawurlencode($match[0]), $path);
        $this->gatewayTags[] = "uri:{$path}";

        return $this;
    }

    /**
     * Purges the URL, and has the gateway fetch it again, so the next visitor gets a cached page.
     */
    public function refresh(string $url, array $headers = []): static
    {
        $this->fetchUrls[] = $url;

        return $this->purge($url);
    }

    public function invalidatePrefixes(array $prefixes): static
    {
        array_push($this->prefixes, ...array_values($prefixes));

        return $this;
    }

    /**
     * Purges pages, assets and transforms.
     */
    public function clear(): static
    {
        return $this->clearPages()->clearAssets();
    }

    public function clearPages(): static
    {
        $this->gatewayTags[] = 'uri';

        return $this;
    }

    /**
     * Purges assets and transforms.
     */
    public function clearAssets(): static
    {
        array_push($this->gatewayTags, 'cdn', 'rasterize');

        return $this;
    }

    public function flush(): int
    {
        [$tags, $gatewayTags, $fetchUrls, $prefixes] = [$this->tags, $this->gatewayTags, $this->fetchUrls, $this->prefixes];
        $this->tags = $this->gatewayTags = $this->fetchUrls = $this->prefixes = [];

        $tags = $tags === [] ? [] : [...$this->cacheTags->hash($tags), $this->cacheTags->overflowTag()];
        $gatewayTags = array_map($this->cacheTags->gatewayTag(...), $gatewayTags);
        [$purgeTags, $staleTags] = $this->softPurge ? [$gatewayTags, $tags] : [[...$tags, ...$gatewayTags], []];
        $purgeTags = array_values(array_unique($purgeTags));
        $fetchUrls = array_values(array_unique($fetchUrls));
        $prefixes = array_values(array_unique(array_filter($prefixes)));

        /** @var list<Closure(GatewayClient): void> $requests */
        $requests = array_values(array_filter([
            $purgeTags === [] ? null : fn (GatewayClient $gateway) => $gateway->purgeTags($purgeTags, $fetchUrls),
            $staleTags === [] ? null : fn (GatewayClient $gateway) => $gateway->invalidateTags($staleTags),
            $prefixes === [] ? null : fn (GatewayClient $gateway) => $gateway->purgePrefixes($prefixes),
        ]));

        if ($requests === []) {
            return 0;
        }

        $gateway = ($this->gateway)();
        $failure = null;

        // One failed request doesn't drop the others.
        foreach ($requests as $request) {
            try {
                $request($gateway);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return count($requests);
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use FOS\HttpCache\ProxyClient\Invalidation\ClearCapable;
use FOS\HttpCache\ProxyClient\Invalidation\PrefixCapable;
use FOS\HttpCache\ProxyClient\Invalidation\PurgeCapable;
use FOS\HttpCache\ProxyClient\Invalidation\RefreshCapable;
use FOS\HttpCache\ProxyClient\Invalidation\TagCapable;
use HttpMessageSignatures\Algorithm\HmacSha256;
use HttpMessageSignatures\Signer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * The `cloud` HTTP cache client, which purges Craft Cloud's static cache through the signed gateway API.
 *
 * Invalidations are queued until {@see flush()}, which reads the environment ID, so a missing one is reported when the
 * purges are sent instead of failing whatever queued them. Tags are hashed with {@see CacheTags}, so they match
 * the `Cache-Tag` header, and every tag purge also purges its overflow tag, the tag of pages whose tags didn't fit in
 * the header. URLs are purged by the `{environmentId}:uri:{path}` tag the gateway adds to the pages it caches,
 * and the CDN adds `{environmentId}:cdn` and `{environmentId}:rasterize` to assets and transforms.
 *
 * With the client's `soft_purge` option, tag invalidations are sent to the gateway's `cache/invalidate` endpoint, which
 * marks pages stale instead of removing them.
 */
class Gateway implements ClearCapable, PrefixCapable, PurgeCapable, RefreshCapable, TagCapable
{
    public const string CLIENT = 'cloud';

    /** @var list<string> Raw tags, hashed in {@see flush()} */
    private array $purgeTags = [];

    /** @var list<string> Raw tags, hashed in {@see flush()} */
    private array $staleTags = [];

    /** @var list<string> Gateway tags without the `{environmentId}:` prefix, such as `uri:/news` */
    private array $gatewayTags = [];

    /** @var list<string> */
    private array $fetchUrls = [];

    /** @var list<string> */
    private array $prefixes = [];

    public function __construct(
        private readonly CacheTags $tags,
        private readonly bool $softPurge = false,
    ) {}

    public function invalidateTags(array $tags): static
    {
        $tags = array_values($tags);

        if ($this->softPurge) {
            array_push($this->staleTags, ...$tags);
        } else {
            array_push($this->purgeTags, ...$tags);
        }

        return $this;
    }

    public function purge(string $url, array $headers = []): static
    {
        // The gateway's tag for the URL's path, such as `/news/hello`, or `/` for the homepage.
        $path = '/'.trim((string) parse_url($url, PHP_URL_PATH), characters: '/');

        return $this->purgeGatewayTags(
            'uri:'
                .preg_replace_callback(
                    '/[^\x21-\x2B\x2D-\x7E]/',
                    static fn (array $match): string => rawurlencode($match[0]),
                    $path,
                ),
        );
    }

    /**
     * Purges the URL, and has the gateway fetch it again, so the next visitor gets a cached page.
     */
    public function refresh(string $url, array $headers = []): static
    {
        $this->purge($url);
        $this->fetchUrls[] = $url;

        return $this;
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
        return $this->purgeGatewayTags('uri');
    }

    /**
     * Purges assets and transforms.
     */
    public function clearAssets(): static
    {
        return $this->purgeGatewayTags('cdn', 'rasterize');
    }

    /**
     * Purges tags the gateway and CDN add themselves, given without their `{environmentId}:` prefix, such as `uri`.
     */
    private function purgeGatewayTags(string ...$tags): static
    {
        array_push($this->gatewayTags, ...$tags);

        return $this;
    }

    public function flush(): int
    {
        [$purgeTags, $staleTags, $gatewayTags, $fetchUrls, $prefixes] =
            [$this->purgeTags, $this->staleTags, $this->gatewayTags, $this->fetchUrls, $this->prefixes];
        $this->purgeTags = $this->staleTags = $this->gatewayTags = $this->fetchUrls = $this->prefixes = [];

        $environmentId = self::environmentId();
        $overflow = $this->tags->overflowTag();
        $purgeTags = array_values(array_unique([
            ...($purgeTags === [] ? [] : [...$this->tags->encode($purgeTags), $overflow]),
            ...array_map(fn (string $tag): string => "{$environmentId}:{$tag}", $gatewayTags),
        ]));
        $staleTags = $staleTags === [] ? [] : [...$this->tags->encode($staleTags), $overflow];
        $fetchUrls = array_values(array_unique($fetchUrls));

        $requests = array_filter([
            ['purge', $fetchUrls === [] ? ['tags' => $purgeTags] : ['tags' => $purgeTags, 'fetchUrls' => $fetchUrls]],
            ['invalidate', ['tags' => $staleTags]],
            ['purge', ['prefixes' => array_values(array_unique(array_filter($prefixes)))]],
        ], fn (array $request): bool => array_first($request[1]) !== []);

        // Each request is sent even if an earlier one fails, so one failure doesn't drop the other purges.
        $failure = null;

        foreach ($requests as [$action, $payload]) {
            try {
                $this->send($environmentId, $action, $payload);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return count($requests);
    }

    private static function environmentId(): string
    {
        $environmentId = config('cloud.environment_id');

        if (! is_string($environmentId) || $environmentId === '') {
            throw new RuntimeException('Static cache purges require an environment ID.');
        }

        return $environmentId;
    }

    /** @param array<string, list<string>> $payload */
    private function send(string $environmentId, string $action, array $payload): void
    {
        $signingKey = config('cloud.signing_key');

        if (! is_string($signingKey) || $signingKey === '') {
            throw new RuntimeException('Gateway API requests require a signing key.');
        }

        Log::info('Purging Craft Cloud static cache.', $payload);

        Http::withRequestMiddleware(static function (RequestInterface $request) use ($signingKey): MessageInterface {
            $created = time();

            return new Signer(new HmacSha256($signingKey))->sign(
                $request,
                ['@method', '@target-uri'],
                [
                    'signatureId' => 'sig',
                    'keyid' => 'hmac',
                    'created' => $created,
                    'expires' => $created + 300,
                    'tag' => 'craft-cloud',
                ],
            );
        })
            ->timeout(40)
            ->post(
                rtrim(
                    (string) config('cloud.gateway_base_url'),
                    characters: '/',
                )
                .'/api/'
                .rawurlencode($environmentId)
                ."/cache/{$action}",
                $payload,
            )
            ->throw();
    }
}

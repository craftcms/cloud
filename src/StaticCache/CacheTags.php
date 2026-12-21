<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache;

use FOS\HttpCache\TagHeaderFormatter\TagHeaderFormatter;

/**
 * Craft Cloud's cache tags, as sent in the `Cache-Tag` header and purged through the gateway.
 *
 * Craft's tags are hashed to `{shortEnvironmentId}{crc32}`, so they're short, safe in a header, and unique to the
 * environment. The header stays within Cloudflare's limits of 1,000 tags and 16 KiB. When tags are dropped, the
 * `overflow` tag is added first. The gateway and CDN add their own tags, such as `uri:{path}` and `cdn`, prefixed with
 * the full environment ID.
 */
class CacheTags implements TagHeaderFormatter
{
    private const int MAX_TAGS = 1000;

    private const int MAX_BYTES = 16_384;

    public function __construct(
        private readonly string $environmentId,
    ) {}

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    public function hash(array $tags): array
    {
        $prefix = substr($this->environmentId, 0, 8);

        return array_values(array_unique(array_map(fn (string $tag): string => sprintf('%s%x', $prefix, crc32($tag)), $tags)));
    }

    /**
     * A tag the gateway or CDN adds itself, such as `uri:/news` for a page or `cdn` for assets.
     */
    public function gatewayTag(string $name): string
    {
        return "{$this->environmentId}:{$name}";
    }

    /**
     * The tag of pages whose tags didn't all fit in the header.
     */
    public function overflowTag(): string
    {
        return $this->gatewayTag('overflow');
    }

    public function getTagsHeaderName(): string
    {
        return 'Cache-Tag';
    }

    /** @param  array<string>  $tags */
    public function getTagsHeaderValue(array $tags): string
    {
        $tags = $this->hash(array_values($tags));
        $bounded = $this->truncate($tags);

        if (count($bounded) !== count($tags)) {
            $bounded = $this->truncate([$this->overflowTag(), ...$tags]);
        }

        return implode(',', $bounded);
    }

    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    private function truncate(array $tags): array
    {
        $result = [];
        $length = 0;

        foreach ($tags as $tag) {
            $length += strlen($tag) + ($result === [] ? 0 : 1);

            if (count($result) === self::MAX_TAGS || $length > self::MAX_BYTES) {
                break;
            }

            $result[] = $tag;
        }

        return $result;
    }
}

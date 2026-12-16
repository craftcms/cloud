<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use FOS\HttpCache\TagHeaderFormatter\TagHeaderFormatter;

/**
 * Craft Cloud's cache tag format, used for the `Cache-Tag` header and for tag purges, so purges match what was sent.
 *
 * Each tag is hashed to `{shortEnvironmentId}{crc32}`, so it's short, safe in a header, and unique to the environment.
 * The header stays within Cloudflare's limits of 1,000 tags and 16 KiB. When tags are dropped, {@see overflowTag()} is
 * added first, and {@see Gateway} purges it with every tag purge.
 */
class CacheTags implements TagHeaderFormatter
{
    /**
     * @param  list<string>  $tags
     * @return list<string>
     */
    public function encode(array $tags): array
    {
        $prefix = substr((string) config('cloud.environment_id'), offset: 0, length: 8);

        return array_values(array_unique(array_map(fn (string $tag): string => sprintf('%s%x', $prefix, crc32($tag)), $tags)));
    }

    public function overflowTag(): string
    {
        return config('cloud.environment_id').':overflow';
    }

    public function getTagsHeaderName(): string
    {
        return 'Cache-Tag';
    }

    /** @param array<string> $tags */
    public function getTagsHeaderValue(array $tags): string
    {
        $tags = $this->encode(array_values($tags));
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

            if (count($result) === 1000 || $length > 16_384) {
                break;
            }

            $result[] = $tag;
        }

        return $result;
    }
}

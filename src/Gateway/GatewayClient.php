<?php

declare(strict_types=1);

namespace CraftCms\Cloud\Gateway;

use CraftCms\Cloud\Signing\RequestSigner;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends signed requests to the environment's Craft Cloud gateway API.
 */
class GatewayClient
{
    public function __construct(
        private readonly string $url,
        private readonly string $environmentId,
        private readonly RequestSigner $signer,
    ) {}

    /**
     * Removes cached responses with any of the tags, and has the gateway fetch the URLs again.
     *
     * @param  list<string>  $tags
     * @param  list<string>  $fetchUrls
     */
    public function purgeTags(array $tags, array $fetchUrls = []): void
    {
        $this->post('cache/purge', $fetchUrls === [] ? ['tags' => $tags] : ['tags' => $tags, 'fetchUrls' => $fetchUrls]);
    }

    /**
     * Marks cached responses with any of the tags stale, so they're revalidated instead of removed.
     *
     * @param  list<string>  $tags
     */
    public function invalidateTags(array $tags): void
    {
        $this->post('cache/invalidate', ['tags' => $tags]);
    }

    /**
     * Removes cached responses whose URLs start with any of the prefixes, such as `example.com/blog`.
     *
     * @param  list<string>  $prefixes
     */
    public function purgePrefixes(array $prefixes): void
    {
        $this->post('cache/purge', ['prefixes' => $prefixes]);
    }

    /**
     * @param  array<string, list<string>>  $payload
     */
    private function post(string $path, array $payload): void
    {
        Log::info("Sending Craft Cloud gateway request: {$path}", $payload);

        $this->request()->post($path, $payload)->throw();
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->url, '/').'/api/'.rawurlencode($this->environmentId).'/')
            ->withRequestMiddleware($this->signer->sign(...))
            ->timeout(40);
    }
}

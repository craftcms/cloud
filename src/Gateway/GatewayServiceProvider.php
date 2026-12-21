<?php

declare(strict_types=1);

namespace CraftCms\Cloud\Gateway;

use CraftCms\Cloud\Signing\RequestSigner;
use Illuminate\Support\ServiceProvider;
use Override;
use RuntimeException;

class GatewayServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        // Resolved when a request is sent, so a missing setting fails that request, not whatever queued it.
        $this->app->singleton(GatewayClient::class, fn () => new GatewayClient(
            (string) config('cloud.gateway.url'),
            self::required('environment_id'),
            new RequestSigner(self::required('signing_key')),
        ));
    }

    private static function required(string $key): string
    {
        $value = config("cloud.{$key}");

        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Craft Cloud gateway requests require `cloud.{$key}`.");
        }

        return $value;
    }
}

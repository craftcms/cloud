<?php

declare(strict_types=1);

namespace CraftCms\Cloud;

use CraftCms\Cms\Config\GeneralConfig;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * The `craft-cloud` disk driver: an S3 disk on the project's Craft Cloud bucket, with CDN URLs.
 *
 * ```php
 * // config/filesystems.php
 * 'images' => ['driver' => 'craft-cloud', 'prefix' => 'images'],
 * ```
 *
 * The disk is in the environment's `assets` folder, or another one with `root`, such as `storage`. `prefix` and other
 * options work as they do on any Laravel disk. The bucket, credentials and URL come from the `CRAFT_CLOUD_*` variables,
 * which Craft Cloud sets. Resolving the disk without them throws, so the driver never stands in for another disk.
 */
class Disks
{
    public const string DRIVER = 'craft-cloud';

    /** Upload sessions and temporary asset uploads on Craft Cloud. */
    public const string TMP = 'craft-cloud-tmp';

    /** Soft-deleted assets' files on Craft Cloud, until garbage collection deletes them. */
    public const string TRASH = 'craft-cloud-trash';

    public static function extend(Container $app): void
    {
        self::afterResolving($app, 'filesystem', static function (FilesystemManager $manager): void {
            $manager->extend(
                self::DRIVER,
                fn (mixed $app, array $config) => $manager->build(Disks::config($config)),
            );
        });
    }

    /**
     * Points Craft's own storage at the bucket, since the function's disk doesn't outlive an invocation: upload
     * sessions and temporary asset uploads go to `craft-cloud-tmp`, and soft-deleted assets' files to
     * `craft-cloud-trash`, so they can be restored. Settings and disks the project chose are left alone. Core
     * redefines its own `craft-tmp` and `craft-asset-temp` disks when it boots, so this changes Craft's settings
     * rather than those disks.
     */
    public static function configureCraftStorage(Container $app): void
    {
        foreach ([self::TMP => 'storage/tmp', self::TRASH => 'storage/trash'] as $disk => $root) {
            if (! Config::has('filesystems.disks.'.$disk)) {
                Config::set('filesystems.disks.'.$disk, ['driver' => self::DRIVER, 'root' => $root]);
            }
        }

        self::afterResolving($app, GeneralConfig::class, static function (GeneralConfig $config): void {
            $config->assets->uploadSessionDisk ??= self::TMP;
            $config->assets->tempUploadDisk ??= self::TMP;
            $config->assets->trashDisk ??= self::TRASH;
        });
    }

    /**
     * Returns the `s3` disk config for a `craft-cloud` disk config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function config(array $config): array
    {
        $required = [
            'CRAFT_CLOUD_PROJECT_ID' => self::env('CRAFT_CLOUD_PROJECT_ID'),
            'CRAFT_CLOUD_ENVIRONMENT_ID' => self::env('CRAFT_CLOUD_ENVIRONMENT_ID'),
            'CRAFT_CLOUD_REGION or AWS_REGION' => self::env('CRAFT_CLOUD_REGION') ?? self::env('AWS_REGION'),
        ];
        $missing = array_keys(array_filter($required, static fn (?string $value): bool => $value === null));

        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf(
                'The `craft-cloud` disk driver needs %s to be set.',
                implode(', ', $missing),
            ));
        }

        [$bucket, $environmentId, $region] = array_values($required);
        $endpoint = self::env('CRAFT_CLOUD_STORAGE_ENDPOINT');
        $root = is_string($config['root'] ?? null) ? $config['root'] : 'assets';

        // Without an access key, the SDK finds credentials itself, such as the function's role
        $credentials = array_filter([
            'key' => self::env('CRAFT_CLOUD_ACCESS_KEY'),
            'secret' => self::env('CRAFT_CLOUD_ACCESS_SECRET'),
            'token' => self::env('CRAFT_CLOUD_ACCESS_TOKEN'),
        ]);

        return [
            'visibility' => 'private',
            ...$config,
            ...$credentials,
            'driver' => 's3',
            'bucket' => $bucket,
            'region' => $region,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => $endpoint !== null,
            'root' => $environmentId.'/'.trim($root, '/'),
            // Laravel appends the root and prefix to S3 disks' URLs
            'url' => rtrim(self::env('CRAFT_CLOUD_CDN_BASE_URL') ?? 'https://cdn.craft.cloud', '/'),
        ];
    }

    /**
     * Returns a variable from the function's environment, or `null` if it's unset or empty.
     */
    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Like {@see ServiceProvider::callAfterResolving()}, in case something resolved it early.
     */
    private static function afterResolving(Container $app, string $abstract, callable $callback): void
    {
        $app->afterResolving($abstract, $callback);

        if ($app->resolved($abstract)) {
            $callback($app->make($abstract));
        }
    }
}

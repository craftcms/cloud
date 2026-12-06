<?php

declare(strict_types=1);

use CraftCms\Cms\Config\GeneralConfig;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

const CLOUD_BUCKET = [
    'CRAFT_CLOUD_PROJECT_ID' => 'project-bucket',
    'CRAFT_CLOUD_ENVIRONMENT_ID' => 'environment-id',
    'CRAFT_CLOUD_REGION' => 'us-west-2',
];

const CLOUD_SERVER_KEYS = [
    ...CLOUD_BUCKET,
    'AWS_REGION' => null,
    'CRAFT_CLOUD_ACCESS_KEY' => null,
    'CRAFT_CLOUD_ACCESS_SECRET' => null,
    'CRAFT_CLOUD_ACCESS_TOKEN' => null,
    'CRAFT_CLOUD_STORAGE_ENDPOINT' => null,
    'CRAFT_CLOUD_CDN_BASE_URL' => null,
];

/**
 * Sets `$_SERVER` variables for the test, which are removed again after it.
 *
 * @param  array<string, string>  $values
 */
function cloud_env(array $values): void
{
    $_SERVER = [...$_SERVER, ...$values];
}

beforeEach(function (): void {
    $this->savedServer = array_intersect_key($_SERVER, CLOUD_SERVER_KEYS);
    $_SERVER = array_diff_key($_SERVER, CLOUD_SERVER_KEYS);

    config(['filesystems.disks.images' => ['driver' => 'craft-cloud', 'prefix' => 'images']]);
});

afterEach(function (): void {
    $_SERVER = [...array_diff_key($_SERVER, CLOUD_SERVER_KEYS), ...$this->savedServer];
});

it('puts craft-cloud disks in the project bucket, under the environment, with CDN URLs', function (): void {
    $credentials = ['key' => 'access-key', 'secret' => 'access-secret', 'token' => 'access-token'];
    cloud_env([
        ...CLOUD_BUCKET,
        'CRAFT_CLOUD_ACCESS_KEY' => $credentials['key'],
        'CRAFT_CLOUD_ACCESS_SECRET' => $credentials['secret'],
        'CRAFT_CLOUD_ACCESS_TOKEN' => $credentials['token'],
    ]);
    $this->registerCloud(onCloud: true);

    $disk = Storage::disk('images');

    expect($disk)
        ->toBeInstanceOf(AwsS3V3Adapter::class)
        ->and($disk->getConfig())
        ->toMatchArray(['bucket' => 'project-bucket', 'region' => 'us-west-2', 'visibility' => 'private', 'credentials' => $credentials])
        ->and($disk->path('photo.jpg'))
        ->toBe('environment-id/assets/images/photo.jpg')
        ->and($disk->url('photo.jpg'))
        ->toBe('https://cdn.craft.cloud/environment-id/assets/images/photo.jpg');
});

it('works off Craft Cloud with a bucket, storage endpoint and CDN base URL', function (): void {
    cloud_env([
        ...CLOUD_BUCKET,
        'CRAFT_CLOUD_STORAGE_ENDPOINT' => 'http://minio:9000',
        'CRAFT_CLOUD_CDN_BASE_URL' => 'https://cdn.example.test',
    ]);
    $this->registerCloud(onCloud: false);

    $disk = Storage::disk('images');

    expect($disk)
        ->toBeInstanceOf(AwsS3V3Adapter::class)
        ->and($disk->getConfig())
        ->toMatchArray(['endpoint' => 'http://minio:9000', 'use_path_style_endpoint' => true])
        ->and($disk->url('photo.jpg'))
        ->toBe('https://cdn.example.test/environment-id/assets/images/photo.jpg');
});

it('says which variables are missing when a disk is resolved without a bucket', function (): void {
    // Registering is fine; only resolving the disk throws
    cloud_env(['AWS_REGION' => 'us-west-2', 'CRAFT_CLOUD_ENVIRONMENT_ID' => '']);
    $this->registerCloud(onCloud: false);

    expect(fn () => Storage::disk('images'))->toThrow(
        InvalidArgumentException::class,
        'The `craft-cloud` disk driver needs CRAFT_CLOUD_PROJECT_ID, CRAFT_CLOUD_ENVIRONMENT_ID to be set.',
    );
});

it('keeps the disk’s other options, and its root within the environment', function (): void {
    cloud_env(CLOUD_BUCKET);
    config(['filesystems.disks.storage' => [
        'driver' => 'craft-cloud',
        'root' => '/storage/',
        'bucket' => 'other-bucket',
        'url' => 'https://other.example.test',
        'visibility' => 'public',
        'asset_transformer' => 'craft-cloud',
    ]]);
    $this->registerCloud(onCloud: true);

    $disk = Storage::disk('storage');

    expect($disk->getConfig())
        ->toMatchArray([
            'bucket' => 'project-bucket',
            'visibility' => 'public',
            'asset_transformer' => 'craft-cloud',
        ])
        ->and($disk->url('debug.log'))
        ->toBe('https://cdn.craft.cloud/environment-id/storage/debug.log');
});

it('puts upload sessions, temporary asset uploads and trashed files in the bucket on Craft Cloud', function (): void {
    cloud_env(CLOUD_BUCKET);
    $this->registerCloud(onCloud: true);

    expect(app(GeneralConfig::class)->assets)
        ->getUploadSessionDisk()->toBe('craft-cloud-tmp')
        ->getTempUploadDisk()->toBe('craft-cloud-tmp')
        ->getTrashDisk()->toBe('craft-cloud-trash')
        ->and(Storage::disk('craft-cloud-tmp')->path('photo.jpg'))
        ->toBe('environment-id/storage/tmp/photo.jpg')
        ->and(Storage::disk('craft-cloud-trash')->path('42.jpg'))
        ->toBe('environment-id/storage/trash/42.jpg');
});

it('leaves Craft’s storage disks alone off Craft Cloud', function (): void {
    cloud_env(CLOUD_BUCKET);
    $this->registerCloud(onCloud: false);

    expect(config()->getMany(['filesystems.disks.craft-cloud-tmp', 'filesystems.disks.craft-cloud-trash']))
        ->each->toBeNull()
        ->and(app(GeneralConfig::class)->assets)
        ->getUploadSessionDisk()->toBe('craft-tmp')
        ->getTempUploadDisk()->toBe('craft-asset-temp')
        ->getTrashDisk()->toBeNull();
});

it('leaves storage disks the project has chosen alone', function (): void {
    cloud_env(CLOUD_BUCKET);
    $config = app(GeneralConfig::class)->assets;
    $config->uploadSessionDisk = 'project-uploads';
    $config->tempUploadDisk = 'project-temp';
    $config->trashDisk = 'project-trash';
    $this->registerCloud(onCloud: true);

    expect($config)
        ->getUploadSessionDisk()->toBe('project-uploads')
        ->getTempUploadDisk()->toBe('project-temp')
        ->getTrashDisk()->toBe('project-trash');
});

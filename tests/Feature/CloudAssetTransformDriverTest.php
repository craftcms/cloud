<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use CraftCms\Cloud\Transforms\AssetCdn;
use CraftCms\Cloud\Transforms\CloudAssetTransformDriver;
use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformer;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\CraftAssetTransformDriver;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use GuzzleHttp\Psr7\HttpFactory;
use HttpMessageSignatures\Algorithm\HmacSha256;
use HttpMessageSignatures\Exception\VerificationException;
use HttpMessageSignatures\Url\UrlSigningConfig;
use HttpMessageSignatures\Url\UrlVerifier;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Uri\Components\Query;

const CDN_URL = 'https://cdn.craft.cloud/test-environment/assets';

function s3_disk(array $config): AwsS3V3Adapter
{
    $adapter = new LocalFilesystemAdapter(sys_get_temp_dir());

    return new AwsS3V3Adapter(new Filesystem($adapter), $adapter, $config, new S3Client([
        'region' => 'us-east-1',
        'credentials' => false,
    ]));
}

function transform_asset(
    string $filename,
    string $disk = 'cloud',
    ?array $focalPoint = null,
    ?array $size = null,
    bool $hasUrls = true,
): Asset {
    $asset = new class(['siteId' => 1, 'filename' => $filename, 'folderPath' => 'tests/']) extends Asset
    {
        public Volume $volume;

        public function getVolume(): Volume
        {
            return $this->volume;
        }
    };
    $asset->volume = new Volume(['disk' => $disk, 'hasUrls' => $hasUrls]);

    if ($focalPoint !== null) {
        $asset->kind = 'image';
        $asset->setFocalPoint($focalPoint);
    }

    if ($size !== null) {
        $asset->kind = 'image';
        [$width, $height] = $size;
        $asset->setWidth($width);
        $asset->setHeight($height);
    }

    return $asset;
}

/**
 * Verifies a URL like the Cloud gateway does: without `v`, over `@path` and `@query`, with the signature in `s`.
 */
function gateway_verifies(string $url, string $key = 'test-signing-key'): bool
{
    [$base, $query] = explode('?', $url, limit: 2) + [1 => ''];
    $query = implode('&', array_filter(
        explode('&', $query),
        static fn (string $pair): bool => ! str_starts_with($pair, 'v='),
    ));
    $verifier = new UrlVerifier(
        new HmacSha256($key),
        new HttpFactory,
        new UrlSigningConfig(components: ['@path', '@query'], signatureParam: 's'),
    );

    try {
        return $verifier->verify("{$base}?{$query}");
    } catch (VerificationException) {
        return false;
    }
}

beforeEach(function (): void {
    config()->set('filesystems.disks', [
        'cloud' => ['driver' => 'craft-cloud'],
        'dev-local' => ['driver' => 'local', 'root' => sys_get_temp_dir(), 'url' => '/uploads'],
    ]);

    // Like the `craft-cloud` disk driver: an S3 disk on the project's bucket, with CDN URLs
    Storage::extend('craft-cloud', fn ($app, array $config) => s3_disk([
        ...$config,
        'bucket' => 'cloud-project',
        'root' => 'test-environment/assets',
        'url' => 'https://cdn.craft.cloud',
    ]));

    $this->craftDriver = new class implements AssetTransformDriver
    {
        /** @var list<AssetTransformRequest> */
        public array $requests = [];

        public function definition(): AssetTransformDriverDefinition
        {
            return new AssetTransformDriverDefinition;
        }

        public function transform(AssetTransformRequest $request): AssetTransformResult
        {
            $this->requests[] = $request;

            return new AssetTransformResult(url: 'https://example.test/craft-transform.jpg', mimeType: 'image/jpeg');
        }
    };
    // `instance()` would be skipped, since core builds the craft driver with parameters
    $craftDriver = $this->craftDriver;
    $this->app->bind(CraftAssetTransformDriver::class, fn () => $craftDriver);
    $this->driver = new CloudAssetTransformDriver(app(AssetTransformers::class), new AssetCdn('test-signing-key'));
    $this->transform = fn (
        Asset $asset,
        array $parameters,
    ): AssetTransformResult => $this->driver->transform(new AssetTransformRequest(
        asset: $asset,
        transformer: new AssetTransformer('craft-cloud'),
        parameters: $parameters,
    ));
});

it('returns signed Cloudflare image URLs for images on Cloud disks', function (): void {
    $asset = transform_asset('photo.jpg', focalPoint: ['x' => 0.57, 'y' => 0.7707], size: [4000, 3000]);

    $result = ($this->transform)($asset, [
        'format' => 'webp',
        'height' => 750,
        'mode' => 'crop',
        'position' => 'top-center',
        'width' => 1200,
    ]);

    expect($result->url)->toStartWith(CDN_URL.'/tests/photo.jpg?');
    expect(Query::fromUri($result->url)->parameters())->toEqual([
        'width' => '1200',
        'height' => '750',
        'format' => 'webp',
        'fit' => 'cover',
        'gravity' => ['x' => '0.57', 'y' => '0.7707'],
        's' => Query::fromUri($result->url)->get('s'),
    ]);
    expect([$result->mimeType, $result->width, $result->height])->toBe(['image/webp', 1200, 750]);
    expect(gateway_verifies($result->url))->toBeTrue();
});

it('follows images.upscale when a transform doesn’t set upscale', function (): void {
    Cms::config()->images->upscale = false;

    $result = ($this->transform)(transform_asset('photo.jpg', size: [800, 600]), ['mode' => 'fit', 'width' => 1600]);

    expect(Query::fromUri($result->url)->get('fit'))->toBe('scale-down');
    expect([$result->width, $result->height])->toBe([800, 600]);
});

it('adds the asset revision after signing', function (): void {
    Cms::config()->assets->revUrls = true;
    $asset = transform_asset('test image.jpg');
    $asset->dateModified = new DateTime('@1700000000');

    $result = ($this->transform)($asset, ['height' => 100, 'width' => 100]);

    expect($result->url)->toStartWith(CDN_URL.'/tests/test%20image.jpg?');
    expect($result->url)->toMatch('/&s=[^&]+&v=1700000000$/');
    expect(gateway_verifies($result->url))->toBeTrue();
});

it('rasterizes PDFs', function (array $parameters, array $expected, string $mimeType): void {
    $result = ($this->transform)(transform_asset('document.pdf'), $parameters);

    expect($result->url)->toStartWith(CDN_URL.'/tests/document.pdf?');
    expect(Query::fromUri($result->url)->parameters())->toMatchArray($expected);
    expect([$result->mimeType, $result->width])->toBe([$mimeType, null]);
})->with([
    'negotiated format' => [
        ['height' => 320, 'mode' => 'crop', 'width' => 320],
        ['fit' => 'cover', 'format' => 'auto', 'height' => '320', 'width' => '320'],
        'image/png',
    ],
    'page and format' => [
        ['format' => 'webp', 'height' => 480, 'mode' => 'fit', 'page' => 2, 'upscale' => false, 'width' => 640],
        ['fit' => 'scale-down', 'format' => 'webp', 'height' => '480', 'page' => '2', 'width' => '640'],
        'image/webp',
    ],
]);

it('hands assets the CDN can’t serve to the craft transformer', function (Asset $asset): void {
    $result = ($this->transform)($asset, [
        'blur' => 5,
        'mode' => 'fit',
        'width' => 100,
    ]);

    expect($result->url)->toBe('https://example.test/craft-transform.jpg');
    expect($this->craftDriver->requests)->toHaveCount(1);
    expect($this->craftDriver->requests[0]->transformer)->toEqual(new AssetTransformer('craft'));
    expect($this->craftDriver->requests[0]->parameters)->toBe(['mode' => 'fit', 'width' => 100]);
})->with([
    'disk that isn’t S3' => fn () => transform_asset('photo.jpg', disk: 'dev-local'),
    'volume without public URLs' => fn () => transform_asset('photo.jpg', hasUrls: false),
]);

it('does not transform unsupported files', function (string $filename, array $config): void {
    foreach ($config as $setting => $value) {
        Cms::config()->images->$setting = $value;
    }

    ($this->transform)(transform_asset($filename), ['width' => 100]);
})->with([
    'unsupported extension' => ['archive.tiff', []],
    'GIFs when disabled' => ['animation.gif', ['transformGifs' => false]],
    'SVGs when disabled' => ['logo.svg', ['transformSvgs' => false]],
])->throws(NotSupportedException::class);

it('declares only the Cloudflare options core has no parameter for', function (): void {
    $rules = $this->driver->definition()->parameterRules;

    expect($rules)->toHaveKeys(['blur', 'gravity', 'page', 'zoom']);
    expect($rules)->not->toHaveKeys(['fit', 'format', 'quality', 'width']);
});

<?php

declare(strict_types=1);

namespace CraftCms\Cloud\Transforms;

use CraftCms\Cms\Asset\AssetTransformers;
use CraftCms\Cms\Asset\Contracts\AssetTransformDriver;
use CraftCms\Cms\Asset\Data\AssetTransformDriverDefinition;
use CraftCms\Cms\Asset\Data\AssetTransformer;
use CraftCms\Cms\Asset\Data\AssetTransformRequest;
use CraftCms\Cms\Asset\Data\AssetTransformResult;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Image\Data\ImageTransform;
use CraftCms\Cms\Image\ImageHelper;
use CraftCms\Cms\Shared\Exceptions\NotSupportedException;
use CraftCms\Cms\Support\File;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Arr;

/**
 * Transforms images and PDFs with signed Cloudflare image URLs on Craft Cloud’s asset CDN.
 *
 * On Craft Cloud, the provider defines a `craft-cloud` transformer that uses it and makes it the `defaultTransformer`,
 * unless the project set its own. Assets the CDN can’t serve, on volumes without public URLs or disks that aren’t S3,
 * go to the `craft` transformer.
 */
class CloudAssetTransformDriver implements AssetTransformDriver
{
    public const string DRIVER = 'craft-cloud';

    /** Source extensions the gateway transforms. */
    private const array EXTENSIONS = ['avif', 'gif', 'heic', 'heif', 'jpeg', 'jpg', 'pdf', 'png', 'svg', 'webp'];

    public function __construct(
        private readonly AssetTransformers $transformers,
        private readonly AssetCdn $cdn,
    ) {}

    public function definition(): AssetTransformDriverDefinition
    {
        return new AssetTransformDriverDefinition(parameterRules: CloudflareOptions::rules());
    }

    public function transform(AssetTransformRequest $request): AssetTransformResult
    {
        $asset = $request->asset;
        $parameters = $request->parameters + ['upscale' => Cms::config()->images->upscale];

        $volume = $asset->getVolume();

        // The CDN only serves public files on S3, and Cloud makes this the default transformer for every volume
        if (! $volume->sourceHasUrls() || ! $volume->sourceDisk() instanceof AwsS3V3Adapter) {
            return $this->transformers
                ->transformer('craft')
                ->transform(new AssetTransformRequest(
                    asset: $asset,
                    transformer: new AssetTransformer('craft'),
                    parameters: Arr::only($request->parameters, ImageTransform::CORE_PARAMETERS),
                    namedTransform: $request->namedTransform,
                    immediately: $request->immediately,
                ));
        }

        $extension = $this->supportedExtension($asset);
        $options = CloudflareOptions::fromParameters(
            $parameters,
            $asset->getHasFocalPoint() ? $asset->getFocalPoint() : null,
        );

        // The gateway only rasterizes PDFs when a format is requested. `auto` lets it pick AVIF or WebP.
        if ($extension === 'pdf') {
            $options['format'] ??= 'auto';
        }

        $format = $parameters['format'] ?? ($extension === 'pdf' ? 'png' : $extension);
        [$width, $height] = $this->outputDimensions($asset, $parameters);

        return new AssetTransformResult(
            url: $this->cdn->transformUrl($asset, $options),
            mimeType: File::getMimeTypeByExtension("transform.{$format}") ?? 'application/octet-stream',
            width: $width,
            height: $height,
        );
    }

    private function supportedExtension(Asset $asset): string
    {
        $extension = strtolower($asset->getExtension());
        $disabled = ['gif' => ! Cms::config()->images->transformGifs, 'svg' => ! Cms::config()->images->transformSvgs];

        if (! in_array($extension, self::EXTENSIONS, strict: true) || ($disabled[$extension] ?? false)) {
            throw new NotSupportedException("Craft Cloud doesn’t transform .{$extension} files.");
        }

        return $extension;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array{?int, ?int}
     */
    private function outputDimensions(Asset $asset, array $parameters): array
    {
        $sourceWidth = $asset->getWidth();
        $sourceHeight = $asset->getHeight();

        if (! $sourceWidth || ! $sourceHeight) {
            return [null, null];
        }

        return ImageHelper::targetDimensions(
            $sourceWidth,
            $sourceHeight,
            filter_var($parameters['width'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            filter_var($parameters['height'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            $parameters['mode'] ?? 'crop',
            filter_var($parameters['upscale'], FILTER_VALIDATE_BOOL),
        );
    }
}

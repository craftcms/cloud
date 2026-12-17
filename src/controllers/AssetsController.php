<?php

namespace craft\cloud\controllers;

use Craft;
use craft\cloud\fs\Fs;
use craft\cloud\Module;
use craft\cloud\traits\VolumeSubpathTrait;
use craft\controllers\AssetsControllerTrait;
use craft\elements\Asset;
use craft\elements\conditions\ElementCondition;
use craft\events\ReplaceAssetEvent;
use craft\fields\Assets as AssetsField;
use craft\helpers\Assets;
use craft\helpers\Db;
use craft\web\Controller;
use DateTime;
use Throwable;
use yii\base\Event;
use yii\base\Exception;
use yii\base\Model;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class AssetsController extends Controller
{
    use AssetsControllerTrait;
    use VolumeSubpathTrait;

    public function actionGetUploadUrl(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();
        $originalFilename = $this->request->getRequiredBodyParam('filename');
        $extension = pathinfo($originalFilename, PATHINFO_EXTENSION);

        // The extension ends up in a signed value, so it can't carry Twig or path characters
        if (!preg_match('/^[a-z0-9]*$/i', $extension)) {
            throw new BadRequestHttpException('Invalid filename.');
        }

        $filename = sprintf('%s.%s', uniqid('upload', true), $extension);
        $fieldId = $this->request->getBodyParam('fieldId');
        $assetId = $this->request->getBodyParam('assetId');
        $folderId = $this->request->getBodyParam('folderId');
        $assetToReplace = null;

        if ($assetId) {
            $assetToReplace = Craft::$app->getAssets()->getAssetById($assetId);
            if (!$assetToReplace) {
                throw new NotFoundHttpException('Asset not found.');
            }
            $folderId = $assetToReplace->folderId;
        }

        if (!$folderId && !$fieldId) {
            throw new BadRequestHttpException('No target destination provided for uploading');
        }

        if (!$folderId) {
            /** @var AssetsField|null $field */
            $field = Craft::$app->getFields()->getFieldById($fieldId);
            $elementId = $this->request->getBodyParam('elementId');
            $siteId = $this->request->getBodyParam('siteId');
            $element = $elementId
                ? Craft::$app->getElements()->getElementById($elementId, null, $siteId)
                : null;

            $folderId = $field->resolveDynamicPathToFolderId($element);
        }

        if (!$folderId) {
            throw new BadRequestHttpException('The target destination provided for uploading is not valid');
        }

        $folder = Craft::$app->getAssets()->findFolder(['id' => $folderId]);

        if (!$folder) {
            throw new BadRequestHttpException('The target folder provided for uploading is not valid');
        }

        if ($assetToReplace) {
            $this->requireVolumePermissionByAsset('replaceFiles', $assetToReplace);
            $this->requirePeerVolumePermissionByAsset('replacePeerFiles', $assetToReplace);
        } else {
            $this->requireVolumePermissionByFolder('saveAssets', $folder);
        }

        $volume = $folder->getVolume();
        $pathInVolume = sprintf('%s%s%s', $this->volumeSubpath($volume), $folder->path, $filename);

        /** @var Fs $fs */
        $fs = $folder->getVolume()->getFs();

        // TODO: use setting for expiry
        // TODO: tagging isn't working
        $url = $fs->presignedUrl('PutObject', $pathInVolume, new DateTime('+20 minutes'));

        return $this->asJson([
            'url' => $url,
            'originalFilename' => $originalFilename,
            'targetFilename' => Assets::prepareAssetName($originalFilename),
            'filename' => Craft::$app->getSecurity()->hashData($filename, $this->uploadFilenameKey()),
            'bucket' => $fs->getBucketName(),
            'key' => $fs->createBucketPath($pathInVolume)->toString(),
            'folderId' => $folder->id,
        ]);
    }

    public function actionCreateAsset(): Response
    {
        $this->requireAcceptsJson();

        $filename = $this->uploadedFilename($this->request->getRequiredBodyParam('filename'));
        $originalFilename = $this->request->getRequiredBodyParam('originalFilename');
        $targetFilename = $this->request->getRequiredBodyParam('targetFilename');
        $elementsService = Craft::$app->getElements();
        $lastModifiedMs = (int) $this->request->getBodyParam('lastModified');
        $dateModified = $lastModifiedMs
            ? DateTime::createFromFormat('U', (string) floor($lastModifiedMs / 1000))
            : new DateTime();

        if (!$filename) {
            throw new BadRequestHttpException('No file was uploaded');
        }

        $folderId = (int)$this->request->getBodyParam('folderId') ?: null;

        // TODO: do I need to account for fieldId, since we resolve it in get-url?
        $fieldId = (int)$this->request->getBodyParam('fieldId') ?: null;

        if (!$folderId && !$fieldId) {
            throw new BadRequestHttpException('No target destination provided for uploading');
        }

        $assets = Craft::$app->getAssets();
        $selectionCondition = null;
        $element = null;

        if ($fieldId) {
            /** @var AssetsField|null $field */
            $field = Craft::$app->getFields()->getFieldById((int)$fieldId);

            if (!$field instanceof AssetsField) {
                throw new BadRequestHttpException('The field provided is not an Assets field');
            }

            if ($elementId = $this->request->getBodyParam('elementId')) {
                $siteId = $this->request->getBodyParam('siteId') ?: null;
                $element = $elementsService->getElementById($elementId, null, $siteId);
            }

            $folderId = $field->resolveDynamicPathToFolderId($element);
            $selectionCondition = $field->getSelectionCondition();
            if ($selectionCondition instanceof ElementCondition) {
                $selectionCondition->referenceElement = $element;
            }
        }

        if (empty($folderId)) {
            throw new BadRequestHttpException('The target destination provided for uploading is not valid');
        }

        $folder = $assets->findFolder(['id' => $folderId]);

        if (!$folder) {
            throw new BadRequestHttpException('The target folder provided for uploading is not valid');
        }

        // Check the permissions to upload in the resolved folder.
        $this->requireVolumePermissionByFolder('saveAssets', $folder);
        $this->requireNewUpload($folder->id, $filename);

        $asset = new Asset();
        $asset->setFilename($filename);
        $asset->setVolumeId($folder->volumeId);
        $asset->uploaderId = Craft::$app->getUser()->getId();
        $asset->avoidFilenameConflicts = true;
        $asset->dateModified = $dateModified;

        // Setting newFolderId, so that extension validation on newLocation occurs
        $asset->newFolderId = $folder->id;

        // Setting these so that Asset::_relocateFile doesn't try to download
        $asset->folderId = $folder->id;

        // Handle special characters that have been encoded from the presigned URL
        $asset->folderPath = is_string($folder->path) ? Fs::urlEncodePathSegments($folder->path) : $asset->folderPath;

        $this->setUploadedAssetMetadata($asset, $filename, $originalFilename);

        if (!$selectionCondition) {
            $asset->newFilename = $targetFilename;
        }

        if ($originalFilename) {
            $asset->title = Assets::filename2Title(pathinfo($originalFilename, PATHINFO_FILENAME));
        }

        $asset->setScenario(Asset::SCENARIO_CREATE);
        $saved = $this->saveAsset($asset);

        // In case of error, let user know about it.
        if (!$saved) {
            // TODO: delete stray file
            $errors = $asset->getFirstErrors();
            return $this->asFailure(implode("\n", $errors));
        }

        if ($selectionCondition) {
            if (!$selectionCondition->matchElement($asset)) {
                // delete and reject it
                $elementsService->deleteElement($asset, true);
                return $this->asFailure(Craft::t('app', '{filename} isn’t selectable for this field.', [
                    'filename' => $originalFilename,
                ]));
            }

            $asset->newFilename = $targetFilename;
            $asset->setScenario(Asset::SCENARIO_MOVE);

            if (!$elementsService->saveElement($asset)) {
                $errors = $asset->getFirstErrors();
                return $this->asJson([
                    'error' => $this->asFailure(implode("\n", $errors)),
                ]);
            }
        }

        if ($asset->conflictingFilename !== null) {
            $conflictingAsset = Asset::findOne(['folderId' => $folder->id, 'filename' => $asset->conflictingFilename]);

            return $this->asJson([
                'conflict' => Craft::t('app', 'A file with the name “{filename}” already exists.', ['filename' => $asset->conflictingFilename]),
                'assetId' => $asset->id,
                'filename' => $asset->conflictingFilename,
                'conflictingAssetId' => $conflictingAsset->id ?? null,
                'suggestedFilename' => $asset->suggestedFilename,
                'conflictingAssetUrl' => ($conflictingAsset && ($conflictingAsset->getVolume()->getFs()->hasUrls ?? false))
                    ? $conflictingAsset->getUrl()
                    : null,
            ]);
        }

        return $this->asSuccess(data: [
            'filename' => $asset->getFilename(),
            'assetId' => $asset->id,
        ]);
    }

    public function actionReplaceFile(): Response
    {
        $this->requireAcceptsJson();

        $assetId = $this->request->getBodyParam('assetId');
        $sourceAssetId = $this->request->getBodyParam('sourceAssetId');
        $filename = $this->uploadedFilename($this->request->getBodyParam('filename'));
        $targetFilename = $this->request->getBodyParam('targetFilename');
        $this->requirePlainFilename($targetFilename);

        $lastModifiedMs = (int) $this->request->getBodyParam('lastModified');
        $dateModified = $lastModifiedMs
            ? DateTime::createFromFormat('U', (string) floor($lastModifiedMs / 1000))
            : new DateTime();

        $assets = Craft::$app->getAssets();

        // Must have at least one existing asset (source or target).
        // Must have either target asset or target filename.
        // Must have either uploaded file or source asset.
        if (empty($assetId) && empty($sourceAssetId) && empty($targetFilename)) {
            throw new BadRequestHttpException('Incorrect combination of parameters.');
        }

        $sourceAsset = null;
        $assetToReplace = null;

        if ($assetId && !$assetToReplace = $assets->getAssetById($assetId)) {
            throw new NotFoundHttpException('Asset not found.');
        }

        if ($sourceAssetId && !$sourceAsset = $assets->getAssetById($sourceAssetId)) {
            throw new NotFoundHttpException('Asset not found.');
        }

        // The source asset's file replaces the target's, and then the source asset is deleted,
        // so the user needs replace permissions on both
        if ($assetToReplace) {
            $this->requireVolumePermissionByAsset('replaceFiles', $assetToReplace);
            $this->requirePeerVolumePermissionByAsset('replacePeerFiles', $assetToReplace);
        }
        if ($sourceAsset) {
            $this->requireVolumePermissionByAsset('replaceFiles', $sourceAsset);
            $this->requirePeerVolumePermissionByAsset('replacePeerFiles', $sourceAsset);
        }

        // Handle the Element Action
        if ($assetToReplace !== null && $filename) {
            $this->requireNewUpload($assetToReplace->folderId, $filename);
            $this->setUploadedAssetMetadata($assetToReplace, $filename, $targetFilename);
            $assetToReplace->dateModified = $dateModified;
            if (!$this->replaceAssetFile($assetToReplace, $filename, $targetFilename)) {
                throw new Exception('Unable to replace asset.');
            }
        } elseif ($sourceAsset !== null) {
            // Or replace using an existing Asset

            // See if we can find an Asset to replace.
            if ($assetToReplace === null) {
                if ($targetFilename === null) {
                    throw new Exception('No target filename provided.');
                }

                // Make sure the extension didn't change
                if (pathinfo($targetFilename, PATHINFO_EXTENSION) !== $sourceAsset->getExtension()) {
                    throw new Exception($targetFilename . ' doesn\'t have the original file extension.');
                }

                // The permission checks below need volumeId and uploaderId; without them,
                // they check the temp volume and skip the peer check
                /** @var Asset|null $assetToReplace */
                $assetToReplace = Asset::find()
                    ->select(['elements.id', 'assets.volumeId', 'assets.uploaderId'])
                    ->folderId($sourceAsset->folderId)
                    ->filename(Db::escapeParam($targetFilename))
                    ->one();

                if ($assetToReplace) {
                    $this->requireVolumePermissionByAsset('replaceFiles', $assetToReplace);
                    $this->requirePeerVolumePermissionByAsset('replacePeerFiles', $assetToReplace);
                }
            }

            // If we have an actual asset for which to replace the file, just do it.
            // e.g. triggered by selecting "replace it" in asset index modal
            if ($assetToReplace) {
                // TODO: do this without downloading local file if both Cloud FSs
                $assets->replaceAssetFile(
                    $assetToReplace,
                    $sourceAsset->getCopyOfFile(),
                    $assetToReplace->getFilename()
                );
                Craft::$app->getElements()->deleteElement($sourceAsset);
            } else {
                // TODO: when/how does this occur? (possible dead-code)
                // If all we have is the filename, then make sure that the destination is empty and go for it.
                $volume = $sourceAsset->getVolume();
                $volume->deleteFile(rtrim($sourceAsset->folderPath, '/') . '/' . $targetFilename);
                $sourceAsset->newFilename = $targetFilename;
                // Don't validate required custom fields
                Craft::$app->getElements()->saveElement($sourceAsset);
                $assetId = $sourceAsset->id;
            }
        }

        $resultingAsset = $assetToReplace ?: $sourceAsset;

        return $this->asSuccess(data: [
            'assetId' => $assetId,
            'filename' => $resultingAsset->getFilename(),
            'formattedSize' => $resultingAsset->getFormattedSize(0),
            'formattedSizeInBytes' => $resultingAsset->getFormattedSizeInBytes(false),
            'formattedDateUpdated' => Craft::$app->getFormatter()->asDatetime(
                $resultingAsset->dateUpdated,
                \yii\i18n\Formatter::FORMAT_WIDTH_SHORT,
            ),
            'dimensions' => $resultingAsset->getDimensions(),
        ]);
    }

    public function replaceAssetFile(Asset $asset, string $filename, string $targetFilename): bool
    {
        $assets = Craft::$app->getAssets();

        if ($assets->hasEventHandlers($assets::EVENT_BEFORE_REPLACE_ASSET)) {
            $event = new ReplaceAssetEvent([
                'asset' => $asset,
                'replaceWith' => '',
                'filename' => '',
            ]);
            $assets->trigger($assets::EVENT_BEFORE_REPLACE_ASSET, $event);
            $targetFilename = $event->filename ?: $targetFilename;
        }

        $oldPath = $asset->getPath();
        $asset->uploaderId = Craft::$app->getUser()->getId();
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_REPLACE);
        $asset->setFilename($filename);
        $asset->newFilename = $targetFilename;

        $saved = $this->saveAsset($asset);

        $asset->getVolume()->deleteFile($oldPath);

        // Try again, in case the resulting filename has a tmp suffix from `avoidFilenameConflicts`
        if ($saved && $targetFilename !== $asset->getFilename()) {
            $asset->newFilename = $targetFilename;
            $saved = $this->saveAsset($asset);
        }

        if ($assets->hasEventHandlers($assets::EVENT_AFTER_REPLACE_ASSET)) {
            $assets->trigger($assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent([
                'asset' => $asset,
                'filename' => $filename,
            ]));
        }

        return $saved;
    }

    protected function saveAsset(Asset $asset): bool
    {
        $asset->setScenario(Asset::SCENARIO_CREATE);

        // Set tempFilePath to pass required validation, but unset immediately after
        $asset->tempFilePath = '__tempFilePath__';
        $asset->on(Model::EVENT_AFTER_VALIDATE, function(Event $event) {
            $event->sender->tempFilePath = null;
        });

        return Craft::$app->getElements()->saveElement($asset);
    }

    protected function setUploadedAssetMetadata(Asset $asset, string $filename, ?string $displayFilename = null): void
    {
        try {
            $asset->size = $this->uploadedAssetSize($asset, $filename, $displayFilename);
            [$width, $height] = $this->uploadedImageDimensions($asset, $filename);
            $asset->width = $width;
            $asset->height = $height;
        } catch (Throwable $e) {
            $this->deleteUploadedAsset($asset, $filename);
            throw $e;
        }
    }

    protected function uploadedAssetSize(Asset $asset, string $filename, ?string $displayFilename = null): int
    {
        $size = $asset->getVolume()->getFileSize($asset->getPath($filename));
        $maxUploadSize = Craft::$app->getConfig()->getGeneral()->maxUploadFileSize;

        if ($maxUploadSize && $size > $maxUploadSize) {
            throw new BadRequestHttpException(Craft::t('app', '“{filename}” is too large.', [
                'filename' => $displayFilename ?: $filename,
            ]));
        }

        return $size;
    }

    protected function uploadedImageDimensions(Asset $asset, string $filename): array
    {
        $volume = $asset->getVolume();
        $fs = $volume->getFs();

        // Null dimensions are safer than browser-oriented dimensions for EXIF
        // images, but they can still prevent image-editor use until reindexed.
        return $fs instanceof Fs
            ? $fs->getImageDimensions($this->volumeSubpath($volume) . $asset->getPath($filename)) ?? [null, null]
            : [null, null];
    }

    /**
     * Returns the upload filename that `actionGetUploadUrl()` signed.
     *
     * The filename names an object already in the folder, so only names this
     * server generated are accepted. Otherwise a request could name another
     * user's file and move it into a new asset.
     */
    private function uploadedFilename(mixed $filename): ?string
    {
        if ($filename === null || $filename === '') {
            return null;
        }

        $filename = is_string($filename)
            ? Craft::$app->getSecurity()->validateData($filename, $this->uploadFilenameKey())
            : false;

        if ($filename === false) {
            throw new BadRequestHttpException('Invalid filename.');
        }

        return $filename;
    }

    /**
     * Returns the key that signs upload filenames.
     *
     * It's derived from Cloud's signing key for this purpose only, so other
     * signatures made with either key, such as ESI URLs, transform URLs, or
     * `redirect` params, aren't valid filenames, and signed filenames aren't
     * valid anywhere else.
     */
    private function uploadFilenameKey(): string
    {
        $signingKey = Module::getInstance()->getConfig()->signingKey;

        if (!$signingKey) {
            throw new Exception('Uploads require a signing key.');
        }

        return Craft::$app->getSecurity()->hkdf('sha256', $signingKey, info: 'craft-cloud:upload-filename');
    }

    /**
     * Signed upload filenames don't expire, so once an asset uses one, a replayed
     * signature could take that asset's file, even after another user replaces it.
     * Pending uploads never have an asset yet.
     */
    private function requireNewUpload(int $folderId, string $filename): void
    {
        $exists = Asset::find()
            ->folderId($folderId)
            ->filename(Db::escapeParam($filename))
            ->status(null)
            ->trashed(null)
            ->exists();

        if ($exists) {
            throw new BadRequestHttpException('Invalid filename.');
        }
    }

    /**
     * Filenames are joined onto folder paths, so they can't contain directory separators.
     */
    private function requirePlainFilename(mixed $filename): void
    {
        if (
            $filename !== null &&
            $filename !== '' &&
            (!is_string($filename) || str_contains($filename, '/') || str_contains($filename, '\\'))
        ) {
            throw new BadRequestHttpException('Invalid filename.');
        }
    }

    private function deleteUploadedAsset(Asset $asset, string $filename): void
    {
        try {
            $asset->getVolume()->deleteFile($asset->getPath($filename));
        } catch (Throwable) {
        }
    }
}

<?php

namespace craft\cloud\tests\unit;

use Codeception\Test\Unit;
use Craft;
use craft\cloud\cli\controllers\assets\RepairController;
use craft\cloud\cli\controllers\assets\ReplaceMetadataController;
use craft\cloud\controllers\AssetsController;
use craft\cloud\fs\Fs;
use craft\cloud\Module as CloudModule;
use craft\console\Controller as ConsoleController;
use craft\elements\Asset;
use craft\models\Volume;
use craft\models\VolumeFolder;
use craft\services\Assets as AssetsService;
use ReflectionMethod;
use yii\base\Exception;
use yii\base\Module as BaseModule;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;

class AssetsControllerTest extends Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    private ?string $signingKey;

    protected function _before(): void
    {
        parent::_before();

        if (CloudModule::getInstance() === null) {
            $module = new CloudModule('cloud');
            $module->bootstrap(Craft::$app);
        }

        $config = CloudModule::getInstance()->getConfig();
        $this->signingKey = $config->signingKey;
        $config->signingKey = 'test-signing-key';
    }

    protected function _after(): void
    {
        CloudModule::getInstance()->getConfig()->signingKey = $this->signingKey;

        parent::_after();
    }

    public function testGetUploadUrlRejectsExtensionsWithSpecialCharacters(): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->expects($this->never())->method('findFolder');
        Craft::$app->set('assets', $assetsMock);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson', 'requirePostRequest'])
            ->getMock();

        try {
            foreach (['x.{{ craft }}', 'x.jp g', 'x.jpg\\..\\y', 'x.%2e'] as $filename) {
                $request->setBodyParams(['filename' => $filename, 'folderId' => 1]);
                try {
                    $controller->actionGetUploadUrl();
                    $this->fail("Expected “{$filename}” to be rejected.");
                } catch (BadRequestHttpException) {
                }
            }
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    public function testGetUploadUrlRequiresSaveAssetsPermission(): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $folder = new VolumeFolder(['id' => 1]);
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->method('findFolder')->willReturn($folder);
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['filename' => 'test.jpg', 'folderId' => 1]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson', 'requirePostRequest', 'requireVolumePermissionByFolder'])
            ->getMock();
        $controller->expects($this->once())
            ->method('requireVolumePermissionByFolder')
            ->with('saveAssets', $folder)
            ->willThrowException(new ForbiddenHttpException());

        $this->expectException(ForbiddenHttpException::class);

        try {
            $controller->actionGetUploadUrl();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    public function testGetUploadUrlRequiresReplacementPermissions(): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $asset = new Asset();
        $asset->folderId = 2;
        $folder = new VolumeFolder(['id' => 2]);
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->expects($this->once())->method('getAssetById')->with(1)->willReturn($asset);
        $assetsMock->expects($this->once())->method('findFolder')->with(['id' => 2])->willReturn($folder);
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['filename' => 'test.jpg', 'assetId' => 1, 'folderId' => 1]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods([
                'requireAcceptsJson',
                'requirePostRequest',
                'requireVolumePermissionByAsset',
                'requirePeerVolumePermissionByAsset',
            ])
            ->getMock();
        $controller->expects($this->once())
            ->method('requireVolumePermissionByAsset')
            ->with('replaceFiles', $asset);
        $controller->expects($this->once())
            ->method('requirePeerVolumePermissionByAsset')
            ->with('replacePeerFiles', $asset)
            ->willThrowException(new ForbiddenHttpException());

        $this->expectException(ForbiddenHttpException::class);

        try {
            $controller->actionGetUploadUrl();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    public function testGetUploadUrlRejectsUnknownReplacementAsset(): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->expects($this->once())->method('getAssetById')->with(1)->willReturn(null);
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['filename' => 'test.jpg', 'assetId' => 1]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson', 'requirePostRequest'])
            ->getMock();

        $this->expectException(NotFoundHttpException::class);

        try {
            $controller->actionGetUploadUrl();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    public function testReplaceFileRequiresReplacePermissionOnSourceAsset(): void
    {
        $this->assertReplaceFileChecksSourceAsset('requireVolumePermissionByAsset', 'replaceFiles');
    }

    public function testReplaceFileRequiresReplacePeerPermissionOnSourceAsset(): void
    {
        $this->assertReplaceFileChecksSourceAsset('requirePeerVolumePermissionByAsset', 'replacePeerFiles');
    }

    private function assertReplaceFileChecksSourceAsset(string $deniedMethod, string $deniedPermission): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetToReplace = new Asset();
        $sourceAsset = new Asset();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->method('getAssetById')->willReturnCallback(
            fn($id) => match ((int)$id) {
                81 => $assetToReplace,
                80 => $sourceAsset,
                default => null,
            },
        );
        $assetsMock->expects($this->never())->method('replaceAssetFile');
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['assetId' => 81, 'sourceAssetId' => 80]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods([
                'requireAcceptsJson',
                'requireVolumePermissionByAsset',
                'requirePeerVolumePermissionByAsset',
            ])
            ->getMock();

        // The user may replace the target asset, but not the source asset
        $checked = [];
        foreach (['requireVolumePermissionByAsset', 'requirePeerVolumePermissionByAsset'] as $method) {
            $controller->method($method)->willReturnCallback(
                function(string $permission, Asset $asset) use ($method, $deniedMethod, $deniedPermission, $sourceAsset, &$checked) {
                    $checked[] = [$permission, $asset];
                    if ($method === $deniedMethod && $permission === $deniedPermission && $asset === $sourceAsset) {
                        throw new ForbiddenHttpException();
                    }
                },
            );
        }

        try {
            $controller->actionReplaceFile();
            $this->fail('Expected a ForbiddenHttpException.');
        } catch (ForbiddenHttpException) {
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }

        $this->assertContains(['replaceFiles', $assetToReplace], $checked);
        $this->assertContains(['replacePeerFiles', $assetToReplace], $checked);
        $this->assertContains([$deniedPermission, $sourceAsset], $checked);
    }

    public function testVolumeSubpathReturnsEmptyStringOnCraft4(): void
    {
        $volume = new Volume();

        if (method_exists($volume, 'getSubpath')) {
            $this->markTestSkipped('Craft 5 volume subpath behavior is covered by a separate test.');
        }

        $this->assertSame('', $this->invokeVolumeSubpath($volume));
    }

    public function testVolumeSubpathReturnsVolumeSubpathOnCraft5(): void
    {
        $volume = new Volume();

        if (!method_exists($volume, 'getSubpath')) {
            $this->markTestSkipped('Craft 4 volumes do not implement getSubpath().');
        }

        $volume->setSubpath('volume-prefix');

        $this->assertSame('volume-prefix/', $this->invokeVolumeSubpath($volume));
    }

    public function testUploadedAssetMetadataUsesVolumeMetadata(): void
    {
        $controller = new SizeTestAssetsController('cloud-assets', Craft::$app);
        $fs = new HeaderTestFs();
        $fs->header = "\xFF\xD8"
            . "\xFF\xE1" . pack('n', 4) . 'xx'
            . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('n', 3024) . pack('n', 4032) . str_repeat("\0", 10);
        $volume = new TestVolume(123, $fs);

        if (method_exists($volume, 'setSubpath')) {
            $volume->setSubpath('volume-prefix');
        }

        $asset = new TestAsset($volume);
        $asset->setFilename('upload.jpeg');
        $asset->kind = Asset::KIND_IMAGE;

        $controller->setUploadedAssetMetadataForTest($asset, 'upload.jpeg');

        $this->assertSame(123, $asset->size);
        $this->assertSame(4032, $asset->getWidth());
        $this->assertSame(3024, $asset->getHeight());
        $this->assertSame(1, $fs->readCount);
        $this->assertSame([method_exists($volume, 'getSubpath') ? 'volume-prefix/upload.jpeg' : 'upload.jpeg'], $fs->requestedPaths);
    }

    public function testUploadedAssetMetadataLeavesUnreadableDimensionsNull(): void
    {
        $controller = new SizeTestAssetsController('cloud-assets', Craft::$app);
        $asset = new TestAsset(new TestVolume(123, new NullDimensionsTestFs()));
        $asset->setFilename('upload.png');
        $asset->kind = Asset::KIND_IMAGE;

        $controller->setUploadedAssetMetadataForTest($asset, 'upload.png');

        $this->assertSame(123, $asset->size);
        $this->assertNull($asset->getWidth());
        $this->assertNull($asset->getHeight());
    }

    public function testUploadedAssetMetadataDeletesUploadedObjectOnValidationFailure(): void
    {
        $maxUploadSize = Craft::$app->getConfig()->getGeneral()->maxUploadFileSize;

        if (!$maxUploadSize) {
            $this->markTestSkipped('Max upload size is not configured.');
        }

        $controller = new SizeTestAssetsController('cloud-assets', Craft::$app);
        $volume = new TestVolume((int)$maxUploadSize + 1);
        $asset = new TestAsset($volume);
        $asset->folderPath = 'folder/';
        $asset->setFilename('original.jpeg');

        try {
            $controller->setUploadedAssetMetadataForTest($asset, 'upload.jpeg', 'original.jpeg');
        } catch (BadRequestHttpException) {
        }

        $this->assertSame(['folder/upload.jpeg'], $volume->deletedPaths);
    }

    public function testUploadedImageDimensionsRetryBoundedRanges(): void
    {
        $fs = new HeaderTestFs();
        $fs->headers = [
            "\xFF\xD8" . "\xFF\xE1" . pack('n', 4) . 'xx',
            "\xFF\xD8" . "\xFF\xE1" . pack('n', 4) . 'xx',
            "\xFF\xD8"
            . "\xFF\xE1" . pack('n', 4) . 'xx'
            . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('n', 3024) . pack('n', 4032) . str_repeat("\0", 10),
        ];

        $this->assertSame([4032, 3024], $fs->getImageDimensions('upload.jpeg'));
        $this->assertSame(3, $fs->readCount);
    }

    public function testUploadedImageDimensionsStopAfterBoundedRanges(): void
    {
        $fs = new FullStreamHeaderTestFs();
        $fs->headers = array_fill(0, 4, "\xFF\xD8" . "\xFF\xE1" . pack('n', 4) . 'xx');
        $fs->streamHeader = "\xFF\xD8"
            . "\xFF\xE1" . pack('n', 4) . 'xx'
            . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('n', 3024) . pack('n', 4032) . str_repeat("\0", 10);

        $this->assertNull($fs->getImageDimensions('upload.jpeg'));
        $this->assertSame(4, $fs->readCount);
        $this->assertSame(0, $fs->streamReadCount);
    }

    public function testCliAssetsRepairRoutesResolveThroughYiiModule(): void
    {
        $module = new BaseModule('cloud');
        $module->controllerNamespace = 'craft\\cloud\\cli\\controllers';

        $this->assertCliRoute($module, 'assets/repair', RepairController::class, '', 'missing');
        $this->assertCliRoute($module, 'assets/repair/missing', RepairController::class, 'missing');
        $this->assertCliRoute($module, 'assets/repair/metadata', RepairController::class, 'metadata');
        $this->assertCliRoute($module, 'assets/replace-metadata', ReplaceMetadataController::class, '', 'index');
    }

    public function testCliAssetsCommandsDoNotExposeTopLevelOrUnreleasedRoutes(): void
    {
        $module = new BaseModule('cloud');
        $module->controllerNamespace = 'craft\\cloud\\cli\\controllers';

        $this->assertFalse($module->createController('assets'));
        $this->assertFalse($module->createController('assets/repair-metadata'));
    }

    public function testCliAssetsCommandsExposeAssetFilters(): void
    {
        $repairController = new RepairController('assets/repair', Craft::$app);
        $replaceMetadataController = new ReplaceMetadataController('assets/replace-metadata', Craft::$app);

        $this->assertCliAssetFilterOptions($repairController, 'missing');
        $this->assertCliAssetFilterOptions($repairController, 'metadata');
        $this->assertCliAssetFilterOptions($replaceMetadataController, 'index');
    }

    public function testRepairAssetDimensionsUsesVolumeSubpath(): void
    {
        if (!method_exists(new Volume(), 'setSubpath')) {
            $this->markTestSkipped('Craft 4 volumes do not implement a subpath.');
        }

        $fs = new HeaderTestFs();
        $fs->header = "\xFF\xD8"
            . "\xFF\xE1" . pack('n', 4) . 'xx'
            . "\xFF\xC0" . pack('n', 17) . "\x08" . pack('n', 3024) . pack('n', 4032) . str_repeat("\0", 10);
        $volume = new TestVolume(123, $fs);
        $volume->setSubpath('volume-prefix');
        $asset = new TestAsset($volume);
        $asset->setFilename('upload.jpeg');
        $asset->setWidth(4032);
        $asset->setHeight(3024);

        $controller = new TestRepairController('assets/repair', Craft::$app);

        $this->assertSame([4032, 3024], $controller->repairAssetDimensionsForTest($asset));
        $this->assertSame(['volume-prefix/upload.jpeg'], $fs->requestedPaths);
    }

    public function testReplaceFileRejectsTargetFilenameWithDirectorySeparators(): void
    {
        foreach (['../../other/file.jpg', 'sub/file.jpg', '..\\other\\file.jpg', 'file.jpg/'] as $targetFilename) {
            try {
                $this->replaceFileWithTargetFilename($targetFilename);
                $this->fail("Expected “{$targetFilename}” to be rejected.");
            } catch (BadRequestHttpException) {
            }
        }
    }

    public function testReplaceFileAcceptsPlainTargetFilename(): void
    {
        // Gets past the filename check to the source asset lookup
        $this->expectException(NotFoundHttpException::class);
        $this->replaceFileWithTargetFilename('file..name.jpg');
    }

    public function testReplaceFileRejectsUnsignedFilename(): void
    {
        foreach ($this->unsignedFilenames() as $filename) {
            try {
                $this->replaceFileWithFilename($filename);
                $this->fail("Expected “{$filename}” to be rejected.");
            } catch (BadRequestHttpException) {
            }
        }
    }

    public function testReplaceFileAcceptsSignedFilename(): void
    {
        // Gets past the filename check to the asset lookup
        $this->expectException(NotFoundHttpException::class);
        $this->replaceFileWithFilename($this->signUploadFilename('upload6745a1b2c3d4e5.12345678.jpg'));
    }

    public function testCreateAssetRejectsUnsignedFilename(): void
    {
        foreach ($this->unsignedFilenames() as $filename) {
            try {
                $this->createAssetWithFilename($filename, false);
                $this->fail("Expected “{$filename}” to be rejected.");
            } catch (BadRequestHttpException) {
            }
        }
    }

    public function testCreateAssetAcceptsSignedFilename(): void
    {
        // Gets past the filename check to the folder lookup, which finds nothing
        $this->expectException(BadRequestHttpException::class);
        $this->createAssetWithFilename($this->signUploadFilename('upload6745a1b2c3d4e5.12345678.jpg'), true);
    }

    public function testCreateAssetFailsClosedWithoutSigningKey(): void
    {
        $filename = $this->signUploadFilename('upload6745a1b2c3d4e5.12345678.jpg');
        CloudModule::getInstance()->getConfig()->signingKey = null;

        try {
            $this->createAssetWithFilename($filename, false);
            $this->fail('Expected an exception.');
        } catch (Exception $e) {
            $this->assertNotInstanceOf(HttpException::class, $e);
        }
    }

    /**
     * Names of objects the user didn't upload: another file in the same folder,
     * an unsigned upload name, a path into another folder, a valid signature
     * with the name swapped, and names signed with Craft's security key or
     * the raw Cloud signing key.
     */
    private function unsignedFilenames(): array
    {
        $name = 'upload6745a1b2c3d4e5.12345678.pdf';
        $signed = $this->signUploadFilename($name);
        $security = Craft::$app->getSecurity();

        return [
            'victim.pdf',
            $name,
            '../other-folder/victim.pdf',
            substr($signed, 0, -strlen($name)) . 'victim.pdf',
            $security->hashData($name),
            $security->hashData($name, 'test-signing-key'),
        ];
    }

    private function signUploadFilename(string $filename): string
    {
        $security = Craft::$app->getSecurity();
        $key = $security->hkdf('sha256', 'test-signing-key', info: 'craft-cloud:upload-filename');

        return $security->hashData($filename, $key);
    }

    private function replaceFileWithFilename(string $filename): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->method('getAssetById')->willReturn(null);
        $assetsMock->expects($this->never())->method('replaceAssetFile');
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['assetId' => 81, 'filename' => $filename, 'targetFilename' => 'mine.jpg']);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson'])
            ->getMock();

        try {
            $controller->actionReplaceFile();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    private function createAssetWithFilename(string $filename, bool $expectFolderLookup): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->expects($expectFolderLookup ? $this->once() : $this->never())
            ->method('findFolder')
            ->willReturn(null);
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams([
            'filename' => $filename,
            'originalFilename' => 'photo.jpg',
            'targetFilename' => 'photo.jpg',
            'folderId' => 1,
        ]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson'])
            ->getMock();

        try {
            $controller->actionCreateAsset();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    private function replaceFileWithTargetFilename(string $targetFilename): void
    {
        $assets = Craft::$app->getAssets();
        $request = Craft::$app->getRequest();
        $bodyParams = $request->getBodyParams();
        $assetsMock = $this->createMock(AssetsService::class);
        $assetsMock->method('getAssetById')->willReturn(null);
        $assetsMock->expects($this->never())->method('replaceAssetFile');
        Craft::$app->set('assets', $assetsMock);
        $request->setBodyParams(['sourceAssetId' => 80, 'targetFilename' => $targetFilename]);

        $controller = $this->getMockBuilder(AssetsController::class)
            ->setConstructorArgs(['cloud-assets', Craft::$app])
            ->onlyMethods(['requireAcceptsJson'])
            ->getMock();

        try {
            $controller->actionReplaceFile();
        } finally {
            Craft::$app->set('assets', $assets);
            $request->setBodyParams($bodyParams);
        }
    }

    private function invokeVolumeSubpath(Volume $volume): string
    {
        $controller = new AssetsController('cloud-assets', Craft::$app);
        $method = new ReflectionMethod($controller, 'volumeSubpath');
        $method->setAccessible(true);

        return $method->invoke($controller, $volume);
    }

    /**
     * @param class-string $controllerClass
     */
    private function assertCliRoute(
        BaseModule $module,
        string $route,
        string $controllerClass,
        string $actionId,
        ?string $effectiveActionId = null,
    ): void {
        $result = $module->createController($route);

        $this->assertIsArray($result);

        [$controller, $resolvedActionId] = $result;
        $this->assertInstanceOf($controllerClass, $controller);
        $this->assertSame($actionId, $resolvedActionId);

        $action = $controller->createAction($resolvedActionId);

        $this->assertNotNull($action);
        $this->assertSame($effectiveActionId ?? $actionId, $action->id);
    }

    private function assertCliAssetFilterOptions(ConsoleController $controller, string $actionId): void
    {
        $options = $controller->options($actionId);

        $this->assertContains('volume', $options);
        $this->assertContains('assetId', $options);
    }
}

class SizeTestAssetsController extends AssetsController
{
    public function setUploadedAssetMetadataForTest(Asset $asset, string $filename, ?string $displayFilename = null): void
    {
        $this->setUploadedAssetMetadata($asset, $filename, $displayFilename);
    }
}

class TestAsset extends Asset
{
    private TestVolume $volume;

    public function __construct(TestVolume $volume)
    {
        $this->volume = $volume;

        parent::__construct();
    }

    public function getVolume(): Volume
    {
        return $this->volume;
    }
}

class HeaderTestFs extends Fs
{
    public string $header;
    public array $headers = [];
    public int $readCount = 0;
    public array $requestedPaths = [];

    public static function displayName(): string
    {
        return 'Header Test';
    }

    public function getFileStreamRange(string $uriPath, int $start, int $end)
    {
        $this->readCount++;
        $this->requestedPaths[] = $uriPath;

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return null;
        }

        fwrite($stream, $this->headers[$this->readCount - 1] ?? $this->header);
        rewind($stream);

        return $stream;
    }
}

class FullStreamHeaderTestFs extends HeaderTestFs
{
    public ?string $streamHeader = null;
    public int $streamReadCount = 0;

    public function getFileStream(string $uriPath)
    {
        $this->streamReadCount++;

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            return null;
        }

        fwrite($stream, $this->streamHeader ?? $this->header);
        rewind($stream);

        return $stream;
    }
}

class NullDimensionsTestFs extends HeaderTestFs
{
    public function getImageDimensions(string $uriPath): ?array
    {
        return null;
    }
}

class TestRepairController extends RepairController
{
    public function repairAssetDimensionsForTest(Asset $asset): ?array
    {
        return $this->repairAssetDimensions($asset);
    }
}

class TestVolume extends Volume
{
    public array $deletedPaths = [];
    private ?Fs $fs;
    private int $fileSize;

    public function __construct(int $fileSize, ?Fs $fs = null)
    {
        $this->fileSize = $fileSize;
        $this->fs = $fs;

        parent::__construct();
    }

    public function getFileSize(string $uri): int
    {
        return $this->fileSize;
    }

    public function getFs(): Fs
    {
        return $this->fs ?? new HeaderTestFs();
    }

    public function deleteFile(string $path): void
    {
        $this->deletedPaths[] = $path;
    }
}

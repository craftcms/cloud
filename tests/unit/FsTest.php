<?php

namespace craft\cloud\tests\unit;

use Codeception\Test\Unit;
use craft\cloud\fs\AssetsFs;
use craft\cloud\Module;

/**
 * SPIKE: an environment with its own bucket stores keys without the environment prefix, while CDN
 * URLs and purge keys keep it, because the gateway's CDN path always starts with the environment.
 */
class FsTest extends Unit
{
    private ?Module $previousModule;

    protected function _before(): void
    {
        $this->previousModule = Module::getInstance();
        $module = new Module('cloud');
        Module::setInstance($module);
        $module->getConfig()->projectId = 'project-1';
        $module->getConfig()->environmentId = 'environment-1';
    }

    protected function _after(): void
    {
        Module::setInstance($this->previousModule);
    }

    public function testSharedProjectBucketKeepsTheEnvironmentPrefix(): void
    {
        $fs = new AssetsFs();
        $fs->useLocalFs = false;

        $this->assertSame('project-1', $fs->getBucketName());
        $this->assertSame('environment-1/assets/a/b.jpg', $fs->createBucketPath('a/b.jpg')->toString());
        $this->assertSame('environment-1/assets/a/b.jpg', $fs->createCdnPath('a/b.jpg')->toString());
    }

    public function testOwnBucketDropsThePrefixFromKeysButNotFromCdnPaths(): void
    {
        Module::getInstance()->getConfig()->bucket = 'env-environment-1';
        $fs = new AssetsFs();
        $fs->useLocalFs = false;

        $this->assertSame('env-environment-1', $fs->getBucketName());
        $this->assertSame('assets/a/b.jpg', $fs->createBucketPath('a/b.jpg')->toString());
        $this->assertSame('environment-1/assets/a/b.jpg', $fs->createCdnPath('a/b.jpg')->toString());
        $this->assertStringEndsWith('/environment-1/assets/a/b.jpg', $fs->createUrl('a/b.jpg')->toString());
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GatesCache;
use Intakt\Gates\RectorPathBatches;
use Intakt\Gates\RectorPathsFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Rector\Config\RectorConfig;
use Rector\Configuration\Option;
use Rector\Configuration\Parameter\SimpleParameterProvider;
use Rector\Configuration\RectorConfigBuilder;
use RuntimeException;

#[CoversClass(GatesCache::class)]
#[UsesClass(RectorPathBatches::class)]
#[UsesClass(RectorPathsFile::class)]
final class AnalyserCacheFolderTest extends SandboxTestCase
{
    private const string RECTOR_CONFIG = __DIR__.'/../../config/gates/rector.php';

    private const string LOCK = __DIR__.'/../../composer.lock';

    public function testPhpStanKeepsItsResultCacheInAFolderNamedAfterIntaktsRules(): void
    {
        $folder = GatesCache::folderNamedAfterCode('phpstan', __DIR__.'/../../config/gates/src/PhpStan');

        self::assertSame(['parameters' => ['tmpDir' => $folder]], require __DIR__.'/../../config/gates/phpstan-cache.php');
    }

    public function testAChangedRuleHelperPicksADifferentFolder(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('Helper.php', '<?php');
        $before = GatesCache::folderNamedAfterCode('phpstan', $rules->root);
        $rules->write('Helper.php', "<?php\n");

        self::assertNotSame($before, GatesCache::folderNamedAfterCode('phpstan', $rules->root));
    }

    public function testRectorKeepsItsCacheBelowItsBatchFolderInAFolderNamedAfterItsConfigAndTheLock(): void
    {
        $hash = hash('xxh128', GatesCache::hashOf(self::RECTOR_CONFIG).GatesCache::hashOf(self::LOCK));

        self::assertSame(RectorPathBatches::cacheDirectory().'/'.$hash, $this->rectorCacheFolderOf(self::RECTOR_CONFIG));
    }

    public function testAChangedRectorConfigurationPicksADifferentFolder(): void
    {
        $install = $this->installWithRectorConfig();
        $before = $this->rectorCacheFolderOf($install->root.'/config/gates/rector.php');
        $install->write('config/gates/rector.php', $this->contentsOf(self::RECTOR_CONFIG)."\n");

        self::assertNotSame($before, $this->rectorCacheFolderOf($install->root.'/config/gates/rector.php'));
    }

    public function testAChangedLockPicksADifferentRectorFolder(): void
    {
        $install = $this->installWithRectorConfig();
        $before = $this->rectorCacheFolderOf($install->root.'/config/gates/rector.php');
        $install->write('composer.lock', $this->contentsOf(self::LOCK)."\n");

        self::assertNotSame($before, $this->rectorCacheFolderOf($install->root.'/config/gates/rector.php'));
    }

    public function testAFolderWhoseNameLooksLikeAGlobPatternIsReadLiterally(): void
    {
        $checkout = $this->emptySandbox();
        $checkout->write('checkout[copy]/Rule.php', '<?php');
        $checkout->write('checkoutc/Other.php', '<?php');
        $before = GatesCache::folderNamedAfterCode('phpstan', $checkout->root.'/checkout[copy]');
        $checkout->write('checkout[copy]/Rule.php', "<?php\n");

        self::assertNotSame($before, GatesCache::folderNamedAfterCode('phpstan', $checkout->root.'/checkout[copy]'));
    }

    public function testOnlyThePhpFilesOfTheFolderNameIt(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('Rule.php', '<?php');
        $before = GatesCache::folderNamedAfterCode('phpstan', $rules->root);
        $rules->write('README.md', 'notes');
        $rules->write('nested/Other.php', '<?php');

        self::assertSame($before, GatesCache::folderNamedAfterCode('phpstan', $rules->root));
    }

    public function testADirectoryNamedLikeAPhpFileDoesNotNameTheFolder(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('Rule.php', '<?php');
        $before = GatesCache::folderNamedAfterCode('phpstan', $rules->root);
        $rules->write('nested.php/Other.php', '<?php');

        self::assertSame($before, GatesCache::folderNamedAfterCode('phpstan', $rules->root));
    }

    public function testAFolderWhosePhpNamesAreAllDirectoriesHasNoRules(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('nested.php/Other.php', '<?php');

        $this->expectExceptionMessage('No PHP file in '.$rules->root);

        GatesCache::folderNamedAfterCode('phpstan', $rules->root);
    }

    public function testAMissingFolderFails(): void
    {
        $this->expectException(RuntimeException::class);

        GatesCache::folderNamedAfterCode('phpstan', $this->emptySandbox()->root.'/missing');
    }

    public function testAFolderWithoutRulesFails(): void
    {
        $this->expectException(RuntimeException::class);

        GatesCache::folderNamedAfterCode('phpstan', $this->emptySandbox()->root);
    }

    public function testAnUnreadableFileFails(): void
    {
        $this->expectException(RuntimeException::class);

        GatesCache::hashOf('/no/such/rector.php');
    }

    public function testAnUnreadableRuleFails(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $rules = $this->emptySandbox();
        $rules->write('Rule.php', '<?php');
        chmod($rules->root.'/Rule.php', 0o000);

        $this->expectException(RuntimeException::class);

        GatesCache::folderNamedAfterCode('phpstan', $rules->root);
    }

    private function installWithRectorConfig(): Sandbox
    {
        $install = $this->emptySandbox();
        $install->write('config/gates/rector.php', $this->contentsOf(self::RECTOR_CONFIG));
        $install->write('composer.lock', $this->contentsOf(self::LOCK));

        return $install;
    }

    private function rectorCacheFolderOf(string $config): string
    {
        $configure = require $config;
        self::assertInstanceOf(RectorConfigBuilder::class, $configure);
        $configure(new RectorConfig());

        return SimpleParameterProvider::provideStringParameter(Option::CACHE_DIR);
    }

    private function contentsOf(string $file): string
    {
        $contents = file_get_contents($file);
        self::assertIsString($contents);

        return $contents;
    }
}

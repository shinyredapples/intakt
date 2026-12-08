<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GatesCache;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(GatesCache::class)]
final class AnalyserCacheFolderTest extends SandboxTestCase
{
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

    public function testAChangedRectorConfigurationGetsADifferentHash(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('rector.php', '<?php');
        $before = GatesCache::hashOf($rules->root.'/rector.php');
        $rules->write('rector.php', "<?php\n");

        self::assertNotSame($before, GatesCache::hashOf($rules->root.'/rector.php'));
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
}

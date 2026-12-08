<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GatesCache;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;

#[CoversClass(GatesCache::class)]
final class PhpStanCacheFolderTest extends SandboxTestCase
{
    public function testPhpStanKeepsItsResultCacheInAFolderNamedAfterIntaktsRules(): void
    {
        $folder = GatesCache::folderNamedAfterCode('phpstan', __DIR__.'/../../config/gates/src/PhpStan');

        self::assertStringStartsWith(GatesCache::directory().'/phpstan-', $folder);
        self::assertSame(['parameters' => ['tmpDir' => $folder]], require __DIR__.'/../../config/gates/phpstan-cache.php');
    }

    public function testAChangedRuleHelperPicksADifferentFolder(): void
    {
        $rules = $this->emptySandbox();
        $rules->write('Rule.php', '<?php');
        $rules->write('Helper.php', '<?php');
        $before = GatesCache::folderNamedAfterCode('phpstan', $rules->root);

        $rules->write('Helper.php', "<?php\n");

        self::assertNotSame($before, GatesCache::folderNamedAfterCode('phpstan', $rules->root));
    }

    public function testAnUnreadableSourceFailsInsteadOfNamingAFolder(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $rules = $this->emptySandbox();
        $rules->write('Rule.php', '<?php');
        chmod($rules->root.'/Rule.php', 0o000);

        $this->expectException(RuntimeException::class);

        GatesCache::folderNamedAfterCode('phpstan', $rules->root);
    }
}

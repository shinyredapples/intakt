<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ProtectedPartOfDiff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProtectedPartOfDiff::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(Paths::class)]
final class ProtectedPartOfDiffTest extends TestCase
{
    private const string CODE = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1 +1 @@\n-a\n+rules/style.txt\n";

    private const string RULES = "diff --git a/rules/style.txt b/rules/style.txt\n--- a/rules/style.txt\n+++ b/rules/style.txt\n@@ -1 +1 @@\n-strict\n+lax\n";

    public function testOnlyTheFilesThatNameAProtectedPathAreKept(): void
    {
        self::assertSame(self::RULES, new ProtectedPartOfDiff()->of(self::CODE.self::RULES.self::CODE, new Paths('rules/style.txt', 'bin/undone')));
    }

    public function testAFileMovedAwayFromAProtectedPathIsKept(): void
    {
        $moved = "diff --git a/rules/style.txt b/src/style.txt\nsimilarity index 100%\nrename from rules/style.txt\nrename to src/style.txt\n";

        self::assertSame($moved, new ProtectedPartOfDiff()->of(self::CODE.$moved, new Paths('rules/style.txt')));
    }

    public function testAProtectedPathGitQuotesIsKept(): void
    {
        $quoted = 'diff --git "a/rules/caf\303\251.txt" "b/rules/caf\303\251.txt"'."\nnew file mode 100644\n";

        self::assertSame($quoted, new ProtectedPartOfDiff()->of(self::CODE.$quoted, new Paths('rules/café.txt')));
    }

    public function testAPathTheWholeDiffNoLongerShowsHasNoPart(): void
    {
        self::assertSame('', new ProtectedPartOfDiff()->of(self::CODE, new Paths('rules/style.txt')));
    }
}

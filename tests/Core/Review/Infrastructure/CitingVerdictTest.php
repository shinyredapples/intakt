<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\DiffAddedLines;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitedLine;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitingVerdict;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CitingVerdict::class)]
#[CoversClass(CitedLine::class)]
#[UsesClass(ReviewerAnswer::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(DiffAddedLines::class)]
#[UsesClass(DiffPaths::class)]
final class CitingVerdictTest extends TestCase
{
    // Line 2 of src/Cart.php is added; line 1 is context and line 3 of src/Other.php is added.
    private const string DIFF = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1 +1,2 @@\n <?php\n+// changed\ndiff --git a/src/Other.php b/src/Other.php\n--- a/src/Other.php\n+++ b/src/Other.php\n@@ -1,2 +1,3 @@\n <?php\n \n+return 1;\n";

    public function testALineTheDiffAddsInTheCitedFileCountsAsCitingTheChange(): void
    {
        self::assertTrue($this->citing(new CitedLine('src/Cart.php', 2))->citesALineOf($this->added()));
    }

    public function testAContextLineOfAChangedFileDoesNotCount(): void
    {
        self::assertFalse($this->citing(new CitedLine('src/Cart.php', 1))->citesALineOf($this->added()));
    }

    public function testTheNumberOfAnAddedLineInAFileTheDiffDoesNotTouchDoesNotCount(): void
    {
        self::assertFalse($this->citing(new CitedLine('src/Gone.php', 2))->citesALineOf($this->added()));
    }

    public function testOneAddedLineAmongCitationsOutsideTheChangeIsEnough(): void
    {
        self::assertTrue($this->citing(new CitedLine('src/Gone.php', 2), new CitedLine('src/Other.php', 3))->citesALineOf($this->added()));
    }

    public function testAFindingAtAnAddedLineCountsAsCitingTheChange(): void
    {
        $answer = new CitingVerdict(Decision::Changes, [$this->findingAt('src/Other.php', 3)], [], [], []);

        self::assertTrue($answer->citesALineOf($this->added()));
    }

    public function testAnAnswerThatCitesNothingDoesNotCiteTheChange(): void
    {
        self::assertFalse($this->citing()->citesALineOf($this->added()));
    }

    public function testItIsReadAsTheVerdictWithoutItsCitations(): void
    {
        self::assertEquals(new Verdict(Decision::Approve, [], [], []), $this->citing(new CitedLine('src/Cart.php', 2))->toVerdict());
    }

    private function citing(CitedLine ...$cited): CitingVerdict
    {
        return new CitingVerdict(Decision::Approve, [], [], [], array_values($cited));
    }

    /**
     * @return list<array{string, int}>
     */
    private function added(): array
    {
        return new DiffAddedLines(new DiffPaths())->in(self::DIFF);
    }

    private function findingAt(string $file, int $line): Finding
    {
        return new Finding(
            id: 'f1',
            severity: Severity::P3,
            file: $file,
            line: $line,
            symbol: null,
            text: 'A name could be clearer.',
            fixable_by: FixableBy::Developer,
            repeat: false,
            requirement: null,
            evidence: null,
            title: 'A name could be clearer',
            kind: FindingKind::Other,
        );
    }
}

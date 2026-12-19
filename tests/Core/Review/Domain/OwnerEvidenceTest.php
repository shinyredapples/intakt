<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\OwnerEvidence;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerEvidence::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingIds::class)]
final class OwnerEvidenceTest extends TestCase
{
    public function testAFindingThatNeedsTheOwnerIsTheOwnersAndKeepsItsSeverity(): void
    {
        $finding = $this->applied('Needs the owner: E2');

        self::assertSame([FixableBy::Owner, Severity::P2], [$finding->fixable_by, $finding->severity]);
        self::assertTrue($finding->asksTheOwnerForEvidence());
    }

    public function testTheMarkerIsReadWhateverItsCaseAndLeadingSpace(): void
    {
        self::assertSame(FixableBy::Owner, $this->applied('  needs THE owner: E1')->fixable_by);
    }

    public function testAFindingThatOnlyMentionsTheMarkerStaysTheBuilders(): void
    {
        self::assertSame(FixableBy::Developer, $this->applied('Storytelling (not Needs the owner: here)')->fixable_by);
    }

    public function testAFindingWithoutARequirementStaysTheBuilders(): void
    {
        $finding = $this->applied(null);

        self::assertSame(FixableBy::Developer, $finding->fixable_by);
        self::assertFalse($finding->asksTheOwnerForEvidence());
    }

    private function applied(?string $requirement): Finding
    {
        $finding = new Finding('F1', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', FixableBy::Developer, false, $requirement, null);

        return new OwnerEvidence()->applyToVerdict(new Verdict(Decision::Changes, [$finding], [], []))->findings[0];
    }
}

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
use Intakt\Core\Review\Domain\OwnerRouting;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerRouting::class)]
#[UsesClass(OwnerEvidence::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingIds::class)]
final class OwnerRoutingTest extends TestCase
{
    public function testARepeatOfOpenOwnerEvidenceThatDropsTheMarkerStaysTheOwners(): void
    {
        $open = $this->finding(Finding::NEEDS_THE_OWNER.' E2', FixableBy::Owner, false);

        $kept = $this->keptOn($this->finding('Evidence', FixableBy::Developer, true), $open);

        self::assertSame([FixableBy::Owner, true], [$kept->fixable_by, $kept->asksTheOwnerForEvidence()]);
    }

    public function testARepeatOfAnOpenFindingOfTheBuilderStaysTheBuilders(): void
    {
        $kept = $this->keptOn($this->finding('Evidence', FixableBy::Developer, true), $this->finding('Evidence', FixableBy::Developer, false));

        self::assertSame(FixableBy::Developer, $kept->fixable_by);
    }

    public function testANewFindingThatNeedsTheOwnerIsTheOwners(): void
    {
        $kept = $this->keptOn($this->finding(Finding::NEEDS_THE_OWNER.' E2', FixableBy::Developer, false), $this->finding('Evidence', FixableBy::Developer, false));

        self::assertSame(FixableBy::Owner, $kept->fixable_by);
    }

    private function finding(string $requirement, FixableBy $fixableBy, bool $repeat): Finding
    {
        return new Finding('F1', Severity::P2, 'PR.md', 1, null, 'E2 is not proved.', $fixableBy, $repeat, $requirement, null);
    }

    private function keptOn(Finding $answered, Finding $open): Finding
    {
        return new OwnerRouting()->keptOn(new Verdict(Decision::Changes, [$answered], [], []), [$open])->findings[0];
    }
}

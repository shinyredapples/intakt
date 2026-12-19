<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\BuilderFeedback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuilderFeedback::class)]
#[UsesClass(Finding::class)]
final class BuilderFeedbackTest extends TestCase
{
    public function testTheActListGivesTheBuilderItsP1sFirstAndKeepsThePanelOrderWithinASeverity(): void
    {
        $list = new BuilderFeedback()->actListOf([
            $this->entry('A', Severity::P3),
            $this->entry('B', Severity::P2),
            $this->entry('C', Severity::P1),
            $this->entry('D', Severity::P2),
            $this->entry('E', Severity::P1),
        ]);

        self::assertSame(['C', 'E', 'B', 'D', 'A'], $this->idsOf($list));
    }

    public function testAnEntryOnlyTheOwnerSettlesNeverReachesTheBuilder(): void
    {
        $list = new BuilderFeedback()->actListOf([$this->entry('A', Severity::P1, FixableBy::Owner), $this->entry('B', Severity::P2)]);

        self::assertSame(['B'], $this->idsOf($list));
    }

    public function testAnActListOfOnlyAnOwnersP1OrP2WaitsOnlyOnTheOwner(): void
    {
        $feedback = new BuilderFeedback();

        self::assertTrue($feedback->waitsOnlyOnTheOwner([$this->entry('A', Severity::P2, FixableBy::Owner)]));
        self::assertTrue($feedback->waitsOnlyOnTheOwner([$this->entry('A', Severity::P1, FixableBy::Owner), $this->entry('B', Severity::P3, FixableBy::Owner)]));
    }

    public function testAnActListWithAnEntryOfTheBuilderDoesNotWaitOnlyOnTheOwner(): void
    {
        self::assertFalse(new BuilderFeedback()->waitsOnlyOnTheOwner([$this->entry('A', Severity::P1, FixableBy::Owner), $this->entry('B', Severity::P3)]));
    }

    public function testAnOwnersP3AloneOrAnEmptyActListWaitsOnNobody(): void
    {
        $feedback = new BuilderFeedback();

        self::assertFalse($feedback->waitsOnlyOnTheOwner([$this->entry('A', Severity::P3, FixableBy::Owner)]));
        self::assertFalse($feedback->waitsOnlyOnTheOwner([]));
    }

    private function entry(string $id, Severity $severity, FixableBy $fixableBy = FixableBy::Developer): Finding
    {
        return new Finding($id, $severity, 'src/Thing.php', 3, null, 'Fix it.', $fixableBy, false, null, null);
    }

    /**
     * @param list<Finding> $list
     *
     * @return list<string>
     */
    private function idsOf(array $list): array
    {
        return array_map(static fn (Finding $finding): string => $finding->id, $list);
    }
}

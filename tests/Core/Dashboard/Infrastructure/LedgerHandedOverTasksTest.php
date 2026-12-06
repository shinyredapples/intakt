<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LedgerHandedOverTasks::class)]
#[UsesClass(HandOverItem::class)]
#[UsesClass(OutcomeCause::class)]
final class LedgerHandedOverTasksTest extends TestCase
{
    private DashboardLedger $ledger;

    public function testAHandedOverTaskWaitsWithItsProjectNumberAndCause(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertSame([['alpha', 7, OutcomeCause::ReviewCycles]], $this->waiting());
    }

    public function testTwoRowsOfOneHandOverWaitAsOneItem(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testABuildStepOfTheTaskAfterItsHandOverEndsTheWait(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');

        self::assertSame([], $this->waiting());
    }

    public function testABuildStepBeforeTheHandOverLeavesItWaiting(): void
    {
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testABuildStepOfAnotherProjectOrTaskLeavesItWaiting(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('beta', '7', 'build_job');
        $this->ledger->passBuildStep('alpha', '77', 'build_job');

        self::assertCount(1, $this->waiting());
    }

    public function testASecondHandOverAfterTheTaskWasBuiltAgainWaitsAgain(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles', 'task-hand-over-2');

        self::assertCount(1, $this->waiting());
    }

    public function testARowOfAnEarlierHandOverAfterItEndedDoesNotBringItBack(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertSame([], $this->waiting());
    }

    public function testARowWithAnUnknownCauseOrNoIssueNumberIsSkipped(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'tired');
        $this->ledger->handOverTask('alpha', -1, 'review_cycles', 'task-hand-over-2');

        self::assertSame([], $this->waiting());
    }

    public function testTheStatusReadsTheSameItemsFromItsOwnRead(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '8', 'build_job');

        self::assertEquals(new LedgerHandedOverTasks($this->ledger)->stillWaiting(), new LedgerHandedOverTasks($this->ledger)->in($this->ledger->readInOrder()));
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    /**
     * @return list<array{string, int, OutcomeCause}>
     */
    private function waiting(): array
    {
        return array_map(static fn (HandOverItem $item): array => [$item->project, $item->task, $item->cause], new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }
}

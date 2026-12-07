<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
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
        $this->ledger->handOverTaskAgain(7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    // Because rows written before hand-overs were keyed on the build step can name one build under two keys (#4504, D2).
    public function testTwoHandOversOfOneTaskWithNoBuildStepBetweenWaitAsOneItem(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->handOverTaskAgain(7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testACompletionRowOfTheTasksOtherHandOverOfTheSameBuildCompletesItsItem(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->handOverTaskAgain(7, 'review_cycles');
        $this->ledger->completeHandOver('task-hand-over-2');

        self::assertNotNull(array_first(new LedgerHandedOverTasks($this->ledger)->stillWaiting())?->completedAt);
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
        $this->ledger->handOverTaskAgain(-1, 'review_cycles');

        self::assertSame([], $this->waiting());
    }

    public function testAHandOverWithoutItsCompletionRowWaitsAsNotFinished(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertNull(array_first(new LedgerHandedOverTasks($this->ledger)->stillWaiting())?->completedAt);
    }

    public function testAHandOverWithItsCompletionRowWaitsAsCompletedAtThatRow(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->completeHandOver('task-hand-over-1');

        self::assertEquals(new DateTimeImmutable('2026-10-28T12:05:00+00:00'), array_first(new LedgerHandedOverTasks($this->ledger)->stillWaiting())?->completedAt);
    }

    public function testACompletionRowOfAnotherHandOverLeavesTheItemNotFinished(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->completeHandOver('task-hand-over-2');

        self::assertSame([null], array_map(static fn (HandOverItem $item): ?DateTimeImmutable => $item->completedAt, new LedgerHandedOverTasks($this->ledger)->stillWaiting()));
    }

    public function testACompletionRowAfterTheTaskWasBuiltAgainDoesNotBringTheItemBack(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');
        $this->ledger->completeHandOver('task-hand-over-1');

        self::assertSame([], $this->waiting());
    }

    public function testTheStatusReadsTheSameItemsFromItsOwnRead(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '8', 'build_job');

        self::assertEquals(new LedgerHandedOverTasks($this->ledger)->stillWaiting(), new LedgerHandedOverTasks($this->ledger)->in($this->ledger->readInOrder()));
    }

    // Because a build recorded without the hand-over lock can land between the step's read and the row's append, and that row belongs to an overtaken build.
    public function testARowKeyedOnAnOlderBuildStepThanTheNewestBeforeItIsNoItem(): void
    {
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $older = $this->newestBuildStep();
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $this->handOverOn($older);

        self::assertSame([], $this->waiting());
    }

    public function testARowKeyedOnTheNewestBuildStepBeforeItWaits(): void
    {
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $this->handOverOn($this->newestBuildStep());

        self::assertSame([['alpha', 7, OutcomeCause::ReviewCycles]], $this->waiting());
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

    private function newestBuildStep(): string
    {
        return (string) array_last([...$this->ledger->readOfKind(LedgerEventKind::BuildStepEnded)])?->id->toRfc4122();
    }

    private function handOverOn(string $buildStep): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskHandedOver, json_encode(['project' => 'alpha', 'task' => '7', 'cause' => 'review_cycles', 'build_step' => $buildStep], JSON_THROW_ON_ERROR), 'task-hand-over-'.$buildStep));
    }
}

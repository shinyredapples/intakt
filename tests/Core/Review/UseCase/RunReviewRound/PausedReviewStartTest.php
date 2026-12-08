<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(BudgetGuard::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(RunReviewRoundHandler::class)]
#[CoversClass(StartGateWait::class)]
#[CoversClass(StartRefused::class)]
#[UsesClass(StartDecision::class)]
#[UsesClass(SharedHold::class)]
final class PausedReviewStartTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAQueuedReviewerCallsNoModelDuringAPauseAndReviewsOnceItEnds(): void
    {
        $round = $this->fixture->start(1);
        $reviewer = $this->fixture->bus->messages[0];
        $vendor = new VerdictPerRole();
        $this->pauseForAnHour();

        $this->fixture->deliver($reviewer, $vendor);
        self::assertSame([0, ReviewerState::Queued], [$vendor->calls, $this->stateOf($round->id()->toRfc4122())]);
        self::assertSame([null, StartGateWait::START_WAIT_SECONDS * 1000], $this->fixture->bus->delays);

        $this->fixture->clock->sleep(3600);
        $this->fixture->deliver($reviewer, $vendor);
        self::assertSame([1, ReviewerState::Verdict], [$vendor->calls, $this->stateOf($round->id()->toRfc4122())]);
    }

    public function testAnInterruptedReviewerRefusedByAPauseRecordsNoNewInterruptionAndIsQueuedAgain(): void
    {
        $round = $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];
        $leases = $this->fixture->leases($this->fixture->entities);
        $leases->recordInterrupted($leases->take($message->reviewerId));
        $kinds = $this->fixture->ledgerKinds();
        $this->pauseForAnHour();

        $this->fixture->deliver($message, new VerdictPerRole());

        self::assertSame($kinds, $this->fixture->ledgerKinds());
        self::assertSame([null, StartGateWait::START_WAIT_SECONDS * 1000], $this->fixture->bus->delays);
        self::assertSame(ReviewerState::Interrupted, $this->stateOf($round->id()->toRfc4122()));
    }

    public function testANewReviewRoundIsRefusedWithTheCausePausedAndNothingIsStored(): void
    {
        $this->pauseForAnHour();

        try {
            $this->fixture->start(1);
            self::fail('The round opened during a pause.');
        } catch (StartRefused $refused) {
            self::assertSame(StartDecision::Paused, $refused->decision);
        }

        self::assertSame([], $this->fixture->storedRounds());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function pauseForAnHour(): void
    {
        $this->fixture->holds->hold(SharedHold::Pause, $this->fixture->clock->now()->modify('+1 hour'));
    }

    private function stateOf(string $round): ReviewerState
    {
        return $this->fixture->round($round)->reviewers()[0]->state();
    }
}

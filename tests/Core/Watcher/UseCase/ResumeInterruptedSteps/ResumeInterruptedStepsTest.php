<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Contract\StepResumed;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Infrastructure\ResumedInterruptions;
use Intakt\Core\Review\Infrastructure\StoredInterruptedSteps;
use Intakt\Core\Review\UseCase\ResumeInterruptedStep\ResumeInterruptedStepHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedSteps;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsSchedule;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Scheduler\RecurringMessage;

#[Group('persistence')]
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(WatcherLedger::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewerMoves::class)]
#[CoversClass(StartGateWait::class)]
#[CoversClass(ResumeInterruptedStepsSchedule::class)]
#[CoversClass(ResumeInterruptedStepHandler::class)]
#[CoversClass(StoredInterruptedSteps::class)]
#[CoversClass(ResumedInterruptions::class)]
#[UsesClass(InterruptedStep::class)]
#[UsesClass(StepResumed::class)]
#[UsesClass(ResumeInterruptedSteps::class)]
#[UsesClass(ResumeFixture::class)]
final class ResumeInterruptedStepsTest extends KernelTestCase
{
    private RoundFixture $rounds;
    private ResumeFixture $task;

    public function testThePollDoesNotProbeWhenNoStepIsInterrupted(): void
    {
        $this->rounds->start(1);

        $this->task->poll();

        self::assertSame(0, $this->rounds->connectivity->asked);
        self::assertSame([], $this->kindsAfterStart());
    }

    public function testAnOfflineProbeResumesNothingAndWritesNoLedgerRow(): void
    {
        $this->interruptOne();
        $before = $this->rounds->ledgerKinds();
        $this->rounds->connectivity->answer = Reachability::Offline;

        $this->task->poll();

        self::assertSame($before, $this->rounds->ledgerKinds());
        self::assertCount(1, $this->rounds->bus->messages);
    }

    public function testTheFirstPassingCheckWritesOutageEndedOnceAndStepResumedPerStep(): void
    {
        $id = $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;

        $this->task->poll();

        $kinds = $this->rounds->ledgerKinds();
        self::assertSame(1, count(array_keys($kinds, LedgerEventKind::OutageEnded, true)));
        self::assertSame(1, count(array_keys($kinds, LedgerEventKind::StepResumed, true)));
        self::assertSame($id, $this->rounds->bus->messages[1]->reviewerId);
        self::assertCount(2, $this->rounds->bus->messages);
    }

    public function testAStepWaitingForItsWorkerIsNotResumedAgainByTheNextPoll(): void
    {
        $this->interruptOne();
        $asked = $this->rounds->connectivity->asked;
        $this->rounds->connectivity->answer = Reachability::Online;

        $this->task->poll();
        $this->task->poll();
        $this->task->poll();

        $kinds = $this->rounds->ledgerKinds();
        self::assertSame(1, count(array_keys($kinds, LedgerEventKind::OutageEnded, true)));
        self::assertCount(2, $this->rounds->bus->messages);
        self::assertSame($asked + 1, $this->rounds->connectivity->asked);
    }

    public function testAStepInterruptedAgainAfterItsResumeIsResumedAgain(): void
    {
        $id = $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->poll();
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($this->rounds->bus->messages[1], new InterruptingVendor());
        $this->rounds->connectivity->answer = Reachability::Online;
        self::assertSame(2, $this->rounds->reviewer($id)->interruptions());

        $this->task->poll();

        self::assertCount(3, $this->rounds->bus->messages);
        self::assertSame(2, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::StepResumed, true)));
    }

    public function testAResumeTheStartGateRefusedOfflineIsQueuedAgainWithoutADelayByTheNextPassingCheck(): void
    {
        $id = $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->poll();
        $this->rounds->network->offline = true;
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($this->rounds->bus->messages[1], new InterruptingVendor());
        $this->rounds->network->offline = false;
        $this->rounds->connectivity->answer = Reachability::Online;

        $this->task->poll();

        self::assertSame([null, null, null], $this->rounds->bus->delays);
        self::assertSame($id, $this->rounds->bus->messages[2]->reviewerId);
        self::assertSame(2, $this->rounds->reviewer($id)->interruptions());
        self::assertSame(ReviewerState::Interrupted, $this->rounds->reviewer($id)->state());
        self::assertSame(2, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::OutageEnded, true)));
    }

    public function testAPollThatStartsWhileAnotherPollRunsQueuesNothing(): void
    {
        $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->beforeTheNextResume = $this->task->poll(...);

        $this->task->poll();

        self::assertCount(2, $this->rounds->bus->messages);
        self::assertSame(1, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::StepResumed, true)));
    }

    public function testARecordedOutageEndsOnThePassingCheckEvenWhenADeliveryAlreadyFinishedEveryInterruptedStep(): void
    {
        $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->rounds->deliver($this->rounds->bus->messages[0], new VerdictPerRole());

        $this->task->poll();

        self::assertSame(1, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::OutageEnded, true)));
        self::assertCount(1, $this->rounds->bus->messages);
    }

    public function testAResumeThatFailedToQueueIsQueuedByTheNextPollWithoutEndingTheOutageTwice(): void
    {
        $this->interruptOne();
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->beforeTheNextResume = static fn () => throw new RuntimeException('Queue unavailable.');
        try {
            $this->task->poll();
            self::fail('The failed queue was not reported.');
        } catch (RuntimeException) {
        }

        $this->task->poll();

        $kinds = $this->rounds->ledgerKinds();
        self::assertSame(1, count(array_keys($kinds, LedgerEventKind::OutageEnded, true)));
        self::assertSame(1, count(array_keys($kinds, LedgerEventKind::StepResumed, true)));
        self::assertCount(2, $this->rounds->bus->messages);
    }

    public function testAResumeThatFailsDoesNotKeepTheNextInterruptedStepFromResuming(): void
    {
        $this->rounds->start(2);
        [$first, $second] = $this->rounds->bus->messages;
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($first, new InterruptingVendor());
        $this->rounds->deliver($second, new InterruptingVendor());
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->beforeTheNextResume = static fn () => throw new RuntimeException('First resume refused.');

        try {
            $this->task->poll();
            self::fail('The failed resume was not reported.');
        } catch (RuntimeException $failed) {
            self::assertSame('First resume refused.', $failed->getMessage());
        }

        self::assertCount(3, $this->rounds->bus->messages);
        self::assertSame(1, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::StepResumed, true)));
        self::assertContains($this->rounds->bus->messages[2]->reviewerId, [$first->reviewerId, $second->reviewerId]);
    }

    public function testAResumeThatFailedBesideAnotherIsQueuedByTheNextPoll(): void
    {
        $this->rounds->start(2);
        [$first, $second] = $this->rounds->bus->messages;
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($first, new InterruptingVendor());
        $this->rounds->deliver($second, new InterruptingVendor());
        $this->rounds->connectivity->answer = Reachability::Online;
        $this->task->beforeTheNextResume = static fn () => throw new RuntimeException('First resume refused.');
        try {
            $this->task->poll();
        } catch (RuntimeException) {
        }

        $this->task->poll();

        $resumed = array_map(static fn (ReviewWithReviewer $message): string => $message->reviewerId, array_slice($this->rounds->bus->messages, 2));
        sort($resumed);
        $expected = [$first->reviewerId, $second->reviewerId];
        sort($expected);
        self::assertSame($expected, $resumed);
        self::assertSame(2, count(array_keys($this->rounds->ledgerKinds(), LedgerEventKind::StepResumed, true)));
    }

    public function testTheScheduleSendsOneResumeTaskEveryFiveSeconds(): void
    {
        $schedule = new ResumeInterruptedStepsSchedule()->getSchedule();

        $messages = $schedule->getRecurringMessages();

        self::assertCount(1, $messages);
        self::assertInstanceOf(RecurringMessage::class, $messages[0]);
        self::assertSame('every 5 seconds', (string) $messages[0]->getTrigger());
    }

    protected function setUp(): void
    {
        $this->rounds = new RoundFixture(self::getContainer());
        $this->task = new ResumeFixture($this->rounds);
    }

    private function interruptOne(): string
    {
        $this->rounds->start(1);
        $id = $this->rounds->bus->messages[0]->reviewerId;
        $this->rounds->connectivity->answer = Reachability::Offline;
        $this->rounds->deliver($this->rounds->bus->messages[0], new InterruptingVendor());

        return $id;
    }

    /**
     * @return list<LedgerEventKind>
     */
    private function kindsAfterStart(): array
    {
        return array_values(array_filter($this->rounds->ledgerKinds(), static fn (LedgerEventKind $kind): bool => LedgerEventKind::OutageEnded === $kind || LedgerEventKind::StepResumed === $kind));
    }
}

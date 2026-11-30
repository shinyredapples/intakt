<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Outage\Contract\OutageBegan;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Contract\StepInterrupted;
use Intakt\Core\Outage\Domain\OutageState;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewerTransition;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewerMoves::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(OutageBegan::class)]
#[CoversClass(StepInterrupted::class)]
#[UsesClass(OutageState::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewerState::class)]
#[UsesClass(ReviewerTransition::class)]
final class OutageInterruptionTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAnAgentThatEndsWithoutAResultWhileOfflineLeavesTheReviewerInterrupted(): void
    {
        $id = $this->deliverEndingMidStep(Reachability::Offline);

        $stored = $this->fixture->reviewer($id);
        self::assertSame(ReviewerState::Interrupted, $stored->state());
        self::assertSame('session-1', $stored->agentSessionId());
        self::assertSame(1, $stored->interruptions());
        self::assertFalse($stored->hasRestarted());
        self::assertNull($stored->failure());
    }

    public function testAnInterruptedStepIsOnTheLedgerWithItsCauseStepAndSession(): void
    {
        $id = $this->deliverEndingMidStep(Reachability::Offline);

        $interrupted = $this->onlyPayload(LedgerEventKind::StepInterrupted, StepInterrupted::class);
        self::assertSame([$id, 'session-1', 'network outage'], [$interrupted->step, $interrupted->session, $interrupted->cause]);
        self::assertNotContains(LedgerEventKind::ReviewerFailed, $this->fixture->ledgerKinds());
    }

    public function testTheOutageBeganOnTheLedgerOfflineSinceTheInterruption(): void
    {
        $id = $this->deliverEndingMidStep(Reachability::Offline);

        $began = $this->onlyPayload(LedgerEventKind::OutageBegan, OutageBegan::class);
        self::assertSame([$id, 'session-1', 'network outage', Reachability::Offline], [$began->step, $began->session, $began->cause, $began->reachability]);
        self::assertEquals($this->fixture->clock->now(), $began->since);
    }

    public function testAnAgentThatEndsWithoutAResultWhileOnlineFailsTheReviewerAsBefore(): void
    {
        $id = $this->deliverEndingMidStep(Reachability::Online);

        $stored = $this->fixture->reviewer($id);
        self::assertSame(ReviewerState::Failed, $stored->state());
        self::assertSame(RuntimeException::class, $stored->failure());
        self::assertSame(0, $stored->interruptions());
        self::assertContains(LedgerEventKind::ReviewerFailed, $this->fixture->ledgerKinds());
        self::assertNotContains(LedgerEventKind::StepInterrupted, $this->fixture->ledgerKinds());
    }

    public function testAReturnedResultIsRecordedWithoutAskingTheNetworkEvenWhenTheProbesFail(): void
    {
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];
        $this->fixture->connectivity->answer = Reachability::Offline;

        $this->fixture->deliver($message, new VerdictPerRole());

        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($message->reviewerId)->state());
        self::assertSame(0, $this->fixture->connectivity->asked);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    // The agent stores its session and the network goes while it runs, both before its process ends, so the order is the fakes' and not the clock's.
    private function deliverEndingMidStep(Reachability $afterTheEnd): string
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;

        $this->fixture->deliver($this->fixture->bus->messages[0], new EndsMidStep(function () use ($id, $afterTheEnd): void {
            $this->fixture->reviewer($id)->recordAgentSession('session-1');
            $this->fixture->entities->flush();
            $this->fixture->connectivity->answer = $afterTheEnd;
        }));

        return $id;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function onlyPayload(LedgerEventKind $kind, string $class): object
    {
        $rows = iterator_to_array($this->fixture->ledger()->readOfKind($kind), false);
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertInstanceOf(RecordedEvent::class, $row);
        $payload = $this->fixture->ledgerPayloads()->of($row, $class);
        self::assertInstanceOf($class, $payload);

        return $payload;
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Outage\Infrastructure\ProbedOutageStatus;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\InterruptedReviewers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\EndsMidStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\ScriptedConnectivity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// One outage on the production start gate, which asks the same check the resume poll asks, with the clock frozen: a step ends offline, starts are refused, the check passes, and both kinds of start go ahead on that answer alone.
#[Group('persistence')]
#[CoversClass(ProbedOutageStatus::class)]
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(BudgetGuard::class)]
#[CoversClass(RoundStarts::class)]
#[CoversClass(StartGateWait::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(InterruptedReviewers::class)]
#[UsesClass(StartedRounds::class)]
final class PassingCheckReopensStartsTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private RecordingCommandBus $watcherStarts;
    private RoundStarts $starts;
    private DateTimeImmutable $frozen;

    public function testTheFirstPassingCheckLetsANewReviewerStartWithoutAClockAdvance(): void
    {
        $this->fixture->start(2);
        $waiting = $this->fixture->bus->messages[1];
        $vendor = new VerdictPerRole();
        $this->interruptTheFirstReviewer();
        $this->fixture->deliver($waiting, $vendor);
        $this->poll();
        self::assertSame(0, $vendor->calls);

        $this->theCheckPasses();
        $this->fixture->deliver($waiting, $vendor);

        self::assertSame(1, $vendor->calls);
        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($waiting->reviewerId)->state());
        self::assertEquals($this->frozen, $this->fixture->clock->now());
    }

    public function testTheFirstPassingCheckLetsTheWatcherLookAtAHeadAgainWithoutAClockAdvance(): void
    {
        $this->fixture->start(1);
        $this->interruptTheFirstReviewer();
        $this->watcherLooks();
        $this->poll();
        self::assertSame([], $this->watcherStarts->started);

        $this->theCheckPasses();
        $this->watcherLooks();

        self::assertCount(1, $this->watcherStarts->started);
        self::assertEquals($this->frozen, $this->fixture->clock->now());
    }

    protected function setUp(): void
    {
        $connectivity = new ScriptedConnectivity();
        $this->fixture = new RoundFixture(
            self::getContainer(),
            connectivity: $connectivity,
            startGate: new ProbedOutageStatus($connectivity),
        );
        $this->frozen = $this->fixture->clock->now();
        $this->watcherStarts = new RecordingCommandBus();
        $entities = $this->fixture->entities;
        $rounds = new StartedRounds($entities, new PendingHeads($entities, $this->fixture->clock), new DiscardedRounds($this->watcherStarts, new NullLogger()));
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());
        $this->starts = new RoundStarts($this->watcherStarts, $rounds, new WatcherLedger(new InMemoryLedger()), $labels, $this->fixture->guard());
    }

    // The network goes while the agent runs, so the step is interrupted and the outage is open on the ledger before any start is asked.
    private function interruptTheFirstReviewer(): void
    {
        $this->fixture->deliver($this->fixture->bus->messages[0], new EndsMidStep(function (): void {
            $this->fixture->connectivity->answer = Reachability::Offline;
        }));
        self::assertContains(LedgerEventKind::OutageBegan, $this->fixture->ledgerKinds());
    }

    // The first answer online is the one the resume poll reads; the poll ends the outage on it, and no start waits for any timer.
    private function theCheckPasses(): void
    {
        $this->fixture->connectivity->answer = Reachability::Online;
        $this->poll();
        self::assertContains(LedgerEventKind::OutageEnded, $this->fixture->ledgerKinds());
    }

    private function poll(): void
    {
        $container = self::getContainer();
        $handler = new ResumeInterruptedStepsHandler(
            new WatcherLedger($container->get(Ledger::class)),
            new InterruptedReviewers($this->fixture->entities, $this->fixture->bus),
            $this->fixture->connectivity,
            new LockFactory(new InMemoryStore()),
            $container->get(Connection::class),
            $this->fixture->clock,
        );

        $handler();
    }

    private function watcherLooks(): void
    {
        $green = new HeadDecision(RecordedForge::change('7', 'b', '2026-10-30T11:00:00Z'), HeadAdmission::Green);
        $this->starts->startFor(new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.'), $green);
    }
}

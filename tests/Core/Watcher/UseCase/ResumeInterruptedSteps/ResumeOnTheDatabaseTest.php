<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Doctrine\DBAL\Connection;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\InterruptedSteps;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\InterruptedReviewers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\StartGateWait;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedStepsHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\EndsMidStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(ResumeInterruptedStepsHandler::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewerMoves::class)]
#[CoversClass(StartGateWait::class)]
final class ResumeOnTheDatabaseTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testAResumeThatFailsRollsTheOutageEndedRowBack(): void
    {
        $this->interruptOneReviewer();
        $failed = null;

        try {
            $this->poll(new ResumeThatThrows());
        } catch (RuntimeException $refused) {
            $failed = $refused;
        }

        self::assertInstanceOf(RuntimeException::class, $failed);
        self::assertContains(LedgerEventKind::OutageBegan, $this->fixture->ledgerKinds());
        self::assertNotContains(LedgerEventKind::OutageEnded, $this->fixture->ledgerKinds());
    }

    public function testAResumeTheStartGateRefusedIsSentAgainOnTheNextPassingPoll(): void
    {
        $id = $this->interruptOneReviewer();
        $this->poll();
        $this->fixture->network->offline = true;
        $this->fixture->deliver($this->fixture->bus->messages[1], new EndsMidStep(static function (): void {}));
        $this->fixture->network->offline = false;

        $this->poll();

        self::assertSame([null, null, null], $this->fixture->bus->delays);
        self::assertSame(ReviewerState::Interrupted, $this->fixture->reviewer($id)->state());
        self::assertSame(2, $this->fixture->reviewer($id)->interruptions());
    }

    public function testAFlappingNetworkLeavesNoDelayedCopyOfAnInterruptedReviewer(): void
    {
        $this->interruptOneReviewer();

        foreach ([1, 2, 3] as $flap) {
            $this->fixture->network->offline = false;
            $this->poll();
            $this->fixture->network->offline = true;
            $this->fixture->deliver($this->fixture->bus->messages[$flap], new EndsMidStep(static function (): void {}));
        }

        self::assertSame([null, null, null, null], $this->fixture->bus->delays);
    }

    public function testAResumeStillInTheQueueIsNotSentAgain(): void
    {
        $this->interruptOneReviewer();

        $this->poll();
        $this->poll();

        self::assertCount(2, $this->fixture->bus->messages);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function interruptOneReviewer(): string
    {
        $this->fixture->start(1);
        $id = $this->fixture->bus->messages[0]->reviewerId;
        $this->fixture->deliver($this->fixture->bus->messages[0], new EndsMidStep(function (): void {
            $this->fixture->connectivity->answer = Reachability::Offline;
        }));
        $this->fixture->connectivity->answer = Reachability::Online;

        return $id;
    }

    private function poll(?InterruptedSteps $steps = null): void
    {
        $container = self::getContainer();
        $handler = new ResumeInterruptedStepsHandler(
            new WatcherLedger($container->get(Ledger::class)),
            $steps ?? new InterruptedReviewers($this->fixture->entities, $this->fixture->bus),
            $this->fixture->connectivity,
            new LockFactory(new InMemoryStore()),
            $container->get(Connection::class),
            $this->fixture->clock,
        );

        $handler();
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Core\Review\Contract\FlagProjectAsReplay;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\FailedVerdictSteps;
use Intakt\Core\Review\UseCase\DecideRound\QueueVerdictStepOfCompletedRound;
use Intakt\Core\Review\UseCase\MarkReplay\FlagProjectAsReplayHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\RecoverReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMessagesInQueue;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// Over the real stored rounds with the container's clock pinned, so every deadline is a moment the test names; a crash is forced by withholding the next delivery, which is what a restart leaves behind.
#[Group('persistence')]
#[CoversClass(RecoverReviewRound::class)]
#[UsesClass(ReviewRounds::class)]
#[UsesClass(ReviewRound::class)]
#[UsesClass(QueueVerdictStepOfCompletedRound::class)]
#[UsesClass(FailedVerdictSteps::class)]
#[UsesClass(ReviewerMessagesInQueue::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(FlagProjectAsReplayHandler::class)]
#[UsesClass(FlagProjectAsReplay::class)]
final class RecoverReviewRoundTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string REPLACEMENT = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string START = '2026-12-20T10:00:00+00:00';
    private RoundFixture $fixture;
    private PinnableClock $clock;
    private RecordingRecoveryQueue $queue;
    private VerdictPerRole $vendor;
    private DateTimeImmutable $start;
    private InMemoryTransport $waiting;
    private InMemoryTransport $parked;

    public function testARestartAfterOneReviewerFinishedResumesOnlyTheMissingReviewerAndTheRoundIsJudged(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $reviewers = $this->fixture->bus->messages;
        $this->fixture->deliver($reviewers[0], $this->vendor);
        $this->restart();

        $this->passAfterMinutes(5);
        $this->fixture->deliver($reviewers[1], $this->vendor);
        $this->judge($this->fixture->judgings());

        self::assertSame([[$reviewers[1]->reviewerId], RoundState::Judged, 1], [$this->queuedReviewers(), $this->fixture->round($roundId)->state(), count($this->publications())]);
    }

    public function testARestartAfterTheLastResultWasStoredButBeforeTheRoundCompletedCompletesItWithoutAskingAReviewerAgain(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $this->vendor);
        }
        $this->entities()->getConnection()->executeStatement("UPDATE review_round SET state = 'collecting'");
        $judgingsBefore = count($this->fixture->judgings());
        $this->restart();

        $this->passAfterMinutes(5);

        self::assertSame([[], RoundState::Complete, $judgingsBefore + 1], [$this->queuedReviewers(), $this->fixture->round($roundId)->state(), count($this->fixture->judgings())]);
    }

    public function testARestartThatLostTheJudgingQueuesItAgainAndTheNextPassesRestoreThePublication(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        $this->restart();

        $this->passAfterMinutes(5);
        $this->judge($this->queuedJudgings());

        self::assertSame([1, 1], [count($this->queuedJudgings()), count($this->publications())]);
    }

    public function testALostDeliveryIsQueuedAgainAtFiveFifteenFortyFiveSixtyAndSixtyMinutesAndNeverEarly(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        $elapsed = 0;
        $queued = [];

        foreach ([5, 15, 45, 60, 60] as $minutes) {
            $this->clock->pinAt($this->after($elapsed + $minutes * 60 - 1));
            $this->pass();
            $before = count($this->queuedJudgings());
            $this->clock->pinAt($this->after($elapsed + $minutes * 60));
            $this->pass();
            $queued[] = [$before, count($this->queuedJudgings())];
            $elapsed += $minutes * 60;
        }

        self::assertSame([[0, 1], [1, 2], [2, 3], [3, 4], [4, 5]], $queued);
    }

    public function testTwoPassesAtOneDeadlineQueueTheWorkOnce(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(5);
        $this->pass();

        self::assertCount(2, $this->queuedReviewers());
    }

    public function testAQueueEntryTheTransportRefusesRollsBackTheClaimAndLeavesTheRoundDue(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->clock->pinAt($this->after(5 * 60));

        try {
            $this->recovery(new FailingBus())->recoverFor('alpha', $this->change(SampleIdentity::HEAD));
            self::fail('The refused queue entry was not reported.');
        } catch (RuntimeException) {
        }

        $this->entities()->clear();
        self::assertTrue($this->fixture->transactions()->stored($roundId)->publicationRetryIsDue($this->clock->now()));
    }

    public function testAReviewerAWorkerStillHoldsIsNotQueuedAgain(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $reviewers = $this->fixture->bus->messages;
        $this->fixture->takeAndStop($reviewers[0]);
        $this->restart();

        $this->passAfterMinutes(5);

        self::assertSame([$reviewers[1]->reviewerId], $this->queuedReviewers());
    }

    public function testAReviewerWhoseHoldRanOutIsQueuedAgain(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $reviewers = $this->fixture->bus->messages;
        $this->fixture->takeAndStop($reviewers[0]);
        $this->restart();

        $this->clock->pinAt($this->after(3 * 24 * 3600));
        $this->pass();

        self::assertSame([$reviewers[0]->reviewerId, $reviewers[1]->reviewerId], $this->queuedReviewers());
    }

    public function testReviewersWhoseMessagesStillWaitInTheQueueAreNotQueuedAgainAtAnyDeadline(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        foreach ($this->fixture->bus->messages as $message) {
            $this->waiting->send(new Envelope($message));
        }

        foreach ([5, 20, 65, 125] as $minutes) {
            $this->passAfterMinutes($minutes);
        }

        self::assertSame([], $this->queue->queued);
    }

    public function testOnlyTheReviewerWhoseMessageIsGoneIsQueuedAgainBesideOneStillWaiting(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $reviewers = $this->fixture->bus->messages;
        $this->waiting->send(new Envelope($reviewers[0]));

        $this->passAfterMinutes(5);

        self::assertSame([$reviewers[1]->reviewerId], $this->queuedReviewers());
    }

    public function testAnInterruptedReviewerIsLeftToTheOutagePollAndOnlyItsQueuedPeerIsQueuedAgain(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $reviewers = $this->fixture->bus->messages;
        $this->interrupt($reviewers[0]->reviewerId);
        $this->restart();

        $this->passAfterMinutes(5);

        self::assertSame([$reviewers[1]->reviewerId], $this->queuedReviewers());
    }

    public function testACompleteRoundWhoseJudgingFailureIsRecordedIsNotJudgedAgain(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::JudgingFailed, '{"round":"'.$roundId.'"}'))->succeeded());
        $this->restart();

        $this->passAfterMinutes(5);

        self::assertSame([RoundState::Complete, []], [$this->fixture->round($roundId)->state(), $this->queuedJudgings()]);
    }

    public function testACompleteRoundWhoseJudgingIsParkedInTheFailureTransportIsNotJudgedAgain(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        $this->parked->send(new Envelope(new DecideRound($roundId)));
        $this->restart();

        $this->passAfterMinutes(5);

        self::assertSame([RoundState::Complete, []], [$this->fixture->round($roundId)->state(), $this->queuedJudgings()]);
    }

    public function testACompleteRoundWhoseJudgingStillWaitsInTheQueueIsNotJudgedAgainAtAnyDeadline(): void
    {
        $roundId = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        $this->waiting->send(new Envelope(new DecideRound($roundId)));
        $this->restart();

        foreach ([5, 20, 65, 125] as $minutes) {
            $this->passAfterMinutes($minutes);
        }

        self::assertSame([RoundState::Complete, []], [$this->fixture->round($roundId)->state(), $this->queuedJudgings()]);
    }

    public function testARoundOfTheSameHeadOpenedBetweenTheReadAndTheClaimKeepsTheOlderRoundFromBeingRecovered(): void
    {
        $older = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->restart();
        $this->clock->pinAt($this->after(5 * 60));
        $newer = null;
        $clock = new ClockThatOpensARoundWhenFirstRead($this->clock, function () use (&$newer): void {
            $newer = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        });

        $this->recovery($this->queue, 'reviewer-for-loop', $clock)->recoverFor('alpha', $this->change(SampleIdentity::HEAD));

        self::assertSame([true, []], [is_string($newer) && $newer !== $older, $this->queue->queued]);
    }

    public function testAReplacementHeadListedAfterTheRoundStartedKeepsTheOldRoundFromBeingRecovered(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(60, self::REPLACEMENT);

        self::assertSame([], $this->queue->queued);
    }

    public function testARoundOfAReplayProjectIsNotRecovered(): void
    {
        new FlagProjectAsReplayHandler($this->fixture->entities)(new FlagProjectAsReplay('alpha'));
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(60);

        self::assertSame([], $this->queue->queued);
    }

    public function testAProjectInLiveModeIsNotRecovered(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $this->passAfterMinutes(60, SampleIdentity::HEAD, 'live');

        self::assertSame([], $this->queue->queued);
    }

    public function testAJudgedRoundIsLeftToThePublicationRecovery(): void
    {
        $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->deliverEveryReviewer();
        $this->judge($this->fixture->judgings());

        $this->passAfterMinutes(60);

        self::assertSame([], $this->queue->queued);
    }

    protected function setUp(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::START);
        $this->clock = $clock;
        $this->start = new MockClock(self::START)->now();
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']));
        $this->fixture->clock->modify(self::START);
        $this->queue = new RecordingRecoveryQueue();
        $this->vendor = new VerdictPerRole();
        $this->waiting = new InMemoryTransport();
        $this->parked = new InMemoryTransport();
    }

    // Fresh state over the same database, because a restarted worker holds no entity from before.
    private function restart(): void
    {
        $this->entities()->clear();
    }

    private function passAfterMinutes(int $minutes, string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop'): void
    {
        $this->clock->pinAt($this->after($minutes * 60));
        $this->pass($head, $mode);
    }

    private function after(int $seconds): string
    {
        return $this->start->modify(sprintf('+%d seconds', $seconds))->format(DATE_ATOM);
    }

    private function pass(string $head = SampleIdentity::HEAD, string $mode = 'reviewer-for-loop'): void
    {
        $this->recovery($this->queue, $mode)->recoverFor('alpha', $this->change($head));
    }

    private function recovery(MessageBusInterface $commands, string $mode = 'reviewer-for-loop', ?ClockInterface $clock = null): RecoverReviewRound
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);

        return new RecoverReviewRound(
            new ConfiguredProjectModes(['alpha' => $mode]),
            $this->fixture->transactions(),
            new FailedVerdictSteps($this->parked, $this->fixture->ledger(), $this->fixture->ledgerPayloads()),
            new QueueVerdictStepOfCompletedRound($commands),
            new ReviewerMessagesInQueue(new AsyncQueuedMessages($doctrine, 'in-memory://', new PhpSerializer(), $this->waiting)),
            $clock ?? $this->clock,
            $commands,
        );
    }

    // The agent stores its session and the network goes while it runs, as in InterruptedReviewersTest, so the reviewer ends interrupted.
    private function interrupt(string $reviewerId): void
    {
        $this->fixture->deliver(new ReviewWithReviewer($reviewerId), new EndsMidStep(function () use ($reviewerId): void {
            $this->fixture->reviewer($reviewerId)->recordAgentSession('session-1', 'claude_code.default');
            $this->fixture->entities->flush();
            $this->fixture->connectivity->answer = Reachability::Offline;
        }));
    }

    private function change(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId($head), $this->clock->now());
    }

    /**
     * @param list<DecideRound> $judgings
     */
    private function judge(array $judgings): void
    {
        foreach ($judgings as $judging) {
            $this->fixture->judge($this->vendor)($judging);
        }
    }

    /**
     * @return list<string>
     */
    private function queuedReviewers(): array
    {
        return array_values(array_map(static fn (ReviewWithReviewer $message): string => $message->reviewerId, array_filter($this->queue->queued, static fn (object $message): bool => $message instanceof ReviewWithReviewer)));
    }

    /**
     * @return list<PublishVerdict>
     */
    private function publications(): array
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        return array_values(array_filter(array_map(static fn ($sent): object => $sent->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof PublishVerdict));
    }

    private function entities(): EntityManagerInterface
    {
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        return $entities;
    }

    private function deliverEveryReviewer(): void
    {
        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $this->vendor);
        }
    }

    /**
     * @return list<DecideRound>
     */
    private function queuedJudgings(): array
    {
        return array_values(array_filter($this->queue->queued, static fn (object $message): bool => $message instanceof DecideRound));
    }
}

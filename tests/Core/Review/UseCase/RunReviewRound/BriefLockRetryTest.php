<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\BlockReviewerOfFailedMessage;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefRetried;
use Intakt\Core\Review\UseCase\RunReviewRound\BriefStayedLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\LockedBriefs;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryLockedBrief;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryVerdictStore;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Support\KernelTestCase;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

// A real worker over a serializing in-memory queue on the fixture's clock, so the retry stamps, the delays and the failure listeners run as messenger:consume runs them.
#[Group('persistence')]
#[CoversClass(RetryLockedBrief::class)]
#[CoversClass(LockedBriefs::class)]
#[CoversClass(BriefLocked::class)]
#[CoversClass(BriefRetried::class)]
#[CoversClass(BriefStayedLocked::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(BlockReviewerOfFailedMessage::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(LockedBeforeTheCall::class)]
#[UsesClass(CountedRetries::class)]
#[UsesClass(RetryVerdictStore::class)]
final class BriefLockRetryTest extends KernelTestCase
{
    // The async transport's max_retries in config/packages/messenger.yaml, because a delivery that already came back that often has no ordinary retry left.
    private const int MAX_RETRIES = 2;
    private const string FIRST_ROLE = 'Look at part 1.';
    private RoundFixture $fixture;
    private VerdictPerRole $reviewers;
    private Vendor $vendor;
    private Ledger $ledger;
    private InMemoryTransport $queue;
    private InMemoryTransport $failed;

    public function testAReviewerThatWaitedThreeTimesAndMeetsOneLockWhileItIsTakenIsTriedAgainAndReviews(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $vendor = $this->waitThreeTimesForTheOtherReviewer();
        $this->fixture->deliver($this->fixture->bus->messages[1], $vendor);
        $entities = new LockedFirstTakes($this->fixture->entities, 1);

        $this->fixture->clock->sleep(31);
        $this->consume($entities);

        self::assertSame([1, 1], [$entities->refused, array_last($this->queue->getSent())?->last(LockedBriefs::class)?->count]);
        self::assertSame([ReviewerState::Queued, ReviewerState::Verdict], $this->states());

        $this->fixture->clock->sleep(1.5);
        $this->consume($entities);

        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
        self::assertSame([self::FIRST_ROLE], $vendor->substituted);
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerBlocked));
        self::assertSame([], $this->failed->getSent());
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testATakeThatStaysLockedAfterThreeWaitsUsesBothRetriesBeforeTheReviewerIsBlockedWithItsReason(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $vendor = $this->waitThreeTimesForTheOtherReviewer();
        $this->fixture->deliver($this->fixture->bus->messages[1], $vendor);
        $entities = new LockedFirstTakes($this->fixture->entities, 3);

        $this->fixture->clock->sleep(31);
        $this->consumeThreeTimes($entities);

        self::assertSame(3, $entities->refused);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Verdict], $this->states());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
        self::assertSame([], $vendor->substituted);
        self::assertCount(1, $this->failed->getSent());
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
        self::assertSame([], $this->fixture->log->cleanLogs());
    }

    public function testATakeThatStaysLockedForAFinishedReviewerLeavesItsVerdict(): void
    {
        $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], $this->reviewers);

        $this->consumeThreeTimes(new LockedFirstTakes($this->fixture->entities, 3));

        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerBlocked));
        self::assertCount(1, $this->failed->getSent());
    }

    public function testALockedTakeAndALockedBriefShareOneBound(): void
    {
        $this->fixture->start(1);
        $takes = new LockedFirstTakes($this->fixture->entities, 1);

        $this->consume($takes);
        $this->fixture->clock->sleep(1.5);
        $this->consume(new LockedFirstBriefs($this->fixture->entities, 1));
        $this->fixture->clock->sleep(2.5);
        $this->consume(new LockedFirstBriefs($this->fixture->entities, 1));

        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
        self::assertSame(0, $this->reviewers->calls);
    }

    public function testATakeWhoseLedgerLineIsLockedOutIsTriedAgainAfterEveryOrdinaryRetryWasUsed(): void
    {
        $this->fixture->start(1);
        $this->ledger = $appends = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1, LedgerEventKind::ReviewerStarted);
        $this->queue->send(new Envelope($this->fixture->bus->messages[0], [new RedeliveryStamp(self::MAX_RETRIES)]));

        $this->consume($this->fixture->entities);

        self::assertSame([1, 1], [$appends->refused, array_last($this->queue->getSent())?->last(LockedBriefs::class)?->count]);
        self::assertSame([ReviewerState::Queued], $this->states());

        $this->fixture->clock->sleep(1.5);
        $this->consume($this->fixture->entities);

        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->failed->getSent());
    }

    public function testATakeTheLedgerRefusesForAnotherReasonIsNotCountedAsALock(): void
    {
        $this->fixture->start(1);
        $this->ledger = RefusingVerdictsFirst::refused($this->fixture->ledger(), 1, LedgerEventKind::ReviewerStarted);
        $this->queue->send(new Envelope($this->fixture->bus->messages[0], [new RedeliveryStamp(self::MAX_RETRIES)]));

        $this->consume($this->fixture->entities);

        self::assertNull(array_last($this->queue->getSent())?->last(LockedBriefs::class));
        self::assertCount(1, $this->failed->getSent());
        self::assertSame([ReviewerLeases::MESSAGE_FAILED], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
    }

    public function testAReviewerWhoseBriefMeetsALockOnceRunsAgainAndTheRoundIsJudgedWithBothVotes(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $entities = new LockedFirstBriefs($this->fixture->entities, 1);

        $this->consume($entities);

        $sentBack = $this->queue->getSent()[2];
        self::assertSame([1, 1], [$sentBack->last(LockedBriefs::class)?->count, $sentBack->last(RedeliveryStamp::class)?->getRetryCount()]);
        // Within a tenth of the transport's first delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(1000, $sentBack->last(DelayStamp::class)?->getDelay(), 100);
        self::assertSame([ReviewerState::Queued, ReviewerState::Verdict], $this->states());
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
        // No judging yet, because only a judged round is published, so nothing can publish error while the reviewer waits.
        self::assertSame([], $this->fixture->judgings());
        self::assertSame(1, $this->reviewers->calls);

        $this->fixture->clock->sleep(1.5);
        $this->consume($entities);

        self::assertSame([2, 1], [$this->reviewers->calls, $entities->refused]);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerFailed));
        self::assertSame([], $this->failed->getSent());
        $votes = $this->judged($round)['votes'];
        self::assertIsArray($votes);
        self::assertCount(2, $votes);
        self::assertSame(HeadStatus::Success, $this->publication($round));
    }

    public function testABriefThatStaysLockedPastTheRetriesEndsTheReviewerWithItsReasonAndPublishesError(): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $entities = new LockedFirstBriefs($this->fixture->entities, 3);

        $this->consumeThreeTimes($entities);

        self::assertSame([0, 3], [$this->reviewers->calls, $entities->refused]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertCount(1, $this->failed->getSent());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
        $this->judged($round);
        self::assertSame(HeadStatus::Error, $this->publication($round));
        self::assertSame([], $this->fixture->log->cleanLogs());
    }

    /**
     * @param Closure(ReviewerLeases, RoundReviewer): void $afterTheStart
     */
    #[DataProvider('newAttempts')]
    public function testAnExhaustedBriefLeavesANewAttemptAnotherWorkerStartedBeforeTheBlockAlone(Closure $afterTheStart, ReviewerState $expected): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $lockedOut = null;

        // Between the last hand-back and the block, because that is when another delivery finds the reviewer queued and can take it.
        $this->consumeThreeTimes(new LockedFirstBriefs($this->fixture->entities, 3), beforeTheBlock: function () use ($reviewerId, $afterTheStart, &$lockedOut): void {
            $lockedOut = $this->fixture->reviewer($reviewerId);
            $leases = $this->fixture->leases($this->fixture->entities);
            $afterTheStart($leases, $leases->take($reviewerId));
        });

        self::assertInstanceOf(RoundReviewer::class, $lockedOut);
        self::assertSame(ReviewerState::Queued, $lockedOut->state());
        $reviewer = $this->fixture->reviewer($reviewerId);
        self::assertSame($expected, $reviewer->state());
        self::assertFalse($reviewer->isSameAttemptAs($lockedOut));
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerBlocked));
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
        self::assertCount(1, $this->failed->getSent());
        self::assertSame([], $this->fixture->log->cleanLogs());
    }

    /**
     * @return iterable<string, array{Closure(ReviewerLeases, RoundReviewer): void, ReviewerState}>
     */
    public static function newAttempts(): iterable
    {
        yield 'still running' => [static function (): void {}, ReviewerState::Running];
        yield 'handed back to its own message' => [static fn (ReviewerLeases $leases, RoundReviewer $attempt) => $leases->handBack($attempt), ReviewerState::Queued];
    }

    public function testAnExhaustedBriefWhoseHandBackMeetsTheLockTooStillEndsItsRunningAttempt(): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $this->consume(new LockedFirstBriefs($this->fixture->entities, 1));
        $this->fixture->clock->sleep(1.5);
        $this->consume(new LockedFirstBriefs($this->fixture->entities, 1));
        $this->fixture->clock->sleep(2.5);
        $entities = new LockedFirstBriefs($this->fixture->entities, 1, RoundReviewer::class);

        $this->consume($entities);

        self::assertTrue($entities->hasRefusedTheNextStep());
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testABriefLockedAsOftenAsTheRetriesAllowStillReachesTheModel(): void
    {
        $this->fixture->start(1);
        $entities = new LockedFirstBriefs($this->fixture->entities, 2);

        // Already at the transport's max_retries, as after held or rate-limited deliveries, so only the briefs' own bound can let the reviewer come back.
        $this->queue->send(new Envelope($this->fixture->bus->messages[0], [new RedeliveryStamp(self::MAX_RETRIES)]));
        $this->consumeThreeTimes($entities);

        self::assertSame([1, 2], [$this->reviewers->calls, $entities->refused]);
        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->failed->getSent());
        // Within a tenth of the second delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(2000, $this->queue->getSent()[2]->last(DelayStamp::class)?->getDelay(), 200);
    }

    public function testABriefThatFailsForAnotherReasonIsStillRecordedAsFailedAtOnce(): void
    {
        $round = $this->fixture->start(1);
        $this->fixture->entities->getConnection()->executeStatement('UPDATE review_round SET open_findings = ?', ['no JSON']);

        $this->consume($this->fixture->entities);

        self::assertSame(0, $this->reviewers->calls);
        self::assertCount(1, $this->queue->getSent());
        self::assertSame([ReviewerState::Failed], $this->states());
        self::assertCount(1, $this->payloadsOf(LedgerEventKind::ReviewerFailed));
        self::assertSame(RoundState::Complete, $this->fixture->round($round->id()->toRfc4122())->state());
    }

    // The real vendor down to a scripted platform, because only it knows that the refused row is the usage reservation and that no model was asked.
    public function testAReviewerLockedOutAtItsUsageReservationRunsAgainAndTheRoundIsJudgedWithBothVotes(): void
    {
        $round = $this->fixture->startOnTheSampleProject(2)->id()->toRfc4122();
        $asked = 0;
        $usage = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1, LedgerEventKind::UsageRecorded);
        $this->vendor = $this->realVendor(static function () use (&$asked): TextResult {
            ++$asked;

            return new TextResult(VerdictDocument::fromTheDesign()->with('verdict', 'approve')->with('resolved', [])->with('findings', [])->json());
        }, $usage);

        $this->consume($this->fixture->entities);

        self::assertSame([1, 1], [$usage->refused, $asked]);
        self::assertSame([ReviewerState::Queued, ReviewerState::Verdict], $this->states());
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
        self::assertSame([], $this->fixture->judgings());
        self::assertSame(1, $this->queue->getSent()[2]->last(LockedBriefs::class)?->count);

        $this->fixture->clock->sleep(1.5);
        $this->consume($this->fixture->entities);

        // One call per reviewer, so the locked one asked its model once in total.
        self::assertSame(2, $asked);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerFailed));
        self::assertSame([], $this->failed->getSent());
        $votes = $this->judged($round)['votes'];
        self::assertIsArray($votes);
        self::assertCount(2, $votes);
        self::assertSame(HeadStatus::Success, $this->publication($round));
    }

    public function testALockAfterTheModelCallStartedIsRecordedAsAFailureAndTheModelIsNotAskedAgain(): void
    {
        $this->fixture->startOnTheSampleProject(1);
        $asked = 0;
        $this->vendor = $this->realVendor(static function () use (&$asked): never {
            ++$asked;

            throw new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null);
        });

        $this->consume($this->fixture->entities);

        self::assertSame(1, $asked);
        self::assertCount(1, $this->queue->getSent());
        self::assertSame([ReviewerState::Failed], $this->states());
        self::assertCount(1, $this->payloadsOf(LedgerEventKind::ReviewerFailed));
    }

    public function testAReviewerLockedOutBeforeItsModelCallThroughEveryRetryIsBlockedWithItsReasonAndPublishesError(): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $this->vendor = $locked = new LockedFirstCalls($this->reviewers, 3);

        $this->consumeThreeTimes($this->fixture->entities);

        self::assertSame([0, 3], [$this->reviewers->calls, $locked->refused]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertCount(1, $this->failed->getSent());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
        $this->judged($round);
        self::assertSame(HeadStatus::Error, $this->publication($round));
    }

    public function testALockedBriefAndALockBeforeTheModelCallShareOneBound(): void
    {
        $this->fixture->start(1);
        $entities = new LockedFirstBriefs($this->fixture->entities, 1);
        $this->vendor = $locked = new LockedFirstCalls($this->reviewers, 2);

        $this->consumeThreeTimes($entities);

        self::assertSame([1, 2, 0], [$entities->refused, $locked->refused, $this->reviewers->calls]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertSame([BriefStayedLocked::REASON], array_column($this->payloadsOf(LedgerEventKind::ReviewerBlocked), 'reason'));
    }

    public function testAHandBackThatMeetsTheLockTooLeavesTheReviewerToRunAgainAfterItsHold(): void
    {
        $this->fixture->start(1);
        $entities = new LockedFirstBriefs($this->fixture->entities, 1, RoundReviewer::class);

        $this->consume($entities);

        self::assertTrue($entities->hasRefusedTheNextStep());
        self::assertSame([ReviewerState::Running], $this->states());
        self::assertSame(1, $this->queue->getSent()[1]->last(LockedBriefs::class)?->count);

        $this->fixture->clock->sleep(1.5);
        $this->consume($entities);
        self::assertSame(0, $this->reviewers->calls);

        $this->fixture->clock->sleep(RoundReviewer::REVIEW_CEILING_SECONDS);
        $this->consume($entities);

        self::assertSame(1, $this->reviewers->calls);
        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->payloadsOf(LedgerEventKind::ReviewerFailed));
        self::assertSame([], $this->failed->getSent());
    }

    public function testALockedBriefReadsNoProgressThatCouldMeetTheSameLockAndHideIt(): void
    {
        $this->fixture->start(1);
        $entities = new LockedFirstBriefs($this->fixture->entities, 1, ReviewRound::class);

        $this->consume($entities);

        self::assertFalse($entities->hasRefusedTheNextStep());
        self::assertSame([ReviewerState::Queued], $this->states());
        self::assertSame(1, $this->queue->getSent()[1]->last(LockedBriefs::class)?->count);
    }

    public function testALockedBriefOfADirectCallReachesItsCallerBecauseNoQueueCouldBringItBack(): void
    {
        $this->fixture->start(1);
        $bus = $this->bus(new LockedFirstBriefs($this->fixture->entities, 1));

        try {
            $bus->dispatch($this->fixture->bus->messages[0]);
            self::fail('The lock did not reach the caller.');
        } catch (HandlerFailedException $failed) {
            self::assertCount(1, $failed->getWrappedExceptions(BriefLocked::class));
        }

        self::assertSame([ReviewerState::Queued], $this->states());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->vendor = $this->reviewers = new VerdictPerRole();
        $this->ledger = $this->fixture->ledger();
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->fixture->clock);
        $this->failed = new InMemoryTransport(new PhpSerializer(), $this->fixture->clock);
    }

    // Only the first reviewer's message is queued, because its own model is out, so it waits half a minute at a time for the second, which nothing delivers yet.
    private function waitThreeTimesForTheOtherReviewer(): OwnModelOutForRole
    {
        $this->vendor = $vendor = new OwnModelOutForRole($this->reviewers, [self::FIRST_ROLE]);
        $this->queue->send(new Envelope($this->fixture->bus->messages[0]));

        $this->consume($this->fixture->entities);
        $this->fixture->clock->sleep(31);
        $this->consume($this->fixture->entities);
        $this->fixture->clock->sleep(31);
        $this->consume($this->fixture->entities);

        self::assertSame(3, array_last($this->queue->getSent())?->last(RedeliveryStamp::class)?->getRetryCount());
        self::assertSame([ReviewerState::Queued, ReviewerState::Queued], $this->states());

        return $vendor;
    }

    /**
     * @param Closure(): TextResult $answer
     */
    private function realVendor(Closure $answer, ?Ledger $usage = null): Vendor
    {
        $platform = MockPlatformFactory::createPlatform($answer, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);

        return new ScriptedDemoVendor($this->fixture, self::createStub(ReviewServerAccesses::class))->of($platform, null, $usage);
    }

    // Sleeps longer than the transport's first and second delay, because the strategy adds up to a tenth of jitter to each.
    private function consumeThreeTimes(EntityManagerInterface $entities, ?Closure $beforeTheBlock = null): void
    {
        $this->consume($entities);
        $this->fixture->clock->sleep(1.5);
        $this->consume($entities);
        $this->fixture->clock->sleep(2.5);
        $this->consume($entities, $beforeTheBlock);
    }

    // Each run is a new worker process with its own handler; the reviewer messages are queued once, so a later run consumes what the retry listener sent back.
    private function consume(EntityManagerInterface $entities, ?Closure $beforeTheBlock = null): void
    {
        if ([] === $this->queue->getSent()) {
            foreach ($this->fixture->bus->messages as $message) {
                $this->queue->send(new Envelope($message));
            }
        }

        $strategy = $this->strategy();
        $events = new EventDispatcher();
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): RetryStrategyInterface => $strategy])));

        if ($beforeTheBlock instanceof Closure) {
            // Between the retry listener and the block, because only there is the message given up on while the reviewer is not yet blocked.
            $events->addListener(WorkerMessageFailedEvent::class, static fn () => $beforeTheBlock(), 50);
        }

        $events->addListener(WorkerMessageFailedEvent::class, $this->fixture->failedMessages());
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->failed])));

        new Worker(['async' => $this->queue], $this->bus($entities), $events, clock: $this->fixture->clock)->run(['sleep' => 0, 'stop_when_empty' => true]);
    }

    // With the verdict's middleware beside it, as on the application's bus, so neither takes the other's lock.
    private function bus(EntityManagerInterface $entities): MessageBus
    {
        $handler = $this->fixture->worker($entities, $this->vendor, $this->ledger);
        $retries = new CountedRetries($this->strategy());

        return new MessageBus([new RetryVerdictStore($retries), new RetryLockedBrief($retries), new HandleMessageMiddleware(new HandlersLocator([ReviewWithReviewer::class => [$handler]]))]);
    }

    private function strategy(): RetryStrategyInterface
    {
        return self::getContainer()->get('messenger.retry.multiplier_retry_strategy.async');
    }

    /**
     * @return list<ReviewerState>
     */
    private function states(): array
    {
        return array_map(fn (ReviewWithReviewer $message): ReviewerState => $this->fixture->reviewer($message->reviewerId)->state(), $this->fixture->bus->messages);
    }

    /**
     * @return list<array<mixed>>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        return array_map(static function (RecordedEvent $event): array {
            $payload = json_decode($event->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);

            return $payload;
        }, iterator_to_array($this->fixture->ledger()->readOfKind($kind), false));
    }

    /**
     * @return array<mixed>
     */
    private function judged(string $round): array
    {
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
        foreach ($this->fixture->judgings() as $judging) {
            $this->fixture->judge(new VerdictPerRole())($judging);
        }

        $judged = $this->payloadsOf(LedgerEventKind::JudgeDone);
        self::assertCount(1, $judged);

        return $judged[0];
    }

    private function publication(string $round): HeadStatus
    {
        return self::getContainer()->get(VerdictForTheLoop::class)->of($this->fixture->round($round))->status;
    }
}

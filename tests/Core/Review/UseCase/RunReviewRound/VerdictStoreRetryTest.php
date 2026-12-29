<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\BlockReviewerOfFailedMessage;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingReviewerEnd;
use Intakt\Core\Review\UseCase\RunReviewRound\PendingVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\RetryVerdictStore;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMoves;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerVerdicts;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreLocked;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreRetried;
use Intakt\Core\Review\UseCase\RunReviewRound\VerdictStoreStayedLocked;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Vendor\Contract\NoProviderLeft;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Throwable;

// A real worker over a serializing in-memory queue on the fixture's clock, so the retry stamps, the delays and the failure listeners run as messenger:consume runs them.
#[Group('persistence')]
#[CoversClass(RetryVerdictStore::class)]
#[CoversClass(PendingVerdict::class)]
#[CoversClass(PendingReviewerEnd::class)]
#[CoversClass(VerdictStoreLocked::class)]
#[CoversClass(VerdictStoreRetried::class)]
#[CoversClass(VerdictStoreStayedLocked::class)]
#[CoversClass(ReviewerLeases::class)]
#[CoversClass(ReviewerMoves::class)]
#[CoversClass(ReviewerVerdicts::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(BlockReviewerOfFailedMessage::class)]
final class VerdictStoreRetryTest extends KernelTestCase
{
    use AssertsLoggedErrors;

    // The async transport's max_retries in config/packages/messenger.yaml, because a delivery that already came back that often has no ordinary retry left.
    private const int MAX_RETRIES = 2;
    private const string FIRST_ROLE = 'Look at part 1.';
    private const string OUTAGE = 'Every provider of the tier is out: anthropic for 300 s.';
    private RoundFixture $fixture;
    private VerdictPerRole $reviewers;
    private InMemoryTransport $queue;
    private InMemoryTransport $failed;

    public function testAVerdictWhoseFirstStoreMeetsALockIsStoredOnRedeliveryAndJudgedWithBothVotes(): void
    {
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1);

        $this->consume($ledger);

        $sentBack = $this->queue->getSent()[2];
        self::assertSame([1, 1], [$sentBack->last(PendingVerdict::class)?->stores, $sentBack->last(RedeliveryStamp::class)?->getRetryCount()]);
        // Within a tenth of the transport's first delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(1000, $sentBack->last(DelayStamp::class)?->getDelay(), 100);
        self::assertSame([ReviewerState::Running, ReviewerState::Verdict], $this->states());
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
        // No judging yet, because only a judged round (or one whose judging failed for good) is published, so nothing can publish error while the store is pending.
        self::assertSame([], $this->fixture->judgings());
        self::assertSame(2, $this->reviewers->calls);

        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);

        self::assertSame(2, $this->reviewers->calls);
        self::assertSame([ReviewerState::Verdict, ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->failed->getSent());
        $votes = $this->judged($round)['votes'];
        self::assertIsArray($votes);
        self::assertCount(2, $votes);
    }

    public function testAVerdictStoreThatStaysLockedPastTheRetriesBlocksTheReviewerWithItsReasonAndPublishesError(): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 3);

        $this->consume($ledger);
        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);
        $this->fixture->clock->sleep(2.5);
        $this->consume($ledger);

        self::assertSame([1, 3], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertCount(1, $this->failed->getSent());
        self::assertSame(VerdictStoreStayedLocked::REASON, $this->payloadOf(LedgerEventKind::ReviewerBlocked)['reason']);
        $this->judged($round);
        self::assertSame(HeadStatus::Error, $this->publication($round));
        self::assertSame([], $this->fixture->log->cleanLogs());
    }

    public function testARedeliveredVerdictForAnAttemptThatIsNoLongerRunningLeavesTheReviewerAlone(): void
    {
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1);
        $this->consume($ledger);
        $message = $this->fixture->bus->messages[0];
        $this->fixture->leases($this->fixture->entities)->recordBlocked($message->reviewerId, 'stopped by the owner');

        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);

        self::assertSame([1, 1], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertSame('stopped by the owner', $this->payloadOf(LedgerEventKind::ReviewerBlocked)['reason']);
        self::assertSame([], $this->failed->getSent());
        self::assertSame(RoundState::Complete, $this->fixture->round($round)->state());
    }

    public function testAnExhaustedStoreLeavesANewAttemptAnotherWorkerStartedBeforeTheBlockRunning(): void
    {
        $this->fixture->start(1);
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 3);
        $this->consume($ledger);
        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);
        $reviewerId = $this->fixture->bus->messages[0]->reviewerId;
        $answered = $this->fixture->reviewer($reviewerId)->conversationId();
        $this->fixture->clock->sleep(2.5);

        // Between the last store's rollback and the block, because that is when another worker can take the reviewer after the ceiling and start a new attempt.
        $this->consume($ledger, beforeTheBlock: function () use ($reviewerId): void {
            $this->fixture->clock->sleep(RoundReviewer::REVIEW_CEILING_SECONDS + 1);
            $this->fixture->leases($this->fixture->entities)->take($reviewerId);
        });

        $reviewer = $this->fixture->reviewer($reviewerId);
        self::assertSame(ReviewerState::Running, $reviewer->state());
        self::assertFalse($reviewer->conversationId()->equals($answered));
        self::assertSame(0, iterator_count($this->fixture->ledger()->readOfKind(LedgerEventKind::ReviewerBlocked)));
        self::assertCount(1, $this->failed->getSent());
    }

    public function testAVerdictStoreKeepsItsOwnRetriesAfterTheDeliveryUsedUpTheOrdinaryOnes(): void
    {
        $this->fixture->start(1);
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 2);

        $this->consumeAfterUsedUpRetries($ledger);
        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);
        $this->fixture->clock->sleep(2.5);
        $this->consume($ledger);

        self::assertSame([1, 2], [$this->reviewers->calls, $ledger->refused]);
        $this->assertStoredAfterTwoOwnDelays();
    }

    public function testALockOnTheRedeliveryLookupIsRetriedAsAnotherStoreAfterTheDeliveryUsedUpTheOrdinaryRetries(): void
    {
        $this->fixture->start(1);
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1);
        $lookups = new LockedFirstLookups($this->fixture->entities, 1);

        $this->consumeAfterUsedUpRetries($ledger);
        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger, $lookups);
        $this->fixture->clock->sleep(2.5);
        $this->consume($ledger);

        self::assertSame([1, 1, 1], [$this->reviewers->calls, $ledger->refused, $lookups->refused]);
        self::assertSame(2, $this->queue->getSent()[2]->last(PendingVerdict::class)?->stores);
        $this->assertStoredAfterTwoOwnDelays();
    }

    public function testAnOrdinaryRefusalOfTheVerdictIsStillRetriedInTheSameDelivery(): void
    {
        $this->fixture->start(1);
        $ledger = RefusingVerdictsFirst::refused($this->fixture->ledger(), 1);

        $this->consume($ledger);

        self::assertSame([1, 1], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertCount(1, $this->queue->getSent());
    }

    public function testAFailureWhoseStoreMeetsALockBesideAnApprovalUnderQuorumAllIsRecordedOnRedeliveryWithoutAnotherCall(): void
    {
        $this->reviewers = new VerdictPerRole(failures: [self::FIRST_ROLE => VerdictUnreadable::becauseKeySafe('the answer named no decision.')]);
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1, LedgerEventKind::ReviewerFailed);

        $this->consume($ledger);

        $this->assertPendingAfterTheFirstStore($round, PendingReviewerEnd::failed(VerdictUnreadable::IN_WORDS.': the answer named no decision.'));

        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);

        self::assertSame([2, 1], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Failed, ReviewerState::Verdict], $this->states());
        self::assertSame(VerdictUnreadable::IN_WORDS.': the answer named no decision.', $this->payloadOf(LedgerEventKind::ReviewerFailed)['failure']);
        self::assertSame([], $this->failed->getSent());
        $this->assertJudgedAsWithoutTheLock($round);
    }

    public function testAnEngineFailureWhoseStoreMeetsALockIsRecordedOnRedeliveryWithItsReason(): void
    {
        $this->reviewers = new VerdictPerRole(failures: [self::FIRST_ROLE => DockerEngineFailed::unexpected('wait')->withKeySafeReason('the engine broke off')]);
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1, LedgerEventKind::ReviewerFailed);

        $this->consume($ledger);

        $this->assertPendingAfterTheFirstStore($round, PendingReviewerEnd::failed(DockerEngineFailed::class, 'the engine broke off'));

        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);

        $row = $this->payloadOf(LedgerEventKind::ReviewerFailed);
        self::assertSame([DockerEngineFailed::class, 'the engine broke off'], [$row['failure'], $row['reason']]);
    }

    // Without the property at all, because the earlier release queued the stamp when its class had none.
    public function testAnEndQueuedByTheEarlierReleaseReadsBackWithoutACause(): void
    {
        $now = serialize(PendingReviewerEnd::failed('timeout'));
        $before = preg_replace(['/^(O:\d+:"[^"]+"):3:/', '/s:\d+:"\0[^"]+\0cause";N;/'], ['$1:2:', ''], $now);
        self::assertIsString($before);
        self::assertStringNotContainsString('cause', $before);

        $read = unserialize($before);

        self::assertInstanceOf(PendingReviewerEnd::class, $read);
        self::assertSame(['timeout', null], [$read->reason, $read->cause()]);
    }

    public function testABlockWhoseStoreMeetsALockIsRecordedOnRedeliveryWithItsOriginalReasonWithoutAnotherCall(): void
    {
        $this->reviewers = new VerdictPerRole(failures: [self::FIRST_ROLE => new NoProviderLeft(self::OUTAGE, new RuntimeException('every provider answered 529'))]);
        $round = $this->fixture->start(2)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 1, LedgerEventKind::ReviewerBlocked);

        $this->consume($ledger);

        $this->assertPendingAfterTheFirstStore($round, PendingReviewerEnd::blocked(self::OUTAGE));

        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);

        self::assertSame([2, 1], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Blocked, ReviewerState::Verdict], $this->states());
        self::assertSame(self::OUTAGE, $this->payloadOf(LedgerEventKind::ReviewerBlocked)['reason']);
        self::assertSame([], $this->failed->getSent());
        $this->assertJudgedAsWithoutTheLock($round);
    }

    #[DataProvider('endsOfAReviewer')]
    public function testAFailureOrBlockWhoseStoreStaysLockedPastTheRetriesBlocksTheReviewerWithTheStoreReasonAndPublishesError(Throwable $ended, LedgerEventKind $kind): void
    {
        $this->reviewers = new VerdictPerRole(failure: $ended);
        $round = $this->fixture->start(1)->id()->toRfc4122();
        $ledger = RefusingVerdictsFirst::lockedOut($this->fixture->ledger(), 3, $kind);

        $this->consume($ledger);
        $this->fixture->clock->sleep(1.5);
        $this->consume($ledger);
        $this->fixture->clock->sleep(2.5);
        $this->consume($ledger);

        self::assertSame([1, 3], [$this->reviewers->calls, $ledger->refused]);
        self::assertSame([ReviewerState::Blocked], $this->states());
        self::assertCount(1, $this->failed->getSent());
        self::assertSame(VerdictStoreStayedLocked::REASON, $this->payloadOf(LedgerEventKind::ReviewerBlocked)['reason']);
        self::assertSame(0, iterator_count($this->fixture->ledger()->readOfKind(LedgerEventKind::ReviewerFailed)));
        $this->judged($round);
        self::assertSame(HeadStatus::Error, $this->publication($round));
        // The listener blocked the reviewer, so it logged no failure of its own.
        self::assertSame([], $this->fixture->log->cleanLogs());
    }

    /**
     * @return iterable<string, array{Throwable, LedgerEventKind}>
     */
    public static function endsOfAReviewer(): iterable
    {
        yield 'a failure' => [VerdictUnreadable::becauseKeySafe('the answer named no decision.'), LedgerEventKind::ReviewerFailed];
        yield 'a block' => [new NoProviderLeft(self::OUTAGE, new RuntimeException('every provider answered 529')), LedgerEventKind::ReviewerBlocked];
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->reviewers = new VerdictPerRole();
        $this->queue = new InMemoryTransport(new PhpSerializer(), $this->fixture->clock);
        $this->failed = new InMemoryTransport(new PhpSerializer(), $this->fixture->clock);
    }

    // Already at the transport's max_retries, as after held or rate-limited deliveries, so only the stores' own bound can let the verdict come back.
    private function consumeAfterUsedUpRetries(RefusingVerdictsFirst $ledger): void
    {
        foreach ($this->fixture->bus->messages as $message) {
            $this->queue->send(new Envelope($message, [new RedeliveryStamp(self::MAX_RETRIES)]));
        }

        $this->consume($ledger);
    }

    // Sent back with the original end and the first delay, while the round keeps collecting, so no judging can publish error before the end is stored.
    private function assertPendingAfterTheFirstStore(string $round, PendingReviewerEnd $end): void
    {
        $sentBack = $this->queue->getSent()[2];
        self::assertEquals($end, $sentBack->last(PendingVerdict::class)?->review);
        self::assertSame([1, 1], [$sentBack->last(PendingVerdict::class)?->stores, $sentBack->last(RedeliveryStamp::class)?->getRetryCount()]);
        // Within a tenth of the transport's first delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(1000, $sentBack->last(DelayStamp::class)?->getDelay(), 100);
        self::assertSame([ReviewerState::Running, ReviewerState::Verdict], $this->states());
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
        self::assertSame([], $this->fixture->judgings());
        self::assertSame(2, $this->reviewers->calls);
    }

    // The approval alone is counted and the head reads error under quorum all, as for a reviewer that ended so with no lock.
    private function assertJudgedAsWithoutTheLock(string $round): void
    {
        $votes = $this->judged($round)['votes'];
        self::assertIsArray($votes);
        self::assertCount(1, $votes);
        self::assertSame(HeadStatus::Error, $this->publication($round));
    }

    private function assertStoredAfterTwoOwnDelays(): void
    {
        $sent = $this->queue->getSent();
        self::assertCount(3, $sent);
        // Within a tenth of the first and the second delay, because the strategy adds up to that much jitter.
        self::assertEqualsWithDelta(1000, $sent[1]->last(DelayStamp::class)?->getDelay(), 100);
        self::assertEqualsWithDelta(2000, $sent[2]->last(DelayStamp::class)?->getDelay(), 200);
        self::assertSame([ReviewerState::Verdict], $this->states());
        self::assertSame([], $this->failed->getSent());
    }

    // Each run is a new worker process with its own handler; only the reviewer messages not yet queued are queued, so a later run consumes what the retry listener sent back.
    private function consume(RefusingVerdictsFirst $ledger, ?EntityManagerInterface $entities = null, ?Closure $beforeTheBlock = null): void
    {
        if ([] === $this->queue->getSent()) {
            foreach ($this->fixture->bus->messages as $message) {
                $this->queue->send(new Envelope($message));
            }
        }

        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.async');
        $handler = $this->fixture->worker($entities ?? $this->fixture->entities, $this->reviewers, $ledger);
        $bus = new MessageBus([new RetryVerdictStore(new CountedRetries($strategy)), new HandleMessageMiddleware(new HandlersLocator([ReviewWithReviewer::class => [$handler]]))]);
        $events = new EventDispatcher();
        $events->addSubscriber(new SendFailedMessageForRetryListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->queue]), new ServiceLocator(['async' => static fn (): RetryStrategyInterface => $strategy])));

        if ($beforeTheBlock instanceof Closure) {
            // Between the retry listener and the block, because only there is willRetry() decided while the reviewer is not yet blocked.
            $events->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use ($beforeTheBlock): void {
                if (!$event->willRetry()) {
                    $beforeTheBlock();
                }
            }, 50);
        }

        $events->addListener(WorkerMessageFailedEvent::class, $this->fixture->failedMessages($ledger));
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener(new ServiceLocator(['async' => fn (): InMemoryTransport => $this->failed])));

        new Worker(['async' => $this->queue], $bus, $events, clock: $this->fixture->clock)->run(['sleep' => 0, 'stop_when_empty' => true]);
    }

    /**
     * @return list<ReviewerState>
     */
    private function states(): array
    {
        return array_map(fn (ReviewWithReviewer $message): ReviewerState => $this->fixture->reviewer($message->reviewerId)->state(), $this->fixture->bus->messages);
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

        return $this->payloadOf(LedgerEventKind::JudgeDone);
    }

    /**
     * @return array<mixed>
     */
    private function payloadOf(LedgerEventKind $kind): array
    {
        $rows = array_filter(iterator_to_array($this->fixture->ledger()->readInOrder()), static fn (RecordedEvent $event): bool => $kind === $event->event->kind);
        self::assertCount(1, $rows);
        $row = array_first($rows);
        self::assertInstanceOf(RecordedEvent::class, $row);
        $payload = json_decode($row->event->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function publication(string $round): HeadStatus
    {
        return self::getContainer()->get(VerdictForTheLoop::class)->of($this->fixture->round($round))->status;
    }
}

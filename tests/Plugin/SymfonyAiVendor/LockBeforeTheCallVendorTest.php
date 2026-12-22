<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Closure;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\NoReviewServerAccess;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Reviewer;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TierRoutedPlatform;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\UsageNotRecorded;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\UuidV7;
use Throwable;

// Every order is forced by a double that raises the lock at one named step, so no case depends on timing.
#[CoversClass(SymfonyAiVendor::class)]
#[CoversClass(TierRoutedPlatform::class)]
#[CoversClass(UsageLedger::class)]
#[CoversClass(LockedBeforeTheCall::class)]
#[CoversClass(UsageNotRecorded::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(VendorAccountLimit::class)]
final class LockBeforeTheCallVendorTest extends KernelTestCase
{
    private const string UNREADABLE = 'I approve the first change, but not the second one.';

    private int $asked = 0;

    public function testAReservationTheLedgerIsLockedOutOfIsToldApartAndTheCallIsNeverSent(): void
    {
        $ledger = new InMemoryLedger(lockedOut: [1]);

        $thrown = $this->failureOf($this->vendor($ledger));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertInstanceOf(UsageNotRecorded::class, $thrown->lock);
        self::assertSame([0, []], [$this->asked, $ledger->payloads()]);
    }

    public function testALockWhileTheAnsweringModelIsChosenIsToldApartBeforeAnyUsageRow(): void
    {
        $ledger = new InMemoryLedger();
        $lock = self::lock();
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('answering')->willThrowException($lock);

        $thrown = $this->failureOf($this->vendor($ledger, tiers: $tiers));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertSame($lock, $thrown->lock);
        self::assertSame([], $ledger->payloads());
    }

    public function testALockWhileTheConversationIsSavedIsToldApartAndItsReservationCountsNoUsage(): void
    {
        $ledger = new InMemoryLedger();

        $thrown = $this->failureOf($this->vendor($ledger, $this->reviewerWhoseConversationsStayLockedAfter(0)));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertSame(0, $this->asked);
        self::assertSame([['started', null], ['settled', []]], self::rows($ledger));
    }

    public function testALockOnTheSettlementOfAnUnaskedCallTooStillTellsThatNoModelWasAsked(): void
    {
        $lock = self::lock();
        $reviewer = self::createStub(Reviewer::class);
        $reviewer->method('review')->willThrowException($lock);

        $thrown = $this->failureOf($this->vendor(new InMemoryLedger(lockedOut: [2]), $reviewer));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertSame($lock, $thrown->lock);
    }

    public function testALockWhileTheReviewServerAccessIsReadIsToldApartAndItsReservationCountsNoUsage(): void
    {
        $ledger = new InMemoryLedger();
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willThrowException(self::lock());

        $thrown = $this->failureOf($this->subscriptionVendor($ledger, $servers), $this->request(round: new UuidV7()));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertSame([['started', null], ['settled', []]], self::rows($ledger));
    }

    public function testALockedSettlementOfAReviewThatGetsNoReviewServerIsToldApart(): void
    {
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willThrowException(NoReviewServerAccess::because(new RuntimeException('no server')));

        $thrown = $this->failureOf($this->subscriptionVendor(new InMemoryLedger(lockedOut: [2]), $servers), $this->request(round: new UuidV7()));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertInstanceOf(UsageNotRecorded::class, $thrown->lock);
    }

    public function testALockedSettlementOfAReviewerThatAskedNoModelIsToldApart(): void
    {
        $reviewer = self::createStub(Reviewer::class);
        $reviewer->method('review')->willReturn(Verdict::noTools());

        $thrown = $this->failureOf($this->vendor(new InMemoryLedger(lockedOut: [2]), $reviewer));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
        self::assertInstanceOf(UsageNotRecorded::class, $thrown->lock);
    }

    public function testALockDuringTheModelCallReachesTheRoundAsItIsAndLeavesTheCallUnsettled(): void
    {
        $ledger = new InMemoryLedger();
        $lock = self::lock();

        $thrown = $this->failureOf($this->vendor($ledger, answer: static fn (): never => throw $lock));

        self::assertSame($lock, $thrown);
        self::assertSame(['started', 'unsettled'], array_column(self::rows($ledger), 0));
    }

    public function testASettlementTheLedgerIsLockedOutOfAfterTheAnswerIsUsageNotRecorded(): void
    {
        $thrown = $this->failureOf($this->vendor(new InMemoryLedger(lockedOut: [2])));

        self::assertInstanceOf(UsageNotRecorded::class, $thrown);
        self::assertSame(1, $this->asked);
    }

    public function testALockedReservationOfTheSecondTryIsNotToldApartBecauseTheFirstAskedAModel(): void
    {
        $thrown = $this->failureOf($this->vendor(new InMemoryLedger(lockedOut: [3]), answer: static fn (): string => self::UNREADABLE));

        self::assertInstanceOf(UsageNotRecorded::class, $thrown);
        self::assertSame(1, $this->asked);
    }

    public function testALockWhileTheSecondTrysConversationIsSavedReachesTheRoundAsTheLockItself(): void
    {
        $vendor = $this->vendor(new InMemoryLedger(), $this->reviewerWhoseConversationsStayLockedAfter(1), static fn (): string => self::UNREADABLE);

        $thrown = $this->failureOf($vendor);

        self::assertInstanceOf(LockWaitTimeoutException::class, $thrown);
        self::assertSame(1, $this->asked);
    }

    public function testALockInsideAReviewJobReachesTheRoundAsItIs(): void
    {
        $lock = self::lock();
        $jobs = self::createStub(JobReviewer::class);
        $jobs->method('review')->willThrowException($lock);
        $vendor = $this->subscriptionVendor(new InMemoryLedger(), self::createStub(ReviewServerAccesses::class));

        $thrown = $this->failureOf($vendor, $this->request(job: new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', $jobs)));

        self::assertSame($lock, $thrown);
    }

    public function testAReservationOfAReviewJobTheLedgerIsLockedOutOfNeverStartsTheJob(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::never())->method('review');
        $vendor = $this->subscriptionVendor(new InMemoryLedger(lockedOut: [1]), self::createStub(ReviewServerAccesses::class));

        $thrown = $this->failureOf($vendor, $this->request(job: new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', $jobs)));

        self::assertInstanceOf(LockedBeforeTheCall::class, $thrown);
    }

    private static function lock(): LockWaitTimeoutException
    {
        return new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null);
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private static function rows(InMemoryLedger $ledger): array
    {
        return array_map(static fn (array $row): array => [$row['phase'], $row['usages'] ?? null], $ledger->payloads());
    }

    private function failureOf(SymfonyAiVendor $vendor, ?ReviewRequest $request = null): Throwable
    {
        try {
            $reviewed = $vendor->review('alpha', Tier::Strong, $request ?? $this->request());
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail(sprintf('The review ended with a verdict: %s.', $reviewed->verdict->verdict->value));
    }

    private function request(?UuidV7 $round = null, ?JobReview $job = null): ReviewRequest
    {
        return new ReviewRequest(new Checkout(sys_get_temp_dir()), new ReviewBrief(new ChangeUnderReview('alpha', 'Review the change.', 'diff --git a/a b/a'), [], 1), new ReviewerConversation('You review for correctness.', new UuidV7(), $round), job: $job);
    }

    private function vendor(InMemoryLedger $ledger, ?Reviewer $reviewer = null, ?Closure $answer = null, ?TierInvoker $tiers = null): SymfonyAiVendor
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['strong' => ['provider' => Provider::Anthropic->value, 'model' => 'big']]]], []);

        return $this->vendorOn($tiers ?? $this->tiersAnswering(Provider::Anthropic, $answer), $resolver, $reviewer ?? $this->reviewer(new InMemoryMessageStore()), $ledger, self::createStub(ReviewServerAccesses::class));
    }

    // The subscription CLI is the provider given the review server and review jobs.
    private function subscriptionVendor(InMemoryLedger $ledger, ReviewServerAccesses $servers): SymfonyAiVendor
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['strong' => ['provider' => Provider::ClaudeCode->value, 'model' => 'big']]]], []);

        return $this->vendorOn($this->tiersAnswering(Provider::ClaudeCode, null), $resolver, $this->reviewer(new InMemoryMessageStore()), $ledger, $servers);
    }

    private function vendorOn(TierInvoker $tiers, ConfiguredTierResolver $resolver, Reviewer $reviewer, InMemoryLedger $ledger, ReviewServerAccesses $servers): SymfonyAiVendor
    {
        $clock = new MockClock('2026-10-28 12:00:00');
        $usage = new UsageLedger($ledger, $clock, new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiVendor($tiers, $resolver, $reviewer, self::createStub(VerdictStep::class), $usage, $limit, $clock, $servers);
    }

    private function tiersAnswering(Provider $provider, ?Closure $answer): TierInvoker
    {
        $answer ??= static fn (): string => VerdictDocument::fromTheDesign()->json();
        $platform = MockPlatformFactory::createPlatform(function () use ($answer): mixed {
            ++$this->asked;

            return $answer();
        }, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('answering')->willReturn(new ResolvedModel($provider, 'big'));
        $tiers->method('invoke')->willReturnCallback(static fn (ResolvedModel $model, TierRequest $request): DeferredResult => $request->invokeOn($platform, $model->model));

        return $tiers;
    }

    private function reviewer(MessageStoreInterface $conversations): ReviewerAgent
    {
        return new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), new ReviewerRuns($conversations, new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));
    }

    // Counted by conversation and not by save, because the agent saves its own conversation again after each answer.
    private function reviewerWhoseConversationsStayLockedAfter(int $accepted): ReviewerAgent
    {
        return $this->reviewer(new class($accepted, self::lock()) implements MessageStoreInterface {
            /** @var array<string, true> */
            private array $saved = [];

            public function __construct(
                private readonly int $accepted,
                private readonly LockWaitTimeoutException $lock,
                private readonly InMemoryMessageStore $inner = new InMemoryMessageStore(),
            ) {
            }

            public function load(AbstractUid&TimeBasedUidInterface $id): MessageBag
            {
                return $this->inner->load($id);
            }

            public function save(MessageBag $messages): void
            {
                $id = $messages->getId()->toRfc4122();
                if (!isset($this->saved[$id]) && count($this->saved) >= $this->accepted) {
                    throw $this->lock;
                }

                $this->saved[$id] = true;
                $this->inner->save($messages);
            }

            public function delete(AbstractUid&TimeBasedUidInterface $id): void
            {
                $this->inner->delete($id);
            }
        });
    }
}

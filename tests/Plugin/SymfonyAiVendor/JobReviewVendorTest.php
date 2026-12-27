<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\JobVerdict;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewCeiling;
use Intakt\Core\Review\Contract\Reviewer;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Contract\VerdictUnreadableStage;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AnsweringTier;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\ApprovalWithoutRead;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\JobReportedNoUsage;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\JobRoute;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TypedProviderFailure;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageReservation;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

// The job reviewer is a stand-in, because what is under test is how the vendor counts a job's approve and settles its usage, not the job itself.
#[CoversClass(SymfonyAiVendor::class)]
#[CoversClass(ApprovalWithoutRead::class)]
#[CoversClass(JobRoute::class)]
#[CoversClass(UsageLedger::class)]
#[CoversClass(JobReportedNoUsage::class)]
#[CoversClass(TypedProviderFailure::class)]
#[UsesClass(ReviewJobFailure::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(AnsweringTier::class)]
#[UsesClass(UsageReservation::class)]
#[UsesClass(UsageStarted::class)]
#[UsesClass(UsageSettled::class)]
#[UsesClass(UsageUnsettled::class)]
#[UsesClass(TokenUsageRow::class)]
#[UsesClass(VendorAccountLimit::class)]
#[UsesClass(JobReview::class)]
#[CoversClass(JobVerdict::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountChoice::class)]
#[UsesClass(VerdictUnreadable::class)]
final class JobReviewVendorTest extends TestCase
{
    // Repeated here, because SymfonyAiVendor keeps its margin for the clone and the work around a job private.
    private const int SETUP_SECONDS = 300;

    private const string ROUND = '01938a6e-0000-7000-8000-000000000001';

    private const string REVIEWER = '01938a6e-0000-7000-8000-000000000002';

    private InMemoryLedger $ledger;

    // The ledger the usage is written to, the in-memory one unless a test needs a write that takes time.
    private Ledger $written;

    private MockClock $clock;

    public function testAJobApproveWithoutAReadOfTheCheckoutIsBlockedAsAnUnreadApproval(): void
    {
        $verdict = $this->reviewed(new JobVerdict($this->approve(), false, [$this->spent()], null));

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertEquals(Verdict::unreadApproval(), $verdict);
    }

    public function testAJobApproveAfterAReadOfTheCheckoutCounts(): void
    {
        $verdict = $this->reviewed(new JobVerdict($this->approve(), true, [$this->spent()], null));

        self::assertSame(Decision::Approve, $verdict->verdict);
    }

    // Refused, because a Claude Code job keeps its own proof and a citation is no read (#3401 D3).
    public function testAClaudeCodeJobsCitationAloneDoesNotCountItsApproval(): void
    {
        $verdict = $this->reviewed(new JobVerdict($this->approve(), false, [$this->spent()], null, citedAChangedLine: true));

        self::assertEquals(Verdict::unreadApproval(), $verdict);
    }

    public function testACodexJobApproveThatCitesAChangedLineCounts(): void
    {
        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($this->approve(), false, [$this->spent()], null, citedAChangedLine: true));

        self::assertSame(Decision::Approve, $verdict->verdict);
    }

    public function testACodexJobApproveWithoutACitedChangedLineIsBlockedAsAnUnreadApprovalForThatReason(): void
    {
        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($this->approve(), false, [$this->spent()], null));

        self::assertEquals(Verdict::uncitedApproval(), $verdict);
        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
        self::assertStringContainsString('cited no line the change adds or removes', (string) $verdict->blockedReason());
    }

    // The read is the Claude Code proof; a Codex job is held to its own, so a reported read alone counts nothing.
    public function testACodexJobsReadOfTheCheckoutAloneDoesNotCountItsApproval(): void
    {
        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($this->approve(), true, [$this->spent()], null));

        self::assertEquals(Verdict::uncitedApproval(), $verdict);
    }

    public function testAClaudeCodeJobApproveAfterAReadCarriesTheReadOfTheCheckoutAsItsProof(): void
    {
        $verdict = $this->reviewed(new JobVerdict($this->approve(), true, [$this->spent()], null));

        self::assertSame(ApprovalProof::CheckoutRead, $verdict->proof());
    }

    public function testACodexJobApproveThatCitesAChangedLineCarriesTheCitationAsItsProof(): void
    {
        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($this->approve(), false, [$this->spent()], null, citedAChangedLine: true));

        self::assertSame(ApprovalProof::ChangeCited, $verdict->proof());
    }

    public function testARefusedJobApproveCarriesNoProof(): void
    {
        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($this->approve(), true, [$this->spent()], null));

        self::assertNull($verdict->proof());
    }

    public function testAJobsChangesVerdictCarriesNoProof(): void
    {
        $changes = new Verdict(Decision::Changes, [Verdict::noTools()->findings[0]], [], []);

        self::assertNull($this->reviewed(new JobVerdict($changes, true, [$this->spent()], null))->proof());
    }

    public function testACodexJobsChangesVerdictIsKeptWithoutACitation(): void
    {
        $changes = new Verdict(Decision::Changes, [Verdict::noTools()->findings[0]], [], []);

        $verdict = $this->reviewedAs(Provider::Codex, new JobVerdict($changes, false, [$this->spent()], null));

        self::assertSame($changes, $verdict);
    }

    public function testWithAContainerEngineACodexReviewerRunsInAReviewJob(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::once())->method('review')->willReturn(new JobVerdict($this->approve(), false, [$this->spent()], null, citedAChangedLine: true));
        $reviewer = $this->createMock(Reviewer::class);
        $reviewer->expects(self::never())->method('review');

        self::assertSame(Decision::Approve, $this->reviewedOn(Provider::Codex, $jobs, $reviewer)->verdict);
    }

    // Unread, because without a container engine the review server's read rule still decides its approval and this call read nothing through it.
    public function testWithoutAContainerEngineACodexReviewerRunsInTheAppsOwnProcess(): void
    {
        $reviewer = $this->createMock(Reviewer::class);
        $reviewer->expects(self::once())->method('review')->willReturn($this->approve());

        self::assertEquals(Verdict::unreadApproval(), $this->reviewedWithoutAnEngine(Provider::Codex, $reviewer));
    }

    public function testAJobsReportedUsageSettlesTheCall(): void
    {
        $spent = new TokenUsage(
            promptTokens: 1200,
            completionTokens: 80,
            cachedTokens: 900,
        );

        $this->reviewed(new JobVerdict($this->approve(), true, [$spent], null));

        $row = $this->settledRow();
        self::assertSame([1200, 80, 900], [$row['prompt'], $row['completion'], $row['cached']]);
    }

    public function testAJobThatReportedNoUsageLeavesTheCallUnsettledInsteadOfSettlingZero(): void
    {
        $this->reviewed(new JobVerdict($this->approve(), true, [], null));

        $unsettled = $this->ledger->payloads()[1];
        self::assertSame(['unsettled', JobReportedNoUsage::class, []], [$unsettled['phase'], $unsettled['failure'], $unsettled['usages']]);
    }

    public function testAnUnreadableVerdictWithReportedUsageSettlesTheCallWithIt(): void
    {
        self::assertInstanceOf(VerdictUnreadable::class, $this->failureOf(new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], new Account(Provider::ClaudeCode, 'team'))));
        $row = $this->settledRow();
        self::assertSame(['claude_code.team', 10, 2], [$row['account'], $row['prompt'], $row['completion']]);
    }

    public function testAFailedJobWithReportedUsageSettlesTheCallWithItAndFails(): void
    {
        $failure = new RuntimeException('The CLI failed.');

        self::assertSame($failure, $this->failureOf(new JobVerdict($failure, false, [$this->spent()], null)));
        self::assertSame('settled', $this->ledger->payloads()[1]['phase']);
    }

    public function testAJobThatEndedOnAPlanLimitSettlesItsReportedUsageAndIsThrownAsRateLimited(): void
    {
        $limit = new RateLimitExceededException();

        $thrown = $this->failureOf($this->endedOn($limit));

        self::assertInstanceOf(ProviderRateLimited::class, $thrown);
        self::assertSame($limit, $thrown->getPrevious());
        self::assertSame(10, $this->settledRow()['prompt']);
    }

    public function testAJobThatEndedOnARejectedLoginIsThrownAsARejectedKeyWithTheRejectionAsItsCause(): void
    {
        $rejected = new KeyRejected(new Account(Provider::Codex, 'team'));

        $thrown = $this->failureOf($this->endedOn($rejected));

        self::assertInstanceOf(ProviderRejectedTheKey::class, $thrown);
        // The direct cause, because AccountLimitedVendor moves to another account only for it.
        self::assertSame($rejected, $thrown->getPrevious());
    }

    public function testAJobWhoseEveryAccountIsOutCarriesTheWaitOfTheFirstFreeOne(): void
    {
        $thrown = $this->failureOf($this->endedOn(new EveryAccountCoolingDown(Provider::Codex, 30)));

        self::assertInstanceOf(ProviderRateLimited::class, $thrown);
        self::assertSame(30, $thrown->retryAfterSeconds);
    }

    public function testAJobFailureWithoutAnAccountErrorIsThrownUnchanged(): void
    {
        $failure = ReviewJobFailure::cliFailed(Provider::Codex, 1, []);

        self::assertSame($failure, $this->failureOf(new JobVerdict($failure, false, [], null)));
    }

    public function testAFailedJobWhoseCliRanAndReportedNoUsageLeavesTheCallUnsettledForThatReason(): void
    {
        $failure = new RuntimeException('The CLI failed.');

        self::assertSame($failure, $this->failureOf(new JobVerdict($failure, false, [], null)));
        $unsettled = $this->ledger->payloads()[1];
        self::assertSame(['unsettled', JobReportedNoUsage::class, []], [$unsettled['phase'], $unsettled['failure'], $unsettled['usages']]);
    }

    public function testAJobThatThrowsWithoutUsageLeavesTheCallUnsettledAndFailsTyped(): void
    {
        $jobs = self::createStub(JobReviewer::class);
        $jobs->method('review')->willThrowException(new EveryAccountCoolingDown(Provider::ClaudeCode, 60));

        try {
            $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class));
            self::fail('A job that threw was taken as a verdict.');
        } catch (ProviderRateLimited) {
        }

        self::assertSame(['unsettled', EveryAccountCoolingDown::class], [$this->ledger->payloads()[1]['phase'], $this->ledger->payloads()[1]['failure']]);
    }

    public function testAnUnreadableJobVerdictIsTriedAgainInANewJobWhileOneStillFitsTheCeiling(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $answers = [new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], null), new JobVerdict($this->approve(), true, [$this->spent()], null)];
        $call = 0;
        $jobs->expects(self::exactly(2))->method('review')->willReturnCallback(function () use ($answers, &$call): JobVerdict {
            $this->clock->sleep(60);

            return $answers[$call++];
        });

        self::assertSame(Decision::Approve, $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class))->verdict);
    }

    // By identity, because the job names its account in the object the caller reads after the review.
    public function testBothJobsOfAReviewGetTheAccountChoiceItWasAskedWith(): void
    {
        $choice = new AccountChoice('claude_code.default');
        $given = [];
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::exactly(2))->method('review')->willReturnCallback(function (ReviewRequest $request) use (&$given): JobVerdict {
            $given[] = $request->accounts;

            return 1 === count($given) ? new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], null) : new JobVerdict($this->approve(), true, [$this->spent()], null);
        });
        $request = $this->request(new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', $jobs), $choice);

        $this->vendorFor(Provider::ClaudeCode, self::createStub(Reviewer::class))->review('alpha', Tier::Strong, $request);

        self::assertSame([$choice, $choice], $given);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function firstJobLengths(): iterable
    {
        yield 'a first job of 1600 seconds' => [1600];
        yield 'a first job past the longest limit' => [JobReview::LONGEST_SECONDS + 1];
    }

    #[DataProvider('firstJobLengths')]
    public function testASecondJobIsAskedForAtMostTheTimeLeftInTheHoldLessTheSetupMargin(int $firstJob): void
    {
        $started = $this->clock->now()->getTimestamp();
        $limits = [];
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::exactly(2))->method('review')->willReturnCallback(function (ReviewRequest $request, JobReview $job) use ($firstJob, &$limits): JobVerdict {
            $limits[] = $job->seconds;
            $this->clock->sleep(1 === count($limits) ? $firstJob : $job->seconds);

            return 1 === count($limits) ? new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], null) : new JobVerdict($this->approve(), true, [$this->spent()], null);
        });

        self::assertSame(Decision::Approve, $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class))->verdict);
        self::assertSame([JobReview::LONGEST_SECONDS, ReviewCeiling::SECONDS - $firstJob - self::SETUP_SECONDS], $limits);
        self::assertLessThan(ReviewCeiling::SECONDS, $this->clock->now()->getTimestamp() - $started);
    }

    public function testAnUnreadableJobVerdictIsNotTriedAgainWhenOnlyTheSetupMarginIsLeft(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::once())->method('review')->willReturnCallback(function (): JobVerdict {
            $this->clock->sleep(ReviewCeiling::SECONDS - self::SETUP_SECONDS);

            return new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], null);
        });

        try {
            $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class));
            self::fail('An unreadable verdict was taken as a verdict.');
        } catch (VerdictUnreadable) {
        }
    }

    public function testARetryWithOneSecondLeftAfterItsReservationGetsAOneSecondJob(): void
    {
        $limits = [];
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::exactly(2))->method('review')->willReturnCallback(function (ReviewRequest $request, JobReview $job) use (&$limits): JobVerdict {
            $limits[] = $job->seconds;
            if (1 === count($limits)) {
                $this->clock->sleep(ReviewCeiling::SECONDS - self::SETUP_SECONDS - 1);

                return new JobVerdict(VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson), false, [$this->spent()], null);
            }

            return new JobVerdict($this->approve(), true, [$this->spent()], null);
        });

        self::assertSame(Decision::Approve, $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class))->verdict);
        self::assertSame([JobReview::LONGEST_SECONDS, 1], $limits);
    }

    // The retry's reservation is the ledger's third write; it takes the last second, so no time is left for a second job.
    public function testARetryWhoseReservationTakesTheLastSecondStartsNoJobAndKeepsTheFirstFailure(): void
    {
        $limits = [];
        $first = VerdictUnreadable::because('no verdict', VerdictUnreadableStage::BrokenJson);
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::once())->method('review')->willReturnCallback(function (ReviewRequest $request, JobReview $job) use (&$limits, $first): JobVerdict {
            $limits[] = $job->seconds;
            $this->clock->sleep(ReviewCeiling::SECONDS - self::SETUP_SECONDS - 1);

            return new JobVerdict($first, false, [$this->spent()], null);
        });
        $ledger = self::createStub(Ledger::class);
        $writes = 0;
        $this->written = $ledger;
        $ledger->method('append')->willReturnCallback(function (LedgerEvent $event) use (&$writes): AppendResult {
            if (3 === ++$writes) {
                $this->clock->sleep(1);
            }

            return $this->ledger->append($event);
        });

        try {
            $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class));
            self::fail('A retry with no time left was started or taken as a verdict.');
        } catch (VerdictUnreadable $thrown) {
            self::assertSame($first, $thrown);
        }
        self::assertSame([JobReview::LONGEST_SECONDS], $limits);
        self::assertSame(['started', 'settled', 'started', 'settled'], array_column($this->ledger->payloads(), 'phase'));
        self::assertSame([], $this->ledger->payloads()[3]['usages']);
    }

    // Asked of the same reviewer in the same round, because the retry must show in the ledger as a second call of that reviewer (#4790).
    public function testAClaudeCodeJobThatApprovesUnreadIsAskedOnceMoreAndItsReadApprovalCounts(): void
    {
        $asked = $this->conversationsAsked([new JobVerdict($this->approve(), false, [$this->spent()], null), new JobVerdict($this->approve(), true, [$this->spent()], null)]);

        $verdict = $this->reviewedInRound(Provider::ClaudeCode, $asked['jobs']);

        self::assertSame([Decision::Approve, ApprovalProof::CheckoutRead], [$verdict->verdict, $verdict->proof()]);
        self::assertSame([[false, false], [true, true]], array_map(static fn (ReviewerConversation $conversation): array => [$conversation->askedAgain, $conversation->askedToReadFirst], $asked['conversations']()));
        self::assertSame(['started', 'settled', 'started', 'settled'], array_column($this->ledger->payloads(), 'phase'));
        self::assertSame([[self::ROUND, self::REVIEWER], [self::ROUND, self::REVIEWER]], array_map(static fn (array $started): array => [$started['round'], $started['reviewer']], array_values(array_filter($this->ledger->payloads(), static fn (array $payload): bool => 'started' === $payload['phase']))));
    }

    public function testAClaudeCodeJobThatApprovesUnreadTwiceIsBlockedAsAnUnreadApprovalAfterTheRetry(): void
    {
        $asked = $this->conversationsAsked([new JobVerdict($this->approve(), false, [$this->spent()], null), new JobVerdict($this->approve(), false, [$this->spent()], null)]);

        $verdict = $this->reviewedInRound(Provider::ClaudeCode, $asked['jobs']);

        self::assertSame([Decision::Blocked, Verdict::UNREAD_APPROVAL], [$verdict->verdict, $verdict->findings[0]->id]);
        self::assertStringContainsString('without reading the change through the review tools', (string) $verdict->blockedReason());
        self::assertSame([false, true], array_map(static fn (ReviewerConversation $conversation): bool => $conversation->askedToReadFirst, $asked['conversations']()));
    }

    // Kept, because a job with no time of its own would only be discarded as late.
    public function testAClaudeCodeJobThatApprovesUnreadWithOnlyTheSetupMarginLeftIsBlockedWithoutARetry(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::once())->method('review')->willReturnCallback(function (): JobVerdict {
            $this->clock->sleep(ReviewCeiling::SECONDS - self::SETUP_SECONDS);

            return new JobVerdict($this->approve(), false, [$this->spent()], null);
        });

        self::assertEquals(Verdict::unreadApproval(), $this->reviewedOn(Provider::ClaudeCode, $jobs, self::createStub(Reviewer::class)));
    }

    // Asked of the same reviewer in the same round and told to cite, because a Codex job's proof is a cited changed line, never a read (#4791).
    public function testACodexJobThatApprovesUncitedIsAskedOnceMoreAndItsCitedApprovalCounts(): void
    {
        $asked = $this->conversationsAsked([new JobVerdict($this->approve(), false, [$this->spent()], null), new JobVerdict($this->approve(), false, [$this->spent()], null, citedAChangedLine: true)]);

        $verdict = $this->reviewedInRound(Provider::Codex, $asked['jobs']);

        self::assertSame([Decision::Approve, ApprovalProof::ChangeCited], [$verdict->verdict, $verdict->proof()]);
        self::assertSame([[false, false, false], [true, true, false]], array_map(static fn (ReviewerConversation $conversation): array => [$conversation->askedAgain, $conversation->askedToCite, $conversation->askedToReadFirst], $asked['conversations']()));
        self::assertSame(['started', 'settled', 'started', 'settled'], array_column($this->ledger->payloads(), 'phase'));
        self::assertSame([[self::ROUND, self::REVIEWER], [self::ROUND, self::REVIEWER]], array_map(static fn (array $started): array => [$started['round'], $started['reviewer']], array_values(array_filter($this->ledger->payloads(), static fn (array $payload): bool => 'started' === $payload['phase']))));
    }

    public function testACodexJobThatApprovesUncitedTwiceIsBlockedAsAnUnreadApprovalAfterTheRetry(): void
    {
        $asked = $this->conversationsAsked([new JobVerdict($this->approve(), false, [$this->spent()], null), new JobVerdict($this->approve(), true, [$this->spent()], null)]);

        $verdict = $this->reviewedInRound(Provider::Codex, $asked['jobs']);

        self::assertSame([Decision::Blocked, Verdict::UNREAD_APPROVAL], [$verdict->verdict, $verdict->findings[0]->id]);
        self::assertEquals(Verdict::uncitedApproval(), $verdict);
        self::assertSame([false, true], array_map(static fn (ReviewerConversation $conversation): bool => $conversation->askedToCite, $asked['conversations']()));
    }

    // Kept, because a job with no time of its own would only be discarded as late.
    public function testACodexJobThatApprovesUncitedWithOnlyTheSetupMarginLeftIsBlockedWithoutARetry(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::once())->method('review')->willReturnCallback(function (): JobVerdict {
            $this->clock->sleep(ReviewCeiling::SECONDS - self::SETUP_SECONDS);

            return new JobVerdict($this->approve(), false, [$this->spent()], null);
        });

        self::assertEquals(Verdict::uncitedApproval(), $this->reviewedOn(Provider::Codex, $jobs, self::createStub(Reviewer::class)));
    }

    public function testAnApiKeyProviderReviewsInTheAppsOwnProcess(): void
    {
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::never())->method('review');
        $reviewer = $this->createMock(Reviewer::class);
        $reviewer->expects(self::once())->method('review')->willReturn(Verdict::unreadApproval());

        $this->reviewedOn(Provider::Anthropic, $jobs, $reviewer);
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->written = $this->ledger;
        $this->clock = new MockClock('2026-11-19 10:00:00');
    }

    /**
     * @return array<mixed>
     */
    private function settledRow(): array
    {
        $settled = $this->ledger->payloads()[1];
        self::assertSame('settled', $settled['phase']);
        $usages = $settled['usages'];
        self::assertIsArray($usages);
        self::assertIsArray($usages[0]);

        return $usages[0];
    }

    private function failureOf(JobVerdict $answer): RuntimeException
    {
        try {
            $this->reviewed($answer);
        } catch (RuntimeException $failure) {
            return $failure;
        }
        self::fail('A failed job was taken as a verdict.');
    }

    private function endedOn(RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown $error): JobVerdict
    {
        return new JobVerdict(ReviewJobFailure::onAccountError(ReviewJobFailure::cliFailed(Provider::Codex, 1, [$this->spent()]), $error), false, [$this->spent()], null);
    }

    private function approve(): Verdict
    {
        return new Verdict(Decision::Approve, [], [], []);
    }

    private function spent(): TokenUsage
    {
        return new TokenUsage(
            promptTokens: 10,
            completionTokens: 2,
        );
    }

    private function reviewed(JobVerdict $answer): Verdict
    {
        return $this->reviewedAs(Provider::ClaudeCode, $answer);
    }

    private function reviewedAs(Provider $provider, JobVerdict $answer): Verdict
    {
        $jobs = self::createStub(JobReviewer::class);
        $jobs->method('review')->willReturn($answer);

        return $this->reviewedOn($provider, $jobs, self::createStub(Reviewer::class));
    }

    private function reviewedOn(Provider $provider, JobReviewer $jobs, Reviewer $reviewer): Verdict
    {
        return $this->vendorFor($provider, $reviewer)->review('alpha', Tier::Strong, $this->request(new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', $jobs)))->verdict;
    }

    /**
     * @param list<JobVerdict> $answers
     *
     * @return array{jobs: JobReviewer, conversations: Closure(): list<ReviewerConversation>}
     */
    private function conversationsAsked(array $answers): array
    {
        $conversations = [];
        $jobs = $this->createMock(JobReviewer::class);
        $jobs->expects(self::exactly(count($answers)))->method('review')->willReturnCallback(static function (ReviewRequest $request) use ($answers, &$conversations): JobVerdict {
            $conversations[] = $request->conversation;

            return $answers[count($conversations) - 1];
        });

        return ['jobs' => $jobs, 'conversations' => static function () use (&$conversations): array {
            return $conversations;
        }];
    }

    private function reviewedInRound(Provider $provider, JobReviewer $jobs): Verdict
    {
        $request = new ReviewRequest(
            new Checkout(sys_get_temp_dir()),
            new ReviewBrief(new ChangeUnderReview('alpha', 'Task', 'Diff'), [], 1),
            new ReviewerConversation('Review correctness', new UuidV7(), Uuid::fromString(self::ROUND), Uuid::fromString(self::REVIEWER)),
            job: new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', $jobs),
        );

        return $this->vendorFor($provider, self::createStub(Reviewer::class))->review('alpha', Tier::Strong, $request)->verdict;
    }

    // Without a job, because an install without a container engine sends its requests so.
    private function reviewedWithoutAnEngine(Provider $provider, Reviewer $reviewer): Verdict
    {
        return $this->vendorFor($provider, $reviewer)->review('alpha', Tier::Strong, $this->request(null))->verdict;
    }

    private function vendorFor(Provider $provider, Reviewer $reviewer): SymfonyAiVendor
    {
        $answering = new ResolvedModel($provider, 'review-model');
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('answering')->willReturn($answering);
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['strong' => ['provider' => $provider->value, 'model' => 'review-model']]]], []);
        $clock = $this->clock;
        $usage = new UsageLedger($this->written, $clock, new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiVendor($tiers, $resolver, $reviewer, self::createStub(VerdictStep::class), $usage, $limit, $clock, self::createStub(ReviewServerAccesses::class));
    }

    private function request(?JobReview $job, ?AccountChoice $accounts = null): ReviewRequest
    {
        return new ReviewRequest(
            new Checkout(sys_get_temp_dir()),
            new ReviewBrief(new ChangeUnderReview('alpha', 'Task', 'Diff'), [], 1),
            new ReviewerConversation('Review correctness', new UuidV7()),
            job: $job,
            accounts: $accounts,
        );
    }
}

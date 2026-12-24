<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\CiRerun;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\JudgedRedRun;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Domain\TransientCiFailure;
use Intakt\Core\Lanes\Infrastructure\CiReruns;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MainAtCiRun;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\RetryTransientCi;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobReruns;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainConflicts;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

#[Group('persistence')]
#[CoversClass(SendBackRedCi::class)]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[CoversClass(RetryTransientCi::class)]
#[CoversClass(CiReruns::class)]
#[CoversClass(CiRerun::class)]
#[UsesClass(TransientCiFailure::class)]
#[UsesClass(HoldForOpenBlocker::class)]
#[UsesClass(FailedCiRun::class)]
#[UsesClass(AdmitToReviewLane::class)]
#[UsesClass(ReviewCycles::class)]
#[UsesClass(ReviewCycleLimit::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(AdmittedHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(StoredChangeRequests::class)]
#[UsesClass(CycleTally::class)]
#[UsesClass(MainAtCiRun::class)]
#[UsesClass(HeldBaseWhen::class)]
#[UsesClass(JudgedRedRun::class)]
final class RedCiSendBackTest extends KernelTestCase
{
    private const string RED = 'runs_failed.json';
    private const string GREEN = 'runs_green.json';
    private const string CANCELLED = 'runs_cancelled.json';
    private const string PENDING = 'runs_in_progress.json';
    private const string CHANGE = 'https://github.com/acme/widgets/pull/7';
    private const int FAILED_JOBS = 3;

    private MockClock $clock;
    private Ledger $ledger;
    private FailedJobs $jobs;
    private FailedJobsResult $result;
    private ?ChangeRequests $requestsSeen = null;
    private string $listedHead = '1';
    private ?Throwable $headReadFailure = null;
    /** @var list<string> */
    private array $reads = [];
    /** @var list<string> */
    private array $reruns = [];
    private ?Throwable $rerunFailure = null;
    private ?Closure $duringRerun = null;
    private bool $blockerOpen = false;
    private bool $ownsReruns = true;
    private ?bool $heldMain = true;
    private ?Closure $duringMainRead = null;
    private string $mainHead = 'ffffffffffffffffffffffffffffffffffffffff';
    private ?TemporaryRepository $clone = null;

    /**
     * @return iterable<string, array{string}>
     */
    public static function transientLogs(): iterable
    {
        yield 'a registry and the forge that do not resolve' => ['name-resolution.log'];
        yield 'a registry that times out' => ['registry-timeout.log'];
        yield 'the forge resetting the connection' => ['forge-reset.log'];
        yield 'a registry answering 503' => ['registry-server-error.log'];
        yield 'a runner that shut down' => ['runner-shutdown.log'];
        yield 'a runner that lost the server' => ['runner-lost.log'];
    }

    #[DataProvider('transientLogs')]
    public function testARecordedTransientFailureRerunsTheFailedJobsOnceAndTheHeadWaitsLikePendingCi(string $log): void
    {
        $this->push('1');
        $this->clock->sleep(60);
        $this->result = $this->failedTransiently($log, 1);

        self::assertSame([], $this->admit(self::RED, 1));
        self::assertSame([['widgets 701#1'], [], $this->head('1'), '10:01:00'], [$this->reruns, $this->sendBacks(), $this->queued()?->head, $this->queued()?->pendingSince?->format('H:i:s')]);
    }

    public function testASecondFailureOfTheSameHeadAfterItsRerunGoesBackAsRedCi(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);
        $this->admit(self::RED, 1);

        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('runner-lost.log', 2);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testALateReadOfTheAttemptAlreadyRerunKeepsTheHeadWaitingWithoutASecondRerun(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('registry-timeout.log', 1);
        $this->admit(self::RED, 1);

        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], [], $this->head('1')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    public function testALateReadOfTheAttemptAlreadyRerunIsPendingWithItsFreshRowAndKeepsTheAgeOfTheRerun(): void
    {
        $this->push('1');
        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('registry-timeout.log', 1);
        $this->admit(self::RED, 1);

        $this->clock->sleep(120);
        $looked = $this->lookAtTheQueuedHead(self::RED);

        self::assertSame([HeadLook::Pending, '10:01:00', '10:01:00', ['widgets 701#1']], [$looked->look, $looked->head->pendingSince?->format('H:i:s'), $this->queued()?->pendingSince?->format('H:i:s'), $this->reruns]);
    }

    public function testARerunWhoseQueueEntryAPushReplacedDuringTheRequestIsNotReportedPending(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);
        $this->duringRerun = function (): void {
            $this->push('2');
        };

        $looked = $this->lookAtTheQueuedHead(self::RED);

        self::assertSame([HeadLook::Failed, $this->head('1'), ['widgets 701#1'], [], $this->head('2'), null], [$looked->look, $looked->head->head, $this->reruns, $this->sendBacks(), $this->queued()?->head, $this->queued()?->pendingSince]);
    }

    /**
     * @return iterable<string, array{FailedJobsResult}>
     */
    public static function mixedCauses(): iterable
    {
        $excerpt = new RedactedCiExcerpt('Install dependencies', 'Error: The runner has received a shutdown signal.');

        yield 'a transient job beside another failed job' => [new FailedJobsResult(2, $excerpt, [new FailedCiRun('701', 1)])];
        yield 'a transient job in one of two failed runs' => [new FailedJobsResult(2, $excerpt, [new FailedCiRun('701', 1), new FailedCiRun('702', 1)])];
    }

    #[DataProvider('mixedCauses')]
    public function testAFailureWithMixedCausesGoesBackAtOnceWithoutARerun(FailedJobsResult $mixed): void
    {
        $this->push('1');
        $this->result = $mixed;

        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testAHeadAnOpenBlockerHoldsIsNeitherRerunNorSentBackAndStaysFailedAndDue(): void
    {
        $this->push('1');
        $this->blockerOpen = true;
        $this->result = $this->failedTransiently('runner-lost.log', 1);

        $looked = $this->lookAtTheQueuedHead(self::RED);

        self::assertSame([HeadLook::Failed, [], [], [$this->head('1')]], [$looked->look, $this->reruns, $this->sendBacks(), array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->due($this->clock->now()))]);
        self::assertSame([], $this->admit(self::RED, 1), 'A held head is never admitted.');
    }

    public function testOnceTheBlockerIsNoLongerOpenTheHeldHeadIsSentBackOnceWithoutARerun(): void
    {
        $this->push('1');
        $this->blockerOpen = true;
        $this->result = $this->failedTransiently('gate-finding.log', 1);
        $this->admit(self::RED, 1);
        self::assertSame($this->head('1'), $this->queued()?->head);

        $this->blockerOpen = false;
        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failuresOfAProjectWhoseRerunsAnotherControllerOwns(): iterable
    {
        yield 'a transient failure seen before the other controller reruns it' => ['runner-lost.log'];
        yield 'a test finding' => ['test-finding-with-network-text.log'];
        yield 'a failure the list does not name' => ['unknown-crash.log'];
    }

    #[DataProvider('failuresOfAProjectWhoseRerunsAnotherControllerOwns')]
    public function testWithIntaktsRerunsOffARedHeadGoesBackAtOnceAndIntaktAsksForNothing(string $log): void
    {
        $this->ownsReruns = false;
        $this->push('1');
        $this->result = $this->failedTransiently($log, 1);

        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testWithIntaktsRerunsOffAHeadWithoutAnExcerptGoesBackAtOnceAndIntaktAsksForNothing(): void
    {
        $this->ownsReruns = false;
        $this->push('1');
        $this->result = new FailedJobsResult(1, null, [new FailedCiRun('701', 1)]);

        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    // The other controller reran first, so Intakt reads the rerun running and waits, then reads its second failure.
    public function testWithIntaktsRerunsOffARerunAnotherControllerStartedFirstIsWaitedForAndItsSecondFailureGoesBack(): void
    {
        $this->ownsReruns = false;
        $this->push('1');
        self::assertSame([], $this->admit(self::PENDING, 1));
        self::assertSame([[], $this->head('1')], [$this->sendBacks(), $this->queued()?->head]);

        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('runner-lost.log', 2);
        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testWithIntaktsRerunsOffAHeadAnOpenBlockerHoldsStaysHeldAndIntaktAsksForNothing(): void
    {
        $this->ownsReruns = false;
        $this->blockerOpen = true;
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);

        $this->admit(self::RED, 1);

        self::assertSame([[], [], $this->head('1')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function projectFailures(): iterable
    {
        yield 'a test finding that prints a network error' => ['test-finding-with-network-text.log'];
        yield 'a gate finding' => ['gate-finding.log'];
        yield 'a failure the list does not name' => ['unknown-crash.log'];
    }

    #[DataProvider('projectFailures')]
    public function testATestOrGateFindingGoesBackAtOnceWithoutARerun(string $log): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently($log, 1);

        $this->admit(self::RED, 1);

        self::assertSame([[], null, 1], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testARerunTheForgeDidNotConfirmSendsTheHeadBackAtOnceAndIsNeverAskedAgain(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('registry-server-error.log', 1);
        $this->rerunFailure = new ForgeWriteFailed('GitHub answered 502 to the rerun of the failed jobs of run 701.');
        $this->admit(self::RED, 1);

        $this->rerunFailure = null;
        $this->push('1');
        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], null, 2], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testAHeadSentBackAfterItsRerunGetsNoSecondRerunWhenItIsQueuedAgain(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-shutdown.log', 1);
        $this->admit(self::RED, 1);
        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('runner-shutdown.log', 2);
        $this->admit(self::RED, 1);

        $this->push('1');
        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('runner-shutdown.log', 3);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], null, 2], [$this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testANewCommitOfTheChangeGetsItsOwnRerun(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('name-resolution.log', 1);
        $this->admit(self::RED, 1);

        $this->push('2');
        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1', 'widgets 701#1'], [], $this->head('2')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    public function testAHeadThatAgedWhilePendingWaitsAfreshAfterItsRerunAndGreenCiAdmitsIt(): void
    {
        $this->push('1');
        self::assertSame([], $this->admit(self::PENDING, 1));
        $this->clock->sleep(31 * 60);
        $this->result = $this->failedTransiently('forge-reset.log', 1);

        self::assertSame([], $this->admit(self::RED, 1), 'A rerun head must not be admitted by the age of its first pending read.');
        self::assertSame('10:31:00', $this->queued()?->pendingSince?->format('H:i:s'));

        $this->clock->sleep(60);
        self::assertCount(1, $this->admit(self::GREEN, 1));
    }

    public function testANewerLookThatFoundTheHeadGreenDuringTheFailedJobReadPreventsTheRerun(): void
    {
        $this->push('1');
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(function (): FailedJobsResult {
            $entry = $this->queued();
            self::assertInstanceOf(ReviewLaneHead::class, $entry);
            $this->heads()->recordFinished($entry, $this->clock->now(), (int) $this->heads()->startLook($entry));

            return $this->failedTransiently('runner-lost.log', 1);
        });
        $this->jobs = $jobs;

        $this->admit(self::RED, 1);

        self::assertSame([[], [], '10:00:00'], [$this->reruns, $this->sendBacks(), $this->queued()?->ciFinishedAt?->format('H:i:s')]);
    }

    public function testALookWhileAnotherLookAsksForTheRerunNeitherAsksAgainNorSendsTheHeadBack(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);
        $this->duringRerun = function (): void {
            $this->clock->sleep(60);
            $this->admit(self::RED, 1);
        };

        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], [], $this->head('1')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    public function testALookWhoseExcerptCouldNotBeReadWhileAnotherLookAsksForTheRerunNeitherAsksAgainNorSendsTheHeadBack(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);
        $this->duringRerun = function (): void {
            $this->clock->sleep(60);
            $this->result = new FailedJobsResult(1, null, [new FailedCiRun('701', 1)]);
            $this->admit(self::RED, 1);
        };

        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], [], $this->head('1')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    public function testALateReadWithoutAnExcerptOfTheAttemptAlreadyRerunKeepsTheHeadWaitingWithoutASecondRerun(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('registry-timeout.log', 1);
        $this->admit(self::RED, 1);

        $this->clock->sleep(60);
        $this->result = new FailedJobsResult(1, null, [new FailedCiRun('701', 1)]);
        $this->admit(self::RED, 1);

        self::assertSame([['widgets 701#1'], [], $this->head('1')], [$this->reruns, $this->sendBacks(), $this->queued()?->head]);
    }

    public function testAConfirmedRerunWhoseRestartedWaitCouldNotBeWrittenStaysUnconfirmedAndTheHeadGoesBack(): void
    {
        $this->push('1');
        $queued = $this->queued();
        self::assertInstanceOf(ReviewLaneHead::class, $queued);
        $reruns = new CiReruns(self::getContainer()->get(EntityManagerInterface::class));
        $reruns->claim(CiRerun::claimedFor($queued, $this->failedTransiently('runner-lost.log', 1), $this->clock->now()));

        try {
            $reruns->recordRequested($queued, $this->clock->now(), static fn () => throw new LogicException('The worker stopped.'));
            self::fail('The stopped write must not pass.');
        } catch (LogicException) {
        }
        $this->clock->sleep(60);
        $this->result = $this->failedTransiently('runner-lost.log', 1);
        $this->admit(self::RED, 1);

        self::assertSame([null, [], null, 1], [$reruns->of($queued)?->requestedAt, $this->reruns, $this->queued(), count($this->sendBacks())]);
    }

    public function testACancelledHeadIsNeverRerunEvenWithATransientLog(): void
    {
        $this->push('1');
        $this->result = $this->failedTransiently('runner-lost.log', 1);

        $this->admit(self::CANCELLED, 1);

        self::assertSame([[], 'ci_cancelled'], [$this->reruns, $this->sendBacks()[0]['cause'] ?? null]);
    }

    public function testARedHeadWithAFreeReviewSlotIsSentBackWithItsFailedJobCountAndNoReviewerStarts(): void
    {
        $this->push('1');

        self::assertSame([[], null], [$this->admit(self::RED, 1), $this->queued()]);
        self::assertSame([[['project' => 'widgets', 'change' => self::CHANGE, 'head' => $this->head('1'), 'failed_jobs' => self::FAILED_JOBS, 'requests_before' => 0, 'cause' => 'ci_failed', 'contained_main' => true]], ['ci']], [$this->sendBacks(), $this->reads]);
    }

    public function testAHeadTheWorkflowScanClearedIsSentBackWithTheRedactedExcerptBesideItsFailedJobCount(): void
    {
        $this->push('1');
        $this->result = new FailedJobsResult(self::FAILED_JOBS, new RedactedCiExcerpt('Run tests', "Error: a test failed\nAuthorization: [REDACTED]"), []);

        $this->admit(self::RED, 1);

        self::assertSame([[self::FAILED_JOBS, ['step' => 'Run tests', 'text' => "Error: a test failed\nAuthorization: [REDACTED]"]]], array_map(static fn (array $sentBack): array => [$sentBack['failed_jobs'] ?? null, $sentBack['excerpt'] ?? null], $this->sendBacks()));
    }

    // The forge gives no excerpt when its workflow scan refuses a workflow, cannot read one, or fails, so all three reach the lane as the count alone.
    public function testAHeadTheWorkflowScanDidNotClearIsSentBackWithItsFailedJobCountAndNoExcerpt(): void
    {
        $this->push('1');
        $this->result = new FailedJobsResult(self::FAILED_JOBS, null, []);

        $this->admit(self::RED, 1);

        self::assertSame([[self::FAILED_JOBS, false]], array_map(static fn (array $sentBack): array => [$sentBack['failed_jobs'] ?? null, array_key_exists('excerpt', $sentBack)], $this->sendBacks()));
    }

    public function testAHeadWhoseOnlyRunWasCancelledAndNeverReplacedIsSentBackWithTheCancelledCause(): void
    {
        $this->push('1');

        self::assertSame([[], null], [$this->admit(self::CANCELLED, 1), $this->queued()]);
        self::assertSame([[self::FAILED_JOBS, 'ci_cancelled']], array_map(static fn (array $sentBack): array => [$sentBack['failed_jobs'] ?? null, $sentBack['cause'] ?? null], $this->sendBacks()));
        self::assertSame(['ci', 'listing'], $this->reads);
    }

    /**
     * @return iterable<string, array{?Throwable}>
     */
    public static function failedConfirmations(): iterable
    {
        yield 'a push moved the head on' => [null];
        yield 'read failed' => [new ForgeReadFailed('GitHub answered 502 to a read.')];
        yield 'rate limited' => [new ForgeRateLimited(new DateTimeImmutable('2026-11-02T11:00:00+00:00'))];
    }

    #[DataProvider('failedConfirmations')]
    public function testACancelledHeadNotConfirmedAsThePullRequestsHeadStaysQueuedAndIsNotSentBack(?Throwable $failure): void
    {
        $this->push('1');
        $this->listedHead = '2';
        $this->headReadFailure = $failure;

        self::assertSame([[], $this->head('1'), null], [$this->admit(self::CANCELLED, 1), $this->queued()?->head, $this->queued()?->ciMarkLook]);
        self::assertSame([[], ['ci', 'listing']], [$this->sendBacks(), $this->reads]);
    }

    public function testTwoRedCiSendBacksInARowUseNoCycleAndTheThirdCountsAgainstTheCap(): void
    {
        foreach (['1', '2'] as $head) {
            $this->push($head);
            self::assertSame([], $this->admit(self::RED, 1));
        }
        $this->push('3');
        self::assertCount(1, $this->admit(self::GREEN, 1), 'Two red-CI send-backs in a row leave a limit of one cycle unused.');

        $this->push('4');
        self::assertSame([], $this->admit(self::RED, 1));
        $this->push('5');

        self::assertSame([], $this->admit(self::GREEN, 1));
        self::assertSame([$this->head('5'), '10:00:00'], [$this->queued()?->head, $this->queued()?->handedOverAt?->format('H:i:s')]);
        self::assertSame([3, 1], [count($this->sendBacks()), $this->changeRequests()->completedCycles('widgets', self::CHANGE)]);
    }

    // Over a real clone and the install's query bus, because only real commit times show that main is read as of the recorded run's start at 09:00: main gets one commit before it and one after it.
    public function testRedHeadsBehindTheMainOfTheirRunUseNoCycleHoweverManyAndThreeThatHeldItUseOne(): void
    {
        $clone = $this->cloneWithMain();
        $clone->checkoutNewBranch('behind');
        $behind = array_map(fn (int $minute): string => $clone->commitFileAt($this->at('08:1'.$minute), 'behind.php', "$minute\n"), [1, 2, 3, 4]);
        $clone->checkout('main');
        $clone->commitFileAt($this->at('08:30'), 'main.php', "before the run\n");
        $clone->checkoutNewBranch('current');
        $current = array_map(fn (int $minute): string => $clone->commitFileAt($this->at('08:4'.$minute), 'current.php', "$minute\n"), [1, 2, 3]);
        $clone->checkout('main');
        $this->mainHead = $clone->commitFileAt($this->at('09:30'), 'main.php', "after the run\n");
        $this->clone = $clone;

        array_map($this->sentBackRed(...), $behind);
        self::assertSame([[false, false, false, false], 0], [$this->containedMain(), $this->changeRequests()->completedCycles('widgets', self::CHANGE)]);

        array_map($this->sentBackRed(...), $current);
        self::assertSame([[false, false, false, false, true, true, true], 1], [$this->containedMain(), $this->changeRequests()->completedCycles('widgets', self::CHANGE)]);
    }

    public function testAThirdRedHeadBehindMainLeavesTheLastReviewCycleUnused(): void
    {
        $this->heldMain = false;
        foreach (['1', '2', '3'] as $head) {
            $this->push($head);
            self::assertSame([], $this->admit(self::RED, 1));
        }
        $this->push('4');

        self::assertCount(1, $this->admit(self::GREEN, 1));
        self::assertSame([[false, false, false], 0], [$this->containedMain(), $this->changeRequests()->completedCycles('widgets', self::CHANGE)]);
    }

    public function testARedHeadWhoseMainCouldNotBeReadStaysQueuedAndDueAndTheNextTurnSendsItBackOnce(): void
    {
        $this->push('1');
        $this->heldMain = null;
        $this->admit(self::RED, 1);
        self::assertSame([[$this->head('1')], []], [array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->due($this->clock->now())), $this->sendBacks()]);

        $this->heldMain = false;
        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([null, [false]], [$this->queued(), $this->containedMain()]);
    }

    // The question may fetch for a minute, so a verdict of the change must be publishable meanwhile.
    public function testAVerdictOfTheChangeCanBePublishedWhileMainIsRead(): void
    {
        $this->push('1');
        $publishable = null;
        $this->duringMainRead = function () use (&$publishable): void {
            $lock = $this->publications()->tryToHold('widgets', self::CHANGE);
            $publishable = $lock instanceof LockInterface;
            $lock?->release();
        };

        $this->admit(self::RED, 1);

        self::assertSame([true, 1], [$publishable, count($this->sendBacks())]);
    }

    public function testANewerLookThatFoundTheHeadGreenDuringTheFailedJobReadKeepsItQueuedAndUncharged(): void
    {
        $this->push('1');
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(function (): FailedJobsResult {
            $entry = $this->queued();
            self::assertInstanceOf(ReviewLaneHead::class, $entry);
            $this->heads()->recordFinished($entry, $this->clock->now(), (int) $this->heads()->startLook($entry));

            return new FailedJobsResult(self::FAILED_JOBS, new RedactedCiExcerpt('Run tests', 'Error: a test failed'), []);
        });
        $this->jobs = $jobs;

        self::assertSame([], $this->admit(self::RED, 1));
        self::assertSame(['10:00:00', []], [$this->queued()?->ciFinishedAt?->format('H:i:s'), $this->sendBacks()]);
    }

    public function testARefusedRecordLeavesTheRedHeadQueuedAndTheNextTurnSendsItBackOnce(): void
    {
        $this->push('1');
        $this->ledger = new InMemoryLedger(0);
        $this->admit(self::RED, 1);
        self::assertSame($this->head('1'), $this->queued()?->head);

        $this->ledger = new InMemoryLedger();
        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([null, 1], [$this->queued(), count($this->sendBacks())]);
    }

    public function testAFailedJobCountTheForgeDidNotGiveLeavesTheRedHeadQueuedAndDue(): void
    {
        $this->push('1');
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willThrowException(new ForgeRateLimited($this->clock->now()->modify('+1 hour')));
        $this->jobs = $jobs;

        $this->admit(self::RED, 1);

        self::assertSame([[$this->head('1')], []], [array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->due($this->clock->now())), $this->sendBacks()]);
    }

    public function testAZeroFailedJobCountIsStillASendBack(): void
    {
        $this->push('1');
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(static fn (string $project, ChangeId $change, CiState $ci): FailedJobsResult => new FailedJobsResult(CiRunState::Failed === $ci->decidingState() ? 0 : 1, null, []));
        $this->jobs = $jobs;

        $this->admit(self::RED, 1);

        self::assertSame([null, 0], [$this->queued(), $this->sendBacks()[0]['failed_jobs'] ?? null]);
    }

    public function testASendBackRecordsTheRequestsForChangesPublishedBeforeIt(): void
    {
        $this->push('1');
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('publishedRequests')->willReturn(2);
        $this->requestsSeen = $requests;

        $this->admit(self::RED, 1);

        self::assertSame(2, $this->sendBacks()[0]['requests_before'] ?? null);
    }

    public function testARedHeadWhoseVerdictIsBeingPublishedStaysQueuedAndDueUntilThePublicationEnds(): void
    {
        $this->push('1');

        $this->publications()->whileHeld('widgets', self::CHANGE, function (): void {
            $this->admit(self::RED, 1);
        });
        self::assertSame([$this->head('1'), []], [$this->queued()?->head, $this->sendBacks()]);

        $this->clock->sleep(60);
        $this->admit(self::RED, 1);

        self::assertSame([null, 1], [$this->queued(), count($this->sendBacks())]);
    }

    public function testNoVerdictOfTheChangeIsPublishedWhileTheSendBackCountsItsRequestsForChanges(): void
    {
        $this->push('1');
        $publishable = null;
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('publishedRequests')->willReturnCallback(function () use (&$publishable): int {
            $lock = $this->publications()->tryToHold('widgets', self::CHANGE);
            $publishable = $lock instanceof LockInterface;
            $lock?->release();

            return 0;
        });
        $this->requestsSeen = $requests;

        $this->admit(self::RED, 1);

        self::assertSame([false, 1], [$publishable, count($this->sendBacks())]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->result = new FailedJobsResult(self::FAILED_JOBS, null, []);
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(fn (): FailedJobsResult => $this->result);
        $this->jobs = $jobs;
    }

    protected function tearDown(): void
    {
        $this->clone?->remove();
        parent::tearDown();
    }

    private function push(string $digit): void
    {
        $this->pushCommit($this->head($digit));
    }

    private function pushCommit(string $hash): void
    {
        $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::CHANGE), new CommitId($hash)), $this->clock->now());
    }

    private function cloneWithMain(): TemporaryRepository
    {
        $this->clone = new TemporaryRepository();
        $this->clone->commitFileAt($this->at('08:00'), 'README.md', "base\n");

        return $this->clone;
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-02T00:00:00Z')->modify($time);
    }

    private function sentBackRed(string $hash): void
    {
        $this->pushCommit($hash);
        self::assertSame([], $this->admit(self::RED, 1));
        self::assertNull($this->queued());
    }

    /**
     * @return list<mixed>
     */
    private function containedMain(): array
    {
        return array_column($this->sendBacks(), 'contained_main');
    }

    // Recorded excerpts of a failed step in the shape the forge hands them over, because the lane sees a log only after the workflow scan cleared it.
    private function failedTransiently(string $log, int $attempt): FailedJobsResult
    {
        $text = file_get_contents(dirname(__DIR__, 2).'/Domain/recorded-ci/'.$log);
        self::assertIsString($text);

        return new FailedJobsResult(1, new RedactedCiExcerpt('Install dependencies', rtrim($text)), [new FailedCiRun('701', $attempt)]);
    }

    /**
     * @return list<AdmittedHead>
     */
    private function admit(string $runs, int $freeSlots): array
    {
        $look = $this->looking($runs);
        // The install's stored change requests, so the red-CI send-backs count against the cap as the shipped count reads them; a limit of one makes the third send-back's cycle the last.
        $cycles = new ReviewCycles($this->changeRequests(), $this->publications(), $this->heads(), $this->ledger, new QueuedCycleHandOvers(), new NullLogger(), 1);

        return new AdmitToReviewLane($look, $this->heads(), new ReviewAdmission(), $cycles, self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
    }

    private function looking(string $runs): LookAtQueuedHead
    {
        $main = $this->mainAtCiRun();

        return new LookAtQueuedHead($this->recorded($runs), $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), $this->ledger, new NullLogger()), new SendBackRedCi($this->jobs, $this->heads(), $this->ledger, $this->requestsSeen ?? $this->changeRequests(), $this->publications(), StoredSerializerFactory::create(), new NullLogger(), $this->retry(), $main), $this->listing(), NoBlockerDetection::create(), $this->holds(), NoMainConflicts::create($this->heads()));
    }

    // The install's own bus once a test made a clone, otherwise the switch, because most cases need no git.
    private function mainAtCiRun(): MainAtCiRun
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturn([new ForgeBranch('main', new CommitId($this->mainHead), true, true, false)]);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);

        return new MainAtCiRun([$forge], $this->clone instanceof TemporaryRepository ? self::getContainer()->get('query.bus') : $this->switchedAnswers(), ['widgets' => ['repository' => $this->clone->path ?? '/clones/widgets', 'base' => 'main']]);
    }

    private function switchedAnswers(): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (HeldBaseWhen $query): Envelope {
            if ($this->duringMainRead instanceof Closure) {
                ($this->duringMainRead)();
            }

            if (null === $this->heldMain) {
                throw new HandlerFailedException(new Envelope($query), [new ForgeReadFailed('The base could not be brought current.')]);
            }

            return new Envelope($query, [new HandledStamp($this->heldMain, 'handler')]);
        });

        return $bus;
    }

    private function lookAtTheQueuedHead(string $runs): LookedHead
    {
        $queued = $this->queued();
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $this->looking($runs)->lookedAt($queued);
    }

    private function publications(): ChangePublications
    {
        return new ChangePublications(self::getContainer()->get(LockFactory::class));
    }

    private function changeRequests(): ChangeRequests
    {
        return self::getContainer()->get(ChangeRequests::class);
    }

    // Replays what GitHub answered through the real mapping, with the recorded run moved to the head asked about, so each pushed head gets its own CI.
    private function recorded(string $runs): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head) use ($runs): CiState {
            $this->reads[] = 'ci';

            return new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, ['workflow_runs' => $this->runsOn($runs, $head), 'check_suites' => $this->fixture('suites_none.json')]));
        });

        return $forge;
    }

    // Built anew for each turn like the rest of the lane, so only the database and the shared lock carry the rerun from one turn to the next.
    private function retry(): RetryTransientCi
    {
        $forge = self::createStub(FailedJobReruns::class);
        $forge->method('rerunFailedJobsOf')->willReturnCallback(function (string $project, FailedCiRun $run): void {
            $this->reruns[] = $project.' '.$run->id.'#'.$run->attempt;
            $during = $this->duringRerun;
            $this->duringRerun = null;
            if ($during instanceof Closure) {
                $during();
            }
            if ($this->rerunFailure instanceof Throwable) {
                throw $this->rerunFailure;
            }
        });
        $entities = self::getContainer()->get(EntityManagerInterface::class);

        return new RetryTransientCi($forge, new CiReruns($entities), $this->heads(), self::getContainer()->get(LockFactory::class), $this->clock, new NullLogger(), ['widgets' => $this->ownsReruns]);
    }

    private function listing(): ChangeHeads
    {
        $changes = self::createStub(ChangeHeads::class);
        $changes->method('isHeadOf')->willReturnCallback(function (string $project, ChangeId $change, CommitId $head): bool {
            $this->reads[] = 'listing';
            if ($this->headReadFailure instanceof Throwable) {
                throw $this->headReadFailure;
            }

            return self::CHANGE === $change->value && $head->equals(new CommitId($this->head($this->listedHead)));
        });

        return $changes;
    }

    // While the blocker is open, every failure of the head reads as the audit alone, so the hold answers from the switch only.
    private function holds(): HoldForOpenBlocker
    {
        $marks = self::createStub(BlockerMarks::class);
        $marks->method('openBlockerBesides')->willReturnCallback(fn (): ?ChangeId => $this->blockerOpen ? new ChangeId('4870') : null);
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn(MarkConfirmedBlocker::ADVISORY_GATE);

        // Closed without merging once it is no longer open, because the stub names no merge commit.
        return new HoldForOpenBlocker($marks, $evidence, new NullLogger(), $this->heads(), NoBlockerDetection::afterMerge($this->heads(), $marks));
    }

    /**
     * @return array<mixed>
     */
    private function runsOn(string $fixture, CommitId $head): array
    {
        $listing = $this->fixture($fixture);
        self::assertIsArray($listing['workflow_runs']);
        $listing['workflow_runs'] = array_map(static fn (mixed $run): mixed => is_array($run) ? ['head_sha' => $head->hash] + $run : $run, $listing['workflow_runs']);

        return $listing;
    }

    /**
     * @return array<mixed>
     */
    private function fixture(string $name): array
    {
        $content = file_get_contents(dirname(__DIR__, 4).'/Plugin/GitHubForge/Fixtures/'.$name);
        self::assertIsString($content);
        $answer = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    private function head(string $digit): string
    {
        return str_repeat($digit, 40);
    }

    /**
     * @return list<array<mixed>>
     */
    private function sendBacks(): array
    {
        $payloads = [];
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, 'widgets') as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    private function queued(): ?ReviewLaneHead
    {
        return $this->heads()->queued('widgets', new ChangeId(self::CHANGE));
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\ReviewCycles;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobs;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainConflicts;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

#[Group('persistence')]
#[CoversClass(SendBackRedCi::class)]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(ReviewLaneHeads::class)]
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
final class RedCiSendBackTest extends KernelTestCase
{
    private const string RED = 'runs_failed.json';
    private const string GREEN = 'runs_green.json';
    private const string CANCELLED = 'runs_cancelled.json';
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

    public function testARedHeadWithAFreeReviewSlotIsSentBackWithItsFailedJobCountAndNoReviewerStarts(): void
    {
        $this->push('1');

        self::assertSame([[], null], [$this->admit(self::RED, 1), $this->queued()]);
        self::assertSame([[['project' => 'widgets', 'change' => self::CHANGE, 'head' => $this->head('1'), 'failed_jobs' => self::FAILED_JOBS, 'requests_before' => 0, 'cause' => 'ci_failed']], ['ci']], [$this->sendBacks(), $this->reads]);
    }

    public function testAHeadTheWorkflowScanClearedIsSentBackWithTheRedactedExcerptBesideItsFailedJobCount(): void
    {
        $this->push('1');
        $this->result = new FailedJobsResult(self::FAILED_JOBS, new RedactedCiExcerpt('Run tests', "Error: a test failed\nAuthorization: [REDACTED]"));

        $this->admit(self::RED, 1);

        self::assertSame([[self::FAILED_JOBS, ['step' => 'Run tests', 'text' => "Error: a test failed\nAuthorization: [REDACTED]"]]], array_map(static fn (array $sentBack): array => [$sentBack['failed_jobs'] ?? null, $sentBack['excerpt'] ?? null], $this->sendBacks()));
    }

    // The forge gives no excerpt when its workflow scan refuses a workflow, cannot read one, or fails, so all three reach the lane as the count alone.
    public function testAHeadTheWorkflowScanDidNotClearIsSentBackWithItsFailedJobCountAndNoExcerpt(): void
    {
        $this->push('1');
        $this->result = new FailedJobsResult(self::FAILED_JOBS, null);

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

    public function testANewerLookThatFoundTheHeadGreenDuringTheFailedJobReadKeepsItQueuedAndUncharged(): void
    {
        $this->push('1');
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(function (): FailedJobsResult {
            $entry = $this->queued();
            self::assertInstanceOf(ReviewLaneHead::class, $entry);
            $this->heads()->recordFinished($entry, $this->clock->now(), (int) $this->heads()->startLook($entry));

            return new FailedJobsResult(self::FAILED_JOBS, new RedactedCiExcerpt('Run tests', 'Error: a test failed'));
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
        $jobs->method('resultOf')->willReturnCallback(static fn (string $project, ChangeId $change, CiState $ci): FailedJobsResult => new FailedJobsResult(CiRunState::Failed === $ci->decidingState() ? 0 : 1, null));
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
        $this->result = new FailedJobsResult(self::FAILED_JOBS, null);
        $jobs = self::createStub(FailedJobs::class);
        $jobs->method('resultOf')->willReturnCallback(fn (): FailedJobsResult => $this->result);
        $this->jobs = $jobs;
    }

    private function push(string $digit): void
    {
        $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::CHANGE), new CommitId($this->head($digit))), $this->clock->now());
    }

    /**
     * @return list<AdmittedHead>
     */
    private function admit(string $runs, int $freeSlots): array
    {
        $look = new LookAtQueuedHead($this->recorded($runs), $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), $this->ledger, new NullLogger()), new SendBackRedCi($this->jobs, $this->heads(), $this->ledger, $this->requestsSeen ?? $this->changeRequests(), $this->publications(), StoredSerializerFactory::create(), new NullLogger()), $this->listing(), NoBlockerDetection::create(), NoBlockerDetection::holding($this->heads()), NoMainConflicts::create($this->heads()));
        // The install's stored change requests, so the red-CI send-backs count against the cap as the shipped count reads them; a limit of one makes the third send-back's cycle the last.
        $cycles = new ReviewCycles($this->changeRequests(), $this->publications(), $this->heads(), $this->ledger, new QueuedCycleHandOvers(), new NullLogger(), 1);

        return new AdmitToReviewLane($look, $this->heads(), new ReviewAdmission(), $cycles, self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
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

    private function queued(): ?ReviewLaneHead
    {
        return $this->heads()->queued('widgets', new ChangeId(self::CHANGE));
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

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}

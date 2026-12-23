<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\IssueOfChange;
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
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\ComparedFiles;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\ConflictingFiles;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\TakeConflictPath;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Review\Domain\CycleTally;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Plugin\Forge\Contract\ChangedFile;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\FileStatus;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoBlockerDetection;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoMainToHold;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\NoTransientRetries;
use Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead\UncountedFailedJobs;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Throwable;

#[Group('persistence')]
#[CoversClass(TakeConflictPath::class)]
#[CoversClass(ConflictingFiles::class)]
#[CoversClass(ComparedFiles::class)]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(HeadLook::class)]
#[UsesClass(AdmitToReviewLane::class)]
#[UsesClass(ReviewCycles::class)]
#[UsesClass(ReviewCycleLimit::class)]
#[UsesClass(ReviewAdmission::class)]
#[UsesClass(ReviewLaneHead::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(AdmittedHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(SendBackRedCi::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(StoredChangeRequests::class)]
#[UsesClass(CycleTally::class)]
final class ConflictPathTest extends KernelTestCase
{
    private const string CONFLICTING = 'https://github.com/acme/widgets/pull/7';
    private const string MERGING = 'https://github.com/acme/widgets/pull/8';
    private const string MAIN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private MockClock $clock;
    private Ledger $ledger;
    /** @var list<string> */
    private array $ciReads = [];
    /** @var list<string> */
    private array $conflicting = [];
    private ?Throwable $conflictReadFailure = null;
    private ?int $builtIssue = 7;
    private bool $listsWhole = true;
    private ?Throwable $postFailure = null;
    /** @var array<string, array{number: int, body: string}> */
    private array $notices = [];
    private int $posts = 0;
    /** @var list<string> */
    private array $alsoShared = [];
    private ?Closure $duringComparison = null;
    private string $mainHead = self::MAIN;

    public function testAConflictingHeadTakesTheConflictPathWithoutACiReadAndTheSecondQueuedHeadIsReviewedInTheSameTurn(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];

        $admitted = $this->admit(1);

        self::assertSame([self::MERGING], array_map(static fn (AdmittedHead $admittedHead): string => $admittedHead->head->change, $admitted));
        self::assertSame([$this->head('2')], $this->ciReads, 'The conflicting head, due first, reads no CI.');
        self::assertNull($this->queued(self::CONFLICTING));
        self::assertSame([['project' => 'widgets', 'change' => self::CONFLICTING, 'head' => $this->head('1'), 'route' => 'merge_main']], $this->conflicts());
        self::assertSame([], $this->notices);
    }

    public function testAConflictingPullRequestIntaktDidNotBuildGetsOneNoticeNamingTheFilesBothSidesChanged(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;

        self::assertCount(1, $this->admit(1));

        self::assertSame(['main-conflict-'.$this->head('1')], array_keys($this->notices));
        $notice = $this->notices['main-conflict-'.$this->head('1')];
        self::assertSame(7, $notice['number']);
        self::assertStringContainsString("- `composer.lock`\n- `docs/guide/it'''s.md`", $notice['body']);
        self::assertStringNotContainsString('src/Ours.php', $notice['body']);
        self::assertStringNotContainsString('src/Theirs.php', $notice['body']);
        self::assertSame([['project' => 'widgets', 'change' => self::CONFLICTING, 'head' => $this->head('1'), 'route' => 'notice', 'files' => ['composer.lock', 'docs/guide/it```s.md']]], $this->conflicts());
    }

    public function testTheSameConflictingHeadQueuedAgainGetsNoSecondNoticeAndNoSecondRecord(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->admit(1);

        $this->clock->sleep(60);
        $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::CONFLICTING), new CommitId($this->head('1'))), $this->clock->now());
        $this->admit(1);

        self::assertSame([1, 1, null], [count($this->notices), count($this->conflicts()), $this->queued(self::CONFLICTING)]);
    }

    public function testAHeadWhoseConflictReadFailsFallsThroughToItsCiRead(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->conflictReadFailure = new ForgeReadFailed('GitHub has not said yet whether pull request #7 merges with its base.');

        self::assertCount(2, $this->admit(2));
        self::assertSame([[$this->head('1'), $this->head('2')], []], [$this->ciReads, $this->conflicts()]);
    }

    public function testANoticeTheForgeRefusesLeavesTheConflictingHeadQueuedAndDueWhileTheSecondHeadIsReviewed(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->postFailure = new ForgeWriteFailed('GitHub answered 502 to a write.');

        self::assertCount(1, $this->admit(1));
        self::assertSame([$this->head('1'), $this->head('2')], array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->due($this->clock->now())));
        self::assertSame([[$this->head('2')], []], [$this->ciReads, $this->conflicts()]);
    }

    public function testAFileListTheForgeCannotGiveWholeLeavesTheConflictingHeadQueuedWithoutANotice(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->listsWhole = false;

        $this->admit(1);

        self::assertSame([$this->head('1'), 0, []], [$this->queued(self::CONFLICTING)?->head, $this->posts, $this->conflicts()]);
    }

    public function testARefusedRecordLeavesTheConflictingHeadQueuedAndTheNextTurnRecordsItOnce(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->ledger = new InMemoryLedger(0);
        $this->admit(1);
        self::assertSame($this->head('1'), $this->queued(self::CONFLICTING)?->head);

        $this->ledger = new InMemoryLedger();
        $this->clock->sleep(60);
        $this->admit(1);

        self::assertSame([null, 1], [$this->queued(self::CONFLICTING), count($this->conflicts())]);
    }

    public function testANoticeOverGitHubsCommentLimitNamesTheFilesThatFitAndCountsTheRestWhileTheLedgerKeepsEveryFile(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->alsoShared = array_map(static fn (int $file): string => sprintf('src/%s/File%04d.php', str_repeat('deep', 15), $file), range(1, 2000));

        $this->admit(1);

        $body = $this->notices['main-conflict-'.$this->head('1')]['body'];
        self::assertMatchesRegularExpression('/\n- and (\d+) more, which this comment has no room for\n/', $body);
        self::assertSame(1, preg_match('/- and (\d+) more/', $body, $omitted));
        self::assertSame(2002, substr_count($body, "\n- `") + (int) ($omitted[1] ?? 0));
        self::assertGreaterThan(59000, mb_strlen($body));
        self::assertLessThanOrEqual(60000, mb_strlen($body));
        $recorded = $this->conflicts()[0]['files'] ?? null;
        self::assertIsArray($recorded);
        self::assertCount(2002, $recorded);
    }

    public function testANoticeThatFitsListsEveryFileWithoutACountOfOmittedOnes(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;

        $this->admit(1);

        self::assertStringNotContainsString('more, which this comment has no room for', $this->notices['main-conflict-'.$this->head('1')]['body']);
    }

    public function testAHeadPushedAgainWhileItsFilesAreComparedGetsNoNoticeAndItsNewEntryStaysQueued(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->duringComparison = fn () => $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::CONFLICTING), new CommitId($this->head('3'))), $this->clock->now());

        $this->admit(1);

        self::assertSame([0, [], $this->head('3')], [$this->posts, $this->conflicts(), $this->queued(self::CONFLICTING)?->head]);
    }

    public function testAPullRequestWhoseHeadMovesOnTheForgeWhileItsFilesAreComparedGetsNoNotice(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->duringComparison = function (): void {
            $this->conflictReadFailure = new ForgeReadFailed('GitHub holds pull request #7 on another head than the one asked about, so whether it conflicts with its base is not known.');
        };

        $this->admit(1);

        self::assertSame([0, [], $this->head('1')], [$this->posts, $this->conflicts(), $this->queued(self::CONFLICTING)?->head]);
    }

    public function testAMainThatMovesWhileTheFilesAreComparedLeavesTheConflictingHeadDueWithoutANotice(): void
    {
        $this->pushInOrder();
        $this->conflicting = [$this->head('1')];
        $this->builtIssue = null;
        $this->duringComparison = function (): void {
            $this->mainHead = str_repeat('c', 40);
        };

        $this->admit(1);

        self::assertSame([0, [], $this->head('1')], [$this->posts, $this->conflicts(), $this->queued(self::CONFLICTING)?->head]);
        self::assertSame([$this->head('1'), $this->head('2')], array_map(static fn (ReviewLaneHead $head): string => $head->head, $this->heads()->due($this->clock->now())));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->ledger = self::getContainer()->get(Ledger::class);
    }

    // The conflicting head is queued a second earlier, so it is due first and the turn looks at it before the head that merges.
    private function pushInOrder(): void
    {
        $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::CONFLICTING), new CommitId($this->head('1'))), $this->clock->now()->modify('-1 second'));
        $this->heads()->queue(new PushedHead('widgets', new ChangeId(self::MERGING), new CommitId($this->head('2'))), $this->clock->now());
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }

    private function head(string $digit): string
    {
        return str_repeat($digit, 40);
    }

    /**
     * @return list<AdmittedHead>
     */
    private function admit(int $freeSlots): array
    {
        $conflictPath = new TakeConflictPath($this->conflictReads(), $this->issues(), new ConflictingFiles([$this->mainBranch()], $this->comparisons()), $this->comments(), $this->heads(), $this->ledger, new NullLogger());
        $look = new LookAtQueuedHead($this->greenCi(), $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), new NullLogger(), NoTransientRetries::create(self::getContainer()->get(EntityManagerInterface::class)), NoMainToHold::create()), self::createStub(ChangeHeads::class), NoBlockerDetection::create(), NoBlockerDetection::holding(), $conflictPath);
        $cycles = new ReviewCycles(self::getContainer()->get(ChangeRequests::class), new ChangePublications(self::getContainer()->get(LockFactory::class)), $this->heads(), new InMemoryLedger(), new QueuedCycleHandOvers(), new NullLogger(), 3);

        return new AdmitToReviewLane($look, $this->heads(), new ReviewAdmission(), $cycles, self::getContainer()->get(LockFactory::class), $this->clock)($freeSlots);
    }

    private function conflictReads(): HeadConflicts
    {
        $forge = self::createStub(HeadConflicts::class);
        $forge->method('conflictsAtHead')->willReturnCallback(function (string $project, ChangeId $change, CommitId $head): bool {
            if ($this->conflictReadFailure instanceof Throwable) {
                throw $this->conflictReadFailure;
            }

            return in_array($head->hash, $this->conflicting, true);
        });

        return $forge;
    }

    private function issues(): IssueOfChange
    {
        $issues = self::createStub(IssueOfChange::class);
        $issues->method('issueOf')->willReturnCallback(fn (): ?int => $this->builtIssue);

        return $issues;
    }

    private function mainBranch(): ProjectForgeBranches
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturnCallback(fn (): array => [new ForgeBranch('feat/other', new CommitId(str_repeat('b', 40)), false, false, false), new ForgeBranch('main', new CommitId($this->mainHead), true, true, false)]);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);

        return $forge;
    }

    // Each side changed one file of its own, because the notice must name only the files both changed; one shared name holds backticks, because names come from the forge.
    private function comparisons(): ChangedFilesBetween
    {
        $files = self::createStub(ChangedFilesBetween::class);
        $files->method('changedFilesBetween')->willReturnCallback(function (string $project, CommitRange $commits): ?ChangedFiles {
            if (!$this->listsWhole) {
                return null;
            }

            $during = $this->duringComparison;
            $this->duringComparison = null;
            if ($during instanceof Closure) {
                $during();
            }

            $other = self::MAIN === $commits->base->hash ? 'src/Ours.php' : 'src/Theirs.php';

            return new ChangedFiles(new ChangedFile('composer.lock', FileStatus::Modified), new ChangedFile('docs/guide/it```s.md', FileStatus::Modified), new ChangedFile($other, FileStatus::Added), ...array_map(static fn (string $path): ChangedFile => new ChangedFile($path, FileStatus::Modified), $this->alsoShared));
        });

        return $files;
    }

    // Keyed like the forge's own, so a post under a key the forge already holds adds nothing.
    private function comments(): TaskComments
    {
        $comments = self::createStub(TaskComments::class);
        $comments->method('postOnce')->willReturnCallback(function (string $project, int $number, KeyedComment $comment): void {
            ++$this->posts;
            if ($this->postFailure instanceof Throwable) {
                throw $this->postFailure;
            }

            $this->notices[$comment->key] ??= ['number' => $number, 'body' => $comment->body];
        });

        return $comments;
    }

    // GitHub's recorded green runs moved to the head asked about, because then only the conflict read can keep a head from review.
    private function greenCi(): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head): CiState {
            $this->ciReads[] = $head->hash;
            $runs = $this->fixture('runs_green.json');
            self::assertIsArray($runs['workflow_runs']);
            $runs['workflow_runs'] = array_map(static fn (mixed $run): mixed => is_array($run) ? ['head_sha' => $head->hash] + $run : $run, $runs['workflow_runs']);

            return new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, ['workflow_runs' => $runs, 'check_suites' => $this->fixture('suites_none.json')]));
        });

        return $forge;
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

    private function queued(string $change): ?ReviewLaneHead
    {
        return $this->heads()->queued('widgets', new ChangeId($change));
    }

    /**
     * @return list<array<mixed>>
     */
    private function conflicts(): array
    {
        $payloads = [];
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::HeadConflictsWithMain, 'widgets') as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }
}

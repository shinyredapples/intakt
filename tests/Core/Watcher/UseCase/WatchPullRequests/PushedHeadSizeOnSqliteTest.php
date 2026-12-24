<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use ArrayObject;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Lanes\Domain\MeasuredHead;
use Intakt\Core\Lanes\Domain\PushedHeadSize;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge\ReviewUnlandedMergeHandler;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\LookAtHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\StatusLabels;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Whole ticks of the installed watcher with the real measurement over a real clone, with only the forge recorded, because the hand-over of an oversize head must show in what a tick really writes.
#[CoversClass(LookAtHeads::class)]
#[CoversClass(SizePushedHead::class)]
#[CoversClass(ReviewUnlandedMergeHandler::class)]
#[UsesClass(PushedHeadSize::class)]
#[UsesClass(MeasuredHead::class)]
#[UsesClass(WatchPullRequestsHandler::class)]
#[Group('persistence')]
final class PushedHeadSizeOnSqliteTest extends KernelTestCase
{
    private const string PROJECT = 'widgets';
    private const string CHANGE = '12';
    private const string RECORDING_VARIABLE = 'WATCHER_RECORDING';
    private const int LIMIT = 100;

    private TemporaryRepository $repository;

    private string $recording;

    private string $firstHead;

    /** @var ArrayObject<int, string> */
    private ArrayObject $ciReads;

    // Run once, inside the next read of a whole change, as a push would land while a head is measured.
    private ?Closure $whileMeasuring = null;

    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    public function testAReworkedHeadPastTheSplitTierReachesTheMaintainerWithoutACiReadBuildReviewSendBackOrHold(string $conclusion): void
    {
        $this->reviewTheFirstHead();
        $reworked = $this->commitPastTheLimit();
        $this->listAsHead($reworked, $conclusion);

        $this->tick();
        $this->tick();

        $this->assertHandedOverWithoutReview($reworked);
    }

    // A push lands while the head is measured, because that forces the other screening that starts nothing.
    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    public function testAHeadReplacedWhileItIsMeasuredGetsNoCiReadSendBackOrReview(string $conclusion): void
    {
        $this->reviewTheFirstHead();
        $measured = $this->commitPastTheLimit();
        $replacement = $this->commitOnTheBranch('next.php', "<?php\n");
        $this->listAsHead($measured, $conclusion);
        $this->whileMeasuring = fn () => $this->service(ReviewLaneQueue::class)->queue(self::PROJECT, new ChangeId(self::CHANGE), new CommitId($replacement));

        $this->tick();

        self::assertNull($this->whileMeasuring, 'The replacement was queued while the head was measured.');
        self::assertSame([$replacement], array_column($this->laneRows(), 'head'));
        self::assertNotContains($measured, $this->ciReads->getArrayCopy());
        self::assertNotContains($replacement, $this->ciReads->getArrayCopy());
        self::assertSame([], $this->payloadsOf(LedgerEventKind::HeadSplitRequested));
        self::assertStringNotContainsString($measured, $this->handedOverHeads());
        $this->assertNothingButTheFirstRound();
    }

    // Left to its landing turn and marked queued first, because that is how a listing during that turn leaves the merge.
    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    public function testAnUnlandedMergePastTheSplitTierReachesTheMaintainerWithoutACiReadReviewOrSendBack(string $conclusion): void
    {
        $this->reviewTheFirstHead();
        $merge = $this->mergeMainPastTheLimit();
        $this->listAsHead($merge, $conclusion);
        $find = $this->service(FindChangedPullRequests::class);
        $listed = $find(self::PROJECT);
        $find->leaveToLanding(self::PROJECT, $listed);
        $find->markQueued(self::PROJECT, $listed[0] ?? self::fail('The merge was not listed.'));

        $this->service(ReviewUnlandedMergeHandler::class)(new MergeLeftUnlanded(self::PROJECT, self::CHANGE, $merge));
        $pending = array_map(static fn (OpenChange $head): string => $head->head->hash, $this->service(PendingHeads::class)->dueFor(self::PROJECT));
        $this->tick();
        $this->tick();

        self::assertSame([$merge], $pending);
        $this->assertHandedOverWithoutReview($merge);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/widgets"}');
        $this->repository->checkoutNewBranch('feature');
        $this->firstHead = $this->repository->commitFile('feature.php', "<?php\n");
        $this->repository->checkout('main');
        $this->recording = $this->repository->path.'.recording.json';
        $this->ciReads = new ArrayObject();
        $_SERVER[self::RECORDING_VARIABLE] = $_ENV[self::RECORDING_VARIABLE] = $this->recording;
        $this->installTheWatcher();
        EmptyDatabase::rowsIn(self::getContainer());
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::RECORDING_VARIABLE], $_ENV[self::RECORDING_VARIABLE]);
        new Filesystem()->remove($this->recording);
        $this->repository->remove();
        parent::tearDown();
    }

    // Before anything reads the container, because a service it already made cannot be replaced.
    private function installTheWatcher(): void
    {
        $container = self::getContainer();
        $recorded = new RecordedPullRequests($this->recording, $this->ciReads);
        $watched = [self::PROJECT => ['repository' => $this->repository->path, 'base' => 'main', 'task' => 'Review the change against its title.']];
        $container->set(RecordedPullRequests::class, $recorded);
        $container->set(WatchedProjects::class, new WatchedProjects($watched, $recorded, $recorded));
        $container->set(JobRunner::class, self::createStub(JobRunner::class));
        $container->set(JobImages::class, self::createStub(JobImages::class));
        $container->set(ChangeAuthorship::class, self::createStub(ChangeAuthorship::class));
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All));
        $container->set(Panels::class, $panels);
        $container->set(StatusLabels::class, new RecordedStatusLabels());
        $container->set(PushedHeadSizing::class, $this->measurementOf($watched));
    }

    // Built here, because the compiled one knows only the projects of the test install and the default limit.
    /**
     * @param array<string, array{repository: string, base: string, task: string}> $watched
     */
    private function measurementOf(array $watched): SizePushedHead
    {
        $queries = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queries);
        $pushedWhileRead = self::createStub(MessageBusInterface::class);
        $pushedWhileRead->method('dispatch')->willReturnCallback(function (QueryMessage $query) use ($queries): Envelope {
            $meanwhile = $query instanceof WholeChangeAt ? $this->whileMeasuring : null;
            if ($meanwhile instanceof Closure) {
                $this->whileMeasuring = null;
                $meanwhile();
            }

            return $queries->dispatch($query);
        });
        $limits = new ReviewSizeLimits([new ProjectSizeLimit(self::PROJECT, new ReviewSizeLimit(self::LIMIT))]);

        return new SizePushedHead($pushedWhileRead, $watched, $limits, new ReviewLaneHeads($this->service(EntityManagerInterface::class)), $this->service(Ledger::class), $this->service(IssueOfChange::class), $this->service(MessageBusInterface::class), $this->service(ClockInterface::class), new NullLogger());
    }

    // A head within the limit gets its round, so the next one is a rework of a reviewed pull request.
    private function reviewTheFirstHead(): void
    {
        $this->listAsHead($this->firstHead, 'success');
        $this->tick();
        self::assertSame([$this->firstHead], array_column($this->payloadsOf(LedgerEventKind::RoundQueued), 'head'));
    }

    // One added line, one character past the limit, so the whole change measures exactly that.
    private function commitPastTheLimit(): string
    {
        return $this->commitOnTheBranch('feature.php', str_repeat('a', self::LIMIT + 1)."\n");
    }

    private function commitOnTheBranch(string $path, string $content): string
    {
        $this->repository->checkout('feature');
        $commit = $this->repository->commitFile($path, $content);
        $this->repository->checkout('main');

        return $commit;
    }

    private function mergeMainPastTheLimit(): string
    {
        $this->repository->commitFile('main.php', "<?php\n");
        $this->repository->checkout('feature');
        $merge = $this->repository->mergeChanging('main', 'feature.php', str_repeat('a', self::LIMIT + 1)."\n");
        $this->repository->checkout('main');

        return $merge;
    }

    // Untrusted, so nothing is booted, with one finished CI run of the listed head.
    private function listAsHead(string $head, string $conclusion): void
    {
        $at = $head === $this->firstHead ? '2026-11-01T00:00:00+00:00' : '2026-11-02T00:00:00+00:00';
        $pull = ['number' => (int) self::CHANGE, 'head' => ['sha' => $head], 'updated_at' => $at, 'author_trusted' => false];
        $run = ['name' => 'ci', 'event' => 'pull_request', 'head_sha' => $head, 'created_at' => $at, 'status' => 'completed', 'conclusion' => $conclusion];
        new Filesystem()->dumpFile($this->recording, json_encode(['pulls' => [$pull], 'workflow_runs' => [$run]], JSON_THROW_ON_ERROR));
    }

    private function tick(): void
    {
        $this->service(WatchPullRequestsHandler::class)(new WatchPullRequests(self::PROJECT));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function assertHandedOverWithoutReview(string $head): void
    {
        self::assertSame(1, substr_count($this->handedOverHeads(), $head));
        $lane = $this->laneRows();
        self::assertSame([$head], array_column($lane, 'head'));
        self::assertNotNull($lane[0]['handed_over_at'] ?? null);
        self::assertSame(
            [[$head, self::LIMIT + 1, self::LIMIT]],
            array_map(static fn (array $split): array => [$split['head'] ?? null, $split['characters'] ?? null, $split['limit'] ?? null], $this->payloadsOf(LedgerEventKind::HeadSplitRequested)),
        );
        self::assertContains($this->firstHead, $this->ciReads->getArrayCopy(), 'CI reads are counted.');
        self::assertNotContains($head, $this->ciReads->getArrayCopy());
        $this->assertNothingButTheFirstRound();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function laneRows(): array
    {
        return $this->connection()->fetchAllAssociative('SELECT head, handed_over_at FROM review_lane_head');
    }

    /**
     * @return list<array<mixed>>
     */
    private function payloadsOf(LedgerEventKind $kind): array
    {
        $payloads = [];

        foreach ($this->service(Ledger::class)->readOfKind($kind) as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    private function handedOverHeads(): string
    {
        $kernel = self::$kernel;
        self::assertInstanceOf(KernelInterface::class, $kernel);
        $tester = new CommandTester(new Application($kernel)->find('intakt:lanes:handed-over'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        return $tester->getDisplay();
    }

    private function assertNothingButTheFirstRound(): void
    {
        self::assertSame([$this->firstHead], array_column($this->payloadsOf(LedgerEventKind::RoundQueued), 'head'));
        self::assertCount(1, $this->connection()->fetchFirstColumn('SELECT id FROM review_round'));
        $kinds = [LedgerEventKind::HeadRed, LedgerEventKind::RedCiSentBack, LedgerEventKind::ReworkAccepted, LedgerEventKind::ReworkHeld, LedgerEventKind::BuildStepEnded, LedgerEventKind::HeadFailed, LedgerEventKind::HeadHandedOver];
        self::assertSame(array_fill(0, count($kinds), []), array_map($this->payloadsOf(...), $kinds));
    }

    private function connection(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }
}

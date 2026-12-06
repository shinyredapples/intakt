<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedAtHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\AdmitToReviewLane\AdmitToReviewLane;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(AdmitToReviewLane::class)]
#[CoversClass(ReviewAdmission::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(LookAtQueuedHead::class)]
#[UsesClass(LookedAtHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class AdmitToReviewLaneTest extends KernelTestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about.
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string NEWER_HEAD = '2222222222222222222222222222222222222222';

    private MockClock $clock;
    private LockFactory $locks;

    public function testAFinishedHeadIsTakenBeforeAnOlderHeadPendingForThirtyMinutes(): void
    {
        $forge = $this->recorded(['alpha' => 'runs_in_progress.json', 'beta' => 'runs_green.json']);
        $this->queue('alpha');
        $this->admitWith($forge)(0);
        $this->clock->sleep(30 * 60);
        $this->queue('beta');

        $taken = $this->admitWith($forge)(1);

        self::assertSame([['beta'], '10:30:30'], [$this->projectsOf($taken), $this->queued('alpha')?->lookAgainAt->format('H:i:s')]);
    }

    public function testAHeadPendingForThirtyMinutesIsAdmitted(): void
    {
        $forge = $this->recorded(['alpha' => 'runs_in_progress.json']);
        $this->queue('alpha');
        $first = $this->admitWith($forge)(1);
        $this->clock->sleep(30 * 60);

        $taken = $this->admitWith($forge)(1);

        self::assertSame([[], ['alpha'], null], [$first, $this->projectsOf($taken), $this->queued('alpha')]);
    }

    public function testAHeadWithoutRunsIsStillNotAdmittedThirtyMinutesLater(): void
    {
        $forge = $this->recorded(['alpha' => 'runs_none.json']);
        $this->queue('alpha');
        $this->admitWith($forge)(1);
        $this->clock->sleep(30 * 60);

        $taken = $this->admitWith($forge)(1);

        $queued = $this->queued('alpha');
        self::assertSame([[], null, '10:30:30'], [$taken, $queued?->pendingSince, $queued?->lookAgainAt->format('H:i:s')]);
    }

    public function testABusyLaneLockLeavesTheChosenHeadDueForTheNextTurn(): void
    {
        $forge = $this->recorded(['alpha' => 'runs_in_progress.json', 'beta' => 'runs_in_progress.json']);
        $this->queue('alpha');
        $this->admitWith($forge)(0);
        $this->clock->sleep(30 * 60);
        $this->queue('beta');
        $held = $this->locks->createLock(AdmitToReviewLane::LANE_LOCK);
        $held->acquire();

        $busy = $this->admitWith($forge)(1);

        self::assertSame([[], '10:00:30', '10:30:30'], [$busy, $this->queued('alpha')?->lookAgainAt->format('H:i:s'), $this->queued('beta')?->lookAgainAt->format('H:i:s')]);
        $held->release();
        self::assertSame(['alpha'], $this->projectsOf($this->admitWith($forge)(1)), 'The chosen head is taken on the next turn.');
    }

    public function testAPendingHeadThatIsNotTakenGetsALookAgainTimeAndHoldsNoSlotAndNoLaneLock(): void
    {
        $this->queue('alpha');
        $lockFreeDuringTheRead = null;
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head) use (&$lockFreeDuringTheRead): CiState {
            $probe = $this->locks->createLock(AdmitToReviewLane::LANE_LOCK);
            $lockFreeDuringTheRead = $probe->acquire();
            $probe->release();

            return $this->recordedState('runs_in_progress.json');
        });

        $taken = $this->admitWith($forge)(2);

        $queued = $this->queued('alpha');
        self::assertSame([[], '10:00:30', '10:00:00', true], [$taken, $queued?->lookAgainAt->format('H:i:s'), $queued?->pendingSince?->format('H:i:s'), $lockFreeDuringTheRead]);
        self::assertSame([0, 0], [$this->rowsIn('build_slot'), $this->rowsIn('lane_task')], 'A pending head takes no build slot and starts no lane task.');
    }

    public function testAFinishedHeadTakenFirstLeavesNoSecondFreeSlotIdle(): void
    {
        $forge = $this->recorded(['alpha' => 'runs_in_progress.json', 'beta' => 'runs_green.json']);
        $this->queue('alpha');
        $this->admitWith($forge)(0);
        $this->clock->sleep(30 * 60);
        $this->queue('beta');

        $taken = $this->admitWith($forge)(2);

        self::assertSame(['beta', 'alpha'], $this->projectsOf($taken));
    }

    // The replacement lands between the look and the take, because that is the order in which a taken slot could be wasted on a head no longer queued.
    public function testAHeadReplacedBeforeItIsTakenFreesItsSlotForTheNextHead(): void
    {
        $this->queue('alpha');
        $this->queue('beta');
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head): CiState {
            if ('alpha' === $project) {
                $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::NEWER_HEAD)), $this->clock->now());
            }

            return $this->recordedState('runs_green.json');
        });

        $taken = $this->admitWith($forge)(1);

        self::assertSame([['beta'], self::NEWER_HEAD], [$this->projectsOf($taken), $this->queued('alpha')?->head]);
    }

    public function testAHeadThatReachesThirtyMinutesPendingDuringASlowReadIsAdmitted(): void
    {
        $this->queue('alpha');
        $this->admitWith($this->recorded(['alpha' => 'runs_in_progress.json']))(0);
        $this->clock->sleep(30 * 60 - 1);

        $taken = $this->admitWith($this->slowRead('runs_in_progress.json', 1))(1);

        self::assertSame(['alpha'], $this->projectsOf($taken));
    }

    public function testAWaitingHeadLooksAgainThirtySecondsAfterASlowReadEnded(): void
    {
        $this->queue('alpha');

        $taken = $this->admitWith($this->slowRead('runs_in_progress.json', 31))(1);

        self::assertSame([[], '10:01:01'], [$taken, $this->queued('alpha')?->lookAgainAt->format('H:i:s')]);
    }

    public function testAHeadNotDueYetIsNotRead(): void
    {
        $this->queue('alpha');
        $this->admitWith($this->recorded(['alpha' => 'runs_in_progress.json']))(1);
        $forge = $this->createMock(HeadChecks::class);
        $forge->expects(self::never())->method('ciStateOf');

        self::assertSame([], $this->admitWith($forge)(1));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->locks = new LockFactory(new InMemoryStore());
    }

    /**
     * @param array<string, string> $runsByProject
     */
    private function recorded(array $runsByProject): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(fn (string $project): CiState => $this->recordedState($runsByProject[$project]));

        return $forge;
    }

    private function slowRead(string $runs, int $seconds): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(function () use ($runs, $seconds): CiState {
            $this->clock->sleep($seconds);

            return $this->recordedState($runs);
        });

        return $forge;
    }

    // Replays what GitHub answered through the real mapping, so the fold sees the runs a live read would give.
    private function recordedState(string $runs): CiState
    {
        $head = new CommitId(self::HEAD);
        $answers = ['workflow_runs' => $this->fixture($runs), 'check_suites' => $this->fixture('suites_none.json')];

        return new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, $answers));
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

    private function queue(string $project): void
    {
        $this->heads()->queue(new PushedHead($project, new ChangeId('7'), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function admitWith(HeadChecks $forge): AdmitToReviewLane
    {
        return new AdmitToReviewLane(new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger()), $this->heads(), $this->clock, $this->locks);
    }

    /**
     * @param list<ReviewLaneHead> $heads
     *
     * @return list<string>
     */
    private function projectsOf(array $heads): array
    {
        return array_map(static fn (ReviewLaneHead $head): string => $head->project, $heads);
    }

    private function queued(string $project): ?ReviewLaneHead
    {
        return $this->heads()->queued($project, new ChangeId('7'));
    }

    private function rowsIn(string $table): int
    {
        $rows = $this->manager()->getConnection()->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

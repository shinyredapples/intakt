<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\ReviewAdmissionClosed;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployMark;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\IdleWaitEnd;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\ClaimedBuildHeldBack;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Contract\BuildEnd;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// The deploy's real idle wait and mark against the real handler, over one lock store and one claim; every step of the deploy runs from inside the build or between two deliveries, so the order never depends on time.
#[Group('persistence')]
#[CoversClass(BuildClaimedTaskHandler::class)]
#[CoversClass(ClaimedBuildHeldBack::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(BuildTask::class)]
#[UsesClass(ClaimRunLock::class)]
#[UsesClass(DeployIdle::class)]
#[UsesClass(DeployMark::class)]
#[UsesClass(DeployOwnership::class)]
#[UsesClass(DeployReviewAdmissionMark::class)]
#[UsesClass(FinishedClaims::class)]
#[UsesClass(IdleWaitEnd::class)]
#[UsesClass(NewestBuildStep::class)]
#[UsesClass(OwnerHoldEnd::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(ReviewAdmissionClosed::class)]
#[UsesClass(SlotClaim::class)]
final class QueuedBuildDuringADeployTest extends KernelTestCase
{
    use ScriptedBuildTask;

    private Connection $connection;

    private DeployReviewAdmissionMark $admission;

    private RecordingEndedBuilds $ended;

    private InMemoryLedger $ledger;

    public function testAQueuedBuildPickedUpAfterTheDeployClosedAdmissionStartsOnlyOnceTheDrainIsLifted(): void
    {
        $drain = $this->admission->placeTheDeploysDrain(OwnerHoldEnd::last());
        self::assertSame(IdleWaitEnd::Idle, $this->deployWaitsForIdle($drain));

        $heldBack = $this->heldBack();

        self::assertTrue($heldBack->forceRetry());
        self::assertSame('The queued build of issue 7 of project "alpha" in slot 1 does not start now and comes back later: '.ReviewAdmissionClosed::BY_A_DEPLOY, $heldBack->getMessage());
        $this->assertNothingOfTheBuildHappened();

        self::assertTrue($this->admission->liftTheDeploysDrain($drain));
        $this->handler($this->admission)($this->build());

        self::assertCount(1, $this->clonedInto);
        self::assertSame([BuildEnd::Pushed], array_column($this->ended->releases, 1));
    }

    // The deploy looks between the build's marker and its question, because that is the one moment the two could miss each other.
    public function testABuildThatTookItsMarkerBeforeTheFinalIdleReadRunsAndKeepsTheDeployWaiting(): void
    {
        $drain = $this->admission->placeTheDeploysDrain(OwnerHoldEnd::last());
        $wait = null;

        $this->handler($this->askedAfter(function () use ($drain, &$wait): void {
            $wait = $this->deployWaitsForIdle($drain);
        }))($this->build());

        self::assertSame(IdleWaitEnd::DeadlinePassed, $wait);
        self::assertCount(1, $this->clonedInto);
        self::assertSame(IdleWaitEnd::Idle, $this->deployWaitsForIdle($drain));
    }

    public function testARunningBuildLeavesTheRoundStartLockFreeAndKeepsTheDeployWaiting(): void
    {
        $drain = $this->admission->placeTheDeploysDrain(OwnerHoldEnd::last());
        $free = null;
        $wait = null;
        $this->ended->duringTheSend = function () use ($drain, &$free, &$wait): void {
            $lock = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
            $free = $lock->acquire(false);
            $lock->release();
            $wait = $this->deployWaitsForIdle($drain);
        };

        $this->handler($this->admission)($this->build());

        self::assertTrue($free);
        self::assertSame(IdleWaitEnd::DeadlinePassed, $wait);
    }

    public function testAQueuedBuildThatFindsTheRoundStartLockBusyComesBackAndStartsOnceItIsFree(): void
    {
        $deploysRead = $this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK);
        self::assertTrue($deploysRead->acquire(false));

        $this->heldBack();
        $this->assertNothingOfTheBuildHappened();

        $deploysRead->release();
        $this->handler($this->admission)($this->build());

        self::assertCount(1, $this->clonedInto);
    }

    public function testABuildClaimedBeforeAnOwnersDrainStillRuns(): void
    {
        $this->admission->placeAnOwnersDrain(new DateTimeImmutable('2026-12-15T12:00:00Z'));

        $this->handler($this->admission)($this->build());

        self::assertCount(1, $this->clonedInto);
    }

    protected function setUp(): void
    {
        $this->prepareBuildParts();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->connection = self::getContainer()->get(Connection::class);
        $this->admission = new DeployReviewAdmissionMark($this->folder.'/deploy', new OwnerHolds($this->connection, new MockClock('2026-12-15T10:00:00Z')), new DeployOwnership($this->folder.'/deploy', new MockClock()), $this->locks);
        $this->ended = new RecordingEndedBuilds();
        $this->ledger = new InMemoryLedger();
    }

    protected function tearDown(): void
    {
        $this->removeBuildParts();
        parent::tearDown();
    }

    private function deployWaitsForIdle(string $drain): IdleWaitEnd
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn([$this->claim()]);

        return new DeployIdle($claims, new ClaimRunLock($this->locks), $this->locks, $this->admission, new MockClock())->closeReviewAdmissionOnceIdle(3, $drain, static fn (): bool => false);
    }

    private function claim(): SlotClaim
    {
        $build = $this->build();

        return new SlotClaim($build->project, $build->issue, $build->slot, $build->claimedAt);
    }

    private function heldBack(): ClaimedBuildHeldBack
    {
        try {
            $this->handler($this->admission)($this->build());
        } catch (ClaimedBuildHeldBack $heldBack) {
            return $heldBack;
        }

        self::fail('The queued build was not held back.');
    }

    private function assertNothingOfTheBuildHappened(): void
    {
        self::assertSame([], $this->ledger->payloads());
        self::assertSame([], $this->clonedInto);
        self::assertSame([], $this->ended->releases);
        self::assertFalse($this->finished()->finished($this->build()));
        self::assertFalse(new ClaimRunLock($this->locks)->isRunning($this->claim()));
    }

    private function finished(): FinishedClaims
    {
        return new FinishedClaims($this->connection, new MockClock());
    }

    private function handler(DeployReviewAdmission $admission): BuildClaimedTaskHandler
    {
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn('acme/alpha');
        $claims = self::createStub(HeldClaims::class);
        // The revision Issues::task() reads, so the claim is still vouched for.
        $claims->method('standingOf')->willReturn(new DateTimeImmutable('2026-11-10T10:00:00Z'));

        return new BuildClaimedTaskHandler($this->buildTask($this->ledger), $repositories, ['alpha' => 'intakt-job/alpha:review'], $this->folder.'/builds', $this->locks, new NullLogger(), $claims, $this->finished(), new NewestBuildStep($this->ledger), new ClaimRunLock($this->locks), $this->ended, $admission);
    }

    private function build(): BuildClaimedTask
    {
        return new BuildClaimedTask('alpha', 7, 1, new DateTimeImmutable('2026-12-15T09:00:00Z'));
    }

    /**
     * @param Closure(): void $first
     */
    private function askedAfter(Closure $first): DeployReviewAdmission
    {
        return new readonly class($first, $this->admission) implements DeployReviewAdmission {
            /**
             * @param Closure(): void $first
             */
            public function __construct(private Closure $first, private DeployReviewAdmission $admission)
            {
            }

            public function closedByADeploy(): bool
            {
                return $this->admission->closedByADeploy();
            }

            public function startWhileOpen(Closure $start): mixed
            {
                ($this->first)();

                return $this->admission->startWhileOpen($start);
            }

            public function startUnderAHeldRoundStartLock(Closure $start): mixed
            {
                return $this->admission->startUnderAHeldRoundStartLock($start);
            }
        };
    }
}

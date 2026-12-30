<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReleaseBuildSlot;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\SlotHeldClaims;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\QueuedSlotRelease;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Core\Build\UseCase\BuildTask\ScriptedBuildTask;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightChecks;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\NoHolds;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// Task 7 of alpha on build slot 1, claimed by the real fill and released by the end of the real build, so a test of what follows a build starts from a slot that a task held.
trait BuildOnASlot
{
    use ScriptedBuildTask;

    private function claimTheSlot(QueuedBuilds $queue): BuildClaimedTask
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $source = $this->sourceOfTaskSeven();

        new FillBuildSlotHandler($source, new BuildSlots($manager->getConnection()), new LaneTasks($manager), new BuildStarts($manager), $manager, self::getContainer()->get('state_machine.lane_task'), 1, ['alpha' => 100], new MockClock('2026-12-20T08:00:00Z'), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, new NullLogger()), HeadsInFlightChecks::off($source, ['alpha' => 100]), $queue, new RolledBackClaim(self::getContainer()->get(ManagerRegistry::class)), NoHolds::forBuilds())(new FillBuildSlot('alpha', 1));
        self::assertCount(1, $queue->messages);

        return $queue->messages[0];
    }

    private function endTheBuild(BuildClaimedTask $build, QueuedBuilds $queue): void
    {
        $this->prepareBuildParts();

        try {
            $this->claimedTaskHandler($queue)($build);
        } finally {
            $this->removeBuildParts();
        }

        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $release = array_shift($queue->releases);
        self::assertInstanceOf(ReleaseBuildSlot::class, $release);
        new ReleaseBuildSlotHandler(new BuildSlots($manager->getConnection()), new LaneTasks($manager), $manager, self::getContainer()->get('state_machine.lane_task'), $queue, ['alpha' => 100])($release);
    }

    private function sourceOfTaskSeven(): WorkSource
    {
        $source = self::createStub(WorkSource::class);
        $source->method('nextWork')->willReturn(WorkPick::picked(new Task(7, 'Task 7', null, null)));
        // The revision Issues::task() reads, so the build handler finds the claim still vouched for.
        $source->method('stillLists')->willReturn(new DateTimeImmutable('2026-11-10T10:00:00Z'));

        return $source;
    }

    private function claimedTaskHandler(QueuedBuilds $queue): BuildClaimedTaskHandler
    {
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn('acme/alpha');
        $ledger = new InMemoryLedger();

        return new BuildClaimedTaskHandler($this->buildTask($ledger), $repositories, ['alpha' => 'intakt-job/alpha:review'], $this->folder.'/builds', $this->locks, new NullLogger(), new SlotHeldClaims(new BuildSlots($connection), $this->sourceOfTaskSeven()), new FinishedClaims($connection, new MockClock('2026-12-20T09:00:00Z')), new NewestBuildStep($ledger), new ClaimRunLock($this->locks), new QueuedSlotRelease($queue), new DeployAdmission());
    }
}

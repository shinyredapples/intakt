<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProjectTurnNotKept;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProjectTurns;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

#[CoversClass(ProjectTurns::class)]
#[CoversClass(ProjectTurnNotKept::class)]
#[UsesClass(WatchedProjects::class)]
#[UsesClass(WatchPullRequests::class)]
final class ProjectTurnsTest extends TestCase
{
    private ArrayAdapter $checkpoints;

    public function testEveryProjectHasItsTurnBeforeTheFirstOneIsLookedAtAgain(): void
    {
        self::assertSame(['alpha', 'beta', 'gamma', 'alpha'], $this->turnsIn($this->turnsOf('alpha', 'beta', 'gamma'), 4));
    }

    public function testANewProcessGoesOnWithTheProjectAfterTheLastOne(): void
    {
        $this->turnsIn($this->turnsOf('alpha', 'beta', 'gamma'), 1);

        self::assertSame(['beta', 'gamma', 'alpha'], $this->turnsIn($this->turnsOf('alpha', 'beta', 'gamma'), 3));
    }

    public function testTheTurnsStartWithTheFirstProjectWhenTheLastOneIsNoLongerWatched(): void
    {
        $this->turnsIn($this->turnsOf('alpha', 'beta', 'gamma'), 2);

        self::assertSame(['alpha', 'gamma'], $this->turnsIn($this->turnsOf('alpha', 'gamma'), 2));
    }

    public function testTheOnlyProjectHasEveryTurn(): void
    {
        self::assertSame(['alpha', 'alpha'], $this->turnsIn($this->turnsOf('alpha'), 2));
    }

    public function testAnInstallThatWatchesNoProjectHasNoTurn(): void
    {
        self::assertSame([], $this->turnsOf()->next());
    }

    public function testATurnThePoolRefusesToKeepIsAFailureThatNamesTheProjectInsteadOfALook(): void
    {
        $this->turnsIn($this->turnsOf('alpha', 'beta', 'gamma'), 1);
        $refusing = self::createStub(CacheItemPoolInterface::class);
        $refusing->method('getItem')->willReturnCallback($this->checkpoints->getItem(...));
        $refusing->method('save')->willReturn(false);

        $this->expectException(ProjectTurnNotKept::class);
        $this->expectExceptionMessageIsOrContains('The turn of the watched project "beta" cannot be kept');

        $this->turnsOver($refusing, 'alpha', 'beta', 'gamma')->next();
    }

    protected function setUp(): void
    {
        $this->checkpoints = new ArrayAdapter();
    }

    private function turnsOf(string ...$names): ProjectTurns
    {
        return $this->turnsOver($this->checkpoints, ...$names);
    }

    private function turnsOver(CacheItemPoolInterface $checkpoints, string ...$names): ProjectTurns
    {
        return new ProjectTurns(new WatchedProjects(array_fill_keys($names, ['repository' => 'repo', 'base' => 'main', 'task' => 'Review it.']), new RecordedTitle(), new TrustedAuthors()), $checkpoints);
    }

    /**
     * @return list<string>
     */
    private function turnsIn(ProjectTurns $turns, int $count): array
    {
        $projects = [];

        for ($turn = 0; $turn < $count; ++$turn) {
            foreach ($turns->next() as $look) {
                $projects[] = $look->project;
            }
        }

        return $projects;
    }
}

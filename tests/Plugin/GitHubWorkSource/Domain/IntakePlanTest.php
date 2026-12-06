<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Domain;

use Intakt\Plugin\GitHubWorkSource\Domain\HeldIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemReading;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntakePlan::class)]
#[UsesClass(HeldIssue::class)]
#[UsesClass(QueuedIssue::class)]
#[UsesClass(ItemReading::class)]
final class IntakePlanTest extends TestCase
{
    public function testAWaitOnATrustedPullRequestTheListingDidNotShowStandsForTheTaskItCloses(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3]);

        self::assertSame([1], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [3, 4]], 'closedBy' => [3 => [1], 4 => [1]]]));
    }

    public function testAWaitOnANumberThatIsNoPullRequestStandsForThatNumber(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3]);

        self::assertSame([5], $plan->tasksAWaitStandsFor(2, 5, ['of' => [1 => [3]], 'closedBy' => [3 => [1]]]));
    }

    public function testAWaitOnTheWaitingTasksOwnPullRequestTheListingDidNotShowIsNoWait(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3]);

        self::assertSame([], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [4], 2 => [4]], 'closedBy' => [4 => [1, 2]]]));
    }

    public function testAWaitOnAPullRequestOnlyOnTheWaitingTasksBranchStandsForTheOtherTaskItCloses(): void
    {
        $plan = new IntakePlan([], [], [], [], [4], [1 => [4]], [1, 2, 4]);

        self::assertSame([1], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [4], 2 => [4]], 'closedBy' => [4 => [1]]]));
    }

    public function testAnOpenTaskWithoutTheLabelIsParkedAndNeitherAReadyNorAHeldTaskNorAPullRequestIs(): void
    {
        $plan = new IntakePlan([$this->task(1)], [new HeldIssue($this->task(2), 'waits for #1')], [], [], [5], [], [1, 2, 3, 5]);

        self::assertSame([3], $plan->parkedTasks());
    }

    private function task(int $number): QueuedIssue
    {
        return new QueuedIssue(new ItemReading(Issues::task($number), [], [], []));
    }
}

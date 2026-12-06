<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Domain;

use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IntakePlan::class)]
final class IntakePlanTest extends TestCase
{
    public function testAWaitOnATrustedPullRequestTheListingDidNotShowStandsForTheTaskItCloses(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3], [], 'intakt');

        self::assertSame([1], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [3, 4]], 'closedBy' => [3 => [1], 4 => [1]]]));
    }

    public function testAWaitOnANumberThatIsNoPullRequestStandsForThatNumber(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3], [], 'intakt');

        self::assertSame([5], $plan->tasksAWaitStandsFor(2, 5, ['of' => [1 => [3]], 'closedBy' => [3 => [1]]]));
    }

    public function testAWaitOnTheWaitingTasksOwnPullRequestTheListingDidNotShowIsNoWait(): void
    {
        $plan = new IntakePlan([], [], [], [], [3], [1 => [3]], [1, 2, 3], [], 'intakt');

        self::assertSame([], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [4], 2 => [4]], 'closedBy' => [4 => [1, 2]]]));
    }

    public function testAWaitOnAPullRequestOnlyOnTheWaitingTasksBranchStandsForTheOtherTaskItCloses(): void
    {
        $plan = new IntakePlan([], [], [], [], [4], [1 => [4]], [1, 2, 4], [], 'intakt');

        self::assertSame([1], $plan->tasksAWaitStandsFor(2, 4, ['of' => [1 => [4], 2 => [4]], 'closedBy' => [4 => [1]]]));
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\BuildsOnExpiringRoom;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildsOnExpiringRoom::class)]
final class BuildsOnExpiringRoomTest extends TestCase
{
    public function testThePoolCountsTheBuildsOfEveryProject(): void
    {
        self::assertSame(3, new BuildsOnExpiringRoom(['alpha' => 2, 'beta' => 1])->inThePool());
    }

    public function testNoBuildOnTheRoomLeavesThePoolEmpty(): void
    {
        self::assertSame(0, new BuildsOnExpiringRoom()->inThePool());
    }

    public function testAProjectRunsOneOnlyWhenItHasABuildOnTheRoom(): void
    {
        $running = new BuildsOnExpiringRoom(['alpha' => 1, 'beta' => 0]);

        self::assertSame([true, false, false], [$running->runOneOf('alpha'), $running->runOneOf('beta'), $running->runOneOf('gamma')]);
    }
}

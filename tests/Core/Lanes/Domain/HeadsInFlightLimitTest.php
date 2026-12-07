<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\HeadsInFlightCountMustNotBeNegative;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimit;
use Intakt\Core\Lanes\Domain\HeadsInFlightLimitMustNotBeNegative;
use Intakt\Core\Lanes\Domain\ReviewCap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HeadsInFlightLimit::class)]
#[CoversClass(HeadsInFlightLimitMustNotBeNegative::class)]
#[CoversClass(HeadsInFlightCountMustNotBeNegative::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewCap::class)]
final class HeadsInFlightLimitTest extends TestCase
{
    public function testTheLimitHoldsABuilderWhenHeadsWaitingForCiOrLandingFillItBelowTheReviewCap(): void
    {
        $cap = new ReviewCap(2);
        $limit = new HeadsInFlightLimit(4);
        $headsInFlight = [HeadWait::ForCi, HeadWait::ForCi, HeadWait::ForLanding, HeadWait::InReview];

        self::assertTrue($cap->admitsABuildBeside($headsInFlight));
        self::assertFalse($limit->admitsABuildBeside(count($headsInFlight)));
    }

    public function testHeadsWithNoWaitCaseStillFillTheLimit(): void
    {
        $limit = new HeadsInFlightLimit(2);

        self::assertFalse($limit->admitsABuildBeside(2));
    }

    public function testABuilderMayStartWhileFewerHeadsThanTheLimitAreInFlight(): void
    {
        $limit = new HeadsInFlightLimit(3);

        self::assertTrue($limit->admitsABuildBeside(2));
    }

    public function testABuilderMayStartWhenNoHeadIsInFlight(): void
    {
        $limit = new HeadsInFlightLimit(1);

        self::assertTrue($limit->admitsABuildBeside(0));
    }

    public function testALimitOfZeroAdmitsABuildAtAnyCountOfHeads(): void
    {
        $limit = new HeadsInFlightLimit(0);

        self::assertTrue($limit->isOff());
        self::assertTrue($limit->admitsABuildBeside(0));
        self::assertTrue($limit->admitsABuildBeside(PHP_INT_MAX));
    }

    public function testALimitOfOneHeadIsOn(): void
    {
        $limit = new HeadsInFlightLimit(1);

        self::assertFalse($limit->isOff());
        self::assertFalse($limit->admitsABuildBeside(1));
    }

    public function testANegativeLimitIsRefused(): void
    {
        try {
            new HeadsInFlightLimit(-1);
        } catch (HeadsInFlightLimitMustNotBeNegative $refused) {
            self::assertSame('The limit on heads in flight must be 0 (off) or more, -1 given.', $refused->getMessage());

            return;
        }

        self::fail('A negative limit was accepted.');
    }

    public function testANegativeCountOfHeadsInFlightIsRefused(): void
    {
        $this->expectException(HeadsInFlightCountMustNotBeNegative::class);

        new HeadsInFlightLimit(2)->admitsABuildBeside(-1);
    }

    public function testExpiringRoomAboveOneTypicalBuildLiftsTheLimitWithNoBuildPastIt(): void
    {
        self::assertTrue(new HeadsInFlightLimit(2)->isLiftedBy(1.01, 2, 0));
    }

    public function testExpiringRoomOfExactlyOneTypicalBuildLeavesTheLimitInPlace(): void
    {
        self::assertFalse(new HeadsInFlightLimit(2)->isLiftedBy(1.0, 2, 0));
    }

    public function testAnUnknownExpiringRoomLeavesTheLimitInPlace(): void
    {
        self::assertFalse(new HeadsInFlightLimit(2)->isLiftedBy(null, 2, 0));
    }

    public function testEachPullRequestOpenPastTheLimitAsksOneMoreTypicalBuildOfRoom(): void
    {
        $limit = new HeadsInFlightLimit(2);

        self::assertSame([false, true], [$limit->isLiftedBy(2.0, 3, 0), $limit->isLiftedBy(2.01, 3, 0)]);
    }

    public function testEachRunningFreshBuildAtTheLimitAsksOneMoreTypicalBuildOfRoom(): void
    {
        $limit = new HeadsInFlightLimit(2);

        self::assertSame([false, true], [$limit->isLiftedBy(3.0, 2, 2), $limit->isLiftedBy(3.01, 2, 2)]);
    }

    public function testANegativeCountOfRunningFreshBuildsIsRefused(): void
    {
        $this->expectException(HeadsInFlightCountMustNotBeNegative::class);

        new HeadsInFlightLimit(2)->isLiftedBy(5.0, 2, -1);
    }

    public function testANegativeCountOfOpenPullRequestsIsRefusedWhenAskingForTheLift(): void
    {
        $this->expectException(HeadsInFlightCountMustNotBeNegative::class);

        new HeadsInFlightLimit(2)->isLiftedBy(5.0, -1, 0);
    }
}

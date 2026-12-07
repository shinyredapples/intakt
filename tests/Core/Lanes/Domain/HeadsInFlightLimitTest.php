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
        self::assertTrue(HeadsInFlightLimit::isLiftedBy(1.01, 0));
    }

    public function testExpiringRoomOfExactlyOneTypicalBuildLeavesTheLimitInPlace(): void
    {
        self::assertFalse(HeadsInFlightLimit::isLiftedBy(1.0, 0));
    }

    public function testAnUnknownExpiringRoomLeavesTheLimitInPlace(): void
    {
        self::assertFalse(HeadsInFlightLimit::isLiftedBy(null, 0));
    }

    public function testEachFreshBuildStartedPastALimitAsksOneMoreTypicalBuildOfRoom(): void
    {
        self::assertSame([false, true], [HeadsInFlightLimit::isLiftedBy(3.0, 2), HeadsInFlightLimit::isLiftedBy(3.01, 2)]);
    }

    // Three pull requests a person opened past a limit of two spend none of the room, because only builds started past the limit draw on it.
    public function testOpenPullRequestsPastTheLimitAskNoTypicalBuildOfRoom(): void
    {
        self::assertTrue(HeadsInFlightLimit::isLiftedBy(1.5, 0));
    }

    public function testANegativeCountOfBuildsStartedPastALimitIsRefused(): void
    {
        $this->expectException(HeadsInFlightCountMustNotBeNegative::class);

        HeadsInFlightLimit::isLiftedBy(5.0, -1);
    }
}

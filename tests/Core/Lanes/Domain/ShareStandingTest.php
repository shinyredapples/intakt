<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\ShareStanding;
use Intakt\Core\Lanes\Domain\WeeklyStarts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShareStanding::class)]
#[UsesClass(WeeklyStarts::class)]
final class ShareStandingTest extends TestCase
{
    public function testTheProjectFurthestBehindItsShareComesFirst(): void
    {
        $standing = ShareStanding::of(['alpha' => 60, 'beta' => 40], new WeeklyStarts(['alpha' => 3, 'beta' => 1]), ['alpha', 'beta']);

        self::assertSame(['beta', 'alpha'], $standing->order());
    }

    public function testALargerShareKeepsItsProjectAheadWithMoreStarts(): void
    {
        $standing = ShareStanding::of(['alpha' => 60, 'beta' => 20], new WeeklyStarts(['alpha' => 2, 'beta' => 1]), ['beta', 'alpha']);

        self::assertSame(['alpha', 'beta'], $standing->order());
    }

    // Forced order: each step records one start, as a claim would, and reads the standing again.
    public function testEachRecordedStartHandsTheFirstPlaceToTheOtherProjectWithAnEqualShare(): void
    {
        $shares = ['alpha' => 50, 'beta' => 50];
        $both = ['alpha', 'beta'];

        $before = ShareStanding::of($shares, new WeeklyStarts([]), $both)->order();
        $afterAlpha = ShareStanding::of($shares, new WeeklyStarts(['alpha' => 1]), $both)->order();
        $afterBeta = ShareStanding::of($shares, new WeeklyStarts(['alpha' => 1, 'beta' => 1]), $both)->order();

        self::assertSame([['alpha', 'beta'], ['beta', 'alpha'], ['alpha', 'beta']], [$before, $afterAlpha, $afterBeta]);
    }

    public function testAtEqualStandingTheLargerShareComesFirst(): void
    {
        $standing = ShareStanding::of(['alpha' => 20, 'beta' => 80], new WeeklyStarts([]), ['alpha', 'beta']);

        self::assertSame(['beta', 'alpha'], $standing->order());
    }

    public function testAProjectWithNothingToBuildLeavesItsShareToTheOther(): void
    {
        $standing = ShareStanding::of(['alpha' => 90, 'beta' => 10], new WeeklyStarts(['beta' => 5]), ['beta']);

        self::assertSame(['beta'], $standing->order());
    }

    public function testAProjectWithAShareOfZeroIsNeverInTheOrder(): void
    {
        $standing = ShareStanding::of(['alpha' => 0, 'beta' => 10], new WeeklyStarts(['beta' => 5]), ['alpha', 'beta']);

        self::assertSame(['beta'], $standing->order());
    }

    public function testAProjectWithoutAConfiguredShareIsNeverInTheOrder(): void
    {
        $standing = ShareStanding::of(['beta' => 10], new WeeklyStarts([]), ['gamma', 'beta']);

        self::assertSame(['beta'], $standing->order());
    }

    public function testAProjectNamedWithDigitsTakesItsPlaceByItsName(): void
    {
        $standing = ShareStanding::of([7 => 50, 'beta' => 50], new WeeklyStarts(['beta' => 1]), ['beta', '7']);

        self::assertSame(['7', 'beta'], $standing->order());
        self::assertSame(1, $standing->positionOf('beta'));
    }

    public function testProjectNamesThatDifferOnlyByCaseStandApart(): void
    {
        $standing = ShareStanding::of(['Alpha' => 50, 'alpha' => 50], new WeeklyStarts(['Alpha' => 1]), ['Alpha', 'alpha']);

        self::assertSame(['alpha', 'Alpha'], $standing->order());
    }

    public function testAProjectListedTwiceWithWorkTakesOnePlace(): void
    {
        $standing = ShareStanding::of(['alpha' => 50], new WeeklyStarts([]), ['alpha', 'alpha']);

        self::assertSame(['alpha'], $standing->order());
    }

    public function testThePositionOfAProjectIsItsPlaceInTheOrderCountedFromZero(): void
    {
        $standing = ShareStanding::of(['alpha' => 50, 'beta' => 50], new WeeklyStarts(['alpha' => 1]), ['alpha', 'beta']);

        self::assertSame([0, 1], [$standing->positionOf('beta'), $standing->positionOf('alpha')]);
    }

    public function testANameMissingFromTheOrderCountsAsPositionZero(): void
    {
        $standing = ShareStanding::of(['alpha' => 50, 'beta' => 50], new WeeklyStarts(['alpha' => 1]), ['alpha', 'beta']);

        self::assertSame(0, $standing->positionOf('gamma'));
    }
}

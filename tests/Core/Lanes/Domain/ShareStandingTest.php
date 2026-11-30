<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\ShareStanding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShareStanding::class)]
final class ShareStandingTest extends TestCase
{
    public function testTheProjectWithTheFewestStartsPerPercentOfShareComesFirst(): void
    {
        $standing = new ShareStanding(['alpha' => 30, 'beta' => 70], ['alpha' => 2, 'beta' => 3]);

        self::assertSame(['beta', 'alpha'], $standing->order());
    }

    public function testTiesInStandingGoByProjectName(): void
    {
        $standing = new ShareStanding(['gamma' => 50, 'alpha' => 25, 'beta' => 50], ['gamma' => 2, 'alpha' => 1, 'beta' => 2]);

        self::assertSame(['alpha', 'beta', 'gamma'], $standing->order());
    }

    public function testNumericProjectNamesTieByTheirBytesNotTheirValue(): void
    {
        $standing = new ShareStanding(['9' => 50, '10' => 50], []);

        self::assertSame(['10', '9'], $standing->order());
    }

    public function testAProjectAtShareZeroIsNeverInTheOrder(): void
    {
        $standing = new ShareStanding(['alpha' => 0, 'beta' => 1], ['beta' => 40]);

        self::assertSame(['beta'], $standing->order());
    }

    public function testAProjectWithoutStartsComesBeforeOneWithStartsWhateverTheShares(): void
    {
        $standing = new ShareStanding(['alpha' => 100, 'beta' => 1], ['alpha' => 1]);

        self::assertSame(['beta', 'alpha'], $standing->order());
    }

    public function testFromAProjectLeavesOutTheProjectsRankedBeforeIt(): void
    {
        $standing = new ShareStanding(['alpha' => 50, 'beta' => 50, 'gamma' => 50], ['alpha' => 0, 'beta' => 1, 'gamma' => 2]);

        self::assertSame(['beta', 'gamma'], $standing->from('beta')->order());
    }

    public function testFromAProjectMissingFromTheOrderKeepsEveryRivalAndPutsItNowhereFirst(): void
    {
        $rivals = new ShareStanding(['alpha' => 50, 'beta' => 50, 'gamma' => 0], ['alpha' => 1])->from('gamma');

        self::assertSame(['beta', 'alpha'], $rivals->order());
        self::assertFalse($rivals->putsFirst('gamma'));
    }

    public function testAProjectStaysFirstWhenOnlyAProjectRankedBeforeItStartedMeanwhile(): void
    {
        $rivals = new ShareStanding(['alpha' => 50, 'beta' => 50, 'gamma' => 50], [])->from('beta');

        self::assertTrue($rivals->withStarts(['alpha' => 5])->putsFirst('beta'));
    }

    public function testAProjectIsNoLongerFirstOnceARivalFallsFurtherBehind(): void
    {
        $rivals = new ShareStanding(['alpha' => 50, 'beta' => 50], [])->from('alpha');

        self::assertFalse($rivals->withStarts(['alpha' => 1])->putsFirst('alpha'));
    }
}

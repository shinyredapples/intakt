<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\ExpiringRoomLift;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExpiringRoomLift::class)]
final class ExpiringRoomLiftTest extends TestCase
{
    public function testRoomAboveOneTypicalBuildAdmitsTheFirstFreshBuildPastTheLimit(): void
    {
        self::assertTrue(new ExpiringRoomLift(1.5)->admitsAFreshBuildBeside(0));
    }

    public function testRoomOfExactlyOneTypicalBuildAdmitsNoFreshBuildPastTheLimit(): void
    {
        self::assertFalse(new ExpiringRoomLift(1.0)->admitsAFreshBuildBeside(0));
    }

    public function testEachRunningFreshBuildPastTheLimitTakesOneTypicalBuildOfTheRoom(): void
    {
        self::assertSame([false, true], [new ExpiringRoomLift(2.0)->admitsAFreshBuildBeside(1), new ExpiringRoomLift(2.01)->admitsAFreshBuildBeside(1)]);
    }

    public function testAnUnknownRoomNeverAdmitsAFreshBuildPastTheLimit(): void
    {
        self::assertFalse(new ExpiringRoomLift(null)->admitsAFreshBuildBeside(0));
    }

    public function testARoomThatIsNotANumberAdmitsNoFreshBuildPastTheLimit(): void
    {
        self::assertFalse(new ExpiringRoomLift(NAN)->admitsAFreshBuildBeside(0));
    }
}

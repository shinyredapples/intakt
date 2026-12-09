<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Domain\OwnerHoldEndRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(OwnerHoldEnd::class)]
#[UsesClass(OwnerHoldEndRefused::class)]
final class OwnerHoldEndTest extends TestCase
{
    public function testAnEndInsideTheCurrentSecondIsRefusedBecauseStorageKeepsWholeSeconds(): void
    {
        $ends = new OwnerHoldEnd(new MockClock('2026-12-09 07:00:00.100000 UTC'));

        $this->expectException(OwnerHoldEndRefused::class);

        $ends->read(SharedHold::Drain, '2026-12-09T07:00:00.900000Z');
    }

    public function testAnEndAheadIsKeptToTheWholeSecond(): void
    {
        $ends = new OwnerHoldEnd(new MockClock('2026-12-09 07:00:00.100000 UTC'));

        self::assertSame('2026-12-09 07:00:01.000000', $ends->read(SharedHold::Drain, '2026-12-09T07:00:01.900000Z')->format('Y-m-d H:i:s.u'));
    }
}

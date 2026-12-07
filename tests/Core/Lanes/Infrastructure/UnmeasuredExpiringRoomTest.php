<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Intakt\Core\Lanes\Infrastructure\UnmeasuredExpiringRoom;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(UnmeasuredExpiringRoom::class)]
final class UnmeasuredExpiringRoomTest extends KernelTestCase
{
    public function testTheContainerAnswersThatThePoolsExpiringRoomIsNotKnown(): void
    {
        $room = self::getContainer()->get(ExpiringRoom::class);

        self::assertInstanceOf(UnmeasuredExpiringRoom::class, $room);
        self::assertNull($room->typicalBuilds());
    }
}

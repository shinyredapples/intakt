<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\ExpiringRoom;
use Intakt\Core\Budget\Infrastructure\UnmeasuredExpiringRoom;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(UnmeasuredExpiringRoom::class)]
final class UnmeasuredExpiringRoomTest extends KernelTestCase
{
    public function testThePoolsExpiringRoomIsUnknownWhileNoBuildsShareOfTheWeekIsMeasured(): void
    {
        self::assertNull(new UnmeasuredExpiringRoom()->inTypicalBuilds());
    }

    public function testTheInstallAnswersForExpiringRoomWithTheUnmeasuredRoom(): void
    {
        self::assertInstanceOf(UnmeasuredExpiringRoom::class, self::getContainer()->get(ExpiringRoom::class));
    }
}

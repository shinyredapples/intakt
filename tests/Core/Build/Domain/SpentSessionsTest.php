<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\Domain\UsageReading;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionUsage::class)]
#[CoversClass(TaskSoFar::class)]
#[UsesClass(BuildUsage::class)]
final class SpentSessionsTest extends TestCase
{
    public function testTheUsageOfTwoSessionsIsTheSumOfEachCount(): void
    {
        $sum = SessionUsage::read(new BuildUsage(1, 2, 3, 4))->plus(SessionUsage::read(new BuildUsage(10, 20, 30, 40)));

        self::assertEquals(SessionUsage::read(new BuildUsage(11, 22, 33, 44)), $sum);
    }

    public function testASumWithASessionNobodyCouldReadIsUnknownWhicheverSessionItWas(): void
    {
        $read = SessionUsage::read(new BuildUsage(1, 2, 3, 4));
        $unread = SessionUsage::withoutUsage(UsageReading::TooLarge);

        self::assertSame([$unread, $unread], [$read->plus($unread), $unread->plus($read)]);
    }

    public function testASumNoSessionCouldSpendIsUnknown(): void
    {
        $most = SessionUsage::read(new BuildUsage(BuildUsage::MOST, 0, 0, 0));

        self::assertSame(UsageReading::ReaderFailed, $most->plus(SessionUsage::read(new BuildUsage(1, 0, 0, 0)))->reading);
    }

    public function testTheTaskSoFarGrowsByASessionAndItsTokensStopAtTheLargestInteger(): void
    {
        self::assertEquals(new TaskSoFar(70, 500), new TaskSoFar(60, 400)->plus(10, 100));
        self::assertSame(PHP_INT_MAX, new TaskSoFar(0, PHP_INT_MAX - 1)->plus(0, 2)->tokens);
    }
}

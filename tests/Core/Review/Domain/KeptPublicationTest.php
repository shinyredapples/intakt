<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use DateTimeImmutable;
use Intakt\Core\Review\Domain\KeptPublication;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeptPublication::class)]
final class KeptPublicationTest extends TestCase
{
    public function testAStatusTakenWithTheLatestPublicationCounts(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertSame(HeadStatus::Success, new KeptPublication($at, HeadStatus::Success, $at)->status());
    }

    public function testAStatusTakenInTheSameSecondCounts(): void
    {
        self::assertSame(HeadStatus::Success, new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:00.900'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00.100'))->status());
    }

    public function testAStatusAnOlderReleasePublishedOverInALaterSecondDoesNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:01'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    public function testAPublicationWithoutAKeptStatusHasNone(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    public function testAnUnpublishedRoundHasNoStatus(): void
    {
        self::assertNull(new KeptPublication()->status());
    }

    public function testAMarkedRoundKeepsItsWithdrawal(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertSame(HeadStatus::Failure, new KeptPublication($at, HeadStatus::Failure, $at)->statusOfAMarkedRound());
    }

    public function testAnApprovalKeptBeforeTheMarkDoesNotCountOnAMarkedRound(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertNull(new KeptPublication($at, HeadStatus::Success, $at)->statusOfAMarkedRound());
    }

    public function testAnOwnerAskKeptBeforeTheMarkDoesNotCountOnAMarkedRound(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertNull(new KeptPublication($at, HeadStatus::Pending, $at)->statusOfAMarkedRound());
    }

    public function testAWithdrawalAnOlderReleasePublishedOverDoesNotCountOnAMarkedRound(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:01'), HeadStatus::Failure, new DateTimeImmutable('2026-12-12 10:00:00'))->statusOfAMarkedRound());
    }
}

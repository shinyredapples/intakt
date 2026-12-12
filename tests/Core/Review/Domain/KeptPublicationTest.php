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
    private const string MARK = '1970-01-01 00:00:00';

    public function testAStatusTakenWithTheLatestPublicationCounts(): void
    {
        self::assertSame(HeadStatus::Success, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success)->status());
    }

    public function testAKeptPublicationTellsTheTimeItWasTaken(): void
    {
        self::assertEquals(new DateTimeImmutable('2026-12-12 10:00:00'), KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success)->at());
    }

    public function testAStatusReadBackFromTheColumnsCounts(): void
    {
        self::assertSame(HeadStatus::Success, new KeptPublication(new DateTimeImmutable(self::MARK), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    // Equal seconds, because the release before writes only published_at, at its current second, when it publishes the kept round again in the second this release took the status.
    public function testAStatusAnOlderReleasePublishedOverInTheSameSecondDoesNotCount(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertNull(new KeptPublication($at, HeadStatus::Success, $at)->status());
    }

    // One second before the status time, because a worker of the release before whose clock is a second behind writes that.
    public function testAStatusAnOlderReleaseWithAClockBehindPublishedOverDoesNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 09:59:59'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    public function testAStatusAnOlderReleasePublishedOverInALaterSecondDoesNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:01'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    public function testAPublicationAnOlderReleaseMadeTellsItsOwnTime(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:05');

        self::assertSame($at, new KeptPublication($at, HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->at());
    }

    public function testAPublicationWithoutAKeptStatusHasNone(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:00'))->status());
    }

    public function testTheMarkerWithoutAStatusTimeHasNoStatus(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable(self::MARK), HeadStatus::Success)->status());
    }

    public function testAnUnpublishedRoundHasNoStatus(): void
    {
        self::assertNull(new KeptPublication()->status());
    }

    public function testAMarkedRoundKeepsItsWithdrawal(): void
    {
        self::assertSame(HeadStatus::Failure, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Failure)->statusOfAMarkedRound());
    }

    public function testAnApprovalKeptBeforeTheMarkDoesNotCountOnAMarkedRound(): void
    {
        self::assertNull(KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success)->statusOfAMarkedRound());
    }

    public function testAnOwnerAskKeptBeforeTheMarkDoesNotCountOnAMarkedRound(): void
    {
        self::assertNull(KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Pending)->statusOfAMarkedRound());
    }

    public function testAWithdrawalAnOlderReleasePublishedOverDoesNotCountOnAMarkedRound(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertNull(new KeptPublication($at, HeadStatus::Failure, $at)->statusOfAMarkedRound());
    }
}

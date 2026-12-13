<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use DateTimeImmutable;
use Intakt\Core\Review\Domain\KeptPublication;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeptPublication::class)]
final class KeptPublicationTest extends TestCase
{
    public function testAStatusTakenWithTheLatestPublicationCounts(): void
    {
        self::assertSame(HeadStatus::Success, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success, OwnerFindings::None)->status());
    }

    public function testAKeptPublicationTellsTheTimeItWasTaken(): void
    {
        self::assertEquals(new DateTimeImmutable('2026-12-12 10:00:00'), KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success, OwnerFindings::None)->at());
    }

    public function testAStatusReadBackFromTheColumnsCounts(): void
    {
        self::assertSame(HeadStatus::Success, new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->status());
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
        self::assertNull(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success)->status());
    }

    public function testAnUnpublishedRoundHasNoStatus(): void
    {
        self::assertNull(new KeptPublication()->status());
    }

    public function testATakenPublicationKeepsItsOwnerAsk(): void
    {
        self::assertSame(HeadStatus::Pending, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Pending, OwnerFindings::None)->status());
    }

    public function testATakenRequestForChangesKeepsTheOwnerFindingsItLeavesOpen(): void
    {
        self::assertSame(OwnerFindings::Open, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Failure, OwnerFindings::Open)->ownerFindings());
    }

    public function testOwnerFindingsOfAPublicationAnOlderReleasePublishedOverAreNone(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');

        self::assertSame(OwnerFindings::None, new KeptPublication($at, HeadStatus::Failure, $at, OwnerFindings::Open)->ownerFindings());
    }

    // Unknown rather than none, because the forge already shows the owner findings of such a publication, so the reader decides them from the act list.
    public function testAKeptPublicationStoredBeforeOwnerFindingsWereKeptLeavesThemUnknown(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Failure, new DateTimeImmutable('2026-12-12 10:00:00'))->ownerFindings());
    }
}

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

    public function testATakenPublicationKeepsItsOpenOwnerFindings(): void
    {
        self::assertSame(OwnerFindings::Open, KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success, OwnerFindings::Open)->ownerFindings());
    }

    public function testAPublicationWrittenBeforeTheOwnerFindingsColumnHasUnknownOwnerFindings(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->ownerFindings());
    }

    public function testOwnerFindingsAnOlderReleasePublishedOverDoNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:01'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'), OwnerFindings::Open, new DateTimeImmutable('2026-12-12 10:00:00'))->ownerFindings());
    }

    // The marker and a later status time, because the release before writes both when the forge takes its withdrawal after a rollback.
    public function testOwnerFindingsAnOlderReleaseWithdrewOverWithTheMarkerDoNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Failure, new DateTimeImmutable('2026-12-12 10:00:01'), OwnerFindings::Open, new DateTimeImmutable('2026-12-12 10:00:00'))->ownerFindings());
    }

    public function testOwnerFindingsReadBackBesideTheirStatusTimeCount(): void
    {
        self::assertSame(OwnerFindings::Open, new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00.250000'), OwnerFindings::Open, new DateTimeImmutable('2026-12-12 10:00:00.250000'))->ownerFindings());
    }

    // Whole seconds on both, because that is how the release before this fix wrote them, and an upgrade must not hide them, since recovery fills only empty columns.
    public function testOwnerFindingsTheReleaseBeforeThisFixWroteStillCount(): void
    {
        $at = new DateTimeImmutable('2026-12-12 10:00:00');
        $publication = new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, $at, OwnerFindings::Open, $at);

        self::assertSame([OwnerFindings::Open, false], [$publication->ownerFindings(), $publication->predatesOwnerFindings()]);
    }

    // The status time of the same second without its fraction, because the release before writes whole seconds and leaves the owner-findings columns as they were.
    public function testOwnerFindingsAnOlderReleaseWithdrewOverInTheSameSecondDoNotCount(): void
    {
        self::assertNull(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Failure, new DateTimeImmutable('2026-12-12 10:00:00'), OwnerFindings::Open, new DateTimeImmutable('2026-12-12 10:00:00.000001'))->ownerFindings());
    }

    public function testAStatusTakenWithAFractionKeepsItsTime(): void
    {
        self::assertSame('2026-12-12 10:00:00.250000', KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00.25'), HeadStatus::Success, OwnerFindings::Open)->at()?->format('Y-m-d H:i:s.u'));
    }

    // Read without the microsecond a whole second is stored with, so the time reads as the clock gave it.
    public function testAStatusTimeAMicrosecondPastASecondReadsAsThatSecond(): void
    {
        self::assertSame('2026-12-12 10:00:00.000000', new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00.000001'))->at()?->format('Y-m-d H:i:s.u'));
    }

    public function testAPublicationWrittenBeforeTheOwnerFindingsColumnPredatesThem(): void
    {
        self::assertTrue(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->predatesOwnerFindings());
    }

    // A real time in published_at and no status, because that is how the release before migration Version20261212110000 kept a publication; with no kept status, recovered owner findings would never read back.
    public function testAPublicationWrittenBeforeTheStatusColumnHasNoOwnerFindingsToRecover(): void
    {
        self::assertFalse(new KeptPublication(new DateTimeImmutable('2026-12-12 10:00:00'))->predatesOwnerFindings());
    }

    public function testRecoveredOwnerFindingsReadBackBesideTheKeptStatus(): void
    {
        $recovered = new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Success, new DateTimeImmutable('2026-12-12 10:00:00'))->withOwnerFindings(OwnerFindings::Open);

        self::assertSame([HeadStatus::Success, OwnerFindings::Open, false], [$recovered->status(), $recovered->ownerFindings(), $recovered->predatesOwnerFindings()]);
    }

    public function testAnUnpublishedRoundDoesNotPredateOwnerFindings(): void
    {
        self::assertFalse(new KeptPublication()->predatesOwnerFindings());
    }

    public function testATakenPublicationDoesNotPredateOwnerFindings(): void
    {
        self::assertFalse(KeptPublication::taken(new DateTimeImmutable('2026-12-12 10:00:00'), HeadStatus::Success, OwnerFindings::None)->predatesOwnerFindings());
    }

    public function testOwnerFindingsAnOlderReleaseWithdrewOverDoNotPredateTheColumn(): void
    {
        self::assertFalse(new KeptPublication(new DateTimeImmutable('1970-01-01 00:00:00'), HeadStatus::Failure, new DateTimeImmutable('2026-12-12 10:00:01'), OwnerFindings::Open, new DateTimeImmutable('2026-12-12 10:00:00'))->predatesOwnerFindings());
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
}

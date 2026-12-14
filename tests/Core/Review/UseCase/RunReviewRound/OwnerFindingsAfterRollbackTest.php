<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Domain\KeptPublication;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ReviewRounds::class)]
#[CoversClass(ReviewRound::class)]
#[CoversClass(KeptPublication::class)]
#[UsesClass(OwnerFindings::class)]
#[UsesClass(HeadStatus::class)]
final class OwnerFindingsAfterRollbackTest extends KernelTestCase
{
    // Written by hand, because the release before writes these three columns, and no others, when the forge takes its withdrawal after a rollback.
    public function testAWithdrawalTheReleaseBeforePublishedLeavesTheOwnerFindingsUnknown(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $fixture->transactions()->recordPublication($round, HeadStatus::Success, OwnerFindings::Open);

        $fixture->entities->getConnection()->executeStatement(
            'UPDATE review_round SET published_at = ?, published_status = ?, published_status_at = ? WHERE published_owner_findings = ?',
            ['1970-01-01 00:00:00', 'failure', '2026-10-30 12:00:01', 'open'],
        );

        self::assertNull($fixture->anotherWorkersRounds()->stored($round->id()->toRfc4122())->publishedOwnerFindings());
    }

    // The status time of the same stored second, because the clock of the release before may read it again.
    public function testAWithdrawalInTheSameSecondTheReleaseBeforePublishedLeavesTheOwnerFindingsUnknown(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $fixture->transactions()->recordPublication($round, HeadStatus::Success, OwnerFindings::Open);

        $statusAt = $fixture->entities->getConnection()->fetchOne('SELECT published_status_at FROM review_round');
        self::assertIsString($statusAt);

        $fixture->entities->getConnection()->executeStatement(
            'UPDATE review_round SET published_at = ?, published_status = ?, published_status_at = ? WHERE published_owner_findings = ?',
            ['1970-01-01 00:00:00', 'failure', substr($statusAt, 0, 19), 'open'],
        );

        self::assertNull($fixture->anotherWorkersRounds()->stored($round->id()->toRfc4122())->publishedOwnerFindings());
    }

    // Read as stored, because the releases before read the status only beside this marker.
    public function testAPublicationThisReleaseRecordsKeepsTheMarkerTheReleasesBeforeRead(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $fixture->transactions()->recordPublication($round, HeadStatus::Success, OwnerFindings::Open);

        self::assertSame('1970-01-01 00:00:00', $fixture->entities->getConnection()->fetchOne('SELECT published_at FROM review_round'));
    }

    // Whole seconds written by hand, because the release before this fix stored its owner findings that way, and they must still read back after the upgrade.
    public function testOwnerFindingsTheReleaseBeforeThisFixStoredReadBackFromTheDatabase(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $fixture->transactions()->recordPublication($round, HeadStatus::Success, OwnerFindings::Open);

        $fixture->entities->getConnection()->executeStatement('UPDATE review_round SET published_status_at = ?, published_owner_findings_at = ?', ['2026-10-30 12:00:00', '2026-10-30 12:00:00']);

        self::assertSame(OwnerFindings::Open, $fixture->anotherWorkersRounds()->stored($round->id()->toRfc4122())->publishedOwnerFindings());
    }

    public function testOwnerFindingsThisReleasePublishedReadBackFromTheDatabase(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $fixture->transactions()->recordPublication($round, HeadStatus::Success, OwnerFindings::Open);

        self::assertSame(OwnerFindings::Open, $fixture->anotherWorkersRounds()->stored($round->id()->toRfc4122())->publishedOwnerFindings());
    }
}

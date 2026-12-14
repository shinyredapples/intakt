<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\HeadStatus;

// All nullable, because a round is unpublished until the forge took its verdict, and a round published before migration Version20261212110000 kept only the time. Not readonly, because a refreshed round (ReviewRounds::ofEverySpelling()) sets the columns again with what another worker published since.
#[ORM\Embeddable]
final class KeptPublication
{
    // The epoch, because the release before writes the clock's time into published_at when it publishes a round again after a rollback, and no worker's clock reads the epoch, however far apart the workers' clocks are; that release reads published_at only as set or not (StoredChangeRequests, StoredLatestRoundStatus), so the marker keeps its rounds published for it.
    private const string MARK = '1970-01-01 00:00:00';

    public function __construct(
        // Null until the forge took the verdict, because a judged round whose publication was skipped, refused or is still queued is still in review for the people on the pull request.
        #[ORM\Column(name: 'published_at', nullable: true)]
        private ?DateTimeImmutable $at = null,
        // Kept with the publication, because the label and the board place a published round by the status the forge took, and deciding it again from the ledger would read the whole ledger for every card.
        #[ORM\Column(name: 'published_status', length: 16, nullable: true, enumType: HeadStatus::class)]
        private ?HeadStatus $status = null,
        // The time the status was taken, because published_at holds the marker while the status counts. To the microsecond, because the release before writes whole seconds here, and only the fraction tells this release's time from its rewrite in the same second.
        #[ORM\Column(name: 'published_status_at', type: 'microsecond_datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $statusAt = null,
        // Written with the status, because the people on the pull request read both from the same publication; null for a round published before migration Version20261213100000.
        #[ORM\Column(name: 'published_owner_findings', length: 8, nullable: true, enumType: OwnerFindings::class)]
        private ?OwnerFindings $ownerFindings = null,
        // The status time the owner findings were written with, to the microsecond, because the release before writes the marker, the status and a status time in whole seconds when it publishes a round again after a rollback, without this column, and only a status time this column does not repeat exactly tells that its owner findings are no longer the forge's.
        #[ORM\Column(name: 'published_owner_findings_at', type: 'microsecond_datetime_immutable', nullable: true)]
        private ?DateTimeImmutable $ownerFindingsAt = null,
    ) {
    }

    public static function taken(DateTimeImmutable $at, HeadStatus $status, OwnerFindings $ownerFindings): self
    {
        // A literal, not self::MARK, because the clock gate accepts only a literal moment here; a taken publication reads back as kept, which KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts pins.
        $statusAt = self::withFraction($at);

        return new self(new DateTimeImmutable('1970-01-01 00:00:00'), $status, $statusAt, $ownerFindings, $statusAt);
    }

    public function at(): ?DateTimeImmutable
    {
        return $this->isKept() && $this->statusAt instanceof DateTimeImmutable ? self::withoutFraction($this->statusAt) : $this->at;
    }

    // None unless published_at still holds the marker, so a round the release before published again (after a rollback) is read like a round published before the status was kept.
    public function status(): ?HeadStatus
    {
        return $this->isKept() ? $this->status : null;
    }

    // Only beside the status time they were written with, to the microsecond, because a publication by the release before replaces the forge's state, marker included, without writing these columns. Its clock may read the second this release published in, but it writes whole seconds, and this release writes its status time with a fraction (withFraction()), so even that rewrite drops them. Whole seconds on both columns are a row of the release before this fix, read as before.
    public function ownerFindings(): ?OwnerFindings
    {
        return $this->isKept() && $this->ownerFindingsAt?->format('Y-m-d H:i:s.u') === $this->statusAt?->format('Y-m-d H:i:s.u') ? $this->ownerFindings : null;
    }

    // A kept status with both owner-findings columns empty, because only a release before migration Version20261213100000 publishes that way; a row with either column written is this release's, and one whose status time no longer matches stays unknown, since a later write by the release before may have withdrawn them. A status that is not kept has no owner findings to read beside it.
    public function predatesOwnerFindings(): bool
    {
        return $this->isKept() && !$this->ownerFindings instanceof OwnerFindings && !$this->ownerFindingsAt instanceof DateTimeImmutable;
    }

    // Written with the kept status time, so the recovered owner findings read back beside the status they belong to, and the next publication replaces both. With a fraction, because the release before wrote that time in whole seconds and may write the same second again after another rollback.
    public function withOwnerFindings(OwnerFindings $ownerFindings): self
    {
        $statusAt = $this->statusAt instanceof DateTimeImmutable ? self::withFraction($this->statusAt) : null;

        return new self($this->at, $this->status, $statusAt, $ownerFindings, $statusAt);
    }

    // One microsecond later on a whole second only, because a whole second is all the release before writes, and a microsecond moves no time anyone reads.
    private static function withFraction(DateTimeImmutable $at): DateTimeImmutable
    {
        return '000000' === $at->format('u') ? $at->modify('+1 microsecond') : $at;
    }

    // The time as taken, because the microsecond withFraction() adds is no part of it; a time taken a microsecond past a second reads a microsecond early, which no reader tells apart.
    private static function withoutFraction(DateTimeImmutable $at): DateTimeImmutable
    {
        return '000001' === $at->format('u') ? $at->modify('-1 microsecond') : $at;
    }

    // Compared as written, without a time zone, because the column holds the text the writer formatted; a taken publication reads back as kept (KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts).
    private function isKept(): bool
    {
        return self::MARK === $this->at?->format('Y-m-d H:i:s') && $this->statusAt instanceof DateTimeImmutable;
    }
}

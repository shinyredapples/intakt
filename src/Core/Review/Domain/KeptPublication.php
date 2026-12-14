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

    // The epoch's next second, written by this release only, because the release before writes MARK when it publishes a round again after a rollback, whatever second its clock reads; owner findings count only beside this one, so that write drops them even when its status time falls in the second this release took the status. Not a time any clock reads either.
    private const string OWN_MARK = '1970-01-01 00:00:01';

    public function __construct(
        // Null until the forge took the verdict, because a judged round whose publication was skipped, refused or is still queued is still in review for the people on the pull request.
        #[ORM\Column(name: 'published_at', nullable: true)]
        private ?DateTimeImmutable $at = null,
        // Kept with the publication, because the label and the board place a published round by the status the forge took, and deciding it again from the ledger would read the whole ledger for every card.
        #[ORM\Column(name: 'published_status', length: 16, nullable: true, enumType: HeadStatus::class)]
        private ?HeadStatus $status = null,
        // The time the status was taken, because published_at holds the marker while the status counts.
        #[ORM\Column(name: 'published_status_at', nullable: true)]
        private ?DateTimeImmutable $statusAt = null,
        // Written with the status, because the people on the pull request read both from the same publication; null for a round published before migration Version20261213100000.
        #[ORM\Column(name: 'published_owner_findings', length: 8, nullable: true, enumType: OwnerFindings::class)]
        private ?OwnerFindings $ownerFindings = null,
        // The status time the owner findings were written with, because the release before writes the same marker, status and status time when it publishes a round again after a rollback, and only a status time this column does not repeat tells that its owner findings are no longer the forge's.
        #[ORM\Column(name: 'published_owner_findings_at', nullable: true)]
        private ?DateTimeImmutable $ownerFindingsAt = null,
    ) {
    }

    public static function taken(DateTimeImmutable $at, HeadStatus $status, OwnerFindings $ownerFindings): self
    {
        // A literal, not self::OWN_MARK, because the clock gate accepts only a literal moment here; a taken publication reads back as kept, which KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts pins.
        return new self(new DateTimeImmutable('1970-01-01 00:00:01'), $status, $at, $ownerFindings, $at);
    }

    public function at(): ?DateTimeImmutable
    {
        return $this->isKept() ? $this->statusAt : $this->at;
    }

    // None unless published_at still holds the marker, so a round the release before published again (after a rollback) is read like a round published before the status was kept.
    public function status(): ?HeadStatus
    {
        return $this->isKept() ? $this->status : null;
    }

    // Only beside this release's marker and the status time they were written with, because a publication by the release before replaces the marker and the status time without writing these columns; its marker differs from this release's, so a status time in the same second as the one this release wrote still drops them.
    public function ownerFindings(): ?OwnerFindings
    {
        return $this->isKept() && self::OWN_MARK === $this->at?->format('Y-m-d H:i:s') && $this->ownerFindingsAt?->format('Y-m-d H:i:s') === $this->statusAt?->format('Y-m-d H:i:s') ? $this->ownerFindings : null;
    }

    // A kept status with both owner-findings columns empty, because only a release before migration Version20261213100000 publishes that way; a row with either column written is this release's, and one whose status time no longer matches stays unknown, since a later write by the release before may have withdrawn them. A status that is not kept has no owner findings to read beside it.
    public function predatesOwnerFindings(): bool
    {
        return $this->isKept() && !$this->ownerFindings instanceof OwnerFindings && !$this->ownerFindingsAt instanceof DateTimeImmutable;
    }

    // Written with the kept status time, so the recovered owner findings read back beside the status they belong to, and the next publication replaces both.
    public function withOwnerFindings(OwnerFindings $ownerFindings): self
    {
        return new self(new DateTimeImmutable('1970-01-01 00:00:01'), $this->status, $this->statusAt, $ownerFindings, $this->statusAt);
    }

    // Compared as written, without a time zone, because the column holds the text the writer formatted; a taken publication reads back as kept (KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts).
    private function isKept(): bool
    {
        return \in_array($this->at?->format('Y-m-d H:i:s'), [self::MARK, self::OWN_MARK], true) && $this->statusAt instanceof DateTimeImmutable;
    }
}

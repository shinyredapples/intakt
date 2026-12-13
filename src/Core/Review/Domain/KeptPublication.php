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
        // The time the status was taken, because published_at holds the marker while the status counts.
        #[ORM\Column(name: 'published_status_at', nullable: true)]
        private ?DateTimeImmutable $statusAt = null,
        // Nullable, because a round published before migration Version20261213100000 has no value; ownerFindings() then tells the reader to decide it from the round's act list.
        #[ORM\Column(name: 'published_owner_findings', length: 8, nullable: true, enumType: OwnerFindings::class)]
        private ?OwnerFindings $ownerFindings = null,
    ) {
    }

    public static function taken(DateTimeImmutable $at, HeadStatus $status, OwnerFindings $ownerFindings): self
    {
        // A literal, not self::MARK, because the clock gate accepts only a literal moment here; a taken publication reads back as kept, which KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts pins.
        return new self(new DateTimeImmutable('1970-01-01 00:00:00'), $status, $at, $ownerFindings);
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

    // None unless the status counts, so a publication the release before wrote over never waits on the owner for findings it may no longer hold; null for a counting status published before migration Version20261213100000, so the reader decides it from the act list instead of dropping an owner finding the forge already shows.
    public function ownerFindings(): ?OwnerFindings
    {
        return $this->isKept() ? $this->ownerFindings : OwnerFindings::None;
    }

    // Compared as written, without a time zone, because the column holds the text the writer formatted; a taken publication reads back as kept (KeptPublicationTest::testAStatusTakenWithTheLatestPublicationCounts).
    private function isKept(): bool
    {
        return self::MARK === $this->at?->format('Y-m-d H:i:s') && $this->statusAt instanceof DateTimeImmutable;
    }
}

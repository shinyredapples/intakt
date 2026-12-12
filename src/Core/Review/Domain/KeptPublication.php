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
    public function __construct(
        // Null until the forge took the verdict, because a judged round whose publication was skipped, refused or is still queued is still in review for the people on the pull request.
        #[ORM\Column(name: 'published_at', nullable: true)]
        private ?DateTimeImmutable $at = null,
        // Kept with the publication, because the label and the board place a published round by the status the forge took, and deciding it again from the ledger would read the whole ledger for every card.
        #[ORM\Column(name: 'published_status', length: 16, nullable: true, enumType: HeadStatus::class)]
        private ?HeadStatus $status = null,
        // The publication time the status was taken with, because the release before this column updates only published_at when it publishes the round again after a rollback, and the status then no longer says what the forge shows.
        #[ORM\Column(name: 'published_status_at', nullable: true)]
        private ?DateTimeImmutable $statusAt = null,
    ) {
    }

    // published_at one second before the status time, because the columns hold whole seconds and the release before writes only the current second: its publication after this one, even in the same second, never leaves the pair one second apart.
    public static function taken(DateTimeImmutable $at, HeadStatus $status): self
    {
        return new self($at->modify('-1 second'), $status, $at);
    }

    public function at(): ?DateTimeImmutable
    {
        return $this->isKept() ? $this->statusAt : $this->at;
    }

    // None unless the status was taken with the latest publication, so a round the release before published again (after a rollback) is read like a round published before the status was kept.
    public function status(): ?HeadStatus
    {
        return $this->isKept() ? $this->status : null;
    }

    // Only a withdrawal, because a marked round publishes only failure (VerdictForTheLoop), so any other kept status predates the mark.
    public function statusOfAMarkedRound(): ?HeadStatus
    {
        return HeadStatus::Failure === $this->status() ? HeadStatus::Failure : null;
    }

    private function isKept(): bool
    {
        return $this->at instanceof DateTimeImmutable && $this->statusAt instanceof DateTimeImmutable && $this->at->getTimestamp() === $this->statusAt->getTimestamp() - 1;
    }
}

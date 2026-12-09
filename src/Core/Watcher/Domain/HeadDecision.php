<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\OpenChange;

final readonly class HeadDecision
{
    public function __construct(
        public OpenChange $change,
        public HeadAdmission $admission,
        // Only a pending head has one, because nothing else is read again; it holds no lock and no lane.
        public ?DateTimeImmutable $readAgainAt = null,
        // Only a head sent back by the boot gate has one, because it carries the reason shown for it.
        public ?FailedBoot $failedBoot = null,
    ) {
    }

    public function sentBackFor(FailedBoot $boot): self
    {
        return clone ($this, ['admission' => HeadAdmission::FailedBoot, 'failedBoot' => $boot]);
    }

    // A green head the review lane admitted by age, because the lane's later read found CI running again, so the watcher reads it again like a pending head.
    public function waitingUntil(DateTimeImmutable $readAgainAt): self
    {
        return clone ($this, ['readAgainAt' => $readAgainAt]);
    }

    public function startsRound(): bool
    {
        return HeadAdmission::Green === $this->admission;
    }

    // Pending too, because the review lane admits a head pending for 30 minutes by age; only a head going back never starts one.
    public function startsRoundOnceAdmitted(): bool
    {
        return !$this->goesBack();
    }

    // Red CI and a failed boot alike, because only a new head or a new listing of the pull request can change either answer.
    public function goesBack(): bool
    {
        return HeadAdmission::Red === $this->admission || HeadAdmission::FailedBoot === $this->admission;
    }
}

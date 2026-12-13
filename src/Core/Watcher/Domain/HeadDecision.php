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
        // Only a pending or red head has one, because a failed boot is not read again; it holds no lock and no lane.
        public ?DateTimeImmutable $readAgainAt = null,
        // Only a head sent back by the boot gate has one, because it carries the reason shown for it.
        public ?FailedBoot $failedBoot = null,
    ) {
    }

    public function sentBackFor(FailedBoot $boot): self
    {
        return clone ($this, ['admission' => HeadAdmission::FailedBoot, 'failedBoot' => $boot]);
    }

    public function startsRound(): bool
    {
        return HeadAdmission::Green === $this->admission;
    }

    // Red or cancelled CI and a failed boot, because each is work for the head's author.
    public function goesBack(): bool
    {
        return in_array($this->admission, [HeadAdmission::Red, HeadAdmission::CiCancelled, HeadAdmission::FailedBoot], true);
    }

    public function isReadAgain(): bool
    {
        return $this->readAgainAt instanceof DateTimeImmutable;
    }
}

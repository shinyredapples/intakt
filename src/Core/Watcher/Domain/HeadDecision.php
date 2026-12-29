<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class HeadDecision
{
    public function __construct(
        public OpenChange $change,
        public HeadAdmission $admission,
        // Only a pending or red head, a head started by age and a head that waits for a boot retry have one, because nothing read again can change any other; it holds no lock and no lane.
        public ?DateTimeImmutable $readAgainAt = null,
        // Only a head sent back by the boot gate has one, because it carries the reason shown for it.
        public ?FailedBoot $failedBoot = null,
        // Only a head the review lane admitted by age, because its round may start while the watcher reads its CI pending.
        public bool $admittedByAge = false,
        // Only a head that keeps its boot retry past its time has one, because the ledger must go on naming that time while the head is read again later.
        private ?DateTimeImmutable $promisedAt = null,
    ) {
    }

    // Without a read-again time, because a final failed boot is not read again, even on a pending head the lane admitted by age.
    public function sentBackFor(FailedBoot $boot): self
    {
        return clone ($this, ['admission' => HeadAdmission::FailedBoot, 'failedBoot' => $boot, 'readAgainAt' => null]);
    }

    // Goes back like any failed boot, so a round on the head is withdrawn at once, but with a time to read it again, so it waits for its retry instead of an owner.
    public function bootsAgainAt(FailedBoot $boot, DateTimeImmutable $retryAt): self
    {
        return clone ($this->sentBackFor($boot), ['readAgainAt' => $retryAt]);
    }

    // Still the retry promised before, because the head could not be tried through no fault of its own, so the wait must not count as another one.
    public function keepsItsRetry(FailedBoot $boot, DateTimeImmutable $promisedAt, DateTimeImmutable $readAgainAt): self
    {
        return clone ($this->bootsAgainAt($boot, $readAgainAt), ['promisedAt' => $promisedAt]);
    }

    // Read again like a pending head, also when the watcher read it green, because the lane read it pending and a red run may still follow on the same commit.
    public function startingByAge(DateTimeImmutable $readAgainAt): self
    {
        return clone ($this, ['admittedByAge' => true, 'readAgainAt' => $this->readAgainAt ?? $readAgainAt]);
    }

    public function startsRound(): bool
    {
        return HeadAdmission::Green === $this->admission || (HeadAdmission::Pending === $this->admission && $this->admittedByAge);
    }

    // Not a head the lane admitted by age, because the lane read its CI unfinished.
    public function hasGreenCi(): bool
    {
        return HeadAdmission::Green === $this->admission && !$this->admittedByAge;
    }

    // Red CI and a failed boot alike, because both send the head back to its author; a CI rerun can still turn red CI green on the same head, so a red head is read again, while a failed boot is read again only for a promised retry.
    public function goesBack(): bool
    {
        return in_array($this->admission, [HeadAdmission::Red, HeadAdmission::CiCancelled, HeadAdmission::FailedBoot], true);
    }

    public function isReadAgain(): bool
    {
        return $this->readAgainAt instanceof DateTimeImmutable;
    }

    // Told by the kept promise, because a head whose own retry is still ahead is promised the very time it is read again.
    public function waitsForMain(): bool
    {
        return $this->promisedAt instanceof DateTimeImmutable;
    }

    public function promisedAt(): ?DateTimeImmutable
    {
        return $this->promisedAt ?? $this->readAgainAt;
    }
}

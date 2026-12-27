<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\AdmittedBy;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;

// A head the lane admitted and left queued, with the due time its admission wrote, because the take checks that time too: an admission that a later turn or a postponement overtook takes nothing.
final readonly class AdmittedHead implements AdmittedReviewHead
{
    public function __construct(
        public ReviewLaneHead $head,
        public HeadLook $look,
        public DateTimeImmutable $dueAt,
        // The number of the look the head was admitted on, because its boot ends minutes later and a later look may have decided meanwhile whether it waits for main.
        public ?int $number,
    ) {
    }

    public function project(): string
    {
        return $this->head->project;
    }

    public function change(): ChangeId
    {
        return new ChangeId($this->head->change);
    }

    public function commit(): CommitId
    {
        return $this->head->commitId();
    }

    // Only a pending look is admitted by age, so every other admission is one on finished CI.
    public function admittedBy(): AdmittedBy
    {
        return HeadLook::Pending === $this->look ? AdmittedBy::Age : AdmittedBy::FinishedCi;
    }
}

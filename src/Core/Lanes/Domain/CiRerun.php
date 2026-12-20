<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;

// The one automatic rerun of a head, kept apart from its queue entry, because a send-back removes the entry and the same head may be queued again, and it must never get a second rerun: docs/design/05-architecture/08-merge.md.
#[ORM\Entity]
#[ORM\Table(name: 'review_lane_ci_rerun')]
final readonly class CiRerun
{
    /**
     * @param list<array{id: string, attempt: int}> $runs
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column(name: 'change_id', length: 255)]
        public string $change,
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public string $head,
        // The failed runs with the attempt that failed, because the forge keeps a run's id on a rerun and only the attempt tells the rerun's result from a late read of the failure.
        #[ORM\Column(type: 'json')]
        public array $runs,
        #[ORM\Column(name: 'claimed_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $claimedAt,
        // Empty until the forge confirmed the rerun, so a claim whose request failed or never ended sends the head back instead of waiting on a run nobody started.
        #[ORM\Column(name: 'requested_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $requestedAt = null,
    ) {
    }

    public static function claimedFor(ReviewLaneHead $red, FailedJobsResult $failed, DateTimeImmutable $at): self
    {
        return new self($red->project, $red->change, $red->head, array_map(static fn (FailedCiRun $run): array => ['id' => $run->id, 'attempt' => $run->attempt], $failed->runs), $at);
    }

    // Only the very attempts the rerun was asked for, because any other failed run or attempt of the head is a second failure, and that is red CI.
    public function awaits(FailedJobsResult $failed): bool
    {
        return $this->requestedAt instanceof DateTimeImmutable
            && [] !== $failed->runs
            && array_all($failed->runs, $this->asked(...));
    }

    private function asked(FailedCiRun $run): bool
    {
        return array_any($this->runs, static fn (array $asked): bool => $run->equals(new FailedCiRun($asked['id'], $asked['attempt'])));
    }
}

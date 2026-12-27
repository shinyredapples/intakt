<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Uid\Uuid;

// One pushed head waiting in the review lane's queue, one per change, so a newer head replaces the one it supersedes.
#[ORM\Entity]
#[ORM\Table(name: 'review_lane_head')]
#[ORM\UniqueConstraint(name: 'review_lane_head_change', columns: ['project', 'change_id'])]
final readonly class ReviewLaneHead
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        public Uuid $id,
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Column(name: 'change_id', length: 255)]
        public string $change,
        #[ORM\Column(length: 64)]
        public string $head,
        #[ORM\Column(name: 'look_again_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $lookAgainAt,
        // Empty until a read finds CI pending, so a head whose CI never started does not age into admission.
        #[ORM\Column(name: 'pending_since', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $pendingSince,
        // Empty until a look finds CI finished, because only then can a reviewer take the head, so only then does it hold the review cap.
        #[ORM\Column(name: 'ci_finished_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $ciFinishedAt,
        // How many looks started at this entry, so each look takes its own number before it reads.
        #[ORM\Column(options: ['default' => 0])]
        public int $looks,
        // The number of the look that last set or emptied ciFinishedAt, because two looks can write in the other order than they read, and only the look that started later may decide the mark.
        #[ORM\Column(name: 'ci_mark_look', nullable: true)]
        public ?int $ciMarkLook,
        // Empty until a look finds no CI run at all, so the missed-start time counts from the first such look.
        #[ORM\Column(name: 'no_runs_since', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $noRunsSince = null,
        // Set when a turn claims the pull request read of a missed CI start, before it reads, so two turns never read at once; emptied when the read fails.
        #[ORM\Column(name: 'ci_read_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $ciReadAt = null,
        // Set by the turn that read an open pull request, right before it nudges, so no turn nudges twice and the hand-over counts from the nudge.
        #[ORM\Column(name: 'ci_nudged_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $ciNudgedAt = null,
        // Set once the head went to the Maintainer, so no turn looks at it again until a new head replaces it.
        #[ORM\Column(name: 'handed_over_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $handedOverAt = null,
        // The highest number of a look that found a run, pending, finished or red (0 before any), so a missed-start read can tell that a look saw CI start since it read the entry, even when pending_since was set already.
        #[ORM\Column(name: 'run_seen_look', options: ['default' => 0])]
        public int $runSeenLook = 0,
        // Set when the look that recorded this head's first green confirmed it a blocker and marked it, and kept only for this head, so a push that replaces it must be confirmed again before it goes first: see docs/design/05-architecture/08-merge.md#blockers.
        #[ORM\Column(options: ['default' => false])]
        public bool $blocker = false,
        // The redacted reason of a failed boot the watcher handed back, with or without a review round on the head, kept only for this head, so the Maintainer reads who must fix what until a push replaces it.
        #[ORM\Column(name: 'boot_failure', type: 'text', nullable: true)]
        public ?string $bootFailure = null,
        // The blocker's pull request that held this red head, so a later look can tell whether it merged or closed: see docs/design/05-architecture/08-merge.md#blockers.
        #[ORM\Column(name: 'held_by', length: 255, nullable: true)]
        public ?string $heldBy = null,
        // Set while the watcher keeps the head's boot retry because main could not be booted, so the head keeps ciFinishedAt, its place, without holding the review cap.
        #[ORM\Column(name: 'waits_for_main', options: ['default' => false])]
        private bool $waitsForMain = false,
    ) {
    }

    // CI first, because a head whose finished mark was taken away waits for CI, whatever its boot retry waited for before.
    public function waitsFor(): HeadWait
    {
        return match (true) {
            !$this->ciFinishedAt instanceof DateTimeImmutable => HeadWait::ForCi,
            $this->waitsForMain => HeadWait::ForMain,
            default => HeadWait::ForReviewer,
        };
    }

    public function commitId(): CommitId
    {
        return new CommitId($this->head);
    }
}

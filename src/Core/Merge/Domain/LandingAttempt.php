<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;

// Written before main is pushed to, so a push whose answer was lost is still known as Intakt's. Keyed by what the push does, because a later push of the same head onto the same main belongs to the same attempt (docs/design/05-architecture/08-merge.md, watching main).
#[ORM\Entity]
#[ORM\Table(name: 'landing_attempt')]
#[ORM\Index(name: 'landing_attempt_turn', columns: ['project', 'turn'])]
final readonly class LandingAttempt
{
    // The turn the round was stored in, because the release before starts an attempt again after a rollback without touching the round, which then belongs to an earlier turn.
    #[ORM\Column(name: 'sent_by_round_turn', nullable: true)]
    public ?int $sentByRoundTurn;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column(name: 'change_id', length: 255)]
        public string $change,
        // The commit main moves to and not always the approved head, because a head behind main lands as its clean merge of main.
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public string $head,
        #[ORM\Id]
        #[ORM\Column(name: 'main_commit', length: 64)]
        public string $main,
        #[ORM\Column(length: 255)]
        public string $branch,
        #[ORM\Column(name: 'main_branch', length: 255)]
        public string $mainBranch,
        #[ORM\Column(length: 16, enumType: LandingIdentity::class)]
        public LandingIdentity $identity,
        // The last turn that pushed under it, so a job delivered again finds what its own push did.
        #[ORM\Column]
        public int $turn,
        #[ORM\Column(name: 'recorded_at', type: 'utc_datetime_immutable')]
        public DateTimeImmutable $recordedAt,
        // Null as long as the push may still arrive, because only an answer that cannot change may close the attempt.
        #[ORM\Column(length: 32, nullable: true, enumType: MainStanding::class)]
        public ?MainStanding $outcome = null,
        #[ORM\Column(name: 'settled_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $settledAt = null,
        // Set once the task is closed and the branch is deleted or kept, so a job delivered again repeats neither.
        #[ORM\Column(name: 'finished_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $finishedAt = null,
        // Apart from the end of the whole job, because a person can reopen the task while the branch step is still retried.
        #[ORM\Column(name: 'task_done_at', type: 'utc_datetime_immutable', nullable: true)]
        public ?DateTimeImmutable $taskDoneAt = null,
        #[ORM\Column(name: 'branch_decision', length: 16, nullable: true, enumType: LandedBranchDecision::class)]
        public ?LandedBranchDecision $branchDecision = null,
        // Copied from the queued head, because the queue forgets the head before a late answer of the push announces the landing.
        #[ORM\Column(name: 'sent_by_round', length: 36, nullable: true)]
        public ?string $sentByRound = null,
    ) {
        $this->sentByRoundTurn = $turn;
    }

    public function landing(): BranchMerge
    {
        return new BranchMerge($this->project, $this->branch, $this->head, $this->mainBranch, $this->main);
    }
}

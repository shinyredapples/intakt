<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;

final readonly class AdmissionDecision
{
    // A pending head is admitted by age, so a slow pipeline is not starved by fast ones, see docs/design/05-architecture/08-merge.md.
    public const int ADMITTED_BY_AGE_SECONDS = 1800;

    // Long enough for a forge to start a run after a push, because a shorter time would nudge a head whose run is merely slow to appear.
    public const int MISSED_START_SECONDS = 600;

    public function admissionOf(CiState $ci, CiWait $wait): HeadAdmission
    {
        $ci = $this->withoutReplacedRuns($ci);

        // Red wins over pending, because a failure is final while other runs still go.
        return match (true) {
            $ci->has(CiRunState::Failed) => HeadAdmission::Red,
            $ci->isEmpty() => $wait->hasHadNoRunFor(self::MISSED_START_SECONDS) ? HeadAdmission::MissedStart : HeadAdmission::Pending,
            $ci->has(CiRunState::Queued), $ci->has(CiRunState::Unfinished), $ci->has(CiRunState::Cancelled) => $wait->hasLastedAtLeast(self::ADMITTED_BY_AGE_SECONDS) ? HeadAdmission::AdmittedByAge : HeadAdmission::Pending,
            default => HeadAdmission::Green,
        };
    }

    // Stable sort, so that a running head keeps its place among the running ones.
    /**
     * @param list<HeadDecision> $decisions
     *
     * @return list<HeadDecision>
     */
    public function order(array $decisions): array
    {
        usort($decisions, static fn (HeadDecision $a, HeadDecision $b): int => $a->admission->rank() <=> $b->admission->rank());

        return $decisions;
    }

    // Dropped because a newer run of the same origin on the same head replaced it, see docs/design/05-architecture/08-merge.md.
    private function withoutReplacedRuns(CiState $ci): CiState
    {
        $kept = array_filter($ci->runs, static fn (CiRun $run): bool => !in_array($run->state, [CiRunState::Cancelled, CiRunState::Queued], true)
            || !array_any($ci->runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run)));

        return new CiState($ci->head, array_values($kept));
    }
}

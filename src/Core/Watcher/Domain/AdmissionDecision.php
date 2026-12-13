<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;

final readonly class AdmissionDecision
{
    public function admissionOf(CiState $ci): HeadAdmission
    {
        return match ($ci->decidingState()) {
            CiRunState::Failed => HeadAdmission::Red,
            CiRunState::Cancelled => HeadAdmission::CiCancelled,
            null, CiRunState::Queued, CiRunState::Unfinished => HeadAdmission::Pending,
            CiRunState::Succeeded => HeadAdmission::Green,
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
        usort($decisions, static fn (HeadDecision $a, HeadDecision $b): int => (HeadAdmission::Pending === $a->admission) <=> (HeadAdmission::Pending === $b->admission));

        return $decisions;
    }
}

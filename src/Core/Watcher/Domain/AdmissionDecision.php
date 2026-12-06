<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;

final readonly class AdmissionDecision
{
    private const string ADMITTED_BY_AGE_AFTER = '30 minutes';

    // A head whose CI stays pending this long is reviewed anyway, because a run that never finishes must not hold it back for good.
    public function admissionAt(CiState $ci, DateTimeImmutable $now): HeadAdmission
    {
        $admission = $this->admissionOf($ci);

        return HeadAdmission::Pending === $admission && $this->isPendingSinceLongEnough($ci, $now) ? HeadAdmission::Green : $admission;
    }

    public function pendingSince(CiState $ci): ?DateTimeImmutable
    {
        $started = array_map(
            static fn (CiRun $run): DateTimeImmutable => $run->startedAt,
            array_filter($this->withoutReplacedRuns($ci)->runs, static fn (CiRun $run): bool => in_array($run->state, [CiRunState::Queued, CiRunState::Unfinished], true)),
        );

        return [] === $started ? null : min($started);
    }

    public function admissionOf(CiState $ci): HeadAdmission
    {
        $ci = $this->withoutReplacedRuns($ci);

        // Red wins over pending, because a failure is final while other runs still go.
        return match (true) {
            $ci->has(CiRunState::Failed) => HeadAdmission::Red,
            $ci->isEmpty(), $ci->has(CiRunState::Queued), $ci->has(CiRunState::Unfinished), $ci->has(CiRunState::Cancelled) => HeadAdmission::Pending,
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
        usort($decisions, static function (HeadDecision $a, HeadDecision $b): int {
            $byState = (HeadAdmission::Pending === $a->admission) <=> (HeadAdmission::Pending === $b->admission);
            if (0 !== $byState || HeadAdmission::Pending !== $a->admission) {
                return $byState;
            }

            // A pending head with no running run to date comes last, because nothing says how long it has waited.
            return ($a->pendingSince ?? new DateTimeImmutable('9999-12-31')) <=> ($b->pendingSince ?? new DateTimeImmutable('9999-12-31'));
        });

        return $decisions;
    }

    private function isPendingSinceLongEnough(CiState $ci, DateTimeImmutable $now): bool
    {
        $since = $this->pendingSince($ci);

        return $since instanceof DateTimeImmutable && $since <= $now->modify('-'.self::ADMITTED_BY_AGE_AFTER);
    }

    // Dropped because a newer run of the same origin on the same head replaced it, see docs/design/05-architecture/08-merge.md.
    private function withoutReplacedRuns(CiState $ci): CiState
    {
        $kept = array_filter($ci->runs, static fn (CiRun $run): bool => !in_array($run->state, [CiRunState::Cancelled, CiRunState::Queued], true)
            || !array_any($ci->runs, static fn (CiRun $other): bool => $other->isNewerRunOf($run)));

        return new CiState($ci->head, array_values($kept));
    }
}

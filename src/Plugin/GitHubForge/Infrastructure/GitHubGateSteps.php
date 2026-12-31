<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

final readonly class GitHubGateSteps
{
    // The step of .github/workflows/ci.yml that runs `bin/check`, because a summary printed by any other step or job is no gate's verdict.
    public const string NAME = 'Run the gates';
    // The jobs of that workflow that run the gate step, because one of them that ends without it passed nothing. An earlier run has only the first.
    public const array JOBS = [GitHubCiJobs::CHECK_JOB, 'static', 'gate-tests'];

    public function __construct(
        private GitHubCiJobs $ci,
        private LogStamps $stamps,
    ) {
    }

    // The run's gates are spread over several jobs, so only all of them make a pass, dated by the earliest: a repeat of one job must not make another job's older pass look new. A later step's failure takes nothing from it, and every job's steps are checked first so the job order cannot hide a malformed one.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    public function passStartIn(RepositoryAddress $repository, array $run): ?DateTimeImmutable
    {
        $jobs = $this->ci->jobsOfListedAttempt($repository, $run);
        $steps = array_merge(...array_map($this->stepsOf(...), $jobs));
        $gateSteps = array_values(array_filter($steps, static fn (array $step): bool => self::NAME === $step['name']));
        $passed = static fn (array $step): bool => 'completed' === ($step['status'] ?? null) && 'success' === ($step['conclusion'] ?? null);

        if ([] === $gateSteps || !array_all($gateSteps, $passed) || $this->lacksAPart($jobs) || array_any($jobs, $this->mayHideAGateStep(...))) {
            return null;
        }

        return min(array_map($this->startSecondOf(...), $gateSteps));
    }

    /**
     * @param array<mixed> $job
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    public function stepsOf(array $job): array
    {
        $steps = $job['steps'] ?? null;
        if (!is_array($steps) || !array_is_list($steps) || !array_all($steps, static fn (mixed $step): bool => is_array($step) && is_string($step['name'] ?? null))) {
            throw new ForgeReadFailed(sprintf('GitHub listed the job %d without its steps.', $this->ci->idOf($job)));
        }

        return array_values(array_filter($steps, is_array(...)));
    }

    // Null while unfinished, because a step, job or run that still goes has no conclusion yet.
    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    public function conclusionOf(array $entry): ?string
    {
        if ('completed' !== ($entry['status'] ?? null)) {
            return null;
        }

        $conclusion = $entry['conclusion'] ?? null;

        return is_string($conclusion) && '' !== $conclusion ? $conclusion : throw new ForgeReadFailed(sprintf('GitHub listed the completed entry %d without its conclusion.', $this->ci->idOf($entry)));
    }

    // Only once a part of the split is listed, because an earlier run has the first job alone.
    /**
     * @param list<array<mixed>> $jobs
     *
     * @throws ForgeReadFailed
     */
    private function lacksAPart(array $jobs): bool
    {
        $listed = array_intersect(self::JOBS, array_map($this->ci->nameOf(...), $jobs));

        return !in_array(array_values($listed), [[], [GitHubCiJobs::CHECK_JOB], self::JOBS], true);
    }

    // An unfinished job may not have reached its gate step yet, GitHub lists no steps for one cancelled before it started, a gate job that failed while it was set up lists only that step, and a skipped one ran nothing, so what each would have shown is unknown.
    /**
     * @param array<mixed> $job
     *
     * @throws ForgeReadFailed
     */
    private function mayHideAGateStep(array $job): bool
    {
        $conclusion = $this->conclusionOf($job);
        $steps = array_column($this->stepsOf($job), 'name');

        return match (true) {
            null === $conclusion => true,
            in_array($this->ci->nameOf($job), self::JOBS, true) => !in_array(self::NAME, $steps, true),
            default => [] === $steps && 'skipped' !== $conclusion,
        };
    }

    /**
     * @param array<mixed> $step
     *
     * @throws ForgeReadFailed
     */
    private function startSecondOf(array $step): DateTimeImmutable
    {
        $started = $step['started_at'] ?? null;

        return is_string($started) ? $this->stamps->momentOf($started)->second() : throw new ForgeReadFailed('GitHub listed a passed gate step without its start.');
    }
}

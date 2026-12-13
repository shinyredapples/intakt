<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One reviewer's probes across the jobs of its review: a retry in a new job spends what is left of the same budget, the canary runs once, and the evidence check sees every run of the review. Built per review and never a service, so its state ends with the review.
#[Exclude]
final class JobProbes
{
    private const string RUN = 'run-%d';

    private ProbeBudget $budget;

    private ?ProbeOutcome $canary = null;

    // By the identifier the reviewer cites, because a finding names the run it proves, not the probe's file.
    /** @var array<string, ProbeRan> */
    private array $runs = [];

    public function __construct(
        // Null when the round recorded no repository to run probes in, so every probe is refused as unavailable.
        public readonly ?ProbeTarget $target = null,
    ) {
        $this->budget = ProbeBudget::forOneReview();
    }

    public function budget(): ProbeBudget
    {
        return $this->budget;
    }

    // Null until the first probe of the review asked for it, because a review whose reviewer runs no probe pays no canary.
    public function canary(): ?ProbeOutcome
    {
        return $this->canary;
    }

    public function keepCanary(ProbeOutcome $outcome): void
    {
        $this->canary = $outcome;
    }

    // Every run that was handed to the sandbox is charged, a broken path too, because each one may have cost an install. Its identifier is new for each run of the review, also across its jobs, because two runs of one file name can show different output, and a finding must carry the one it cites.
    public function keepRun(ProbeRan $run): string
    {
        $this->budget = $this->budget->after($run->outcome);
        $id = sprintf(self::RUN, count($this->runs) + 1);
        $this->runs[$id] = $run;

        return $id;
    }

    // Only a run that showed something about the head, because a broken path or a failed install shows the tools.
    public function shownBy(string $run): ?ProbeRan
    {
        $ran = $this->runs[$run] ?? null;

        return true === $ran?->showsTheHead() ? $ran : null;
    }
}

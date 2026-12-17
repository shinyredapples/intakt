<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One reviewer's probes across its review's jobs, so they share one budget, one canary and every run for the evidence check. Never a service, because its state ends with the review.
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
        // The round and role the budget is kept under between deliveries; null keeps it here alone.
        public readonly ?string $review = null,
    ) {
        $this->budget = ProbeBudget::forOneReview();
    }

    public function budget(): ProbeBudget
    {
        return $this->budget;
    }

    // The smaller of each, so an earlier delivery's spending is never given back.
    public function resume(ProbeBudget $kept): void
    {
        $this->budget = new ProbeBudget(min($this->budget->runs, $kept->runs), min($this->budget->seconds, $kept->seconds));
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

    // Every run handed to the sandbox is charged, as it may have cost an install. Each run gets a new identifier, because two runs of one file can differ and a finding carries the one it cites.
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

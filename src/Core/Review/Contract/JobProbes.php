<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One reviewer's probes across its review's jobs, so they share one budget, one canary and the cited runs; no service, because its state ends with the review.
#[Exclude]
final class JobProbes
{
    private const string RUN = 'run-%d';

    private ProbeBudget $budget;

    // The decision only, because the canary's output may hold a credential an argument trace would show.
    private ?bool $canaryPassed = null;

    // By the identifier the reviewer cites, because a finding names the run it proves, not the probe's file.
    /** @var array<string, ProbeRan> */
    private array $runs = [];

    public function __construct(
        // Null when the round recorded no repository to run probes in, so every probe is refused as unavailable.
        public readonly ?ProbeTarget $target = null,
        // The reviewer whose budget is kept between deliveries; null keeps it here alone.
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
    public function canaryPassed(): ?bool
    {
        return $this->canaryPassed;
    }

    public function keepCanary(ProbeOutcome $outcome): void
    {
        $this->canaryPassed = null === ProbeCanary::failureOf($outcome);
    }

    // Every run is charged, as it may have cost an install; each gets a new identifier, because two runs of one file can differ.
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

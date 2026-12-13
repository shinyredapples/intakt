<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One reviewer's probes across the jobs of its review: a retry in a new job spends what is left of the same budget, the canary runs once, and the evidence check sees every run of the review. Built per review and never a service, so its state ends with the review.
#[Exclude]
final class JobProbes
{
    private ProbeBudget $budget;

    private ?ProbeOutcome $canary = null;

    /** @var list<ProbeRan> */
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

    // Every run that was handed to the sandbox is charged, a broken path too, because each one may have cost an install.
    public function keepRun(ProbeRan $run): void
    {
        $this->budget = $this->budget->after($run->outcome);
        $this->runs[] = $run;
    }

    // The latest run of that name that showed something about the head, because a reviewer that fixes its probe runs it again under the same name.
    public function shownBy(string $name): ?ProbeRan
    {
        return array_last(array_filter($this->runs, static fn (ProbeRan $run): bool => $name === $run->probe->name && $run->showsTheHead()));
    }
}

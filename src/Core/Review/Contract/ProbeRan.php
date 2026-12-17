<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;

// One probe Intakt ran for a reviewer and what it gave, so a finding's evidence is taken from what the app recorded, never from the reviewer's own text.
final readonly class ProbeRan
{
    public function __construct(
        public ProbeFile $probe,
        public ProbeOutcome $outcome,
    ) {
    }

    // Only a probe that ran to its end and printed something, because a broken path or a failed install shows the tools, a timeout cannot tell a stalled boot from the probe, and a silent one shows nothing.
    public function showsTheHead(): bool
    {
        return ProbeState::Ran === $this->outcome->state && '' !== trim($this->outcome->printedByTheProbe());
    }

    /**
     * @param Closure(string): string $redacted
     */
    public function asEvidence(Closure $redacted): Evidence
    {
        return new Evidence($redacted($this->probe->content), $redacted($this->outcome->output));
    }
}

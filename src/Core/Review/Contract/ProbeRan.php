<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Closure;

// One probe Intakt ran for a reviewer and its outcome, so evidence is what the app recorded, never the reviewer's text.
final readonly class ProbeRan
{
    public function __construct(
        public ProbeFile $probe,
        public ProbeOutcome $outcome,
    ) {
    }

    // Only a probe that ran to its end and printed something not withheld, because other outcomes show the tools or nothing.
    public function showsTheHead(): bool
    {
        return ProbeState::Ran === $this->outcome->state && !$this->outcome->withholds() && '' !== trim($this->outcome->printedByTheProbe());
    }

    /**
     * @param Closure(string): string $redacted
     */
    public function asEvidence(Closure $redacted): Evidence
    {
        return new Evidence($redacted($this->probe->content), $redacted($this->outcome->output));
    }
}

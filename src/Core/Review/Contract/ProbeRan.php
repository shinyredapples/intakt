<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// One probe Intakt ran for a reviewer and what it gave, so a finding's evidence is taken from what the app recorded, never from the reviewer's own text.
final readonly class ProbeRan
{
    public function __construct(
        public ProbeFile $probe,
        public ProbeOutcome $outcome,
    ) {
    }

    // Only a probe that ran, to its end or to its limit, shows something about the head; a broken path or a failed install shows the tools.
    public function showsTheHead(): bool
    {
        return in_array($this->outcome->state, [ProbeState::Ran, ProbeState::TimedOut], true);
    }

    public function asEvidence(): Evidence
    {
        return new Evidence($this->probe->content, $this->outcome->output);
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

// The commit a reviewer's probes run at and the harness commit they boot with, both pinned from the round's identity, so a branch that moves while the review runs changes neither, and the head never certifies its own probe path.
final readonly class ProbeTarget
{
    public function __construct(
        public BootAt $at,
        public CommitId $harness,
    ) {
    }

    public function run(ProbeFile $probe, ProbeBudget $budget, ?int $withinSeconds = null): RunProbe
    {
        return new RunProbe($this->at, $this->harness, $probe, $budget, $withinSeconds);
    }
}

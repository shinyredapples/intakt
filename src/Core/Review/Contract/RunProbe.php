<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\CommitId;

// Runs one probe at a commit with bin/instance and bin/probe taken from the harness commit, as a head boots with main's harness, so a head cannot certify its own probe path; within what its review's budget has left.
final readonly class RunProbe
{
    public function __construct(
        public BootAt $at,
        public CommitId $harness,
        public ProbeFile $probe,
        public ProbeBudget $budget,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;
use Intakt\Plugin\Forge\Contract\CommitId;

// Runs one probe at a commit with bin/instance and bin/probe taken from the harness commit, as a head boots with main's harness, so a head cannot certify its own probe path; within what its review's budget has left.
final readonly class RunProbe implements QueryMessage
{
    public function __construct(
        public BootAt $at,
        public CommitId $harness,
        public ProbeFile $probe,
        public ProbeBudget $budget,
        // The most the install and the run may take together, for a caller with a deadline of its own (a review job); null leaves each its own limit.
        public ?int $withinSeconds = null,
    ) {
    }
}

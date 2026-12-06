<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Throwable;

// A review job that ended without a verdict, named here because it passes through the vendor to the review flow, which records it as a reviewer failure; never an outage, because how a job ended is Intakt's own fact.
interface ReviewJobFailed extends Throwable
{
    // Fixed words for each way a job ends, because the message can hold the job's log, and a log can echo a key; none when the job's CLI exited cleanly with an answer nobody can read, which part 2 of the issue handles.
    public function keySafeInWords(): ?string;
}

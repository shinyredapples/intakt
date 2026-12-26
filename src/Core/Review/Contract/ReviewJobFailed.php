<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Throwable;

// A review job that ended without a verdict, named here because it passes through the vendor to the review flow, which records it as a reviewer failure; never an outage, because how a job ended is Intakt's own fact.
interface ReviewJobFailed extends Throwable
{
    // Fixed words for each way a job ends, because the message can hold the job's log, and a log can echo a key.
    public function keySafeInWords(): string;

    // The account's limit or rejection the job ended on, null for any other end, because the vendor handles an account error by its account, not as a failure of the reviewer.
    public function accountError(): RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null;
}

<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

// An interface, because the review of a head reads the gating check's result of that head and other modules may use only this module's contract.
interface CheckResults
{
    // None for any head but the one the check ran on, because a result says nothing about a newer commit of the same branch.
    public function ofHead(string $head): ?HeadCheckResult;
}

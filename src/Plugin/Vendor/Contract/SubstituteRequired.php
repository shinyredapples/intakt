<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use RuntimeException;

// Thrown before any usage is reserved and any model is asked, because only the round knows whether another reviewer's rejection makes a substitute's review pointless.
final class SubstituteRequired extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The reviewer\'s own model cannot be served now, and the request does not allow a substitute yet.');
    }
}

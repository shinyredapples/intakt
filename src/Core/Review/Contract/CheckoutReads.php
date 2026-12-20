<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\Paths;

// Asked of the platform a review ran on, because only the events of that call show which files its CLI read through the round's checkout.
interface CheckoutReads
{
    public function readEveryFileOf(Paths $paths): bool;
}

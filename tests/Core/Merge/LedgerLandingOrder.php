<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Merge\Infrastructure\LandingOrder;
use Psr\Log\NullLogger;

// The production order over a test's own ledger, so every fixture that builds the landing queue by hand orders it as the install does.
final class LedgerLandingOrder
{
    public static function over(Ledger $ledger): LandingOrder
    {
        return new LandingOrder(new LedgerMarkedBlockers($ledger, new NullLogger()));
    }
}

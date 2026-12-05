<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\OutageWatch;
use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Tests\Core\Watchdog\HaltsInMemory;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

// The real start gate with no hold, halt or reading, so a test of a round start decides on the network alone.
final class GuardOverTheNetwork
{
    public static function of(OutageStatus $network, ClockInterface $clock): BudgetGuard
    {
        $readings = new ReadingsInMemory($clock);

        return new BudgetGuard(new HoldsInMemory($clock), new CeilingStartGuard($readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0]), new OutageWatch($readings, $clock, new EventDispatcher()), new HaltsInMemory(), $network);
    }
}

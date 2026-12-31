<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Review\Contract\RoundCostList;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Core\Review\Contract\RoundUsage;

// Prices as the real reading does and keeps the most rows one pricing was given, so a test can show the pricing work stays bounded however many calls the ledger holds.
final class RowCountingRoundCosts implements RoundCosts
{
    public int $mostRows = 0;

    public function __construct(private readonly RoundCosts $costs)
    {
    }

    public function costOf(string $roundId): Cost
    {
        return $this->costs->costOf($roundId);
    }

    public function costsOf(string ...$roundIds): RoundCostList
    {
        return $this->costs->costsOf(...$roundIds);
    }

    public function costsIn(RoundUsage $usage, string ...$roundIds): RoundCostList
    {
        $starts = [...$usage->starts];
        $endings = [...$usage->endings];
        $this->mostRows = max($this->mostRows, count($starts) + count($endings));

        return $this->costs->costsIn(new RoundUsage($starts, $endings), ...$roundIds);
    }
}

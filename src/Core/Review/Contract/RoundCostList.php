<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Budget\Contract\Cost;
use InvalidArgumentException;

// The costs of several rounds as one value, because module contracts carry typed objects and never maps.
final readonly class RoundCostList
{
    /** @var array<array-key, Cost> */
    private array $costs;

    /**
     * @param list<RoundCost> $costs
     */
    public function __construct(array $costs)
    {
        $this->costs = array_column($costs, 'cost', 'roundId');
    }

    // A round that was not asked for has no figure, because reading it as zero would show a free round.
    public function of(string $roundId): Cost
    {
        return $this->costs[$roundId] ?? throw new InvalidArgumentException(sprintf('The cost of round "%s" was not asked for.', $roundId));
    }
}

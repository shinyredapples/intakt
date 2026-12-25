<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use ArrayIterator;
use IteratorAggregate;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Traversable;

// The issues a text names as one value, because module contracts carry typed objects and never lists of numbers.
/**
 * @implements IteratorAggregate<int, int>
 */
#[Exclude]
final readonly class IssueNumbers implements IteratorAggregate
{
    /** @var list<int> */
    private array $numbers;

    public function __construct(int ...$numbers)
    {
        $this->numbers = array_values(array_unique($numbers));
    }

    /**
     * @return Traversable<int, int>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->numbers);
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

use ArrayIterator;
use IteratorAggregate;
use Traversable;

// The gates a check's result line names as passed, because module contracts carry typed objects and never lists of strings.
/**
 * @implements IteratorAggregate<int, string>
 */
final readonly class PassedGates implements IteratorAggregate
{
    /** @var list<string> */
    private array $names;

    public function __construct(string ...$names)
    {
        $this->names = array_values($names);
    }

    /**
     * @return Traversable<int, string>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->names);
    }
}

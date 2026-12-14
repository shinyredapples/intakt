<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Contract;

use ArrayIterator;
use IteratorAggregate;
use Traversable;

// The subjects a read keeps rows about as one value, because module contracts carry typed objects and never lists of strings.
/**
 * @implements IteratorAggregate<int, string>
 */
final readonly class Subjects implements IteratorAggregate
{
    /** @var list<string> */
    private array $subjects;

    public function __construct(string ...$subjects)
    {
        $this->subjects = array_values($subjects);
    }

    /**
     * @return Traversable<int, string>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->subjects);
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use InvalidArgumentException;
use IteratorAggregate;
use SensitiveParameter;
use SensitiveParameterValue;
use Traversable;

// The values a job could have copied into its text, so the forge can redact them before anything is posted.
/**
 * @implements IteratorAggregate<int, string>
 */
final readonly class JobCredentials implements IteratorAggregate
{
    // Each value sits in a SensitiveParameterValue, because a dump of what holds the credentials, such as a hand-back, would print a plain string.
    /** @var list<SensitiveParameterValue> */
    private array $held;

    public function __construct(#[SensitiveParameter] string ...$values)
    {
        foreach ($values as $value) {
            if ('' === $value) {
                throw new InvalidArgumentException('A credential has a value.');
            }
        }

        $this->held = array_map(static fn (#[SensitiveParameter] string $value): SensitiveParameterValue => new SensitiveParameterValue($value), array_values($values));
    }

    /**
     * @return Traversable<int, string>
     */
    public function getIterator(): Traversable
    {
        foreach ($this->held as $held) {
            yield $held->getValue();
        }
    }
}

<?php

declare(strict_types=1);

final class Reading
{
}

final class Metrics
{
}

final class Down
{
}

/**
 * @template-covariant T of Reading|Metrics = never
 */
final readonly class Check
{
    /**
     * @param T|Down $source
     */
    private function __construct(public Reading|Metrics|Down $source)
    {
    }

    /**
     * @template S of Reading|Metrics
     *
     * @param S $source
     *
     * @return self<S>
     */
    public static function passed(Reading|Metrics $source): self
    {
        return new self($source);
    }

    /**
     * @return self<never>
     */
    public static function unreadable(Down $down): self
    {
        return new self($down);
    }
}

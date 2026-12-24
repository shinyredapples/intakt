<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use stdClass;

// Read from the gate lines and never from the check's result, because bin/check prints a gate's line the moment that gate ends, so a check that timed out in its tests still shows which gates had finished.
final readonly class FinishedGates
{
    /**
     * @param list<string> $names
     */
    private function __construct(private array $names)
    {
    }

    public static function in(string $stepOutput): self
    {
        $names = [];

        foreach (explode("\n", $stepOutput) as $line) {
            $fields = json_decode($line);

            // Any verdict counts, because a failed gate has finished too, while a line cut short is no JSON and names none.
            if ($fields instanceof stdClass && is_string($fields->gate ?? null) && is_bool($fields->ok ?? null)) {
                $names[] = $fields->gate;
            }
        }

        return new self($names);
    }

    // False for a listing of another shape or without a gate, because it proves nothing about what finished.
    public function holdEveryStaticGateOf(string $listing): bool
    {
        $fields = json_decode($listing);
        $static = $fields instanceof stdClass ? $fields->static ?? null : null;

        if (!is_array($static) || [] === $static) {
            return false;
        }

        return array_all($static, fn (mixed $name): bool => in_array($name, $this->names, true));
    }
}

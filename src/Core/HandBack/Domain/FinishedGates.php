<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use stdClass;

// Read from the gate lines and never from the check's result, because bin/check prints a gate's line the moment that gate ends, so a check that timed out in its tests still shows which gates had finished.
final readonly class FinishedGates
{
    // Far above bin/check's longest gate line (10 findings of 300 characters), because the code under test writes this text and one huge line would decode to many times its size.
    private const int MAX_LINE_BYTES = 64 * 1024;

    private function __construct(private string $stepOutput)
    {
    }

    public static function in(string $stepOutput): self
    {
        return new self($stepOutput);
    }

    // False for a listing of another shape or without a gate, because it proves nothing about what finished.
    public function holdEveryStaticGateOf(string $listing): bool
    {
        $missing = self::staticGatesOf($listing);

        if ([] === $missing) {
            return false;
        }

        $length = strlen($this->stepOutput);

        // Line by line and never split as a whole, because an output of millions of short lines would take hundreds of MiB as an array.
        for ($start = 0; [] !== $missing && $start < $length; $start = $end + 1) {
            $end = strpos($this->stepOutput, "\n", $start);
            $end = false === $end ? $length : $end;
            $gate = $this->gateEndedIn($start, $end);

            if (null !== $gate) {
                unset($missing[$gate]);
            }
        }

        return [] === $missing;
    }

    // Keyed by name, so a gate that ended is struck off without a search.
    /**
     * @return array<true>
     */
    private static function staticGatesOf(string $listing): array
    {
        $static = self::fieldsOf($listing)['static'] ?? null;

        if (!is_array($static)) {
            return [];
        }

        $names = array_filter($static, is_string(...));

        return count($names) === count($static) ? array_fill_keys($names, true) : [];
    }

    // Objects inside stay objects, so an object never passes for the list of gates.
    /**
     * @return array<mixed>
     */
    private static function fieldsOf(string $line): array
    {
        $fields = strlen($line) > self::MAX_LINE_BYTES ? null : json_decode($line);

        return $fields instanceof stdClass ? get_object_vars($fields) : [];
    }

    // Any verdict counts, because a failed gate has finished too, while a line cut short is no JSON and names none.
    private function gateEndedIn(int $start, int $end): ?string
    {
        // Measured before the line is copied out, because one line can be the whole output.
        $fields = $end - $start > self::MAX_LINE_BYTES ? [] : self::fieldsOf(substr($this->stepOutput, $start, $end - $start));
        $gate = $fields['gate'] ?? null;

        return is_string($gate) && is_bool($fields['ok'] ?? null) ? $gate : null;
    }
}

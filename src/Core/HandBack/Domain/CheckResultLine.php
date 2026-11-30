<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use stdClass;

// Read from the check's log, which the code under test can write, so a line is read only when every part has the shape bin/check prints.
final readonly class CheckResultLine
{
    private const string GATE_NAME = '/\A[a-z][a-z0-9-]{0,63}\z/D';

    private const string STEP_HEADER = '$ ';

    /**
     * @param list<string> $passedGates
     */
    private function __construct(
        public array $passedGates,
        public ?int $testCount,
    ) {
    }

    // The last result line with the unbroken run of gate lines right before it, because a log holds the output of every step and bin/check prints its gate lines and then its result line with nothing between them.
    public static function in(string $log): ?self
    {
        $gates = [];
        $read = null;

        foreach (explode("\n", self::lastStepOf($log)) as $line) {
            $fields = self::fieldsOf($line);

            if (null !== $fields && array_key_exists('gate', $fields)) {
                $gates[] = $fields;

                continue;
            }

            $read = null !== $fields && array_key_exists('result', $fields) ? self::read($fields, $gates) : $read;
            $gates = [];
        }

        return $read;
    }

    // The check script writes a header line before each step, so a result line counts only for the step it follows: a last step that prints none leaves none.
    private static function lastStepOf(string $log): string
    {
        $header = strrpos("\n".$log, "\n".self::STEP_HEADER);

        return false === $header ? $log : substr($log, $header);
    }

    // Null for a line of another step's output. Objects inside stay objects, so an empty object never passes for an empty list.
    /**
     * @return ?array<mixed>
     */
    private static function fieldsOf(string $line): ?array
    {
        if (!str_starts_with($line, '{')) {
            return null;
        }

        $decoded = json_decode($line);

        // A JSON line cut short may be the last run's result line, so it counts as an unreadable one and leaves no earlier run's result standing.
        return $decoded instanceof stdClass ? get_object_vars($decoded) : ['result' => null];
    }

    /**
     * @param array<mixed>       $summary
     * @param list<array<mixed>> $gates
     */
    private static function read(array $summary, array $gates): ?self
    {
        $failed = $summary['failed'] ?? null;
        $tests = $summary['tests'] ?? null;

        // A reused pass ran no gate but audit, so its gate lines do not say which gates passed.
        if (!self::isGateList($failed) || ($summary['reused'] ?? false) !== false || !self::isCount($tests)) {
            return null;
        }

        if (($summary['result'] ?? null) !== ([] === $failed ? 'pass' : 'fail')) {
            return null;
        }

        $passed = self::passedOf($gates, $failed);

        return null === $passed ? null : new self($passed, $tests);
    }

    /**
     * @phpstan-assert-if-true list<string> $failed
     */
    private static function isGateList(mixed $failed): bool
    {
        if (!is_array($failed) || !array_is_list($failed)) {
            return false;
        }

        return array_all($failed, self::isGateName(...));
    }

    /**
     * @phpstan-assert-if-true string $name
     */
    private static function isGateName(mixed $name): bool
    {
        return is_string($name) && 1 === preg_match(self::GATE_NAME, $name);
    }

    /**
     * @phpstan-assert-if-true ?int $tests
     */
    private static function isCount(mixed $tests): bool
    {
        return null === $tests || (is_int($tests) && $tests >= 0);
    }

    /**
     * @param list<array<mixed>> $gates
     * @param list<string>       $failed
     *
     * @return ?list<string>
     */
    private static function passedOf(array $gates, array $failed): ?array
    {
        $passed = [];

        foreach ($gates as $gate) {
            if (!self::isGateName($gate['gate']) || !is_bool($gate['ok'] ?? null)) {
                return null;
            }

            if ($gate['ok'] && !in_array($gate['gate'], $failed, true)) {
                $passed[] = $gate['gate'];
            }
        }

        return array_values(array_unique($passed));
    }
}

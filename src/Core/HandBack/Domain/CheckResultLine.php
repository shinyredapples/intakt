<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use stdClass;

// Read from the check's log, which the code under test can write, so a line is read only when every part has the shape bin/check prints.
final readonly class CheckResultLine
{
    private const string GATE_NAME = '/\A[a-z][a-z0-9-]{0,63}\z/D';

    private const string CUT_SHORT = '/\A\{"(?:result|gate)"/';

    // Because json_decode refuses a property name that starts with a NUL byte, no decoded line can carry this key.
    private const string CUT_SHORT_KEY = "\0cut short";

    /**
     * @param list<string> $passedGates
     */
    private function __construct(
        public array $passedGates,
        public ?int $testCount,
    ) {
    }

    // The last result line with the gate lines since the result line before it, because a run may print more than one, and other output of the step may fall between a run's lines.
    public static function in(string $stepOutput): ?self
    {
        $gates = [];
        $read = null;

        foreach (explode("\n", $stepOutput) as $line) {
            $fields = self::fieldsOf($line);

            if (null !== $fields && array_key_exists('gate', $fields)) {
                $gates[] = $fields;
            } elseif (null !== $fields && self::isSummary($fields)) {
                $read = self::read($fields, $gates);
                $gates = [];
            }
        }

        return $read;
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

        if ($decoded instanceof stdClass) {
            return get_object_vars($decoded);
        }

        // A line cut short that starts as bin/check's lines do may be the last run's result, so it leaves no earlier run's result standing; other braced text is the step's own output.
        return 1 === preg_match(self::CUT_SHORT, $line) ? [self::CUT_SHORT_KEY => true] : null;
    }

    // Only a line cut short or one with bin/check's verdict and a list of gate names ends a run, so other braced output that names a result, such as a diagnostic, leaves the gate lines before it standing.
    /**
     * @param array<mixed> $fields
     */
    private static function isSummary(array $fields): bool
    {
        return array_key_exists(self::CUT_SHORT_KEY, $fields) || (in_array($fields['result'] ?? null, ['pass', 'fail'], true) && self::isGateList($fields['failed'] ?? null));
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

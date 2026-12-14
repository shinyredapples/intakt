<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use stdClass;

// Read from the check's log, which the code under test can write, so a line is read only when every part has the shape bin/check prints.
final readonly class CheckResultLine
{
    private const string NAME = '[a-z][a-z0-9-]{0,63}';

    private const string GATE_NAME = '/\A'.self::NAME.'\z/D';

    private const string CUT_SHORT = '/\A\{"(?:result|gate)"/';

    // Because bin/check writes its children's stderr, each line tagged with its gate, between its last gate line and its result line, such a line leaves the run standing.
    private const string CHILD_STDERR = '/\A\['.self::NAME.'\] /';

    /**
     * @param list<string> $passedGates
     */
    private function __construct(
        public array $passedGates,
        public ?int $testCount,
    ) {
    }

    // The last result line with the unbroken run of gate lines right before it, because bin/check prints its gate lines and then its result line with only its children's tagged stderr between them, and a run may print more than one.
    public static function in(string $stepOutput): ?self
    {
        $gates = [];
        $read = null;

        foreach (explode("\n", $stepOutput) as $line) {
            if (1 === preg_match(self::CHILD_STDERR, $line)) {
                continue;
            }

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
        return 1 === preg_match(self::CUT_SHORT, $line) ? ['result' => null] : null;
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

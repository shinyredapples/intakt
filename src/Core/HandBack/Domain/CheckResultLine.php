<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

// Read from the check's log, which the code under test can write, so a line is read only when every part has the shape bin/check prints.
final readonly class CheckResultLine
{
    private const string GATE_NAME = '/\A[a-z][a-z0-9-]{0,63}\z/D';

    /**
     * @param list<string> $passedGates
     */
    private function __construct(
        public array $passedGates,
        public ?int $testCount,
    ) {
    }

    // The last result line with the gate lines printed since the one before it, because a log holds the output of every step and only bin/check's own run ends in a result line.
    public static function in(string $log): ?self
    {
        $gates = [];
        $read = null;

        foreach (explode("\n", $log) as $line) {
            $decoded = self::objectOf($line);

            if (array_key_exists('gate', $decoded)) {
                $gates[] = $decoded;

                continue;
            }

            if (array_key_exists('result', $decoded)) {
                $read = self::read($decoded, $gates);
                $gates = [];
            }
        }

        return $read;
    }

    // Empty for a line that is no JSON object, because such a line is the output of another step.
    /**
     * @return array<mixed>
     */
    private static function objectOf(string $line): array
    {
        if (!str_starts_with($line, '{')) {
            return [];
        }

        $decoded = json_decode($line, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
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

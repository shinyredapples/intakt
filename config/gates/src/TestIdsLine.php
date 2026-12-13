<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;

// Because a child prints its test ids only for a run that writes the raw report, the parent then requires that second line and otherwise refuses it.
enum TestIdsLine: string
{
    case Asked = 'asked';
    case NotAsked = 'not asked';

    // Because only the exact bytes GateResult::toTestIdsJson() writes may pass, anything else leaves no output, which fails the gate.
    /**
     * @return array{?string, list<string>}
     */
    public function splitFrom(string $output): array
    {
        if (self::NotAsked === $this) {
            return [$output, []];
        }

        $cut = str_ends_with($output, "\n") && strlen($output) > 1 ? strrpos($output, "\n", -2) : false;
        $tests = false === $cut ? null : self::testIdsIn(substr($output, $cut + 1, -1));

        return false === $cut || null === $tests ? [null, []] : [substr($output, 0, $cut + 1), $tests];
    }

    /**
     * @return ?list<string>
     */
    private static function testIdsIn(string $line): ?array
    {
        $decoded = json_decode($line, true);
        $tests = is_array($decoded) && ['tests'] === array_keys($decoded) && self::isEncodedAs($decoded, $line) ? $decoded['tests'] : null;

        $strings = is_array($tests) && array_is_list($tests) ? array_values(array_filter($tests, is_string(...))) : null;

        return null !== $strings && count($strings) === count($tests) ? $strings : null;
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private static function isEncodedAs(array $decoded, string $line): bool
    {
        try {
            return $line === json_encode($decoded, GateResult::JSON_FLAGS);
        } catch (JsonException) {
            return false;
        }
    }
}

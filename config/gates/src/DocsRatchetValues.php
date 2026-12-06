<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;
use stdClass;

// Because a malformed list must fail the gate with a finding, every shape these readers do not expect gives null instead of an error.
final readonly class DocsRatchetValues
{
    private const string KEY = '/\A[0-9a-f]{16}\z/';
    private const int DEPTH = 4;

    /**
     * @return ?array<int|string, mixed>
     */
    public static function fields(string $json): ?array
    {
        try {
            // Decoded into objects, because associative arrays would let a JSON list stand in for an object.
            return self::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return ?array<int|string, mixed>
     */
    public static function fieldsOf(mixed $value): ?array
    {
        return $value instanceof stdClass ? get_object_vars($value) : null;
    }

    /**
     * @param array<mixed> $keys
     *
     * @return ?array<int|string, int>
     */
    public static function keyCountsOf(array $keys): ?array
    {
        $counts = [];

        foreach ($keys as $key => $words) {
            if (1 !== preg_match(self::KEY, (string) $key) || !self::isCount($words)) {
                return null;
            }

            $counts[$key] = $words;
        }

        return $counts;
    }

    /**
     * @phpstan-assert-if-true int $words
     */
    public static function isCount(mixed $words): bool
    {
        return is_int($words) && $words > 0;
    }
}

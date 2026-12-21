<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use JsonException;
use stdClass;

// Checked by plain code before anything trusts it, because the builder wrote the text and it becomes the body of a task issue that a later build reads.
final readonly class BuildRemainder
{
    // In the checkout root next to PR.md, because the build script copies only what the builder leaves there.
    public const string FILE = 'REMAINDER.json';

    // Limits, because a steered builder could otherwise fill the issue list; a real remainder is a title and a few paragraphs.
    public const int MAX_TITLE_BYTES = 200;

    public const int MAX_BODY_BYTES = 8192;

    // Larger than both fields together, so only an oversized field is named as the cause.
    private const int MAX_BYTES = 16384;

    private function __construct(
        public string $title,
        public string $body,
    ) {
    }

    /**
     * @throws RemainderRefused
     */
    public static function fromHandedBack(string $text): self
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw RemainderRefused::tooLong('file', self::MAX_BYTES);
        }

        $data = self::decoded($text);
        $title = self::fieldOf($data, 'title', self::MAX_TITLE_BYTES);
        $body = self::fieldOf($data, 'body', self::MAX_BODY_BYTES);

        // \R in Unicode mode, because U+0085, U+2028 and U+2029 break a line as well as CR and LF do.
        return 0 === preg_match('/\R/u', $title) ? new self($title, $body) : throw RemainderRefused::titleNotOneLine();
    }

    /**
     * @return array<mixed>
     */
    private static function decoded(string $text): array
    {
        // Decoded to objects, so a JSON list is never read as the fields.
        try {
            $data = json_decode($text, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw RemainderRefused::notJson();
        }

        return $data instanceof stdClass ? get_object_vars($data) : throw RemainderRefused::notJson();
    }

    /**
     * @param array<mixed> $data
     *
     * @throws RemainderRefused
     */
    private static function fieldOf(array $data, string $name, int $limit): string
    {
        $value = $data[$name] ?? null;
        $text = is_string($value) ? trim($value) : '';

        if ('' === $text) {
            throw RemainderRefused::emptyField($name);
        }

        return strlen($text) > $limit ? throw RemainderRefused::tooLong($name, $limit) : $text;
    }
}

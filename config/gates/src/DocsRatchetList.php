<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;
use stdClass;

final readonly class DocsRatchetList
{
    public const string PATH = 'ratchet/docs.json';
    public const string SHAPE = '{"cleanup": "#<issue>", "paragraphs": {"<page>.md": {"<16 hex key>": <words>}}, "pages": {"<page>.md": <words>}, "summaries": ["<page>.md"]}';

    private const string KEY = '/\A[0-9a-f]{16}\z/';
    private const string CLEANUP_ISSUE = '/\A#[1-9][0-9]*\z/';
    private const array SECTIONS = ['cleanup', 'pages', 'paragraphs'];
    private const string SUMMARIES = 'summaries';
    private const int DEPTH = 4;

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<string, array<int|string, int>> $paragraphs
     * @param array<string, int>                    $pages
     * @param ?list<string>                         $summaries
     */
    private function __construct(
        public string $cleanup,
        public array $paragraphs,
        public array $pages,
        public ?array $summaries,
    ) {
    }

    // Because a deleted key would read as a list from before the summary rule and let the next change add any entry, the checked tree must list summaries.
    public static function fromJson(string $json): ?self
    {
        $list = self::parsed($json);

        return null === $list?->summaries ? null : $list;
    }

    // Because a target branch may still hold a list written before the summary rule, such a list reads with null summaries.
    public static function fromTargetJson(string $json): ?self
    {
        return self::parsed($json);
    }

    // Because a malformed list must fail the gate with a finding, every shape it does not expect gives null instead of an error.
    private static function parsed(string $json): ?self
    {
        try {
            // Decoded into objects, because associative arrays would let a JSON list stand in for an object.
            $decoded = self::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }

        $listsSummaries = null !== $decoded && array_key_exists(self::SUMMARIES, $decoded);

        if (null === $decoded || self::SECTIONS !== self::sortedKeys(array_diff_key($decoded, [self::SUMMARIES => true]))) {
            return null;
        }

        // Because every ratchet list names its one open cleanup issue (docs/design/04-constraints.md), a list without one is malformed.
        $cleanup = $decoded['cleanup'];
        $paragraphs = self::paragraphsOf(self::fieldsOf($decoded['paragraphs']));
        $pages = self::countsOf(self::fieldsOf($decoded['pages']));
        $summaries = $listsSummaries ? self::pathsOf($decoded[self::SUMMARIES]) : null;

        if (!is_string($cleanup) || 1 !== preg_match(self::CLEANUP_ISSUE, $cleanup) || null === $paragraphs || null === $pages || ($listsSummaries && null === $summaries)) {
            return null;
        }

        return new self($cleanup, $paragraphs, $pages, $summaries);
    }

    public function paragraphCeiling(string $page, string $key): ?int
    {
        return $this->paragraphs[$page][$key] ?? null;
    }

    public function listsSummary(string $page): bool
    {
        return in_array($page, $this->summaries ?? [], true);
    }

    public function pageCeiling(string $page): ?int
    {
        return $this->pages[$page] ?? null;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    private static function fieldsOf(mixed $value): ?array
    {
        return $value instanceof stdClass ? get_object_vars($value) : null;
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return list<int|string>
     */
    private static function sortedKeys(array $decoded): array
    {
        $keys = array_keys($decoded);
        sort($keys);

        return $keys;
    }

    /**
     * @param ?array<int|string, mixed> $section
     *
     * @return ?array<string, array<int|string, int>>
     */
    private static function paragraphsOf(?array $section): ?array
    {
        if (null === $section) {
            return null;
        }

        $paragraphs = [];

        foreach ($section as $page => $value) {
            $keys = self::fieldsOf($value);
            $counts = self::isMarkdownPath($page) && null !== $keys && [] !== $keys ? self::keyCountsOf($keys) : null;

            if (null === $counts) {
                return null;
            }

            $paragraphs[$page] = $counts;
        }

        return $paragraphs;
    }

    /**
     * @param ?array<int|string, mixed> $section
     *
     * @return ?array<string, int>
     */
    private static function countsOf(?array $section): ?array
    {
        if (null === $section) {
            return null;
        }

        $counts = [];

        foreach ($section as $page => $words) {
            if (!self::isMarkdownPath($page) || !self::isCount($words)) {
                return null;
            }

            $counts[$page] = $words;
        }

        return $counts;
    }

    /**
     * @return ?list<string>
     */
    private static function pathsOf(mixed $section): ?array
    {
        if (!is_array($section) || !array_is_list($section)) {
            return null;
        }

        $paths = [];

        foreach ($section as $page) {
            // A page listed twice is a mistake the list would otherwise carry silently.
            if (!self::isMarkdownPath($page) || in_array($page, $paths, true)) {
                return null;
            }

            $paths[] = $page;
        }

        return $paths;
    }

    /**
     * @phpstan-assert-if-true string $page
     */
    private static function isMarkdownPath(mixed $page): bool
    {
        // Checked before the name becomes a key of this list, since a numeric name such as "1" arrives as an integer.
        return is_string($page) && str_ends_with($page, '.md');
    }

    /**
     * @param array<mixed> $keys
     *
     * @return ?array<int|string, int>
     */
    private static function keyCountsOf(array $keys): ?array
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
    private static function isCount(mixed $words): bool
    {
        return is_int($words) && $words > 0;
    }
}

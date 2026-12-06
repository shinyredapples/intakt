<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;
use stdClass;

final readonly class DocsRatchetList
{
    public const string PATH = 'ratchet/docs.json';
    public const string DIRECTORY = 'ratchet/docs/';
    public const string CLEANUP_FILE = 'ratchet/docs/cleanup.json';
    public const string SHAPE = 'ratchet/docs/cleanup.json as {"cleanup": "#<issue>"} and one file ratchet/docs/<page>.md.json per page as {"paragraphs": {"<16 hex key>": <words>}, "pages": <words>}';
    private const string LEGACY_SHAPE = '{"cleanup": "#<issue>", "paragraphs": {"<page>.md": {"<16 hex key>": <words>}}, "pages": {"<page>.md": <words>}}';
    private const string PAGE_FILE_SUFFIX = '.md.json';

    private const string KEY = '/\A[0-9a-f]{16}\z/';
    private const string CLEANUP_ISSUE = '/\A#[1-9][0-9]*\z/';
    private const array SECTIONS = ['cleanup', 'pages', 'paragraphs'];
    private const int DEPTH = 4;

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<string, array<int|string, int>> $paragraphs
     * @param array<string, int>                    $pages
     */
    private function __construct(
        public string $cleanup,
        public array $paragraphs,
        public array $pages,
        public bool $legacy = false,
    ) {
    }

    // Because a malformed list must fail the gate with a finding, every shape it does not expect gives null instead of an error.
    public static function fromJson(string $json): ?self
    {
        try {
            // Decoded into objects, because associative arrays would let a JSON list stand in for an object.
            $decoded = self::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }

        if (null === $decoded || self::SECTIONS !== self::sortedKeys($decoded)) {
            return null;
        }

        // Because every ratchet list names its one open cleanup issue (docs/design/04-constraints.md), a list without one is malformed.
        $cleanup = $decoded['cleanup'];
        $paragraphs = self::paragraphsOf(self::fieldsOf($decoded['paragraphs']));
        $pages = self::countsOf(self::fieldsOf($decoded['pages']));

        if (!is_string($cleanup) || 1 !== preg_match(self::CLEANUP_ISSUE, $cleanup) || null === $paragraphs || null === $pages) {
            return null;
        }

        return new self($cleanup, $paragraphs, $pages, true);
    }

    /**
     * @param array<string, string> $files the content of each file under ratchet/docs/, and of ratchet/docs.json when it exists, by repository path
     *
     * @return self|string the path of the file that is missing or malformed
     */
    public static function fromFiles(array $files): self|string
    {
        $pageFiles = array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, self::DIRECTORY) && self::CLEANUP_FILE !== $path);

        // Transition: until the list is split into files, a tree without any of them keeps its single file.
        if ([] === $pageFiles && !isset($files[self::CLEANUP_FILE]) && isset($files[self::PATH])) {
            return self::fromJson($files[self::PATH]) ?? self::PATH;
        }

        $cleanup = self::cleanupOf($files[self::CLEANUP_FILE] ?? null);

        if (null === $cleanup) {
            return self::CLEANUP_FILE;
        }

        sort($pageFiles);
        $paragraphs = [];
        $pages = [];

        foreach ($pageFiles as $path) {
            $page = self::pageOfFile($path);
            $entries = null === $page ? null : self::pageFileOf($files[$path]);

            if (null === $page || null === $entries) {
                return $path;
            }

            if ([] !== $entries['paragraphs']) {
                $paragraphs[$page] = $entries['paragraphs'];
            }

            if (null !== $entries['pages']) {
                $pages[$page] = $entries['pages'];
            }
        }

        return new self($cleanup, $paragraphs, $pages);
    }

    public static function malformedFinding(string $file): string
    {
        return $file.': malformed, expected '.(self::PATH === $file ? self::LEGACY_SHAPE : self::SHAPE).' with the cleanup issue as #<number>, each page a path ending in .md and each count a positive whole number, and no file without entries';
    }

    public function fileOf(string $page): string
    {
        return $this->legacy ? self::PATH : self::DIRECTORY.$page.'.json';
    }

    public function cleanupFile(): string
    {
        return $this->legacy ? self::PATH : self::CLEANUP_FILE;
    }

    public function paragraphCeiling(string $page, string $key): ?int
    {
        return $this->paragraphs[$page][$key] ?? null;
    }

    public function pageCeiling(string $page): ?int
    {
        return $this->pages[$page] ?? null;
    }

    private static function cleanupOf(?string $json): ?string
    {
        $fields = null === $json ? null : self::decodedFields($json);
        $cleanup = $fields['cleanup'] ?? null;

        return null !== $fields && ['cleanup'] === array_keys($fields) && is_string($cleanup) && 1 === preg_match(self::CLEANUP_ISSUE, $cleanup) ? $cleanup : null;
    }

    private static function pageOfFile(string $path): ?string
    {
        $page = substr($path, strlen(self::DIRECTORY), -strlen('.json'));

        return str_ends_with($path, self::PAGE_FILE_SUFFIX) && strlen($path) > strlen(self::DIRECTORY.self::PAGE_FILE_SUFFIX) ? $page : null;
    }

    // Because an empty file would only be a leftover, a file must hold at least one entry.
    /**
     * @return ?array{paragraphs: array<int|string, int>, pages: ?int}
     */
    private static function pageFileOf(string $json): ?array
    {
        $fields = self::decodedFields($json);

        if (null === $fields || [] === $fields || [] !== array_diff(array_keys($fields), ['pages', 'paragraphs'])) {
            return null;
        }

        $keys = isset($fields['paragraphs']) ? self::fieldsOf($fields['paragraphs']) : [];
        $paragraphs = [] === $keys || null === $keys ? null : self::keyCountsOf($keys);
        $pages = $fields['pages'] ?? null;

        if (isset($fields['paragraphs']) && null === $paragraphs || null !== $pages && !self::isCount($pages)) {
            return null;
        }

        return ['paragraphs' => $paragraphs ?? [], 'pages' => $pages];
    }

    /**
     * @return ?array<int|string, mixed>
     */
    private static function decodedFields(string $json): ?array
    {
        try {
            return self::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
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
     * @phpstan-assert-if-true string $page
     */
    private static function isMarkdownPath(int|string $page): bool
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

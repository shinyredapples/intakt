<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;
use stdClass;

final readonly class DocsRatchetList
{
    public const string PATH = 'ratchet/docs.json';
    public const string DIRECTORY = 'ratchet/docs/';
    public const string CLEANUP_PATH = 'ratchet/docs/cleanup.json';
    public const string SHAPE = 'ratchet/docs/cleanup.json {"cleanup": "#<issue>"} and one ratchet/docs/<page>.md.json per listed page {"paragraphs": {"<16 hex key>": <words>}, "pages": <words>} (until the list is split, ratchet/docs.json {"cleanup": "#<issue>", "paragraphs": {"<page>.md": {"<16 hex key>": <words>}}, "pages": {"<page>.md": <words>}})';

    private const string KEY = '/\A[0-9a-f]{16}\z/';
    private const string CLEANUP_ISSUE = '/\A#[1-9][0-9]*\z/';
    private const array SECTIONS = ['cleanup', 'pages', 'paragraphs'];
    private const int DEPTH = 4;
    private const string PAGE_FILE_SUFFIX = '.json';

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<string, array<int|string, int>> $paragraphs
     * @param array<string, int>                    $pages
     */
    private function __construct(
        public string $cleanup,
        public array $paragraphs,
        public array $pages,
        public DocsRatchetLayout $layout = DocsRatchetLayout::Legacy,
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

        return new self($cleanup, $paragraphs, $pages);
    }

    // Because a tree is only its list files, the argument holds the contents under ratchet/docs/ and of ratchet/docs.json by repository path.
    /**
     * @param array<string, string> $files
     */
    public static function fromFiles(array $files): ?self
    {
        // Because a split tree never falls back to the legacy file, any file under ratchet/docs/ decides the layout.
        if (self::isSplit($files)) {
            return self::fromSplitFiles($files);
        }

        return isset($files[self::PATH]) ? self::fromJson($files[self::PATH]) : null;
    }

    /**
     * @param array<string, string> $files
     */
    public static function isSplit(array $files): bool
    {
        return [] !== array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, self::DIRECTORY));
    }

    public function fileOf(string $page): string
    {
        return DocsRatchetLayout::Split === $this->layout ? self::DIRECTORY.$page.self::PAGE_FILE_SUFFIX : self::PATH;
    }

    public function cleanupFile(): string
    {
        return DocsRatchetLayout::Split === $this->layout ? self::CLEANUP_PATH : self::PATH;
    }

    public function listsPage(string $page): bool
    {
        return isset($this->paragraphs[$page]) || isset($this->pages[$page]);
    }

    public function paragraphCeiling(string $page, string $key): ?int
    {
        return $this->paragraphs[$page][$key] ?? null;
    }

    public function pageCeiling(string $page): ?int
    {
        return $this->pages[$page] ?? null;
    }

    /**
     * @param array<string, string> $files
     */
    private static function fromSplitFiles(array $files): ?self
    {
        $cleanup = self::cleanupOf($files[self::CLEANUP_PATH] ?? null);
        $paragraphs = [];
        $pages = [];

        foreach ($files as $path => $json) {
            if (self::CLEANUP_PATH === $path) {
                continue;
            }

            $page = self::pageOf($path);
            $entries = null === $page ? null : self::pageEntriesOf($json);

            if (null === $page || null === $entries) {
                return null;
            }

            $paragraphs[$page] = $entries['paragraphs'];

            if (null !== $entries['pages']) {
                $pages[$page] = $entries['pages'];
            }
        }

        return null === $cleanup ? null : new self($cleanup, $paragraphs, $pages, DocsRatchetLayout::Split);
    }

    private static function cleanupOf(?string $json): ?string
    {
        $decoded = null === $json ? null : self::decode($json);

        if (null === $decoded || ['cleanup'] !== array_keys($decoded)) {
            return null;
        }

        $cleanup = $decoded['cleanup'];

        return is_string($cleanup) && 1 === preg_match(self::CLEANUP_ISSUE, $cleanup) ? $cleanup : null;
    }

    // The page is the path under ratchet/docs/ without the .json suffix, so a file for anything else than a Markdown page is malformed.
    private static function pageOf(string $path): ?string
    {
        if (!str_starts_with($path, self::DIRECTORY) || !str_ends_with($path, self::PAGE_FILE_SUFFIX)) {
            return null;
        }

        $page = substr($path, strlen(self::DIRECTORY), -strlen(self::PAGE_FILE_SUFFIX));

        return self::isMarkdownPath($page) && '.md' !== $page && !str_contains('/'.$page, '/../') && !str_contains('/'.$page, '//') ? $page : null;
    }

    /**
     * @return ?array{paragraphs: array<int|string, int>, pages: ?int}
     */
    private static function pageEntriesOf(string $json): ?array
    {
        $decoded = self::decode($json);

        if (null === $decoded || [] !== array_diff(array_keys($decoded), ['paragraphs', 'pages'])) {
            return null;
        }

        $keys = array_key_exists('paragraphs', $decoded) ? self::fieldsOf($decoded['paragraphs']) : [];
        $paragraphs = null === $keys ? null : self::keyCountsOf($keys);
        $pages = $decoded['pages'] ?? null;

        if (null === $paragraphs || (array_key_exists('pages', $decoded) && !self::isCount($pages))) {
            return null;
        }

        return ['paragraphs' => $paragraphs, 'pages' => $pages];
    }

    /**
     * @return ?array<int|string, mixed>
     */
    private static function decode(string $json): ?array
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

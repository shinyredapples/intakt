<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class DocsRatchetList
{
    public const string PATH = 'ratchet/docs.json';
    public const string DIRECTORY = 'ratchet/docs/';
    public const string CLEANUP_FILE = 'ratchet/docs/cleanup.json';
    public const string SHAPE = 'ratchet/docs/cleanup.json as {"cleanup": "#<issue>"} and one file ratchet/docs/<page>.md.json per page as {"paragraphs": {"<16 hex key>": <words>}, "pages": <words>}';

    private const string LEGACY_SHAPE = '{"cleanup": "#<issue>", "paragraphs": {"<page>.md": {"<16 hex key>": <words>}}, "pages": {"<page>.md": <words>}}';
    private const string PAGE_FILE_SUFFIX = '.md.json';
    private const string CLEANUP_ISSUE = '/\A#[1-9][0-9]*\z/';
    private const array SECTIONS = ['cleanup', 'pages', 'paragraphs'];

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<string, array<int|string, int>> $paragraphs
     * @param array<string, int>                    $pages
     */
    private function __construct(
        public string $cleanup,
        public array $paragraphs,
        public array $pages,
        public DocsRatchetLayout $layout,
    ) {
    }

    // Because a malformed list must fail the gate with a finding, every shape it does not expect gives null instead of an error.
    public static function fromJson(string $json): ?self
    {
        $decoded = DocsRatchetValues::fields($json);

        if (null === $decoded || self::SECTIONS !== self::sortedKeys($decoded)) {
            return null;
        }

        // Because every ratchet list names its one open cleanup issue (docs/design/04-constraints.md), a list without one is malformed.
        $cleanup = $decoded['cleanup'];
        $paragraphs = self::paragraphsOf(DocsRatchetValues::fieldsOf($decoded['paragraphs']));
        $pages = self::countsOf(DocsRatchetValues::fieldsOf($decoded['pages']));

        if (!is_string($cleanup) || 1 !== preg_match(self::CLEANUP_ISSUE, $cleanup) || null === $paragraphs || null === $pages) {
            return null;
        }

        return new self($cleanup, $paragraphs, $pages, DocsRatchetLayout::Legacy);
    }

    // Because a failure names its file, the string result is the path of the file that is missing or malformed; files are keyed by repository path, so a page file is told from the cleanup file by name alone.
    /**
     * @param array<string, string> $files
     */
    public static function fromFiles(array $files): self|string
    {
        $split = array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, self::DIRECTORY));

        // Transition: until the list is split into files, a tree without any of them keeps its single file.
        if ([] === $split && isset($files[self::PATH])) {
            return self::fromJson($files[self::PATH]) ?? self::PATH;
        }

        return self::fromSplitFiles($files);
    }

    // Because a change must not bring the single file back once the target branch is split, such a tree is read without the transition.
    /**
     * @param array<string, string> $files
     */
    public static function fromSplitFiles(array $files): self|string
    {
        $cleanup = self::cleanupOf($files[self::CLEANUP_FILE] ?? null);

        if (null === $cleanup) {
            return self::CLEANUP_FILE;
        }

        $pageFiles = array_values(array_filter(array_keys($files), static fn (string $path): bool => str_starts_with($path, self::DIRECTORY) && self::CLEANUP_FILE !== $path));
        sort($pageFiles);
        $byPage = [];

        foreach ($pageFiles as $path) {
            $page = self::pageOfFile($path);
            $file = null === $page ? null : DocsRatchetPageFile::fromJson($files[$path]);

            if (!$file instanceof DocsRatchetPageFile) {
                return $path;
            }

            $byPage[$page] = $file;
        }

        return new self(
            $cleanup,
            array_filter(array_map(static fn (DocsRatchetPageFile $file): array => $file->paragraphs, $byPage), static fn (array $paragraphs): bool => [] !== $paragraphs),
            array_filter(array_map(static fn (DocsRatchetPageFile $file): ?int => $file->pages, $byPage), static fn (?int $pages): bool => null !== $pages),
            DocsRatchetLayout::Split,
        );
    }

    public static function malformedFinding(string $file): string
    {
        return $file.': malformed, expected '.(self::PATH === $file ? self::LEGACY_SHAPE : self::SHAPE).' with the cleanup issue as #<number>, each page a path ending in .md and each count a positive whole number, and no file without entries';
    }

    public function fileOf(string $page): string
    {
        return DocsRatchetLayout::Legacy === $this->layout ? self::PATH : self::DIRECTORY.$page.'.json';
    }

    public function cleanupFile(): string
    {
        return DocsRatchetLayout::Legacy === $this->layout ? self::PATH : self::CLEANUP_FILE;
    }

    // Because a path listed on the target branch keeps its own entries, a page renamed onto it does not bring its old ones there; $renamed maps old paths to new ones.
    /**
     * @param array<string, string> $renamed
     */
    public function withRenamedPages(array $renamed): self
    {
        return new self($this->cleanup, $this->renamedIn($this->paragraphs, $renamed), $this->renamedIn($this->pages, $renamed), $this->layout);
    }

    /**
     * @return list<string>
     */
    public function listedPages(): array
    {
        return array_values(array_unique([...array_keys($this->paragraphs), ...array_keys($this->pages)]));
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
     * @template T
     *
     * @param array<string, T>      $entries
     * @param array<string, string> $renamed
     *
     * @return array<string, T>
     */
    private function renamedIn(array $entries, array $renamed): array
    {
        $moved = $entries;

        foreach (array_filter($renamed, static fn (string $new, string $old): bool => isset($entries[$old]) && !isset($entries[$new]), ARRAY_FILTER_USE_BOTH) as $old => $new) {
            $moved[$new] = $entries[$old];
            unset($moved[$old]);
        }

        return $moved;
    }

    private static function cleanupOf(?string $json): ?string
    {
        $fields = null === $json ? null : DocsRatchetValues::fields($json);
        $cleanup = $fields['cleanup'] ?? null;

        return ['cleanup'] === array_keys($fields ?? []) && is_string($cleanup) && 1 === preg_match(self::CLEANUP_ISSUE, $cleanup) ? $cleanup : null;
    }

    private static function pageOfFile(string $path): ?string
    {
        $tooShort = strlen($path) <= strlen(self::DIRECTORY.self::PAGE_FILE_SUFFIX);

        return $tooShort || !str_ends_with($path, self::PAGE_FILE_SUFFIX) ? null : substr($path, strlen(self::DIRECTORY), -strlen('.json'));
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
            $keys = DocsRatchetValues::fieldsOf($value);
            $counts = self::isMarkdownPath($page) && null !== $keys && [] !== $keys ? DocsRatchetValues::keyCountsOf($keys) : null;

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
            if (!self::isMarkdownPath($page) || !DocsRatchetValues::isCount($words)) {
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
}

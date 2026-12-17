<?php

declare(strict_types=1);

namespace Intakt\Gates;

use stdClass;

final readonly class DocsRatchetList
{
    public const string PAGE_FILE_SUFFIX = '.json';
    public const string DIRECTORY = 'ratchet/docs/';
    public const string CLEANUP_PATH = 'ratchet/docs/cleanup.json';
    public const string SHAPE = 'ratchet/docs/cleanup.json {"cleanup": "#<issue>"} and one ratchet/docs/<page>.md.json per listed page {"paragraphs": {"<16 hex key>": <words>}, "pages": <words>}';
    public const string CLEANUP_ISSUE = '/\A#[1-9][0-9]*\z/';

    private const string KEY = '/\A[0-9a-f]{16}\z/';

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<string, array<int|string, int>> $paragraphs
     * @param array<string, int>                    $pages
     */
    public function __construct(
        public string $cleanup,
        public array $paragraphs,
        public array $pages,
    ) {
    }

    // Because a tree is only its list files, the argument holds the contents under ratchet/docs/ by repository path.
    /**
     * @param array<string, string> $files
     */
    public static function fromFiles(array $files): ?self
    {
        return new DocsSplitFiles()->listOf($files);
    }

    public function fileOf(string $page): string
    {
        return self::DIRECTORY.$page.self::PAGE_FILE_SUFFIX;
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
     * @return list<string>
     */
    public function listedPages(): array
    {
        return array_values(array_unique([...array_keys($this->paragraphs), ...array_keys($this->pages)]));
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

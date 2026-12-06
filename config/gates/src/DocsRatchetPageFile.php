<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because the page is named by the file's path, its file holds only the entries of that one page.
final readonly class DocsRatchetPageFile
{
    private const array SECTIONS = ['pages', 'paragraphs'];

    // Because PHP turns a key of only digits into an integer, a listed paragraph key may come back as one.
    /**
     * @param array<int|string, int> $paragraphs
     */
    private function __construct(
        public array $paragraphs,
        public ?int $pages,
    ) {
    }

    // Because an empty file would only be a leftover, a file must hold at least one entry.
    public static function fromJson(string $json): ?self
    {
        $fields = DocsRatchetValues::fields($json);

        if (null === $fields || [] === $fields || [] !== array_diff(array_keys($fields), self::SECTIONS)) {
            return null;
        }

        $paragraphs = self::paragraphsOf($fields);
        // Because a JSON null is no count, a present member must hold one; only an absent member means the page has no page entry.
        $pages = array_key_exists('pages', $fields) ? $fields['pages'] : null;

        if (null === $paragraphs || array_key_exists('pages', $fields) && !DocsRatchetValues::isCount($pages)) {
            return null;
        }

        return new self($paragraphs, $pages);
    }

    /**
     * @param array<int|string, mixed> $fields
     *
     * @return ?array<int|string, int>
     */
    private static function paragraphsOf(array $fields): ?array
    {
        if (!array_key_exists('paragraphs', $fields)) {
            return [];
        }

        $keys = DocsRatchetValues::fieldsOf($fields['paragraphs']);

        return null === $keys || [] === $keys ? null : DocsRatchetValues::keyCountsOf($keys);
    }
}

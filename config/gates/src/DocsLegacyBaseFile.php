<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;

// Because the change that splits the list must still be compared with a target branch that holds only the shared file, that file is read there and nowhere else.
final readonly class DocsLegacyBaseFile
{
    public const string PATH = 'ratchet/docs.json';

    private const array SECTIONS = ['cleanup', 'pages', 'paragraphs'];
    private const int DEPTH = 4;

    // Because a malformed list must fail the gate with a finding, every shape it does not expect gives null instead of an error.
    public function listOf(string $json): ?DocsRatchetList
    {
        try {
            // Decoded into objects, because associative arrays would let a JSON list stand in for an object.
            $decoded = DocsRatchetList::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }

        if (null === $decoded || self::SECTIONS !== $this->sortedKeys($decoded)) {
            return null;
        }

        $cleanup = $decoded['cleanup'];
        $paragraphs = $this->paragraphsOf(DocsRatchetList::fieldsOf($decoded['paragraphs']));
        $pages = $this->countsOf(DocsRatchetList::fieldsOf($decoded['pages']));

        if (!is_string($cleanup) || 1 !== preg_match(DocsRatchetList::CLEANUP_ISSUE, $cleanup) || null === $paragraphs || null === $pages) {
            return null;
        }

        return new DocsRatchetList($cleanup, $paragraphs, $pages);
    }

    /**
     * @param array<mixed> $decoded
     *
     * @return list<int|string>
     */
    private function sortedKeys(array $decoded): array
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
    private function paragraphsOf(?array $section): ?array
    {
        if (null === $section) {
            return null;
        }

        $paragraphs = [];

        foreach ($section as $page => $value) {
            $keys = DocsRatchetList::fieldsOf($value);
            $counts = $this->isMarkdownPath($page) && null !== $keys && [] !== $keys ? DocsRatchetList::keyCountsOf($keys) : null;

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
    private function countsOf(?array $section): ?array
    {
        if (null === $section) {
            return null;
        }

        $counts = [];

        foreach ($section as $page => $words) {
            if (!$this->isMarkdownPath($page) || !DocsRatchetList::isCount($words)) {
                return null;
            }

            $counts[$page] = $words;
        }

        return $counts;
    }

    /**
     * @phpstan-assert-if-true string $page
     */
    private function isMarkdownPath(int|string $page): bool
    {
        // Checked before the name becomes a key of this list, since a numeric name such as "1" arrives as an integer.
        return is_string($page) && str_ends_with($page, '.md');
    }
}

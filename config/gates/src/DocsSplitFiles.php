<?php

declare(strict_types=1);

namespace Intakt\Gates;

use JsonException;

final readonly class DocsSplitFiles
{
    private const int DEPTH = 4;
    private const array PAGE_FILE_KEYS = ['paragraphs', 'pages'];

    /**
     * @param array<string, string> $files
     */
    public function listOf(array $files): ?DocsRatchetList
    {
        // Because a split tree is read as split only, a leftover ratchet/docs.json is no page file and is not read.
        $files = array_filter($files, static fn (string $path): bool => str_starts_with($path, DocsRatchetList::DIRECTORY), ARRAY_FILTER_USE_KEY);
        $cleanup = $this->cleanupOf($files[DocsRatchetList::CLEANUP_PATH] ?? null);
        unset($files[DocsRatchetList::CLEANUP_PATH]);
        $paragraphs = [];
        $pages = [];

        foreach ($files as $path => $json) {
            $entries = $this->entriesOf($path, $json);

            if (null === $entries) {
                return null;
            }

            $paragraphs[$entries['page']] = $entries['paragraphs'];

            if (null !== $entries['pages']) {
                $pages[$entries['page']] = $entries['pages'];
            }
        }

        return null === $cleanup ? null : new DocsRatchetList($cleanup, $paragraphs, $pages, DocsRatchetLayout::Split);
    }

    private function cleanupOf(?string $json): ?string
    {
        $decoded = null === $json ? null : $this->decode($json);

        if (null === $decoded || ['cleanup'] !== array_keys($decoded)) {
            return null;
        }

        $cleanup = $decoded['cleanup'];

        return is_string($cleanup) && 1 === preg_match(DocsRatchetList::CLEANUP_ISSUE, $cleanup) ? $cleanup : null;
    }

    /**
     * @return ?array{page: string, paragraphs: array<int|string, int>, pages: ?int}
     */
    private function entriesOf(string $path, string $json): ?array
    {
        $page = $this->pageOf($path);
        $decoded = $this->decode($json);

        if (null === $page || null === $decoded || [] !== array_diff(array_keys($decoded), self::PAGE_FILE_KEYS)) {
            return null;
        }

        $keys = array_key_exists('paragraphs', $decoded) ? DocsRatchetList::fieldsOf($decoded['paragraphs']) : [];
        $paragraphs = null === $keys ? null : DocsRatchetList::keyCountsOf($keys);

        if (null === $paragraphs || (array_key_exists('pages', $decoded) && !DocsRatchetList::isCount($decoded['pages']))) {
            return null;
        }

        $ceiling = $decoded['pages'] ?? null;

        return ['page' => $page, 'paragraphs' => $paragraphs, 'pages' => is_int($ceiling) ? $ceiling : null];
    }

    // The page is the path under ratchet/docs/ without the .json suffix, so a file for anything else than a Markdown page is malformed.
    private function pageOf(string $path): ?string
    {
        if (!str_starts_with($path, DocsRatchetList::DIRECTORY) || !str_ends_with($path, DocsRatchetList::PAGE_FILE_SUFFIX)) {
            return null;
        }

        $page = substr($path, strlen(DocsRatchetList::DIRECTORY), -strlen(DocsRatchetList::PAGE_FILE_SUFFIX));
        $traverses = str_contains('/'.$page.'/', '/../') || str_contains($page, '//');

        return str_ends_with($page, '.md') && '.md' !== $page && !$traverses ? $page : null;
    }

    /**
     * @return ?array<int|string, mixed>
     */
    private function decode(string $json): ?array
    {
        try {
            return DocsRatchetList::fieldsOf(json_decode($json, false, self::DEPTH, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            return null;
        }
    }
}

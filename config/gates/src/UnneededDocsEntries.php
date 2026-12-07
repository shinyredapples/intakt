<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class UnneededDocsEntries
{
    public function __construct(private DocsLimits $limits)
    {
    }

    /**
     * @param array<string, MarkdownPage> $pages
     *
     * @return list<string>
     */
    public function in(DocsRatchetList $list, array $pages): array
    {
        $findings = [];

        foreach ($list->paragraphs as $path => $keys) {
            // Because the page loop already checks a file that lists only the page count, skipping it here reports a deleted page once.
            $pageOnly = [] === $keys && null !== $list->pageCeiling($path);
            $found = $pageOnly ? [] : [...$this->paragraphFindings($path, $keys, $pages[$path] ?? null), $this->emptyFileFinding($list, $path, $pages[$path] ?? null)];
            array_push($findings, ...$this->named($list->fileOf($path), $found));
        }

        foreach ($list->pages as $path => $ceiling) {
            array_push($findings, ...$this->named($list->fileOf($path), [$this->pageFinding($path, $ceiling, $pages[$path] ?? null)]));
        }

        return $findings;
    }

    /**
     * @param array<int|string, int> $keys
     *
     * @return list<string>
     */
    private function paragraphFindings(string $path, array $keys, ?MarkdownPage $page): array
    {
        if (!$page instanceof MarkdownPage) {
            return ['page '.$path.' no longer exists; remove its entry'];
        }

        $words = [];

        foreach ($page->paragraphs() as $paragraph) {
            $words[$paragraph->key()] = $paragraph->words;
        }

        $findings = [];

        foreach ($keys as $key => $ceiling) {
            $findings[] = $this->paragraphFinding('paragraph '.$key.' of '.$path, $ceiling, $words[(string) $key] ?? null);
        }

        return array_values(array_filter($findings, static fn (string $finding): bool => '' !== $finding));
    }

    // Because a file with nothing listed only adds noise, a page whose last entry went is a file to delete.
    private function emptyFileFinding(DocsRatchetList $list, string $path, ?MarkdownPage $page): string
    {
        $empty = [] === $list->paragraphs[$path] && null === $list->pageCeiling($path);

        return $empty && DocsRatchetLayout::Split === $list->layout && $page instanceof MarkdownPage ? 'no entries left; delete the file' : '';
    }

    /**
     * @param list<string> $findings
     *
     * @return list<string>
     */
    private function named(string $file, array $findings): array
    {
        return array_map(static fn (string $finding): string => $file.': '.$finding, array_values(array_filter($findings, static fn (string $finding): bool => '' !== $finding)));
    }

    private function pageFinding(string $path, int $ceiling, ?MarkdownPage $page): string
    {
        if (!$page instanceof MarkdownPage) {
            return 'page '.$path.' no longer exists; remove its entry';
        }

        if (!$this->limits->limitsPage($path)) {
            return 'page '.$path.' has no page limit (only pages under '.$this->limits->limitedFolders().' do); remove its entry';
        }

        $words = $page->words();

        if ($words <= DocsLimits::PAGE_WORDS) {
            return 'page '.$path.' has '.$words.' words, within the limit of '.DocsLimits::PAGE_WORDS.'; remove its entry';
        }

        return $ceiling > $words ? 'page '.$path.' lists '.$ceiling.' words but has '.$words.'; lower it to '.$words : '';
    }

    private function paragraphFinding(string $entry, int $ceiling, ?int $words): string
    {
        if (null === $words) {
            return $entry.' is no longer on the page (changed or removed); remove its key';
        }

        if ($words <= DocsLimits::PARAGRAPH_WORDS) {
            return $entry.' has '.$words.' words, within the limit of '.DocsLimits::PARAGRAPH_WORDS.'; remove its key';
        }

        return $ceiling > $words ? $entry.' lists '.$ceiling.' words but has '.$words.'; lower it to '.$words : '';
    }
}

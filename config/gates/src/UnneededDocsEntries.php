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
            array_push($findings, ...$this->paragraphFindings($path, $keys, $pages[$path] ?? null));
        }

        foreach ($list->pages as $path => $ceiling) {
            $findings[] = $this->pageFinding($path, $ceiling, $pages[$path] ?? null);
        }

        foreach ($list->summaries ?? [] as $path) {
            $findings[] = $this->summaryFinding($path, $pages[$path] ?? null);
        }

        return array_map(static fn (string $finding): string => DocsRatchetList::PATH.': '.$finding, array_values(array_filter($findings, static fn (string $finding): bool => '' !== $finding)));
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

    private function summaryFinding(string $path, ?MarkdownPage $page): string
    {
        $entry = 'summary entry '.$path;

        if (!$page instanceof MarkdownPage) {
            return $entry.': the page no longer exists; remove its entry';
        }

        if (!$this->limits->asksForSummary($path, $page)) {
            return $entry.': only a page in '.DocsLimits::SUMMARIZED_FOLDER.' over '.DocsLimits::PAGE_WORDS.' words needs a summary and this one has '.$page->words().'; remove its entry';
        }

        return ($page->summary()?->fits(DocsLimits::SUMMARY_WORDS) ?? false) ? $entry.': the page now opens with an "In short" section within '.DocsLimits::SUMMARY_WORDS.' words; remove its entry' : '';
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

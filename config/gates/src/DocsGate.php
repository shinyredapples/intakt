<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class DocsGate implements Gate
{
    private const string SHRINK_ONLY = '; this list of oversized paragraphs and pages may only shrink, restore it from the target branch';

    public function __construct(
        private MarkdownReader $reader,
        private DocsLimits $limits = new DocsLimits(),
    ) {
    }

    public function name(): string
    {
        return 'docs';
    }

    public function run(Workspace $workspace): GateResult
    {
        try {
            $files = new DocsListFiles()->inWorkingTree($workspace);
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        if ([] === $files) {
            return GateResult::failedBecause($this->name(), DocsRatchetList::CLEANUP_PATH.': missing'.self::SHRINK_ONLY);
        }

        $list = DocsRatchetList::fromFiles($files);

        if (!$list instanceof DocsRatchetList) {
            return GateResult::failedBecause($this->name(), DocsRatchetList::DIRECTORY.': malformed, expected '.DocsRatchetList::SHAPE.' with the cleanup issue as #<number>, each page a path ending in .md and each count a positive whole number');
        }

        return $this->checked($workspace, $list);
    }

    private function checked(Workspace $workspace, DocsRatchetList $list): GateResult
    {
        try {
            $pages = $this->pagesOf($workspace);
        } catch (MarkdownReadFailure|ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        // The stale entries need only the list and the pages, so they are checked also before the target branch has a list.
        $findings = [...$this->limitFindings($list, $pages), ...new UnneededDocsEntries($this->limits)->in($list, $pages)];

        if (!$workspace->hasGit()) {
            return [] === $findings
                ? GateResult::passedBecause($this->name(), 'target branch comparison skipped, no git history in this tree')
                : GateResult::withFindings($this->name(), $findings);
        }

        $findings = [...$findings, ...$this->targetBranchFindings($workspace, $list, $pages)];

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    /**
     * @return array<string, MarkdownPage>
     */
    private function pagesOf(Workspace $workspace): array
    {
        $files = array_values(array_filter(
            $workspace->repositoryFiles(),
            static fn (string $path): bool => is_file($workspace->root.'/'.$path) && !is_link($workspace->root.'/'.$path),
        ));
        $pages = [];

        foreach ($this->reader->pages($workspace->root, $files) as $page) {
            $pages[$page->path] = $page;
        }

        return $pages;
    }

    /**
     * @param array<string, MarkdownPage> $pages
     *
     * @return list<string>
     */
    private function limitFindings(DocsRatchetList $list, array $pages): array
    {
        $findings = [];

        foreach ($pages as $path => $page) {
            $allowed = [];

            // A listed key allows only its first paragraph on the page, so copying an oversized paragraph cannot add violations.
            foreach ($page->paragraphs() as $paragraph) {
                $key = $paragraph->key();
                $findings[] = $this->paragraphFinding($path, $paragraph, isset($allowed[$key]) ? null : $list);
                $allowed[$key] = true;
            }

            $findings[] = $this->limits->limitsPage($path) ? $this->pageFinding($list, $path, $page->words()) : '';
        }

        return array_values(array_filter($findings, static fn (string $finding): bool => '' !== $finding));
    }

    /**
     * @param array<string, MarkdownPage> $pages
     *
     * @return list<string>
     */
    private function targetBranchFindings(Workspace $workspace, DocsRatchetList $list, array $pages): array
    {
        $mergeBase = $workspace->mergeBase();

        if (null === $mergeBase) {
            return ['no base branch found, pass --base=<ref>'];
        }

        try {
            $baseList = new DocsListFiles()->atBase($workspace, $mergeBase);
        } catch (ScopeFailure $failure) {
            return [DocsRatchetList::DIRECTORY.' on the target branch: unreadable, so the change cannot be compared with it ('.$failure->getMessage().'); fetch the target branch again'];
        }

        // Because the list arrives with its gate, a target branch without one has nothing to compare with.
        if ([] === $baseList) {
            return [];
        }

        $legacy = $baseList[DocsLegacyBaseFile::PATH] ?? null;
        $base = null === $legacy ? DocsRatchetList::fromFiles($baseList) : new DocsLegacyBaseFile()->listOf($legacy);

        if (!$base instanceof DocsRatchetList) {
            return [(null === $legacy ? DocsRatchetList::DIRECTORY : DocsLegacyBaseFile::PATH).' on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'];
        }

        try {
            $renamed = new DocsRenamedPages($base, $list, $this->reader, $this->limits)->pairs($pages, fn (array $paths): array => $this->pagesOnBranch($workspace, $mergeBase, $paths));
        } catch (ScopeFailure $failure) {
            return ['the renamed pages on the target branch: unreadable, so their move cannot be checked ('.$failure->getMessage().'); fetch the target branch again'];
        }

        return new DocsListGrowth()->between($base, $list, $renamed);
    }

    // Because the old text of every moved page arrives in one batch, a change with many renames still costs two git calls; a path the target branch holds is named even when it is no readable page.
    /**
     * @param list<string> $paths
     *
     * @return array<string, ?MarkdownPage>
     */
    private function pagesOnBranch(Workspace $workspace, string $mergeBase, array $paths): array
    {
        $tree = new TreeFiles();
        $entries = array_intersect_key($tree->listed($workspace, $mergeBase, $paths), array_flip($paths));
        $pages = [];

        foreach ($tree->contents($workspace, $entries) as $path => $contents) {
            try {
                $pages[$path] = $this->reader->pageOf($path, $contents);
            } catch (MarkdownReadFailure) {
                // An old page the reader refuses shows no move, so the new file stays refused as growth.
                $pages[$path] = null;
            }
        }

        return $pages;
    }

    private function paragraphFinding(string $path, MarkdownParagraph $paragraph, ?DocsRatchetList $list): string
    {
        $words = $paragraph->words;
        $ceiling = $list?->paragraphCeiling($path, $paragraph->key());

        if ($words <= DocsLimits::PARAGRAPH_WORDS || (null !== $ceiling && $words <= $ceiling)) {
            return '';
        }

        $where = $path.':'.$paragraph->line.': paragraph of '.$words.' words, over ';

        return null === $ceiling
            ? $where.'the limit of '.DocsLimits::PARAGRAPH_WORDS.' words per paragraph; split it or cut words'
            : $where.'its ceiling of '.$ceiling.' words in '.$list->fileOf($path).' and the limit of '.DocsLimits::PARAGRAPH_WORDS.' words per paragraph; split it or cut words to at most '.$ceiling;
    }

    private function pageFinding(DocsRatchetList $list, string $path, int $words): string
    {
        $ceiling = $list->pageCeiling($path);

        if ($words <= DocsLimits::PAGE_WORDS || (null !== $ceiling && $words <= $ceiling)) {
            return '';
        }

        $where = $path.': page of '.$words.' words, over ';

        return null === $ceiling
            ? $where.'the limit of '.DocsLimits::PAGE_WORDS.' words per page in '.$this->limits->limitedFolders().'; split it into pages or cut words'
            : $where.'its ceiling of '.$ceiling.' words in '.$list->fileOf($path).' and the limit of '.DocsLimits::PAGE_WORDS.' words per page; cut it to at most '.$ceiling.' words';
    }
}

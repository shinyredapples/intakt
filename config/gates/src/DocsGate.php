<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class DocsGate implements Gate
{
    private const string SHRINK_ONLY = '; this list of oversized paragraphs and pages may only shrink, restore it from the target branch';

    public function __construct(
        private MarkdownReader $reader,
        private DocsLimits $limits = new DocsLimits(),
        private DocsRatchetFiles $files = new DocsRatchetFiles(),
    ) {
    }

    public function name(): string
    {
        return 'docs';
    }

    public function run(Workspace $workspace): GateResult
    {
        $files = $this->files->inTree($workspace->root);
        $list = $this->files->splitOnBranch($workspace) ? DocsRatchetList::fromSplitFiles($files) : DocsRatchetList::fromFiles($files);

        if (is_string($list)) {
            return GateResult::failedBecause($this->name(), isset($files[$list]) ? DocsRatchetList::malformedFinding($list) : $list.': missing'.self::SHRINK_ONLY);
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

            $findings[] = $this->limits->limitsPage($path) ? $this->pageFinding($path, $page->words(), $list) : '';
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
            $baseFiles = $this->files->onBranch($workspace, $mergeBase);
            // Because the list arrives with its gate, a target branch without one has nothing to compare with.
            $base = [] === $baseFiles ? null : DocsRatchetList::fromFiles($baseFiles);
            $renamed = $base instanceof DocsRatchetList ? $this->renamedPages($workspace, $mergeBase, new DocsRenamedPages($base, $list, $pages)) : [];
        } catch (ScopeFailure $failure) {
            return ['ratchet/docs on the target branch: unreadable, so the change cannot be compared with it ('.$failure->getMessage().'); fetch the target branch again'];
        }

        if (is_string($base)) {
            return [$base.' on the target branch: '.(isset($baseFiles[$base]) ? 'malformed' : 'missing').', so the change cannot be compared with it; fix the list on the target branch first'];
        }

        return $base instanceof DocsRatchetList ? new DocsListGrowth()->between($base->withRenamedPages($renamed), $list) : [];
    }

    /**
     * @return array<string, string>
     *
     * @throws ScopeFailure
     */
    private function renamedPages(Workspace $workspace, string $mergeBase, DocsRenamedPages $renamed): array
    {
        $added = [] === $renamed->gone() ? [] : $renamed->added();
        $newPages = array_values(array_diff($added, $this->files->presentOnBranch($workspace, $mergeBase, $added)));

        return [] === $newPages ? [] : $renamed->between($newPages, $this->pagesOnBranch($workspace, $mergeBase, $renamed->gone()));
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, MarkdownPage>
     *
     * @throws ScopeFailure
     */
    private function pagesOnBranch(Workspace $workspace, string $mergeBase, array $paths): array
    {
        $pages = [];

        // An old page that is not valid UTF-8 has no paragraphs to compare, so a file with only a page count cannot pair with it.
        foreach (array_filter($this->files->textsOnBranch($workspace, $mergeBase, $paths), static fn (string $text): bool => mb_check_encoding($text, 'UTF-8')) as $path => $text) {
            $pages[$path] = $this->reader->pageOf($path, $text);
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

    private function pageFinding(string $path, int $words, DocsRatchetList $list): string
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

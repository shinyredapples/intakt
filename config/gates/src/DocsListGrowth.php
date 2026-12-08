<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class DocsListGrowth
{
    /**
     * @return list<string>
     */
    public function between(DocsRatchetList $base, DocsRatchetList $head): array
    {
        // Because a split target branch is read as split only, a change that brings back the shared file has no list to compare.
        if (DocsRatchetLayout::Split === $base->layout && DocsRatchetLayout::Legacy === $head->layout) {
            return [DocsRatchetList::CLEANUP_PATH.': missing, but the target branch has split the list, so '.DocsRatchetList::PATH.' is no longer read; restore '.DocsRatchetList::DIRECTORY.' from the target branch'];
        }

        return [...$this->cleanupChange($base, $head), ...$this->newFiles($base, $head), ...$this->paragraphGrowth($base, $head), ...$this->pageGrowth($base, $head)];
    }

    // Because only deleting entries and lowering counts is a shrink (docs/design/04-constraints.md), another cleanup issue is a change the list may not make.
    /**
     * @return list<string>
     */
    private function cleanupChange(DocsRatchetList $base, DocsRatchetList $head): array
    {
        if ($head->cleanup === $base->cleanup) {
            return [];
        }

        return [$head->cleanupFile().': the cleanup issue changed from '.$base->cleanup.' to '.$head->cleanup.'; the list may only shrink, so keep '.$base->cleanup];
    }

    // Because a page the target branch does not list is growth, a new file is refused like a new key (a renamed page is for now a deleted file and a new one).
    /**
     * @return list<string>
     */
    private function newFiles(DocsRatchetList $base, DocsRatchetList $head): array
    {
        $findings = [];

        foreach (array_unique([...array_keys($head->paragraphs), ...array_keys($head->pages)]) as $page) {
            if (!$base->listsPage($page)) {
                // Because the legacy file holds every page, its name alone would not say which page is new.
                $subject = DocsRatchetLayout::Split === $head->layout ? $head->fileOf($page) : $head->fileOf($page).': page '.$page;
                $findings[] = $subject.' is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it';
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private function paragraphGrowth(DocsRatchetList $base, DocsRatchetList $head): array
    {
        $findings = [];

        foreach (array_keys($head->paragraphs) as $path) {
            // Because a new file is already refused as a whole, its keys add no second finding.
            if ($base->listsPage($path)) {
                array_push($findings, ...$this->keyGrowth($base, $head, $path));
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private function keyGrowth(DocsRatchetList $base, DocsRatchetList $head, string $path): array
    {
        $findings = [];

        foreach ($head->paragraphs[$path] as $key => $words) {
            $entry = $head->fileOf($path).': paragraph '.$key.' of '.$path;
            $before = $base->paragraphCeiling($path, (string) $key);

            if (null === $before) {
                $findings[] = $entry.' is not on the target branch\'s list; the list may only shrink, so bring the paragraph within '.DocsLimits::PARAGRAPH_WORDS.' words instead';
            } elseif ($words > $before) {
                $findings[] = $entry.' rose from '.$before.' to '.$words.' words; the list may only shrink, so cut the paragraph to at most '.$before.' words instead';
            }
        }

        return $findings;
    }

    /**
     * @return list<string>
     */
    private function pageGrowth(DocsRatchetList $base, DocsRatchetList $head): array
    {
        $findings = [];

        foreach ($head->pages as $path => $words) {
            if (!$base->listsPage($path)) {
                continue;
            }

            $entry = $head->fileOf($path).': page '.$path;
            $before = $base->pageCeiling($path);

            if (null === $before) {
                $findings[] = $entry.' is not on the target branch\'s list; the list may only shrink, so cut the page to at most '.DocsLimits::PAGE_WORDS.' words instead';
            } elseif ($words > $before) {
                $findings[] = $entry.' rose from '.$before.' to '.$words.' words; the list may only shrink, so cut the page to at most '.$before.' words instead';
            }
        }

        return $findings;
    }
}

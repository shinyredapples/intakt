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
        return [...$this->cleanupChange($base, $head), ...$this->paragraphGrowth($base, $head), ...$this->pageGrowth($base, $head), ...$this->summaryGrowth($base, $head)];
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

        return [DocsRatchetList::PATH.': the cleanup issue changed from '.$base->cleanup.' to '.$head->cleanup.'; the list may only shrink, so keep '.$base->cleanup];
    }

    /**
     * @return list<string>
     */
    private function paragraphGrowth(DocsRatchetList $base, DocsRatchetList $head): array
    {
        $findings = [];

        foreach ($head->paragraphs as $path => $keys) {
            foreach ($keys as $key => $words) {
                $entry = DocsRatchetList::PATH.': paragraph '.$key.' of '.$path;
                $before = $base->paragraphCeiling($path, (string) $key);

                if (null === $before) {
                    $findings[] = $entry.' is not on the target branch\'s list; the list may only shrink, so bring the paragraph within '.DocsLimits::PARAGRAPH_WORDS.' words instead';
                } elseif ($words > $before) {
                    $findings[] = $entry.' rose from '.$before.' to '.$words.' words; the list may only shrink, so cut the paragraph to at most '.$before.' words instead';
                }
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
            $entry = DocsRatchetList::PATH.': page '.$path;
            $before = $base->pageCeiling($path);

            if (null === $before) {
                $findings[] = $entry.' is not on the target branch\'s list; the list may only shrink, so cut the page to at most '.DocsLimits::PAGE_WORDS.' words instead';
            } elseif ($words > $before) {
                $findings[] = $entry.' rose from '.$before.' to '.$words.' words; the list may only shrink, so cut the page to at most '.$before.' words instead';
            }
        }

        return $findings;
    }

    // Because a target branch whose list predates the summary rule has no summaries to compare with, its list arrives with this change.
    /**
     * @return list<string>
     */
    private function summaryGrowth(DocsRatchetList $base, DocsRatchetList $head): array
    {
        if (null === $base->summaries) {
            return [];
        }

        return array_map(
            static fn (string $path): string => DocsRatchetList::PATH.': summary entry '.$path.' is not on the target branch\'s list; the list may only shrink, so open the page with "## In short" of at most '.DocsLimits::SUMMARY_WORDS.' words instead',
            array_values(array_diff($head->summaries ?? [], $base->summaries)),
        );
    }
}

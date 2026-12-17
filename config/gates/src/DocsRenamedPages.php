<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;

// Because a renamed page moves its ratchet file, a file new to the target branch whose entries fit those of a page the change deleted, for a page the target branch did not hold, carries them instead of counting as growth.
final readonly class DocsRenamedPages
{
    public function __construct(
        private DocsRatchetList $base,
        private DocsRatchetList $head,
        private MarkdownReader $reader,
        private DocsLimits $limits = new DocsLimits(),
    ) {
    }

    // Because the target branch is read in one go, the closure takes every path at once and names each path it holds, with its page or null when that is no readable page; the result maps each new page to the deleted page it moved from.
    /**
     * @param array<string, MarkdownPage>                         $pages
     * @param Closure(list<string>): array<string, ?MarkdownPage> $onBase
     *
     * @return array<string, string>
     */
    public function pairs(array $pages, Closure $onBase): array
    {
        $candidates = array_filter($this->candidates($pages), static fn (array $olds): bool => [] !== $olds);

        // Because only a change that could move a ceiling needs the target branch, a change without one reads nothing more.
        if ([] === $candidates) {
            return [];
        }

        $found = $onBase($this->toRead($candidates));
        $shown = [];

        foreach ($candidates as $page => $olds) {
            // A page the target branch already holds took the deleted page in (a merge, not a rename), so it carries no ceiling of it.
            if (!array_key_exists($page, $found)) {
                $shown[$page] = array_values(array_filter($olds, fn (string $old): bool => $this->holdsTheKeys($page, $found[$old] ?? null) && (!$this->claimsPageCeiling($page) || $this->showsTheMove($page, $pages[$page] ?? null, $found[$old] ?? null))));
            }
        }

        return new DocsRenamePairing($shown)->pairs();
    }

    // Because a page that is still in the tree did not move and a page the gate never measured proved nothing, only a measured page whose file is gone can hand its entries on, smallest ceilings first.
    /**
     * @param array<string, MarkdownPage> $pages
     *
     * @return array<string, list<string>>
     */
    private function candidates(array $pages): array
    {
        $vacated = array_values(array_filter(
            $this->base->listedPages(),
            fn (string $page): bool => $this->reader->measures($page) && !$this->head->listsPage($page) && !isset($pages[$page]),
        ));
        usort($vacated, fn (string $one, string $other): int => $this->ceilingsOf($one) <=> $this->ceilingsOf($other));
        $new = array_values(array_filter($this->head->listedPages(), fn (string $page): bool => !$this->base->listsPage($page)));
        sort($new);
        $candidates = [];

        foreach ($new as $page) {
            $candidates[$page] = array_values(array_filter($vacated, fn (string $old): bool => $this->fits($page, $old)));
        }

        return $candidates;
    }

    // Because a page the target branch holds is no rename and a stale entry of a page it lacks moves nothing, every new page is read too, besides each deleted page it may take entries of.
    /**
     * @param array<string, list<string>> $candidates
     *
     * @return list<string>
     */
    private function toRead(array $candidates): array
    {
        $toRead = array_values(array_unique([...array_keys($candidates), ...array_merge(...array_values($candidates))]));
        sort($toRead);

        return $toRead;
    }

    /**
     * @return array{int, int, string}
     */
    private function ceilingsOf(string $page): array
    {
        return [$this->base->pageCeiling($page) ?? 0, array_sum($this->base->paragraphs[$page] ?? []), $page];
    }

    private function fits(string $page, string $old): bool
    {
        foreach ($this->head->paragraphs[$page] ?? [] as $key => $words) {
            $before = $this->base->paragraphCeiling($old, (string) $key);

            if (null === $before || $words > $before) {
                return false;
            }
        }

        $ceiling = $this->head->pageCeiling($page);
        $before = $this->base->pageCeiling($old);

        // A page ceiling of a page without a page limit is stale, so it hands nothing on.
        return null === $ceiling || (null !== $before && $this->limits->limitsPage($old) && $ceiling <= $before);
    }

    // Because a paragraph key moves only with its paragraph, the old page read from the target branch must hold every key the new file lists; an old page that is missing or unreadable holds none.
    private function holdsTheKeys(string $page, ?MarkdownPage $old): bool
    {
        if (!$old instanceof MarkdownPage) {
            return false;
        }

        $keys = array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->key(), $old->paragraphs());

        return [] === array_diff(array_map(strval(...), array_keys($this->head->paragraphs[$page] ?? [])), $keys);
    }

    // Paragraph keys prove only their own paragraphs, so a page ceiling moves only when the text shows the move, whatever keys the file also lists.
    private function claimsPageCeiling(string $page): bool
    {
        return null !== $this->head->pageCeiling($page);
    }

    // At least half of the words the new page counts must stand in pieces of the old page, each piece counted at most as often as the old page holds it, so an unrelated page or a replaced table cannot take its count; and since a stale ceiling may exceed the old page, the moved ceiling stays within the old page's words.
    private function showsTheMove(string $path, ?MarkdownPage $page, ?MarkdownPage $old): bool
    {
        if (!$page instanceof MarkdownPage || !$old instanceof MarkdownPage || $this->head->pageCeiling($path) > $old->words()) {
            return false;
        }

        $pieces = $this->wordsByText($page);
        $before = $this->wordsByText($old);
        $kept = 0;

        foreach ($pieces as $text => $words) {
            $kept += min($words, $before[$text] ?? 0);
        }

        return 0 < $kept && 2 * $kept >= array_sum($pieces);
    }

    /**
     * @return array<string, int>
     */
    private function wordsByText(MarkdownPage $page): array
    {
        $words = [];

        foreach ($page->countedPieces() as [$text, $count]) {
            $words[$text] = ($words[$text] ?? 0) + $count;
        }

        return $words;
    }
}

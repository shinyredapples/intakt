<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;

// Because a renamed page moves its ratchet file, a new file whose entries fit those of a page the change deleted carries them instead of counting as growth.
final readonly class DocsRenamedPages
{
    public function __construct(
        private DocsRatchetList $base,
        private DocsRatchetList $head,
    ) {
    }

    // Because the old pages are read from the target branch in one go, the closure takes every path at once; the result maps each new page to the deleted page it moved from.
    /**
     * @param array<string, MarkdownPage>                        $pages
     * @param Closure(list<string>): array<string, MarkdownPage> $pagesOnBase
     *
     * @return array<string, string>
     */
    public function pairs(array $pages, Closure $pagesOnBase): array
    {
        $candidates = $this->candidates($pages);
        $toRead = $this->pagesNeedingText($candidates);
        // Because only a page listed by its page count alone needs its old text, a change without such a move reads nothing more.
        $oldPages = [] === $toRead ? [] : $pagesOnBase($toRead);

        return new DocsRenamePairing($this->movesShown($candidates, $pages, $oldPages))->pairs();
    }

    // Because a page that is still in the tree did not move, only a deleted page whose file is gone can hand its entries on, smallest ceilings first.
    /**
     * @param array<string, MarkdownPage> $pages
     *
     * @return array<string, list<string>>
     */
    private function candidates(array $pages): array
    {
        $vacated = array_values(array_filter(
            $this->base->listedPages(),
            fn (string $page): bool => !$this->head->listsPage($page) && !isset($pages[$page]),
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

    /**
     * @param array<string, list<string>> $candidates
     *
     * @return list<string>
     */
    private function pagesNeedingText(array $candidates): array
    {
        $toRead = [];

        foreach ($candidates as $page => $olds) {
            if ($this->isPageOnly($page)) {
                array_push($toRead, ...$olds);
            }
        }

        $toRead = array_values(array_unique($toRead));
        sort($toRead);

        return $toRead;
    }

    // A file with paragraph keys proves its move by those keys; one with only a page count could fit any deleted page of a larger count, so the text must show the move.
    /**
     * @param array<string, list<string>> $candidates
     * @param array<string, MarkdownPage> $pages
     * @param array<string, MarkdownPage> $oldPages
     *
     * @return array<string, list<string>>
     */
    private function movesShown(array $candidates, array $pages, array $oldPages): array
    {
        foreach ($candidates as $page => $olds) {
            if ($this->isPageOnly($page)) {
                $candidates[$page] = array_values(array_filter($olds, fn (string $old): bool => $this->showsTheMove($pages[$page] ?? null, $oldPages[$old] ?? null)));
            }
        }

        return $candidates;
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

        return null === $ceiling || (null !== $before && $ceiling <= $before);
    }

    private function isPageOnly(string $page): bool
    {
        return [] === ($this->head->paragraphs[$page] ?? []);
    }

    // At least half of the new page's paragraphs must be paragraphs of the old page, so an unrelated page of the same size cannot take its count.
    private function showsTheMove(?MarkdownPage $page, ?MarkdownPage $old): bool
    {
        if (!$page instanceof MarkdownPage || !$old instanceof MarkdownPage) {
            return false;
        }

        $keys = $this->keysOf($page);

        return [] !== $keys && 2 * count(array_intersect_key($keys, $this->keysOf($old))) >= count($keys);
    }

    /**
     * @return array<string, true>
     */
    private function keysOf(MarkdownPage $page): array
    {
        $keys = [];

        foreach ($page->paragraphs() as $paragraph) {
            $keys[$paragraph->key()] = true;
        }

        return $keys;
    }
}

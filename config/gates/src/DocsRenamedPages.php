<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because git's rename detection misses an unstaged move and a page shortened while it moved, a renamed page (decision 4 of #4464) is found by its moved file instead.
final readonly class DocsRenamedPages
{
    /**
     * @param array<string, MarkdownPage> $treePages
     */
    public function __construct(
        private DocsRatchetList $base,
        private DocsRatchetList $head,
        private array $treePages,
    ) {
    }

    /**
     * @return list<string>
     */
    public function gone(): array
    {
        return array_values(array_diff($this->base->listedPages(), $this->head->listedPages(), array_keys($this->treePages)));
    }

    /**
     * @return list<string>
     */
    public function added(): array
    {
        return array_values(array_diff($this->head->listedPages(), $this->base->listedPages()));
    }

    // Because a paragraph key is a hash of its text, keys that come from the old file or the old page show that the page moved and did not grow. $newPages are the added pages the target branch has no file of, $oldPages the gone pages as the target branch has them; the result maps old paths to new ones.
    /**
     * @param list<string>                $newPages
     * @param array<string, MarkdownPage> $oldPages
     *
     * @return array<string, string>
     */
    public function between(array $newPages, array $oldPages): array
    {
        sort($newPages);
        $renamed = [];

        foreach ($newPages as $new) {
            $candidates = array_values(array_diff($this->gone(), array_keys($renamed)));
            $old = $this->oldPathOf($new, array_combine($candidates, array_map(static fn (string $old): ?MarkdownPage => $oldPages[$old] ?? null, $candidates)));

            if (null !== $old) {
                $renamed[$old] = $new;
            }
        }

        return $renamed;
    }

    // Best fit: among the old files whose counts hold, the one with the smallest ceilings comes first, so that one renamed page does not take the ceiling another one needs.
    /**
     * @param array<string, ?MarkdownPage> $candidates
     */
    private function oldPathOf(string $new, array $candidates): ?string
    {
        $carried = array_keys(array_filter($candidates, fn (?MarkdownPage $page, string $old): bool => $this->carriesEntries($old, $new, $page), ARRAY_FILTER_USE_BOTH));
        $holding = array_values(array_filter($carried, fn (string $old): bool => $this->countsHold($old, $new)));
        usort($holding, fn (string $first, string $second): int => $this->ceilingsOf($first) <=> $this->ceilingsOf($second));
        sort($carried);

        return $holding[0] ?? $carried[0] ?? null;
    }

    private function carriesEntries(string $old, string $new, ?MarkdownPage $oldPage): bool
    {
        $keys = array_keys($this->head->paragraphs[$new] ?? []);

        foreach ($keys as $key) {
            if (null === $this->base->paragraphCeiling($old, (string) $key)) {
                return false;
            }
        }

        $pageCarried = null === $this->head->pageCeiling($new) || null !== $this->base->pageCeiling($old);

        // Because a file with only a page count has no key to compare, the page's own text must show the move.
        return $pageCarried && ([] !== $keys || $this->textMoved($oldPage, $new));
    }

    private function countsHold(string $old, string $new): bool
    {
        foreach ($this->head->paragraphs[$new] ?? [] as $key => $words) {
            if ($words > ($this->base->paragraphCeiling($old, (string) $key) ?? 0)) {
                return false;
            }
        }

        return ($this->head->pageCeiling($new) ?? 0) <= ($this->base->pageCeiling($old) ?? 0);
    }

    /**
     * @return array{int, int, string}
     */
    private function ceilingsOf(string $old): array
    {
        return [$this->base->pageCeiling($old) ?? 0, array_sum($this->base->paragraphs[$old] ?? []), $old];
    }

    // At least half of the new page's paragraphs must occur on the old page, so that an unrelated page cannot take a deleted page's ceiling.
    private function textMoved(?MarkdownPage $oldPage, string $new): bool
    {
        $newKeys = array_unique($this->keysOf($this->treePages[$new] ?? null));

        return $oldPage instanceof MarkdownPage && [] !== $newKeys && 2 * count(array_intersect($newKeys, $this->keysOf($oldPage))) >= count($newKeys);
    }

    /**
     * @return list<string>
     */
    private function keysOf(?MarkdownPage $page): array
    {
        return array_map(static fn (MarkdownParagraph $paragraph): string => $paragraph->key(), $page?->paragraphs() ?? []);
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because git's rename detection misses an unstaged move and a page shortened while it moved, a renamed page (decision 4 of #4464) is found by its moved file instead.
final readonly class DocsRenamedPages
{
    /**
     * @param list<string> $treePages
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
        return array_values(array_diff($this->base->listedPages(), $this->head->listedPages(), $this->treePages));
    }

    /**
     * @return list<string>
     */
    public function added(): array
    {
        return array_values(array_diff($this->head->listedPages(), $this->base->listedPages()));
    }

    // Because a paragraph key is a hash of its text, a moved file whose keys all come from the old file shows that the page moved and did not grow. $newPages are the added pages the target branch has no file of; the result maps old paths to new ones.
    /**
     * @param list<string> $newPages
     *
     * @return array<string, string>
     */
    public function between(array $newPages): array
    {
        $renamed = [];

        foreach ($newPages as $new) {
            $old = $this->oldPathOf($new, array_values(array_diff($this->gone(), array_keys($renamed))));

            if (null !== $old) {
                $renamed[$old] = $new;
            }
        }

        return $renamed;
    }

    // An old file whose counts also hold comes first, so that among several candidates the move is not reported as growth by mistake.
    /**
     * @param list<string> $candidates
     */
    private function oldPathOf(string $new, array $candidates): ?string
    {
        $carried = array_values(array_filter($candidates, fn (string $old): bool => $this->carriesEntries($old, $new)));
        $holding = array_values(array_filter($carried, fn (string $old): bool => $this->countsHold($old, $new)));

        return $holding[0] ?? $carried[0] ?? null;
    }

    private function carriesEntries(string $old, string $new): bool
    {
        foreach (array_keys($this->head->paragraphs[$new] ?? []) as $key) {
            if (null === $this->base->paragraphCeiling($old, (string) $key)) {
                return false;
            }
        }

        return null === $this->head->pageCeiling($new) || null !== $this->base->pageCeiling($old);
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
}

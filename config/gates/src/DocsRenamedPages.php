<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because git's rename detection misses an unstaged move and a page shortened while it moved, a renamed page (decision 4 of #4464) is found by its moved file instead.
final readonly class DocsRenamedPages
{
    // Because a paragraph key is a hash of its text, a moved file whose keys all come from the old file shows that the page moved and did not grow.
    /**
     * @param list<string> $gone  pages listed on the target branch that are neither in the tree nor in the list any more
     * @param list<string> $added pages listed in the tree that the target branch has neither listed nor as a file
     *
     * @return array<string, string> the old path of each renamed page mapped to its new one
     */
    public function between(DocsRatchetList $base, DocsRatchetList $head, array $gone, array $added): array
    {
        $renamed = [];

        foreach ($added as $new) {
            $old = $this->oldPathOf($new, array_values(array_diff($gone, array_keys($renamed))), $base, $head);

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
    private function oldPathOf(string $new, array $candidates, DocsRatchetList $base, DocsRatchetList $head): ?string
    {
        foreach ([true, false] as $withCounts) {
            foreach ($candidates as $old) {
                if ($this->carries($old, $new, $base, $head, $withCounts)) {
                    return $old;
                }
            }
        }

        return null;
    }

    private function carries(string $old, string $new, DocsRatchetList $base, DocsRatchetList $head, bool $withCounts): bool
    {
        foreach ($head->paragraphs[$new] ?? [] as $key => $words) {
            $before = $base->paragraphCeiling($old, (string) $key);

            if (null === $before || ($withCounts && $words > $before)) {
                return false;
            }
        }

        $pages = $head->pageCeiling($new);
        $before = $base->pageCeiling($old);

        return null === $pages || (null !== $before && (!$withCounts || $pages <= $before));
    }
}

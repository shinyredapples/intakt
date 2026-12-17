<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because taking the first fitting page lets two renames steal each other's ceiling, each new page takes its preferred page and an earlier pairing moves to its next choice when that frees one (a maximum bipartite matching).
final readonly class DocsRenamePairing
{
    // Because the order of each page's candidates is its preference, the deleted pages it fits come smallest ceilings first.
    /**
     * @param array<string, list<string>> $candidates
     */
    public function __construct(private array $candidates)
    {
    }

    /**
     * @return array<string, string>
     */
    public function pairs(): array
    {
        $owners = [];

        foreach (array_keys($this->candidates) as $page) {
            $owners = $this->augmented($page, $owners, [])[0] ?? $owners;
        }

        return array_flip($owners);
    }

    // Because a search must not try a deleted page twice, it carries the pages it visited along with the owners of the taken ones.
    /**
     * @param array<string, string> $owners
     * @param array<string, true>   $visited
     *
     * @return array{?array<string, string>, array<string, true>}
     */
    private function augmented(string $page, array $owners, array $visited): array
    {
        foreach ($this->candidates[$page] as $old) {
            if (isset($visited[$old])) {
                continue;
            }

            $visited[$old] = true;

            if (!isset($owners[$old])) {
                return [[...$owners, $old => $page], $visited];
            }

            [$moved, $visited] = $this->augmented($owners[$old], $owners, $visited);

            if (null !== $moved) {
                return [[...$moved, $old => $page], $visited];
            }
        }

        return [null, $visited];
    }
}

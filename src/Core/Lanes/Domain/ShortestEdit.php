<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Myers' greedy diff ("An O(ND) Difference Algorithm and Its Variations", 1986), because it costs the number of changed words and not the size of the block, so a long block with few edits is matched exactly.
#[Exclude]
final class ShortestEdit
{
    // Past this many edits in one search the next one starts at the furthest point reached, because a block that changed whole must end too: the script stays valid and may count some kept words, but never hides a change.
    private const int EDITS_AT_ONCE = 2000;

    // For each diagonal (old words read minus new words read) the furthest old word reached, because the paths of one more edit start there.
    /** @var array<int, int> */
    private array $reached = [1 => 0];

    /** @var array<int, int> */
    private array $lengths = [1 => 0];
    private int $bestOld = 0;
    private int $bestDiagonal = 0;

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    private function __construct(
        private readonly array $old,
        private readonly array $new,
        private readonly MatchingWork $work,
    ) {
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     */
    public static function matchedLength(array $old, array $new, MatchingWork $work): int
    {
        $matched = 0;
        while ([] !== $old && [] !== $new) {
            $search = new self($old, $new, $work);
            if (!$search->movesOn()) {
                break;
            }

            $matched += $search->lengths[$search->bestDiagonal];
            $old = array_slice($old, $search->bestOld);
            $new = array_slice($new, $search->bestOld - $search->bestDiagonal);
        }

        return $matched;
    }

    private function movesOn(): bool
    {
        for ($edits = 0; $edits <= self::EDITS_AT_ONCE && !$this->isAtTheEnd() && $this->work->allows($edits + 1); ++$edits) {
            $this->work->spend($edits + 1);
            for ($diagonal = -$edits; $diagonal <= $edits; $diagonal += 2) {
                $this->extend($diagonal);
            }
        }

        return $this->bestReach() > 0;
    }

    private function isAtTheEnd(): bool
    {
        return count($this->old) + count($this->new) === $this->bestReach();
    }

    private function extend(int $diagonal): void
    {
        $adding = $this->reached[$diagonal + 1] ?? -1;
        $adding = $adding - $diagonal > count($this->new) ? -1 : $adding;
        $removing = ($this->reached[$diagonal - 1] ?? -2) + 1;
        $removing = $removing > count($this->old) ? -1 : $removing;

        if (max($adding, $removing) >= 0) {
            $this->follow($diagonal, max($adding, $removing), $this->lengths[$adding >= $removing ? $diagonal + 1 : $diagonal - 1]);
        }
    }

    private function follow(int $diagonal, int $from, int $length): void
    {
        $at = $from;
        while (isset($this->old[$at], $this->new[$at - $diagonal]) && $this->old[$at] === $this->new[$at - $diagonal]) {
            $length += mb_strlen($this->old[$at]);
            ++$at;
        }

        $this->work->spend($at - $from);
        $this->reached[$diagonal] = $at;
        $this->lengths[$diagonal] = $length;

        // Of two paths as far, the one nearer the diagonal both texts end on, because what follows a long insertion or a long rewrite is matched there and the next search then finds it.
        if ([2 * $at - $diagonal, -$this->fromTheEnd($diagonal)] > [$this->bestReach(), -$this->fromTheEnd($this->bestDiagonal)]) {
            $this->bestOld = $at;
            $this->bestDiagonal = $diagonal;
        }
    }

    private function fromTheEnd(int $diagonal): int
    {
        return abs($diagonal - (count($this->old) - count($this->new)));
    }

    private function bestReach(): int
    {
        return 2 * $this->bestOld - $this->bestDiagonal;
    }
}

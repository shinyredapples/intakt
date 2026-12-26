<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedBlockers;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Review\Contract\ChangeAddress;

// Shared by the hand-off and the shown queue, because a queue shown in another order than heads land in would mislead. The mark only orders: every landing check still judges the head (docs/design/05-architecture/08-merge.md#blockers).
final readonly class LandingOrder
{
    public function __construct(
        private MarkedBlockers $marked,
    ) {
    }

    // Each group keeps its order. Fewer than two heads read no mark, because there is nothing to order.
    /**
     * @param list<ReadyHead> $oldestFirst
     *
     * @return list<ReadyHead>
     */
    public function blockersFirst(array $oldestFirst): array
    {
        if (count($oldestFirst) < 2) {
            return $oldestFirst;
        }

        $marked = $this->marked->headsOfEachChange();
        $blockers = array_filter($oldestFirst, fn (ReadyHead $ready): bool => $this->isMarked($ready, $marked));

        return [...$blockers, ...array_diff_key($oldestFirst, $blockers)];
    }

    // The exact head, because a replacement of a marked head may no longer be the fix.
    /**
     * @param list<MarkedHeads> $marked
     */
    private function isMarked(ReadyHead $ready, array $marked): bool
    {
        return array_any($marked, static fn (MarkedHeads $heads): bool => $heads->project === $ready->project
            && ChangeAddress::sameChange($heads->change, $ready->change)
            && $heads->markOf($ready->head) instanceof MarkedBlocker);
    }
}

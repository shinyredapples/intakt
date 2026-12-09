<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Two red-CI send-backs in a row are free per cycle and the third counts as one, because a red head spends no reviewer, yet a head that never turns green must still reach the cycle cap: see docs/plan.md, T57.
final readonly class RedCiSendBack
{
    public const int FREE_IN_A_ROW = 2;

    private function __construct(
        public ReviewLaneHead $head,
        public int $cycles,
        public int $inARow,
    ) {
    }

    // The earlier send-backs counted at the same number of cycles are the ones in a row, because a completed review cycle or a counted send-back moves that number on.
    public static function after(ReviewLaneHead $head, int $cycles, int $earlierInARow): self
    {
        return new self($head, $cycles, $earlierInARow + 1);
    }

    public function countsAsCycle(): bool
    {
        return $this->inARow > self::FREE_IN_A_ROW;
    }
}

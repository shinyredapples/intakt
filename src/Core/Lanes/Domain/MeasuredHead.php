<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// The size with the merge base it was measured from, because the same head is another change once its base branch took part of it in or lost it.
final readonly class MeasuredHead
{
    public function __construct(
        public PushedHeadSize $size,
        public CommitId $mergeBase,
    ) {
    }
}

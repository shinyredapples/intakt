<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\QueryMessage;

// The rounds that reviewed the same head of the same change before this one, because each of them can still write to the pull request under its own token.
final readonly class EarlierRoundsOnHead implements QueryMessage
{
    public function __construct(
        public string $roundId,
    ) {
    }
}

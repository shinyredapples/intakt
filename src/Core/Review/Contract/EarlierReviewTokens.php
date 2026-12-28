<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\ReviewToken;

final readonly class EarlierReviewTokens
{
    /**
     * @param list<ReviewToken> $tokens the newest round first
     */
    public function __construct(
        public array $tokens,
    ) {
    }
}

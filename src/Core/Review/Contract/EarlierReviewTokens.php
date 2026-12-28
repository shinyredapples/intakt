<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\ReviewToken;

// The newest round first, because its section is the likeliest to stand in the text now.
final readonly class EarlierReviewTokens
{
    /**
     * @param list<ReviewToken> $tokens
     */
    public function __construct(
        public array $tokens,
    ) {
    }
}

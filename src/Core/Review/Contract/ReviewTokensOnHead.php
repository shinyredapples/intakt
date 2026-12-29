<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Plugin\Forge\Contract\ReviewToken;

// The newest round first, because its section is the likeliest to stand in the text now.
final readonly class ReviewTokensOnHead
{
    /**
     * @param list<ReviewToken> $tokens
     */
    public function __construct(
        public array $tokens,
    ) {
    }

    // None for a round that is not on the head, because nothing then says which rounds came before it.
    /**
     * @return list<ReviewToken>
     */
    public function earlierThan(string $roundId): array
    {
        $position = array_find_key($this->tokens, static fn (ReviewToken $token): bool => $token->value === $roundId);

        return null === $position ? [] : array_slice($this->tokens, $position + 1);
    }
}

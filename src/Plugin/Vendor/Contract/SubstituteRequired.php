<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Substitution;
use RuntimeException;

// Thrown before any usage is reserved and any model is asked, because only the round knows whether another reviewer's rejection makes a substitute's review pointless.
final class SubstituteRequired extends RuntimeException
{
    private function __construct()
    {
        parent::__construct('The reviewer\'s own model cannot be served now, and the request does not allow a substitute yet.');
    }

    // The very model the review would run on, because a check before the selection could miss an account that runs out in between; null when that is no substitute.
    /**
     * @throws self
     */
    public static function unlessAllowed(ReviewRequest $request, ?ResolvedModel $substitute): void
    {
        if ($substitute instanceof ResolvedModel && Substitution::NotYet === $request->substitution) {
            throw new self();
        }
    }
}

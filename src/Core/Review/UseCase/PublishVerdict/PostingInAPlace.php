<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Closure;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaceNotDecided;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Throwable;

// The request's place goes back when the forge took no request, because the owner then has nothing to answer.
final readonly class PostingInAPlace
{
    public function __construct(
        private OwnerPlaces $places,
        private VerdictsBehindRequests $behind,
    ) {
    }

    /**
     * @param Closure(): bool $publish
     *
     * @throws OwnerPlaceNotDecided
     */
    public function post(ListedHead $listed, Closure $publish): bool
    {
        try {
            $published = $publish();
        }
        // Boundary: the place reserved for this request, because whatever stopped it, no other head may wait for a request nobody posted.
        catch (Throwable $failure) {
            $this->giveBackUnlessPosted($listed);

            throw $failure;
        }

        if (!$published) {
            $this->places->giveBack($listed);
        }

        return $published;
    }

    // Kept while the forge cannot say, because GitHub can store a request and lose its answer, and the owner then reads it; the head's own next try asks again and settles it.
    /**
     * @throws OwnerPlaceNotDecided
     */
    private function giveBackUnlessPosted(ListedHead $listed): void
    {
        try {
            $posted = $this->behind->isPostedAbout($listed);
        } catch (ForgeWriteFailed|ForgeRateLimited) {
            return;
        }

        if (!$posted) {
            $this->places->giveBack($listed);
        }
    }
}

<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushPlaces;
use Override;

// In the failures of the held push, because Messenger brings no push back: its caller has to try again and must read why.
final readonly class HeldPushQueue implements HeldPushPlaces
{
    public function __construct(
        private OwnerPlaces $places,
    ) {
    }

    #[Override]
    public function take(HeldPush $push): bool
    {
        try {
            return $this->places->take($push);
        } catch (OwnerPlaceNotDecided $undecided) {
            throw $this->failureOf($push, $undecided);
        }
    }

    #[Override]
    public function leaveQueue(HeldPush $push): void
    {
        try {
            $this->places->leaveQueue($push);
        } catch (OwnerPlaceNotDecided $undecided) {
            throw $this->failureOf($push, $undecided);
        }
    }

    // The refused record itself where there is one, because it already names the push.
    private function failureOf(HeldPush $push, OwnerPlaceNotDecided $undecided): HeldPushNotRecorded
    {
        $refused = $undecided->getPrevious();

        return $refused instanceof HeldPushNotRecorded ? $refused : HeldPushNotRecorded::of($push, $undecided->getMessage());
    }
}

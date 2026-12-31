<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use NoDiscard;

// The owner's queue as the forge that asks about held pushes sees it, because a push request competes for the same few places as a merge request: docs/design/05-architecture/08-merge.md
interface HeldPushPlaces
{
    // True once the push holds a place and its wait is recorded, so the owner may be asked; false while it stands in the queue. The caller resolves the commit anew at each try and under the lock of its issue, because a commit it resolved earlier looks here like a revision of the newer one.
    /**
     * @throws HeldPushNotRecorded
     */
    #[NoDiscard]
    public function take(HeldPush $push): bool;

    // Whichever commit of the issue is queued, because the issue's change needs no request any more.
    /**
     * @throws HeldPushNotRecorded
     */
    public function leaveQueue(HeldPush $push): void;
}

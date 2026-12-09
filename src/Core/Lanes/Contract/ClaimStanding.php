<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// What a queued build finds when it asks about its claim, because each answer ends the delivery differently.
enum ClaimStanding
{
    case Held;
    // The slot no longer holds this claim, so the build starts nothing and leaves the slot to whatever holds it now.
    case Released;
    // The work source no longer lists the task, or its author or last editor lost write access, so nothing is built. Its slot stays held until #4689 gives it back.
    case NoLongerEligible;
    // The listing came back short, so nobody can say yet and the delivery comes back later.
    case Unread;
}

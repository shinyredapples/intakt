<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

enum RerunDecision: string
{
    case Waits = 'waits';
    case GoesBack = 'goes_back';
    // Another look decides now, or this one is no longer the latest, so the head stays queued and due as it is.
    case Undecided = 'undecided';
}

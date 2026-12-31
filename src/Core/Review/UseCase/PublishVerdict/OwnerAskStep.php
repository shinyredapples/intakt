<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

// Where an approved head that needs the owner stands, because only one publication of the head carries the request: docs/design/05-architecture/08-merge.md
enum OwnerAskStep
{
    case Deferred;
    // Apart from Deferred, because nothing on the forge ends it: a reviewer asked for changes although the quorum approved.
    case Outvoted;
    // Apart from Deferred, because the head is ready and only the owner's full queue holds its request.
    case Queued;
    case Asking;
    case Asked;
    // Apart from Asked, because only questions about the head's decisions stand, and the owner's answer to them still changes what the status says.
    case Questioned;
    case Answered;
    // Nothing is published, because a later review of the head was withdrawn and only a new one speaks for the head again.
    case Withdrawn;

    // Until a request of the head is recorded, because CI, a review, main, a freed place or the owner's own decision can change what its status says at any time and no event tells it.
    public function isLookedAtAgain(): bool
    {
        return match ($this) {
            self::Deferred, self::Outvoted, self::Queued, self::Questioned, self::Answered => true,
            self::Asking, self::Asked, self::Withdrawn => false,
        };
    }
}

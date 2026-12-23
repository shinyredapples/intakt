<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

use Closure;

// Exists because a recovery may only act once the message it stands in for is gone from the async queue.
interface QueuedMessages
{
    // True while the async queue holds a message whose stored body mentions the text and that the closure names: waiting, delayed, or taken by a worker that has not settled it. A mentioning message that does not decode counts too, because a doubt must wait; one parked in the failure transport is gone.
    /**
     * @param Closure(object): bool $names
     */
    public function holdOneMentioning(string $text, Closure $names): bool;
}

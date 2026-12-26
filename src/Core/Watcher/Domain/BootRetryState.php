<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

enum BootRetryState
{
    // No boot of this head failed yet, or a retry led to a round, so its next failure may still get one of the retries left.
    case Available;
    // A retry is promised and has not answered yet, so only a boot that passes admits the head.
    case Owed;
    // The retries did not recover the head, so it is with its owner and is booted again only when the owner asks (intakt:review:retry), which promises it one more.
    case Exhausted;
    // A failure without a retry already sent the head back, so the next boot is judged as any other but gets no retry.
    case Spent;
}

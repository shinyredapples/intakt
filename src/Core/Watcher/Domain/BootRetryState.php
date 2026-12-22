<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

enum BootRetryState
{
    // No boot of this head failed yet, so its first empty-log timeout may still get the one retry.
    case Available;
    // The retry is promised and has not answered yet, so only a boot that passes admits the head.
    case Owed;
    // The retry did not recover the head, so it is with its owner and never booted again.
    case Exhausted;
    // The retry led to a round, or an earlier failure already sent the head back, so the next boot is judged as any other but gets no retry.
    case Spent;
}

<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

enum CiStartNudge: string
{
    case Sent = 'sent';
    // Not nudged, because the listing queues the newer head and its own wait for CI starts there.
    case HeadMoved = 'head_moved';
    // Not nudged, because a closed or merged pull request goes to the maintainer instead.
    case NotOpen = 'not_open';
    // Kept apart from a failed write, because the nudge closed the pull request and could not open it again, so only the maintainer can repair it.
    case LeftClosed = 'left_closed';
}

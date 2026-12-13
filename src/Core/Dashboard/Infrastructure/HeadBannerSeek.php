<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// What a pull request's walk back through its watcher lines still looks for, because the banner readers need only that line to show it as the whole history would.
enum HeadBannerSeek: string
{
    case Nothing = 'nothing';
    case HandOver = 'hand_over';
    case WaitOnHead = 'wait_on_head';
    case WaitRun = 'wait_run';
}

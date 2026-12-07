<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Only Ran means the probe itself ran; the other cases say why the probe path could not run it, and whose lock file a failed install used, because a failure on main's lock is the install's fault and one on the head's own lock may be the head's.
enum ProbeState: string
{
    case Ran = 'ran';
    case PathBroken = 'path_broken';
    case MainLockFailed = 'main_lock_failed';
    case HeadLockFailed = 'head_lock_failed';
}

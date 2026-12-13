<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Closed covers a merge too, because the watcher forgets a merged pull request the way it forgets a closed one.
enum ChangeState: string
{
    case Open = 'open';
    case Closed = 'closed';
}

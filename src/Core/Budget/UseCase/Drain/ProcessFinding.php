<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

enum ProcessFinding: string
{
    case Tracked = 'tracked';
    case Untracked = 'untracked';
    case Undetermined = 'undetermined';
    case Ended = 'ended';
    case Vanished = 'vanished';
}

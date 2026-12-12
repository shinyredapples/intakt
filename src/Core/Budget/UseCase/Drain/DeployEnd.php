<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

// How a deploy ended, because each end tells the owner something different and exits with its own code.
enum DeployEnd: string
{
    case Ran = 'ran';
    case NotStarted = 'not-started';
    case Stopped = 'stopped';
    case OutOfTime = 'out-of-time';
}

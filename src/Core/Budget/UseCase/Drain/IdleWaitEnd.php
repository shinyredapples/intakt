<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

enum IdleWaitEnd: string
{
    case Idle = 'idle';
    case DeadlinePassed = 'deadline passed';
    case Stopped = 'stopped';
}

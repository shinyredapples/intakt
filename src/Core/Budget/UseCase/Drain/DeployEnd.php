<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

enum DeployEnd: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case LaunchFailed = 'launch failed';
    case Stopped = 'stopped';
    case NotCleanedUp = 'not cleaned up';
}

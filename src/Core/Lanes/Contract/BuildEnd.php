<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// How the build of a claim ended, because the lane moves the task by it when it takes the slot back.
enum BuildEnd: string
{
    case Pushed = 'pushed';
    case Failed = 'failed';
    // Handed over with a stored question, so the task waits for the Maintainer's answer.
    case Asked = 'asked';
    // No step ran, for a reason outside the task's change, so the task waits instead of counting as failed.
    case NotStarted = 'not_started';
}

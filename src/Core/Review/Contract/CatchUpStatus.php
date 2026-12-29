<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

enum CatchUpStatus: string
{
    case Waiting = 'waiting';
    case WaitingForRetry = 'waiting_for_retry';
    case HandedOver = 'handed_over';
    case RunRequested = 'run_requested';
    case GivenUp = 'given_up';
    case Approved = 'approved';
    case TaskOwed = 'task_owed';
    case TaskFiled = 'task_filed';
    case Unreadable = 'unreadable';
}

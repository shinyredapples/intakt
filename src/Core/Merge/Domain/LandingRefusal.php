<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Recorded beside the release, so the ledger says which re-read a head failed and not only that it stopped being ready.
enum LandingRefusal: string
{
    case Unreadable = 'unreadable';
    case TaskClosed = 'task_closed';
    case TaskHandsOff = 'task_hands_off';
    case TaskEdited = 'task_edited';
    case PullRequestNotOpen = 'pull_request_not_open';
    case PullRequestHandsOff = 'pull_request_hands_off';
    case PullRequestEdited = 'pull_request_edited';
    case HeadMoved = 'head_moved';
    case BaseNotMain = 'base_not_main';
    case CiNotGreen = 'ci_not_green';
    case MainMoved = 'main_moved';
}

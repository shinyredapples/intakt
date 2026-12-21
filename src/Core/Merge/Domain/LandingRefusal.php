<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Recorded beside the release, so the ledger says which re-read or merge step a head failed and not only that it stopped being ready.
enum LandingRefusal: string
{
    // The head lives in another repository, so Intakt has no branch it may merge main into.
    case BranchUnavailable = 'branch_unavailable';
    case MainConflicts = 'main_conflicts';
    case MergeNotPrepared = 'merge_not_prepared';
    // Main merged in cleanly, but the merged head is not published, so it has no CI and cannot land yet.
    case MergeNeedsPublication = 'merge_needs_publication';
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

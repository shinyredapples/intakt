<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Recorded beside the release, so the ledger says which re-read or merge step a head failed and not only that it stopped being ready.
enum LandingRefusal: string
{
    // The head lives in another repository, so Intakt has no branch it may merge main into.
    case BranchUnavailable = 'branch_unavailable';
    // The bot rebases its own branch into a new head, so Intakt pushes no merge of main to it (docs/design/05-architecture/08-merge.md, dependency bots).
    case BranchLeftToItsBot = 'branch_left_to_its_bot';
    case MainConflicts = 'main_conflicts';
    case MergeNotPrepared = 'merge_not_prepared';
    case MergeNotPublished = 'merge_not_published';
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

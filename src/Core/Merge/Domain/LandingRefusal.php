<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Recorded beside the release, so the ledger says which re-read or merge step a head failed and not only that it stopped being ready.
enum LandingRefusal: string
{
    // The head lives in another repository, so Intakt has no branch it may merge main into.
    case BranchUnavailable = 'branch_unavailable';
    // A person's or another bot's pull request lands by the forge's merge call, which is not built yet, so neither its branch nor main gets a push.
    case NotOpenedByIntakt = 'not_opened_by_intakt';
    // Parked until the owner's approval of a protected head is built, so no such head lands before it is (docs/plan.md, T62 and T64).
    case ProtectedPaths = 'protected_paths';
    // Apart from the protected paths, because the owner's approval of the dependency change already lands this one.
    case DependencyChange = 'dependency_change';
    case MainConflicts = 'main_conflicts';
    case MergeNotPrepared = 'merge_not_prepared';
    case MergeNotPublished = 'merge_not_published';
    case Unreadable = 'unreadable';
    case TaskClosed = 'task_closed';
    case TaskHandsOff = 'task_hands_off';
    case TaskEdited = 'task_edited';
    case PullRequestNotOpen = 'pull_request_not_open';
    // Refused like hands-off, because a draft is how the owner parks a pull request (docs/design/05-architecture/03-choosing-work.md).
    case PullRequestDraft = 'pull_request_draft';
    case PullRequestHandsOff = 'pull_request_hands_off';
    // Apart from an edit, because only the owner's later approval lifts it (docs/design/05-architecture/08-merge.md).
    case OwnerSentBack = 'owner_sent_back';
    // Apart from an edit, because a later review decided it, also before its verdict reaches the pull request.
    case ReviewChanged = 'review_changed';
    case PullRequestEdited = 'pull_request_edited';
    case HeadMoved = 'head_moved';
    case BaseNotMain = 'base_not_main';
    case CiNotGreen = 'ci_not_green';
    case MainMoved = 'main_moved';
    // Apart from a main that moved, because only a person can change the branch protection that usually stands behind it.
    case MainPushRefused = 'main_push_refused';
    case NotFastForward = 'not_fast_forward';
    case UnsignedCommits = 'unsigned_commits';
}

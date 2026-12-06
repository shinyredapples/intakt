# Hand-overs

Part 2 of #349. A hand-over tells the owner that a task needs a person. It labels the issue, comments once and adds a Needs-you item, and it is safe to run again after any stop. Notices through `Plugin/Notifier` are a later part.

## Steps

`Build/UseCase/HandOverTask/HandOverTask::handOver()` takes a `HandedOverTask` (project, issue number, an `OutcomeCause`, and the pull request and head of the outcome). It refuses an issue number below 1 before any record (`TaskNotHandedOver::notAnIssue()`). It then takes a Symfony Lock named by `HandedOverTask::key()` without waiting; a held lock throws `TaskNotHandedOver::busy()`. Under the lock it runs these steps in order:

1. A `task_handed_over` row with the project, task, `cause`, `change` and `head`. It is the Needs-you item.
2. A repository check: when `ConfiguredRepositories::nameOf()` names the project's repository and the pull request's `ChangeAddress::repository()` is another one (case aside), it throws `TaskNotHandedOver::otherRepository()` and writes nothing to the forge, so a project pointed at another repository since the item never gets the old issue number labelled there. A project naming no repository is left to the label write, which fails.
3. The label `intakt:needs-you` (`HandOverTask::LABEL`), through the GitHub contract `TaskLabels::add()`, which reuses `GitHubLabelWrites`.
4. One comment through `TaskComments::postOnce()`, keyed by the hand-over, so a second post is a no-op.
5. A `hand_over_completed` row.

Both rows carry `HandedOverTask::key()` as their subject: a hash of the length-prefixed project, number, pull request and head. A task built again and stopped again on a new head is a new hand-over, with its own item and comment.

## Running it again

A run first looks for `hand_over_completed` and stops if it finds one. Otherwise it skips step 1 when the item exists and repeats the rest, which are idempotent. So a stop after the item, or a failed label or comment, only completes the hand-over on the next run: no second item, no second comment, no new build. A failed forge write or ledger append throws `TaskNotHandedOver`.

## The caller

`intakt:build:rework` hands the task over on every refusal with `run_limit_reached` (cause `review_cycles`), not only the first: a stop between the limit's `task_needs_person` row and the hand-over leaves it to the next request, which only completes it.

A hand-over that stopped after its item is finished by the next request whatever that request would decide (#4503). Before it checks its options or decides anything, the command asks `UnfinishedHandOvers::ofPullRequest()` for every `task_handed_over` row of the project and pull request number without a `hand_over_completed` row of the same key.

It rebuilds each `HandedOverTask` from the row's fields, skipping a row whose fields lack one or do not make its subject, and runs `handOver()` on it. So CI that turned green, a review that no longer asks for changes or a closed pull request cannot leave a hand-over half-done. When one stops again, the command prints `not handed over: ` and the reason and fails there, without checking its options or deciding, so the next request tries it first again. A hand-over the request completed this way is not reported a second time when the request is then refused at the limit again.

`TaskOfChange::numberOf()` finds the task from the newest `pull_request` build step of this install that names the pull request; without one the command prints `not handed over: no build of this install names the task of pull request <n>`. It prints `handed over: issue <n> is labelled intakt:needs-you and waits for you`, or `not handed over: ` and the reason. The build end records its cause only and hands nothing over yet.

## The Needs-you item

`Dashboard/Infrastructure/LedgerHandedOverTasks` reads one `HandOverItem` per hand-over key from its first `task_handed_over` row, until a `build_step_ended` row of the same project and task follows it (a person let the task go on).

The board's Needs you card and the You badge (`WaitingCount`) count these items with the owner notices; the Waiting on you page lists each as `WaitingItem::ofHandOver()` ("Issue 7 of alpha was handed over to you (review_cycles)"), with its project. The item shows from the first row, before the label and comment may be written, so its text says Intakt labels the issue and comments once, and that the next rework request of the pull request finishes a label or comment that failed. `ProjectStatuses` reports the same items in `needs_you` (`task`, `cause`), next to the handed-over heads.

Tests: `HandOverTaskTest` (label, one comment, one item, repeat, new head, failed label, stopped after the item, refused record, issue 0 and 1, an overlapping hand-over refused as busy, a project pointed at another repository, a repository in another case), `GitHubTaskLabelsTest`, `ReworkPullRequestCommandTest` (the hand-over at the limit, an unfinished one completed before `nothing_to_rework` and `not_open`, one that stops again ending the request, and one report per hand-over), `ReworkOnTheContainerTest`, `ChangeAddressTest`, `UnfinishedHandOversTest`, `LedgerHandedOverTasksTest`, `WaitingCountTest`, `ShowBoardControllerTest`, `ListWaitingControllerTest` and `StatusReadModelTest`.

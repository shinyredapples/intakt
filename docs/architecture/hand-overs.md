# Hand-overs

Part 2 of #349. A hand-over tells the owner that a task needs a person. It labels the issue, comments once, adds a Needs-you item and sends the owner a notice through `Plugin/Notifier` ([Notifier](notifier.md), part 3), and it is safe to run again after any stop.

## Steps

`Build/UseCase/HandOverTask/HandOverTask::handOver()` takes a `HandedOverTask` (project, issue number, an `OutcomeCause`, the pull request and head of the outcome, and the id of the task's newest build step). It refuses an issue number below 1 before any record (`TaskNotHandedOver::notAnIssue()`). It then takes a Symfony Lock named by `HandedOverTask::lockName()` (one per project and issue) without waiting; a held lock throws `TaskNotHandedOver::busy()`. Under the lock it decides which hand-over this is (see Keys below), then runs these steps in order:

1. A `task_handed_over` row with the project, task, `cause`, `change`, `head` and `build_step`. It is the Needs-you item.
2. A check that it is still the task's current hand-over: build steps are recorded without this lock, so when one landed during the decision (`NewestBuildStep::of()` is no longer the row's `build_step`, or `CurrentHandOver::of()` returns another key or none), it throws `TaskNotHandedOver::superseded()` before any forge write.
3. A repository check: when `ConfiguredRepositories::nameOf()` names the project's repository and the pull request's `ChangeAddress::repository()` is another one (case aside), it throws `TaskNotHandedOver::otherRepository()` and writes nothing to the forge, so a project pointed at another repository since the item never gets the old issue number labelled there. A project naming no repository is left to the label write, which fails.
4. The label `intakt:needs-you` (`HandOverTask::LABEL`), through the GitHub contract `TaskLabels::add()`, which reuses `GitHubLabelWrites`.
5. One comment through `TaskComments::postOnce()`, keyed by the hand-over, so a second post is a no-op.
6. The check of step 2 again, because a build step can land during the forge writes, then one `owner` notice through `Notices::send()`, with the hand-over's key as its state, so a run again after any attempt, confirmed or failed, sends none. A failed push is recorded as `notice_delivery_failed` and does not stop the hand-over; no later run tries it again, completed or not (see Running it again).
7. A `hand_over_completed` row.

## Keys

Both rows carry `HandedOverTask::key()` as their subject: a hash of the length-prefixed project, number and build step id. The head and the pull request are left out (#4504, D2): a head a person pushes at the run limit, or a second pull request of the issue, is no new hand-over, so it gives no second comment and no second item.

Under the lock, `CurrentHandOver::of()` reads the task's `task_handed_over` and `build_step_ended` rows in append order and returns the task's current hand-over: of the hand-overs since the newest build step, whatever their keys, the first one with a `hand_over_completed` row, else the first one. A row whose `build_step` is not the newest build step before it (that build landed between the step's read and the row's append) is skipped, here and on the card. If there is one, the run finishes it.

Otherwise, when a `task_handed_over` row of the given key exists (a build step overtook it after recovery chose it), the run throws `TaskNotHandedOver::superseded()` and writes nothing, so it never keys that hand-over on the newer step before the new build's outcome is decided.

Otherwise it keys the new one on `NewestBuildStep::of()` read under the lock, so a request that read an older step adds no second item. A task is handed over again only after Intakt recorded a new build step for it.

A row written before #4504 has no `build_step`; `HandedOverTask` then keeps the key it was written with (project, number, pull request and head), so its completion row and its comment are found again and it counts as the current hand-over too. Such rows can name one build under two keys (heads `a1` and `b2`); when one of them completed, it is the current hand-over, so the other is not finished with a second comment.

## Running it again

A run first looks for `hand_over_completed`. If it finds one, it only checks that the hand-over is still current (a build step recorded since throws `TaskNotHandedOver` as superseded, without a push) and stops, sending no notice even after a failed push: build steps are recorded without the hand-over lock, so one can land after that last check, and a push then would announce an item that is gone.

Otherwise it skips step 1 when the item exists and repeats the rest, which are idempotent. So a stop after the item, or a failed label or comment, only completes the hand-over on the next run: no second item, no second comment, no new build. A failed forge write or ledger append throws `TaskNotHandedOver`.

## The caller

`intakt:build:rework` hands the task over on every refusal with `run_limit_reached`, `review_budget_reached` or `past_split_tier` (cause `review_cycles`, `review_budget` and `split_tier`, from `ReworkDecision::handOverCause()`), not only the first: a stop between the limit's `task_needs_person` row and the hand-over leaves it to the next request, which only completes it.

A [merge of main after a blocker](build-rework.md#after-a-blocker) that pushed no head is handed over with `blocker_merge`: by the command, or by the lane's next look when the run was killed (`InterruptedMergeOfMain`).

A hand-over that stopped after its item is finished by the next request whatever that request would decide (#4503). Before it checks its options or decides anything, the command asks `UnfinishedHandOvers::ofPullRequest()` for every `task_handed_over` row of the project and pull request number without a `hand_over_completed` row of the same key that is still its task's current hand-over (no build step of the task recorded since, and no other hand-over of the same build completed).

If a build step overtakes it after this read, also while `handOver()` decides, `handOver()` refuses it as superseded.

It rebuilds each `HandedOverTask` from the row's fields (`HandedOverTask::recordedIn()`, a row without `build_step` under its old key), skipping a row whose fields lack one or do not make its subject, and runs `handOver()` on it. So CI that turned green, a review that no longer asks for changes or a closed pull request cannot leave a hand-over half-done.

When one stops again (also at the repository check), the command prints `not handed over: ` and the reason and fails there, without checking its options or deciding, so the next request tries it first again. A task whose hand-over the request completed this way is not reported a second time when the request is then refused at the limit again.

`TaskOfChange::numberOf()` finds the task from the newest `pull_request` build step of this install that names the pull request; without one the command prints `not handed over: no build of this install names the task of pull request <n>`.

`NewestBuildStep::of()` then gives the id of the task's newest `build_step_ended` row of the project; without one it prints `not handed over: no build step of issue <n> is recorded`. It prints `handed over: issue <n> is labelled intakt:needs-you and waits for you`, or `not handed over: ` and the reason. The build end records its cause only and hands nothing over yet.

## The Needs-you item

`Dashboard/Infrastructure/LedgerHandedOverTasks` reads one `HandOverItem` per project and task from its first `task_handed_over` row, until a `build_step_ended` row of the same project and task follows it (a person let the task go on), skipping a row keyed on an older build step than the newest one before it. That is one item per hand-over as keyed above, also when rows written before #4504 name one build under two keys. A `hand_over_completed` row of any of those keys sets the item's `completedAt`.

The board's Needs you card and the You badge (`WaitingCount`) count these items with the owner notices; the Waiting on you page lists each as `WaitingItem::ofHandOver()` ("Issue 7 of alpha was handed over to you (review_cycles)"), with its project. `ProjectStatuses` reports the same items in `needs_you` (`task`, `cause`), next to the handed-over heads.

The item shows from the first row, so the owner sees it when the forge writes fail (#4504, D3). Only with `completedAt` does its text say Intakt labelled the issue and commented once. Until then it says the hand-over is not finished: Intakt has not confirmed the label and the comment, which may be missing (also when both were written and only the completion row failed).

Notice tests in `HandOverTaskTest`: one notice and none on a repeat or after a confirmed push, a failed push that still completes and is not pushed again by the next run, also when a build step lands after that run's last read and when the completion row was refused.

Tests: `HandOverTaskTest` (label, one comment, one item, repeat, heads `a1` and `b2` or two pull requests with no build step between them, a new build step, an older request after a newer build and hand-over, one a build step overtook, also during the decision, rows from before #4504 (also two of one build, the later completed), failed label or completion row and the card, stopped after the item, refused record, issue 0 and 1, busy, another repository).

More tests: `GitHubTaskLabelsTest`, `ReworkPullRequestCommandTest` (the hand-over at the limit, an unfinished one completed before `nothing_to_rework` and `not_open`, one that stops again ending the request, one report per hand-over, and a head a person pushed at the limit), `ReworkOnTheContainerTest`, `ChangeAddressTest`, `NewestBuildStepTest`, `UnfinishedHandOversTest` (also a row without `build_step`, and a row a build step or an earlier hand-over supersedes), `LedgerHandedOverTasksTest`, `WaitingItemTest`, `WaitingCountTest`, `ShowBoardControllerTest`, `ListWaitingControllerTest` and `StatusReadModelTest`.

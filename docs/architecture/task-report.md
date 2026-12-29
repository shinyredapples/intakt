## The task report: Intakt's and the other loop's outcomes per task

Plan task T72 ([Replacing the earlier loop](../plan.md#replacing-the-earlier-loop)). `intakt:reviewer-for-loop:task-report <project> [--until=<moment>] [--loop=<account>]` (`UseCase/TaskReport/TaskReportCommand` in `Core/ReviewerForLoop`) prints, for one week, the builds, send-backs, hand-overs by cause, cycles to merge and tokens of each task of the project, then the totals. With `--loop` it adds [the other loop's tasks](#the-other-loops-tasks).

It reads only the ledger and, through `Forge/Contract/PullRequestStates::mergedAt()`, whether and when a pull request was merged; with `--loop` also `PullRequestHistory::of()`. It writes nothing. It shows no limits, reset times or failure texts from the ledger.

**The week** is `Domain/Week::endingAt()`, the half-open range of the seven days before `--until` (the `ClockInterface` now without it). A row belongs to the week it was recorded in, a merge to the week of the forge's merge moment. An unreadable `--until` exits with 2.

**The task of a row** (`Infrastructure/LedgerTaskEvents`) is its `task` field when that is the issue number as text. Otherwise it is found from the row's pull request with `IssueOfChange::issueOf()`: the task whose passed `pull_request` step opened it. A `recurring_p1_handed_over` row names only its review round, so its pull request is read from that round's `review_started` row.

A pull request no build of this install opened has no task, and its rows are left out: the review lane also holds another loop's heads. A row of another project, or whose payload cannot be read, is skipped. For these counts only a pull request that a row of the week names is looked up, and its task then also covers its older rows.

**What is counted** (`Infrastructure/LedgerTaskReport`):

- **Build:** a passed `clone` row of `build_step_ended`, so each run that got as far as its build job, a rework run included. A job killed with its worker leaves no `build_job` row and still counts. A run that failed at the build job step counts, also when no job started, because the row does not say.

  One run is left out: a bug task parked for a missing part passes its clone and runs no job. Its `build_job` row is `asked` with no `usage`, while a job that ran and asked a question records its usage (`BuildRows::isParkedBeforeItsJob()`).
- **Send-back:** a `rework_accepted` row without `blocker_merge`, because a merge of main after a blocker sends nothing back (`Build/Contract/BuildRows::isSendBack()`, which the rework limit in `ReworkRuns::countOf()` uses too). A head that was sent back and that nobody reworked has no such row and is not counted.
- **Hand-over:** a `task_handed_over`, `review_cycles_handed_over` or `ci_start_handed_over` row under its `cause`, a `head_split_requested` row as `split_tier`, and a `recurring_p1_handed_over` row as `recurring_p1`. A cause that is not a plain lowercase name of at most 40 characters is counted as `unreadable` and never printed.

**Once per outcome.** A task counts one hand-over per cause until its next `build_step_ended` row, so the review lane and a refused rework recording one outcome count once, in the week of the first row. A `task_handed_over` row keyed on a build step that a newer one had overtaken is not counted (see [Hand-overs](hand-overs.md#keys)).

**Not counted as hand-overs:** `head_handed_over` (its cause is free text), `hand_back_handed_over` (it names no task), `blocker_merge_handed_over` (a request for a merge of main, not a hand-over to a person) and `task_needs_person`.

**Merged tasks** (`Infrastructure/LedgerMergedTasks`). Each run asks the forge once about every pull request a passed `pull_request` step of the project opened before the week's end. A task counts in the week of its first merge, so in one week only. It is listed also without another event in that week.

**Cycles to merge** (`Infrastructure/LedgerMergeCycles`): one for each pull request opened for the task, plus one for each accepted rework of them (the send-back rule above), up to the first merge and from any week. A merged pull request counts also when the forge dates its merge before the row of its opening, so the count is at least 1. The other loop's count below follows the same definition.

**Tokens** are everything the ledger holds for the task before the week's end, from any week, with cached tokens included:

- the `usage` of its `build_job` rows (`Infrastructure/LedgerBuildTokens`, read by `Build/Contract/BuildJobTokens`);
- its sizing calls, and the calls of the review rounds of its pull requests (`Infrastructure/LedgerCallTokens`). Only a call's `started` row names the task or round, and its ending row has the tokens, so they are read in two steps. Cached tokens are added only for a provider whose prompt count leaves them out (`TokenUsageRow::cacheBesidePrompt()`, see [Token figures](vendor.md#token-figures)).

The count is shown as `at least` a number when a part of it is unknown: a build job without a readable usage or without a `build_job` row, or a call that did not settle, or settled without a usage or with one that lacks its prompt or completion count. A sum past PHP's largest integer stays at that integer and is `at least` too. A task parked before its job ran adds nothing.

The averages divide by the merged tasks only. The token average is rounded to the nearest whole number. When one task's count is `at least`, the average is too, and it is rounded down.

### The other loop's tasks

`--loop=<account>` names the account that opens the other loop's pull requests, as GitHub gives their author (`my-loop[bot]`, any letter case). A blank one exits with 2. `Infrastructure/LoopTasks` then builds a `Domain/LoopTaskReport` for the same week, and `UseCase/TaskReport/LoopSection` prints its tasks and a table with both sides' totals.

**Whose task it is.** A pull request is the other loop's when the forge names that account as its author and no `change_handed_to_intakt` row names it (`HandedOverChanges`). Its tasks are the issues its text closes (`GitHubForge/Contract/ClosingReferences`), and it counts for each of them. One that closes no issue is left out, and a last line counts those opened or merged in the week. Other authors are ignored.

**Send-back:** a head that went back and that a newer head of the pull request followed, in the week of the newer head's first row. `Infrastructure/LoopHeadHistory` reads the heads from `head_pending`, `head_red`, `round_queued` and `red_ci_sent_back` rows. Only a head's first row makes it newer, so a later row of an earlier head is no rework.

A head goes back by a `red_ci_sent_back` row, or by a `judge_done` row whose round asks for changes, decided as the published verdict is (`ChangeDecision::publishedFromRows()`). It counts once. A newer head that only merged main cannot be told from a rework and counts.

A round counts only when a `verdict_received` row of it carries the mode `reviewer-for-loop`, because in a `live` project the loop never sees Intakt's review of its heads. A round without a recorded quorum has no outcome and does not count. What the loop's own reviewers sent back is in no row.

- **Builds:** the pull requests opened in the week plus those send-backs, always `at least`, because a run that pushed nothing leaves no trace.
- **Cycles to merge:** the pull requests opened for the task plus their send-backs, up to its first merge, for a task first merged in the week.

The totals count each pull request and each send-back once, also when it closes two issues. They cover every pull request with a task, listed or not.

**`not recorded`** stands for a figure neither source holds, and for a minimum of 0. Without a counted round by the end of the week (for cycles, by the merge), a pull request's send-backs are unknown. A sum with them is `at least` the rest (`Domain/RecordedCount`). A pull request closed before the week adds nothing unknown to the week's send-backs.

The listing ends after 50 pages of 100 pull requests, newest first. When GitHub has more, a line says so and the send-backs are `at least`. Merged tasks, cycles, tokens and their averages are `not recorded`, because a missing pull request may have merged a task first.

**Hand-overs by cause** are those Intakt recorded on the loop's pull requests, always `at least`, because what the loop itself handed over is in no row. They come from `review_cycles_handed_over`, `ci_start_handed_over`, `head_split_requested` and `recurring_p1_handed_over` rows, with the causes named as above (`Infrastructure/HandOverCause`). A cause counts once per head, in the week of its first row, and changes no send-back.

The first three name no mode and count in any project. A `recurring_p1_handed_over` row counts only when its round has a `reviewer-for-loop` verdict.

**Tokens** of a task first merged in the week are those of Intakt's review rounds of its pull requests with a `reviewer-for-loop` verdict, up to the week's end (`LedgerCallTokens::ofRounds()`). They are always `at least`, because the loop's own builds and reviews are in no row. The average counts a pull request that closes two merged tasks once and is rounded down.

### Failures and tests

**When the forge does not answer.** `ForgeRateLimited` and `ForgeReadFailed` end the command with 1 and no report, because a part would read as the whole. The message for a rate limit leaves out the reset time. A pull request that GitHub does not find in the project's own repository is a `ForgeReadFailed` too.

Only a pull request whose address names another repository (`ChangeNotFound`) is left out: it adds no merge, cycle or review tokens, and a last line says how many there were.

Tests: `TaskReportTest` (the totals), `LedgerTaskReportTest` (the counting rules), `LedgerMergedTasksTest` (merges, cycles and tokens), `LoopTasksTest` (the other loop's tasks and measures), `TaskReportOnSqliteTest` (the command over a recorded ledger on SQLite and a recorded forge, both sides included, also for an incomplete listing, a week without a loop task and an average that is only a minimum).

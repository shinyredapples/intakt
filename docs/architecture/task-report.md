## The task report: Intakt's builds, send-backs and hand-overs

Plan task T72 ([Replacing the earlier loop](../plan.md#replacing-the-earlier-loop)). `intakt:reviewer-for-loop:task-report <project> [--until=<moment>]` (`UseCase/TaskReport/TaskReportCommand` in `Core/ReviewerForLoop`) prints, for one week, the builds, send-backs and hand-overs by cause of each task of the project, then the totals.

It reads only the ledger (`Ledger::readOfKinds()` and `Build/Contract/IssueOfChange`, which reads the ledger too), calls no forge and writes nothing. It shows no limits, reset times, failure texts or usage. It has no cycles to merge, tokens or figures of another loop.

**The week** is `Domain/Week::endingAt()`, the half-open range of the seven days before `--until` (the `ClockInterface` now without it). A row belongs to the week it was recorded in. An unreadable `--until` exits with 2.

**The task of a row** (`Infrastructure/LedgerTaskEvents`) is its `task` field when that is the issue number as text. Otherwise it is found from the row's pull request with `IssueOfChange::issueOf()`: the task whose passed `pull_request` step opened it. A `recurring_p1_handed_over` row names only its review round, so its pull request is read from that round's `review_started` row.

A pull request no build of this install opened has no task, and its rows are left out: the review lane also holds another loop's heads. A row of another project, or whose payload cannot be read, is skipped. Only a pull request that a row of the week names is looked up, and its task then also covers its older rows.

**What is counted** (`Infrastructure/LedgerTaskReport`):

- **Build:** a passed `clone` row of `build_step_ended`, so each run that got as far as its build job, a rework run included. A job killed with its worker leaves no `build_job` row and still counts. A run that failed at the build job step counts, also when no job started, because the row does not say.

  One run is left out: a bug task parked for a missing part passes its clone and runs no job. Its `build_job` row is `asked` with no `usage`, while a job that ran and asked a question records its usage.
- **Send-back:** a `rework_accepted` row without `blocker_merge`, because a merge of main after a blocker sends nothing back (the rule of `ReworkRuns::countOf()`). A head that was sent back and that nobody reworked has no such row and is not counted.
- **Hand-over:** a `task_handed_over`, `review_cycles_handed_over` or `ci_start_handed_over` row under its `cause`, a `head_split_requested` row as `split_tier`, and a `recurring_p1_handed_over` row as `recurring_p1`. A cause that is not a plain lowercase name of at most 40 characters is counted as `unreadable` and never printed.

**Once per outcome.** A task counts one hand-over per cause until its next `build_step_ended` row, so the review lane and a refused rework recording one outcome count once, in the week of the first row. A `task_handed_over` row keyed on a build step that a newer one had overtaken is not counted (see [Hand-overs](hand-overs.md#keys)).

**Not counted as hand-overs:** `head_handed_over` (its cause is free text), `hand_back_handed_over` (it names no task), `blocker_merge_handed_over` (a request for a merge of main, not a hand-over to a person) and `task_needs_person`.

Tests: `TaskReportTest` (the totals), `LedgerTaskReportTest` (the counting rules), `TaskReportOnSqliteTest` (the command over a recorded ledger on SQLite).

# The Maintainer's flow report, stall check and audit of main

In short: `Core/Maintainer` does five things in plain code, and no model reads or counts anything here. It counts three figures of the Maintainer's weekly flow review from the open tasks the work source returns. Every minute it checks each [blocker](#the-blocker-stall-check) for a stall and raises an owner action naming what holds it: a red check, an open finding or a missing approval.

It also runs its own dependency audit of current main when CI fails the `audit` gate on main or on two open pull requests that leave the gate's inputs unchanged, records the result, files a blocker issue for what it found and raises an owner action with one notice ([below](#the-audit-of-current-main)). It prints the [pull requests the owner sent back](#the-owners-send-back), and it lists [failed catch-up reviews](#failed-catch-up-reviews) and asks for one more run.

The part that runs the weekly session, files findings and opens its owner cards is not built yet.

## Where the data comes from

`WorkSource::openWork()` returns an `OpenWork` (open tasks and open milestones), or null when the listing came back short or a read failed. `GitHubWorkSource` takes the tasks from the intake plan and hands them to `OpenWorkOfPlan`, which reads at report time:

- write access, through `SteeringAccounts` once per account per report, never from the vouching stored with the listing, so a writer who lost access no longer adds waits on an unchanged listing. Intakt's own App and the Maintainer's App steer by the same check.
- the comments of each umbrella (a task with a split plan in the ledger, `SplitUmbrellas`), through `IssueCommentReads`; their `Waits for` lines are parsed with `IssueReferences::waitsFor()` and count only for a comment by this App (`WrittenComment::$byThisApp`) or a person's own comment (`$byPerson`, no App on it) whose author steers, because another App posting with a writer's token keeps the writer's login.
- the body's waits, only while its author and last editor steer, checked against the issue history like the queue.
- the open milestones, through `MilestoneReads` (`GitHubMilestones`), each with its number, title, due date and open items, so an empty one is read too. A milestone GitHub counts with open items and then lists with none fails the read, so it is never offered to close.
- every open pull request of each open task, through `PullRequestsOfTasks::allOf()`, by the rule of the queue's `reworksOf()`: by closing keyword or task branch, its author and last editor steering now. The queue keeps only the lowest; the report keeps them all, because the queue holds a task that waits on any of them.

Each wait is resolved with `IntakePlan::tasksAWaitStandsFor()` against those pull requests, not the plan's stored closing links: a wait on an open pull request stands for every task it is a pull request of, also when the listing did not show that pull request open and the later read found it (it may have opened or reopened after the listing), and for none when it is a pull request of the waiting task itself, that is one that closes the waiting task by keyword in the history just read, also when it closes other tasks too (the queue ignores such a wait). One that only sits on the waiting task's branch is not the waiting task's own: it still stands for the other tasks it is a pull request of, as the queue holds the wait (`IntakeRules::resolved()` checks only the closing keywords). `PullRequestsOfTasks::allOf()` returns, beside each task's pull requests, the tasks each of them closes by keyword, for this check. Priorities map case by case to `TaskPriority`. Each `OpenTask` also carries the address of its lowest pull request.

## The blocker stall check

Built in #5473 and #5474 (parts 1 and 2 of #4885; design: [Blockers](../design/05-architecture/08-merge.md#blockers)). `BlockerStallSchedule` (`#[AsSchedule('blocker_stalls')]`) sends `CheckBlockerStalls` every minute; the image consumes `scheduler_blocker_stalls` beside the watcher ([Container image](container-image.md)). `CheckBlockerStallsHandler` works under one lock taken without waiting, so of two checks at once only one runs.

Two roles share a blocker. The Maintainer owns this check for every blocker. The Security engineer owns an advisory blocker from the audit finding to the merge; no code does that role's work yet.

One check does this:

1. It reads each marked blocker. `BlockerStallReading` finds a stall when the marked head is still the listed head, turned green at least 30 minutes ago (`LIMIT`), has no build, rework, CI run or review running on it, and one of the holds below applies.
2. For a new stall, or the same head with another hold (two findings are told apart by their ids, since they can read alike), it appends `blocker_stalled`, then sends one owner notice through `Notices` ([Notifier](notifier.md#callers)).
3. When a standing stall is over (merged, closed, a new head, work running, or no hold left), it appends `blocker_stall_ended`.
4. When a line was appended, it dispatches `Contract/StalledBlockersChanged`, so an open Waiting on you page changes ([Live updates](live-updates.md)).

A stall names one hold (`Contract/StallHold`, its kind in `HeldBy`), the first that applies:

1. `red_check`: CI on the head failed, or was cancelled with no newer run, and the watcher has not read it green since. It comes first, because no review settles a head whose CI is red. The ledger's red line names no check, so neither does the action.
2. `finding`: the most severe open finding.
3. `missing_approval`: the newest review published on this head did not approve it, none was published, or a protected head waits for the owner's approval.

An approved head with green CI that is not merged yet raises nothing. The watcher reads no CI of a head the review lane handed over, so a rerun that turns such a head green ends its `red_check` stall only once the head is read again.

The 30 minutes count from the green moment, as the issue decides, not from the review's end. So a finding published 35 minutes after green raises the owner action at the next check, unless a rework already runs, and the action ends once one starts.

A finding is named by its severity and title (its text when it has no title), redacted, on one line, without control characters and cut to 120 columns, because a model wrote it. A refused append is logged and tried again a minute later, and a failed read of one blocker, whatever failed, is logged and leaves the others checked.

`Contract/StalledBlockers::standingOldestFirst()` (`LedgerStalledBlockers`) folds the two kinds of line, the newest per pull request. The dashboard reads it for the Waiting on you page, the You badge and the Needs you card ([Dashboard](dashboard.md)). A line without `held_by`, written before #5474, is read as a finding; one with an unknown hold shows no stall.

What the check reads:

- `Lanes/Contract/MarkedBlockers::headsOfEachChange()`: the `blocker_marked` line of each marked head, grouped by pull request (project, issue, head and the moment the lane's look first saw the head green). The check takes the one of the listed head, because a slow confirmation can record an older head's line after its replacement's. `MarkConfirmedBlocker` appends the line once both labels are written, because the head's lane entry leaves when its review starts. A refused append is logged as an error and changes no admission.
- `Review/Contract/HoldingFindings::mostSevereAt()`: the most severe finding that holds a head. A builder's finding counts while the published verdict asks for changes (not while [a budget head awaits landing](review-flow.md#the-round-budget)), an owner's P1 or P2 until the owner approves it. Both come from the published round, never from a newer unpublished one. It is null while a review runs (up to its wait ceiling), while the strong tier looks at a P1 again, and while CI is red on the head.
- `HoldingFindings::isUnderReview()`: the same review and second look, asked on its own so a red check waits for them too.
- `HoldingFindings::lacksApprovalAt()`: whether the newest published round of this exact head left it without an approval. A success status is one; a pending status (a head that needs the owner) is one only once `WatchedHeads::protectedAskStateAt()` reads the owner's approval, also one given before any request or carried from a question about an unchanged decision. It is false while a review runs.
- `WatchedHeads::newestCiOn()`: what the head's newest CI line says: pending (not a wait for the head's commit), red (a failed or a cancelled run, not a failed boot) or neither. The check reads it once for a blocker, so a rerun recorded meanwhile cannot leave a red head neither red nor running.
- `Watcher/Contract/OwedReads::isOwedOn()` (`StoredOwedReads`): the watcher's `watcher_pending_head` row still holds the head, and its last CI read was not green. A pending or red line counts only while this holds, because a green read writes no CI line.
- `Build/Contract/RunningTaskBuilds::isRunning()`: whether a build or a rework of a task works on this install. `BuildTask` shares one lock per task from the end of the task step until the run ends, so a killed run frees it. When that lock fails, or a probe holds it for more than half a second, the build goes on unmarked (`TaskRunMarker`).
- So a CI run counts as running while the newest line is pending and the read is still owed, however long ago it was due, because a failed read, a rate limit or an outage says nothing about the run. CI is red while the newest line is red and the read is still owed.

Tests: `CheckBlockerStallsTest` (the check on SQLite), `LedgerStalledBlockersTest`, `LedgerMarkedBlockersTest`, `BlockerMarkingOnSqliteTest`, `StoredHoldingFindingsTest`, `WatchedHeadsTest`, `StoredOwedReadsTest`, `TaskRunMarkerTest` and `BuildTaskTest`.

`BlockerMarkingOnSqliteTest` also replays the whole advisory case (#5475) on the test install's container. Main fails the audit and #4871 fixes it: the fix is marked and takes the one free review slot before a green head that waited longer. Three heads failing only the audit stay queued, with no rework and no CI rerun. One second before 30 minutes nothing is raised; at 30 minutes one owner action names the open finding.

## The holders

The command reads who a task waits on from stored state, never from a `status:` label: `Holder::Session` for a task in `ParkedQuestions::tasksOf()` (a build parked on a question), `Holder::Person` for a task with a pull request whose `LatestRoundStatus` is `WaitingOnYou`. A task with both is listed once, on a person.

## The figures

`FlowReport::of($work, $holders, $now)` has no clock and no I/O. Its figures (`HandOver`, `Holder`, `PriorityShare`) live in the module's `Contract/`, for the weekly job of part 2 to read.

- Hand-overs: every open task with a holder, with the number of distinct open tasks that wait on it directly or through a chain (a visited set ends a cycle), most-held first, then by number.
- Overdue milestones: each milestone, by number, whose due date is before now and that holds an open task; a past-due milestone with no open item at all goes to the list of milestones to close.
- Priority mix: the share of each priority; `hasTooManyUrgent($threshold)` is true when the urgent share is strictly above the threshold. Plain code never relabels.

The door is `intakt:maintainer:flow-report <project>` (`ShowFlowReportCommand`); it takes the time from `ClockInterface`, the threshold from `maintainer.urgent_share` (`MaintainerConfiguration`, default one third, printed in the finding cut to four decimals by moving the point in the share's shortest digits that read back as the same number, found without reading a PHP setting, never by multiplying or a rounding format; negative zero prints as `0%`) and strips control characters from titles.

## The owner's send-back

Built in issue #6025 (design: [Merge](../design/05-architecture/08-merge.md)). `intakt:maintainer:sent-back <project>` (`ReceiveSendBacksCommand`) prints the input `MaintainerPrompt` builds. No session starts from it yet.

`StandingSendBacks` takes each head of the newest listing with a standing send-back (`Watcher\Contract\WatchedHeads::ownerDecisionOn()`). The forge must confirm that the Maintainer's App opened it (`ChangeAuthorship::isCreatedByMaintainer()`) and that the head is still the open one. After all forge reads it reads each decision again, so an approval recorded meanwhile drops that head. One failed read hands out nothing.

Tests:

- `MaintainerSendBackOnMigratedInstallTest` (#6071) runs the whole way on the migrated tables: `WatchPullRequestsHandler` lists recorded GitHub answers and records the owner's word while CI is pending, and the registered command prints the input. It covers both kinds of send-back, decisions that do not count (another account, another head, an edited comment), a task's pull request beside the Maintainer's, both kinds of later approval, and an approval a tick records during the command's last forge read.
- `MaintainerSendBackOnSqliteTest` covers the command's failures, notes and heads that moved on.
- `MaintainerPromptTest` covers the text.

## Failed catch-up reviews

Built in issue #6146 (design: [Reviews](../design/05-architecture/07-reviews.md)). `intakt:maintainer:catch-ups` (`RestartCatchUpCommand`) lists the catch-up reviews whose retry failed too, through `Review\Contract\FailedCatchUps`. With a failed run's id it asks for one more run and does not wait for it. No session calls it yet.

The command exits with a failure and records nothing when that run's hand-over was answered already, when the id is not in the list, or when the ledger refuses the row. How the run is claimed and when the catch-up is given up: [Review rounds](review-rounds.md). Test: `RestartCatchUpCommandTest`.

## The audit of current main

Built in issues #5485 and #5487 (parts 1 and 3 of #5417). The watcher's tick calls `Maintainer\Contract\MainAudits::auditWhereItsCiFails(project)` for its project, also in an install that only reviews. `UseCase/AuditMain/AuditMain` implements it. An offline tick does not ask.

The tick asks after its head step and status pass, also when they failed, so the heads never wait for the audit.

1. **When:** `MainLooks` lets one look per project through every 600 seconds, kept in the cache pool `intakt.maintainer.main_audit_looks`. The time is taken before the look, so a failed look is not repeated on every tick. A pool that does not save it skips the look with a warning.
2. **The trigger:** `AuditFailureOnMain` pins main to the head the forge lists and asks `CiGateEvidence::failedGatesOnBranch()`. An `audit` failure at exactly that head, from a run that is not a pull request's, starts an audit. When there is none, two open heads can start it ([below](#two-open-heads)).
3. **The files:** `TrustedAudit` reads `composer.json` and `composer.lock` at that commit through `FilesAtCommit::fileAt()`, never from a clone that may stand on an older main.
4. **The audit:** `Infrastructure/ComposerAudit` runs `composer audit --locked` on the two files ([the command](requirements.md#to-work-on-intakt)) for at most 60 seconds.
5. **The record:** `MainAuditRecords` appends one `main_audited` line ([Ledger](ledger.md)).

The advisories come from this audit alone. CI only says that the gate failed: `FailedCiGate` carries no log text, so an id printed in a log cannot reach the record.

Composer runs in a scratch folder that is removed afterwards, with an empty home and no plugins, scripts or cache. Of this install's environment it gets only `PATH`, the locale, the time zone and the proxy variables, so no login reaches it. Abandoned packages are ignored, because they are no advisory. A folder that cannot be removed is logged and changes no result.

The scratch `composer.json` is main's without `config.audit` and `config.policy`, because both can hide advisories (by id, package or severity) and main would then read as clean. The other settings stay as main has them.

The record's state is `advisories`, `no_advisories` or `unknown`. Composer's exit code does not decide it, because Composer also fails when it finds advisories; a readable report does. An audit that could not run is `unknown` with a cause and no advisories:

- `files_unreadable`: a file could not be read, main holds none, or its `composer.json` is no JSON object Intakt can write back;
- `composer_not_run`: Composer could not start, or its scratch folder could not be written;
- `timed_out`: Composer did not end within the limit;
- `repository_unreachable`: the report names a package repository that did not answer, also when others listed advisories;
- `no_valid_report`: Composer printed no report (as when it stops at a repository that does not answer), or one entry has no readable id or package.

An audit that ran settles its commit for every failure up to the one it followed, so only a later failure of the same main is audited again. An `unknown` one is tried again at every look and written once per failure and cause; each try logs a warning with the end of Composer's error output.

The look, the audit and the write run under a per-project lock tried without waiting and renewed before the write, so overlapping ticks write one line. A failed forge read, lock or ledger append is logged and leaves the rest of the tick as it was.

### Two open heads

Built in issue #5487 (part 3 of #5417). A push to main can reuse a pull request's pass, so main's CI can stay green after an advisory is published. `Lanes\Contract\UntouchedAuditFailures::latestOn(project, main)` then looks at every open pull request, and no fix has to exist.

It answers the latest `audit` failure once at least two distinct heads show one, where each head and the base its run tested hold the audit's inputs as main's pinned head does. One such head alone, or a head or base that changes an input, starts nothing. `FindUntouchedGateFailures` implements it, so this rule is the one that marks a fix ([Review lane](lanes.md), "From other heads").

The heads only start the audit. Its result alone decides what is recorded and filed, whatever their logs name. A failed read of one head ends the look with a warning. While main's CI shows no audit failure, a look costs one listing and up to three reads for each open pull request whose CI did not fail; a failed one adds its jobs and logs. Every look also reads each standing advisory blocker issue once ([The alert](#the-alert)).

The look lists the pull requests through `OpenChangesAboveReserve` ([Forge contract](forge-contract.md#open-pull-request-listing)). Below the forge's reserve that listing is refused before any request, however long the tick's head step took, and takes no slot, so the heads keep the tick's one listing. No head is read, a warning is logged, and a later look tries again. The reserve is asked once, before the listing, so a look that started above it finishes.

### The blocker issue

Built in issue #5486 (part 2 of #5417). At the end of each look, `FileAdvisoryBlocker` reads the newest record of main's current head back. Only the state `advisories` goes on, so an `unknown` audit files nothing.

- **The issue:** `AdvisoryBlockerText` names the packages in the title (as many as fit in 200 characters, then "and N more") and lists at most 100 advisories in the body. `AdvisoryBlockers::fileOnce()` finds or files it ([Forge contract](forge-contract.md#filing-an-advisory-blocker)).
- **One per set:** the set is a hash of the sorted, unique advisory ids, so another commit of main or another order is the same set. A changed set is another issue, and the older one stays open.
- **The record:** `FiledAdvisoryBlockers` appends one `advisory_blocker_filed` line per finding ([Ledger](ledger.md)). For filing, a finding with a line asks the forge nothing more (each later look still [reads its standing issue](#the-alert)); a later audit failure, on main or on two open heads, does ask, so an issue closed too early is filed again then.
- **A failure:** a refused filing is logged, and the next look tries again from the record, without a second audit. When only the ledger refused, the next look finds the issue on the forge. The lock is renewed before the forge is asked, and a lost lock files nothing.

Filing starts no build. The issue carries only the label `blocker`, so it is no task until someone adds the project's eligibility label. Marking the fix keeps its own rules ([Review lane](lanes.md)).

### The alert

Built in issue #5488 (part 4 of #5417). The `advisory_blocker_filed` line is the raised alert: it stands while its issue is open, once per issue, since the first filing. `LedgerAdvisoryAlerts` reads the standing ones and skips a project that is watched no more.

- **Raised:** right after the record, `AdvisoryAlertsOfMain` sends one owner notice with the issue's link ([Notifier](notifier.md#callers)). It starts no build, so it is the same at the open pull-request limit and in an install that only reviews.
- **Kept:** each later look first asks the forge whether the issue is closed (`AdvisoryBlockers::isClosed()`). An open one sends the notice again, for a tick that died after the record; the notice's key keeps it to one push. A failed read is logged, changes nothing and does not stop the filing.
- **The lock:** it is renewed before a notice is sent or the end is recorded, after the issue was filed or read. A tick that lost it does neither.
- **Ended:** a closed issue, or one no longer in the repository, appends `advisory_blocker_closed`. This happens before main's CI is asked, because the merged fix also turns main green. An issue reopened and found again stands again without a second push.
- **Announced (#5866):** each `advisory_blocker_filed` and `advisory_blocker_closed` line, once the ledger holds it, dispatches `Contract/AdvisoryAlertsChanged`, so an open Waiting on you page changes ([Live updates](live-updates.md)). A raise is announced before the lock is renewed, because a later look at the same failure raises nothing. A refused line and a look that finds the issue still open announce nothing.

`Contract/AdvisoryAlerts::standingOldestFirst()` is the same read for other modules (#5865). The dashboard uses it for the card on Waiting on you, the You badge and the Needs you card ([Dashboard](dashboard.md)).

The card names the Security engineer, who owns an advisory blocker. Tests: `AdvisoryAlertsOfMainTest`, `LedgerAdvisoryAlertsTest` and `AuditMainOnSqliteTest`, which also reads the card and the published page after the filing and after the end.

Tests: `AuditMainOnSqliteTest` (the watcher's tick through the container to the ledger and the filed issue, with GitHub scripted and a CI log that names another advisory, from main's red CI and from two open heads beside its green CI, a slow tick below the forge's reserve, and a project at its open pull-request limit).

Also `BlockerMarkingOnSqliteTest` (a person's fix that closes the filed issue stays unmarked), `AuditMainTest` (a stubbed forge, a scripted issue tracker and a script named `composer`), `AdvisoryBlockerTextTest`, `GitHubAdvisoryBlockersTest`, `GitHubForgeTest` (the file read), `WatchPullRequestsHandlerTest` (the call from the tick, after its listing and also when the tick fails).

# The Maintainer's flow report and stall check

In short: `Core/Maintainer` does two things in plain code. It counts three figures of the Maintainer's weekly flow review from the open tasks the work source returns, and every minute it checks each [blocker](#the-blocker-stall-check) for a stall and raises an owner action for one held by an open finding. No model reads or counts anything here. The part that runs the weekly session, files findings and opens its owner cards is not built yet.

## Where the data comes from

`WorkSource::openWork()` returns an `OpenWork` (open tasks and open milestones), or null when the listing came back short or a read failed. `GitHubWorkSource` takes the tasks from the intake plan and hands them to `OpenWorkOfPlan`, which reads at report time:

- write access, through `SteeringAccounts` once per account per report, never from the vouching stored with the listing, so a writer who lost access no longer adds waits on an unchanged listing. Intakt's own App and the Maintainer's App steer by the same check.
- the comments of each umbrella (a task with a split plan in the ledger, `SplitUmbrellas`), through `IssueCommentReads`; their `Waits for` lines are parsed with `IssueReferences::waitsFor()` and count only for a comment by this App (`WrittenComment::$byThisApp`) or a person's own comment (`$byPerson`, no App on it) whose author steers, because another App posting with a writer's token keeps the writer's login.
- the body's waits, only while its author and last editor steer, checked against the issue history like the queue.
- the open milestones, through `MilestoneReads` (`GitHubMilestones`), each with its number, title, due date and open items, so an empty one is read too. A milestone GitHub counts with open items and then lists with none fails the read, so it is never offered to close.
- every open pull request of each open task, through `PullRequestsOfTasks::allOf()`, by the rule of the queue's `reworksOf()`: by closing keyword or task branch, its author and last editor steering now. The queue keeps only the lowest; the report keeps them all, because the queue holds a task that waits on any of them.

Each wait is resolved with `IntakePlan::tasksAWaitStandsFor()` against those pull requests, not the plan's stored closing links: a wait on an open pull request stands for every task it is a pull request of, also when the listing did not show that pull request open and the later read found it (it may have opened or reopened after the listing), and for none when it is a pull request of the waiting task itself, that is one that closes the waiting task by keyword in the history just read, also when it closes other tasks too (the queue ignores such a wait). One that only sits on the waiting task's branch is not the waiting task's own: it still stands for the other tasks it is a pull request of, as the queue holds the wait (`IntakeRules::resolved()` checks only the closing keywords). `PullRequestsOfTasks::allOf()` returns, beside each task's pull requests, the tasks each of them closes by keyword, for this check. Priorities map case by case to `TaskPriority`. Each `OpenTask` also carries the address of its lowest pull request.

## The blocker stall check

Built in #5473 (part 1 of #4885; design: [Blockers](../design/05-architecture/08-merge.md#blockers)). `BlockerStallSchedule` (`#[AsSchedule('blocker_stalls')]`) sends `CheckBlockerStalls` every minute; the image consumes `scheduler_blocker_stalls` beside the watcher ([Container image](container-image.md)). `CheckBlockerStallsHandler` works under one lock taken without waiting, so of two checks at once only one runs:

1. It reads each marked blocker. `BlockerStallReading` finds a stall when the marked head is still the listed head, turned green at least 30 minutes ago (`LIMIT`), has no build, rework, CI run or review running on it, and an open finding holds it.
2. For a new stall, or the same head with another finding, it appends `blocker_stalled`, then sends one owner notice through `Notices` ([Notifier](notifier.md#callers)).
3. When a standing stall is over (merged, closed, a new head, work running, or no finding left), it appends `blocker_stall_ended`.
4. When a line was appended, it dispatches `Contract/StalledBlockersChanged`, so an open Waiting on you page changes ([Live updates](live-updates.md)).

The 30 minutes count from the green moment, as the issue decides, not from the review's end. So a finding published 35 minutes after green raises the owner action at the next check, unless a rework already runs, and the action ends once one starts.

A stall names the finding by its severity and title (its text when it has no title), redacted, on one line, without control characters and cut to 120 columns, because a model wrote it. A refused append is logged and tried again a minute later, and a failed read of one blocker is logged and leaves the others checked.

`Contract/StalledBlockers::standingOldestFirst()` (`LedgerStalledBlockers`) folds the two kinds of line, the newest per pull request. The dashboard reads it for the Waiting on you page, the You badge and the Needs you card ([Dashboard](dashboard.md)).

A blocker with no open finding raises nothing yet: naming a missing approval or a red check is part 2 of #4885.

What the check reads:

- `Lanes/Contract/MarkedBlockers::newestOfEachChange()`: the newest `blocker_marked` line of each pull request (project, issue, head and the moment the lane's look first saw the head green). `MarkConfirmedBlocker` appends the line once both labels are written, because the head's lane entry leaves when its review starts. A refused append is logged as an error and changes no admission.
- `Review/Contract/HoldingFindings::mostSevereAt()`: the most severe finding that holds a head. A builder's finding counts while the published verdict asks for changes, an owner's P1 or P2 until the owner approves it. It is null while a review of the pull request runs (up to its wait ceiling), while the strong tier looks at a P1 again, and while CI is red on the head.
- `Build/Contract/RunningTaskBuilds::isRunning()`: whether a build or a rework of a task works on this install. `BuildTask` shares one lock per task from the end of the task step until the run ends, so a killed run frees it. When that lock fails, the build goes on unmarked (`TaskRunMarker`).
- `WatchedHeads::isCiRunningOn()`: whether the head's newest CI line is pending and its next read is still to come.

Tests: `CheckBlockerStallsTest` (the check on SQLite), `LedgerStalledBlockersTest`, `LedgerMarkedBlockersTest`, `BlockerMarkingOnSqliteTest`, `StoredHoldingFindingsTest`, `WatchedHeadsTest`, `TaskRunMarkerTest` and `BuildTaskTest`.

## The holders

The command reads who a task waits on from stored state, never from a `status:` label: `Holder::Session` for a task in `ParkedQuestions::tasksOf()` (a build parked on a question), `Holder::Person` for a task with a pull request whose `LatestRoundStatus` is `WaitingOnYou`. A task with both is listed once, on a person.

## The figures

`FlowReport::of($work, $holders, $now)` has no clock and no I/O. Its figures (`HandOver`, `Holder`, `PriorityShare`) live in the module's `Contract/`, for the weekly job of part 2 to read.

- Hand-overs: every open task with a holder, with the number of distinct open tasks that wait on it directly or through a chain (a visited set ends a cycle), most-held first, then by number.
- Overdue milestones: each milestone, by number, whose due date is before now and that holds an open task; a past-due milestone with no open item at all goes to the list of milestones to close.
- Priority mix: the share of each priority; `hasTooManyUrgent($threshold)` is true when the urgent share is strictly above the threshold. Plain code never relabels.

The door is `intakt:maintainer:flow-report <project>` (`ShowFlowReportCommand`); it takes the time from `ClockInterface`, the threshold from `maintainer.urgent_share` (`MaintainerConfiguration`, default one third, printed in the finding cut to four decimals by moving the point in the share's shortest digits that read back as the same number, found without reading a PHP setting, never by multiplying or a rounding format; negative zero prints as `0%`) and strips control characters from titles.

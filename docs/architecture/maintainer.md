# The Maintainer's flow report

In short: `Core/Maintainer` counts three figures of the Maintainer's weekly flow review in plain code, from the open tasks the work source returns, and once a week hands that report, as text, to one Maintainer session. The model counts nothing. Its typed answer is validated and logged as a count of findings; filing findings, tunings and owner cards are not built yet.

## Where the data comes from

`WorkSource::openWork()` returns an `OpenWork` (open tasks and open milestones), or null when the listing came back short or a read failed. `GitHubWorkSource` takes the tasks from the intake plan and hands them to `OpenWorkOfPlan`, which reads at report time:

- write access, through `SteeringAccounts` once per account per report, never from the vouching stored with the listing, so a writer who lost access no longer adds waits on an unchanged listing. Intakt's own App and the Maintainer's App steer by the same check.
- the comments of each umbrella (a task with a split plan in the ledger, `SplitUmbrellas`), through `IssueCommentReads`; their `Waits for` lines are parsed with `IssueReferences::waitsFor()` and count only for a comment by this App (`WrittenComment::$byThisApp`) or a person's own comment (`$byPerson`, no App on it) whose author steers, because another App posting with a writer's token keeps the writer's login.
- the body's waits, only while its author and last editor steer, checked against the issue history like the queue.
- the open milestones, through `MilestoneReads` (`GitHubMilestones`), each with its number, title, due date and open items, so an empty one is read too. A milestone GitHub counts with open items and then lists with none fails the read, so it is never offered to close.
- every open pull request of each open task, through `PullRequestsOfTasks::allOf()`, by the rule of the queue's `reworksOf()`: by closing keyword or task branch, its author and last editor steering now. The queue keeps only the lowest; the report keeps them all, because the queue holds a task that waits on any of them.

Each wait is resolved with `IntakePlan::tasksAWaitStandsFor()` against those pull requests, not the plan's stored closing links: a wait on an open pull request stands for every task it is a pull request of, also when the listing did not show that pull request open and the later read found it (it may have opened or reopened after the listing), and for none when it is a pull request of the waiting task itself, that is one that closes the waiting task by keyword in the history just read, also when it closes other tasks too (the queue ignores such a wait). One that only sits on the waiting task's branch is not the waiting task's own: it still stands for the other tasks it is a pull request of, as the queue holds the wait (`IntakeRules::resolved()` checks only the closing keywords). `PullRequestsOfTasks::allOf()` returns, beside each task's pull requests, the tasks each of them closes by keyword, for this check. Priorities map case by case to `TaskPriority`. Each `OpenTask` also carries the address of its lowest pull request.

## The holders

The command reads who a task waits on from stored state, never from a `status:` label: `Holder::Session` for a task in `ParkedQuestions::tasksOf()` (a build parked on a question), `Holder::Person` for a task with a pull request whose `LatestRoundStatus` is `WaitingOnYou`. A task with both is listed once, on a person.

## The figures

`FlowReport::of($work, $holders, $now)` has no clock and no I/O. Its figures (`HandOver`, `Holder`, `PriorityShare`) live in the module's `Contract/`.

- Hand-overs: every open task with a holder, with the number of distinct open tasks that wait on it directly or through a chain (a visited set ends a cycle), most-held first, then by number.
- Overdue milestones: each milestone, by number, whose due date is before now and that holds an open task; a past-due milestone with no open item at all goes to the list of milestones to close.
- Priority mix: the share of each priority; `hasTooManyUrgent($threshold)` is true when the urgent share is strictly above the threshold. Plain code never relabels.

`Infrastructure/FlowReports::of($project)` reads the open work and the holders and builds the report (null when the work could not be read in full); `Domain/FlowReportText::lines()` renders it as plain lines. The console command and the weekly review both use these two, so the session reads exactly what the command prints (before the command strips control characters).

The console door is `intakt:maintainer:flow-report <project>` (`ShowFlowReportCommand`); `FlowReports` takes the time from `ClockInterface`, and the text takes the threshold from `maintainer.urgent_share` (`MaintainerConfiguration`, default one third, printed in the finding cut to four decimals by moving the point in the share's shortest digits that read back as the same number, found without reading a PHP setting, never by multiplying or a rounding format; negative zero prints as `0%`) and strips control characters from titles.

## The weekly review

- **Schedule:** `UseCase/ReviewFlow/MaintainerSchedule` (`#[AsSchedule('maintainer')]`, consumed by `messenger:consume scheduler_maintainer` in the image's scheduler process) adds one `ReviewFlowDue(<project>)` per watched project (`intakt.watcher.projects`), every week from Monday 2026-11-30 06:00 UTC. The schedule is `stateful()` over the cache pool `intakt.maintainer.schedule_state` and counted from that fixed start, because the consumer restarts every hour and a schedule that started afresh would never reach a weekly run. `processOnlyLastMissedRun(true)` runs weeks missed while no consumer ran once, not once per week. The schedule holds the Symfony Lock `intakt.maintainer.schedule_lock` (`MaintainerServices::SCHEDULE_LOCK`, taken without waiting) from reading its checkpoint until the run is saved, so a second consumer polling in between sends nothing instead of a second session for the same week.
- **Hand-off:** Messenger never routes a message it received again, so a message from the scheduler consumer runs there. `ReviewFlowDueHandler` therefore only dispatches a new `ReviewFlow(<project>)`, which is routed to `async`: the model call runs in a queue worker with the `async` retry policy and never holds up the watcher tick.
- **Handler:** `ReviewFlowHandler` builds the report with `FlowReports`, logs a warning and starts no session when the open work could not be read, and otherwise hands the report's lines, joined, to `FlowReviewVendor::review()` as a `FlowReviewRequest`. The urgent-share line stays a finding for the session; no code relabels a task.
- **Session:** `SymfonyAiFlowReviewVendor` runs it on the project's `standard` tier, charges its tokens to the project in the usage ledger (as sizing does, without a task) and turns a provider failure into the vendor's typed exception, which Messenger retries. `Infrastructure/FlowReviewAgent` calls a Symfony AI `Agent` with no toolbox and no message store. `FlowReviewPrompt` builds the messages only through `PromptAssembly`, the report fenced as `flow report`.
- **Answer:** a `FlowReviewAnswer` (`PlatformSubscriber::RESPONSE_FORMAT`): at most 20 `FlowFinding`s, each with `cause`, `change` and `check` of 1 to 2000 characters and not blank once trimmed (`NotBlank(normalizer: 'trim')`). An answer the Validator or the mapping refuses, or whose JSON holds another field, a field twice or an object in place of the list, is no answer: the handler logs an error that the session failed. A valid answer is logged as its number of findings only, because its text is model output that may be kept only after redaction and a secret scan, which come with the filing.

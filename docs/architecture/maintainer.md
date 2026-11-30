# The Maintainer's flow report

In short: `Core/Maintainer` counts three figures of the Maintainer's weekly flow review in plain code, from the open tasks the work source returns. No model reads or counts anything here. The part that runs the weekly session, files findings and opens owner cards is not built yet.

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

`FlowReport::of($work, $holders, $now)` has no clock and no I/O. Its figures (`HandOver`, `Holder`, `PriorityShare`) live in the module's `Contract/`, for the weekly job of part 2 to read.

- Hand-overs: every open task with a holder, with the number of distinct open tasks that wait on it directly or through a chain (a visited set ends a cycle), most-held first, then by number.
- Overdue milestones: each milestone, by number, whose due date is before now and that holds an open task; a past-due milestone with no open item at all goes to the list of milestones to close.
- Priority mix: the share of each priority; `hasTooManyUrgent($threshold)` is true when the urgent share is strictly above the threshold. Plain code never relabels.

The door is `intakt:maintainer:flow-report <project>` (`ShowFlowReportCommand`); it takes the time from `ClockInterface`, the threshold from `maintainer.urgent_share` (`MaintainerConfiguration`, default one third, printed in the finding cut to four decimals by moving the point in the share's shortest digits that read back as the same number, found without reading a PHP setting, never by multiplying or a rounding format; negative zero prints as `0%`) and strips control characters from titles.

# The Intakt user guide

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../../assets/images/mascot/octopus-conducting-dark-144.webp">
    <img src="../../assets/images/mascot/octopus-conducting-light-144.webp" alt="The Intakt octopus, a green octopus holding a conductor's baton" width="96" height="96">
  </picture>
</p>

Your coding agent says it is done. Intakt tells you whether to believe it. This guide follows one developer, you, through a day with Intakt: from the first demo to a review your own agent runs on its own.

It is for developers who let an AI agent write code and want a second opinion before they merge. Each chapter takes three to five minutes.

## The cast

You will meet these characters on the dashboard. Each one stands where its job happens.

- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/mascot/octopus-conducting-dark-144.webp"><img src="../../assets/images/mascot/octopus-conducting-light-144.webp" alt="The octopus with its baton" width="48" height="48"></picture> **The octopus.** Conducts. It runs the review and shows up when nothing else is happening.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/code_reviewer-dark.webp"><img src="../../assets/images/characters/code_reviewer-light.webp" alt="A meerkat with a magnifying glass" width="48" height="48"></picture> **The meerkat, code reviewer.** Reads your change and reports what is wrong with it.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/security_engineer-dark.webp"><img src="../../assets/images/characters/security_engineer-light.webp" alt="A hedgehog with a shield" width="48" height="48"></picture> **The hedgehog, security engineer.** Stands beside the meerkat while the security reviewer reads.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/judge-dark.webp"><img src="../../assets/images/characters/judge-light.webp" alt="An owl with a gavel" width="48" height="48"></picture> **The owl, verdict step.** Weighs every finding and makes one list to fix.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/developer-dark.webp"><img src="../../assets/images/characters/developer-light.webp" alt="A beaver with a wrench" width="48" height="48"></picture> **The beaver, developer.** Stands on the Fix step, while you or your agent fix the list.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/maintainer-dark.webp"><img src="../../assets/images/characters/maintainer-light.webp" alt="A tortoise with a toolbox" width="48" height="48"></picture> **The tortoise, maintainer.** Waits at Merge once a pass approves.
- <picture><source media="(prefers-color-scheme: dark)" srcset="../../assets/images/characters/technical_writer-dark.webp"><img src="../../assets/images/characters/technical_writer-light.webp" alt="A heron with a notebook under its wing" width="48" height="48"></picture> **The heron, technical writer.** A new member of the cast, after the tortoise in the README's team picture. It reviews the docs people read when a change touches them. It is off until your project adds a `technical_writer` section to its review settings, and the dashboard has no view of it yet.

## The chapters

1. [Meet Intakt](01-meet-intakt.md): what one review does, and why you might trust it.
2. [The first five minutes](02-the-first-five-minutes.md): start Intakt and watch a recorded review, no key needed.
3. [Your first real review](03-your-first-real-review.md): add a key and watch the reviewers at work.
4. [Reading the verdict](04-reading-the-verdict.md): the owl's call, the list To fix, and what a finding tells you.
5. [Let your agent drive](05-let-your-agent-drive.md): Claude Code starts the review, fixes, and asks again.
6. [Trends and Status](06-trends-and-status.md): how your reviews go, updated live, and what runs right now.
7. [Keys, providers and costs](07-keys-providers-and-costs.md): whose models answer, and what a review costs.
8. [When something goes wrong](08-when-something-goes-wrong.md): the common surprises, why they happen, what to do.
9. [Running it for a team](09-running-it-for-a-team.md): your own panel, your own CI, and where the details live.

## When a task is too big

You run `intakt:build:size` on a task, and the answer is `split`: too big for one build. A task estimated at 700 changed lines or more (or the project's number) is split too. At most one AI account caps that at 400; a lower number stays.

1. Intakt records its plan first. Then it files two to four new issues, the parts. The AI gives each part as an object with one `line` field in the part's line form. If a part is not an object with exactly that field, or its line does not follow the line form, the answer is recorded as invalid and no part is filed. Each part has the task's labels and waits for the parts it builds on.
2. The task stays open as their umbrella, with one comment naming the parts. It is never built itself: `intakt:queue:show` lists it as held, and the parts as tasks. Editing it later does not size it again.
3. If the command stops halfway, run it again. It finishes from the plan and files no part twice.
4. A task is split only once, and a part is never split again ([details](../reference/user-manual.md#sizing-a-new-task)).
5. Once the last part is closed, the umbrella closes too, with a comment naming the parts. Until Intakt picks tasks on its own, `intakt:umbrellas:close <project>` does this step ([details](../reference/user-manual.md#closing-finished-umbrellas)).

## Which tier a build runs on

When Intakt builds a task, these inputs decide its tier, the first that applies wins:

1. A path the build touches matches one of the project's sensitive paths: strong.
2. An escalation review confirmed a recurring P1 on the change's latest head: strong. A rejected one changes no tier, but starts [one more review](../reference/user-manual.md#a-p1-that-comes-back-on-the-next-head) of that commit with the reasons.
3. An earlier round had a setback the project escalates on: strong.
4. A `model:<tier>` label on the task.
5. The project's default tier.

`intakt:build:tier <project> --change=<change>` shows the choice and its reason. After the same P1 on a third head, it chooses none: the task is handed over to the Maintainer (decision planned). It also chooses none while the latest head is one the reviewed-head budget handed over; `intakt:build:rework` refuses that head with `review_budget_reached`. No build lane passes the change yet ([details](../reference/user-manual.md#which-tier-a-build-starts-on)).

`intakt.build.slots` sets the slots. `intakt:lanes:fill <project>` queues fills; a worker gives free slots to urgent tasks, then the furthest-behind project, one per branch, no new task past its `heads_in_flight` limit, and builds fresh tasks, not reworks yet. `intakt:lanes:release <project> <task> <reason>` frees a slot; builds keep theirs ([details](../reference/user-manual.md#running-a-build)).

`intakt:lanes:handed-over` lists handed-over heads (CI unstarted, cycles used), requeues one with cycles ([details](../architecture/lanes.md#a-missed-ci-start)).

`intakt:check:pull-request-text` checks a pull request text before it goes out: which Evidence items of the task it does not name, and whether the body is too long. It records nothing ([the command and an example](../reference/user-manual.md#the-check-before-a-push)).

A build runs it before its push. A first miss is sent back to the Developer: the build stops with `the pull request text is sent back to the Developer:`, the reason and the missing items, and nothing is pushed. A second miss in a row is handed to the Code reviewers: the head is pushed and they see the gap. Planned: the Developer redoes just the text.

Intakt can boot a change in a container, away from your files. One too slow to install or start fails its boot and, when main boots, can be sent back. [Details](../reference/user-manual.md)

The helper-order check does not recognize a call from a property hook, a `[$this, 'helper']` callable array or a `$this::helper()` call, so a private helper reached only that way is never reported ([the method-order rules](../reference/user-manual.md#when-bincheck-reports-the-order-of-methods)).

`bin/check` refuses a catch in `src/` that takes any failure instead of naming the ones it expects ([generic catches](../reference/user-manual.md#when-bincheck-reports-a-generic-catch)).

The `phpstan` check wants test methods named as sentences: `test` and at least three camel-case words, like `testTheFormIsSent()`. A data provider is exempt only when every concrete class that runs it names it as a provider; otherwise it is reported (drop the `test` prefix to avoid that). A finding can point at a trait alias; overriding it keeps the original name checked ([the test-name rule](../reference/user-manual.md#when-bincheck-reports-a-test-method-name)).

The `routes` check wants every route named `<module>_<use_case>` after its controller's module and the `UseCase/<Name>/` folder directly inside that module, in snake case, so `ShowReviewRecordController` in the Dashboard module is `dashboard_show_review_record`. A finding names the route and, except for a numeric name, its controller. Only a wrong name gets the name it should have. The check judges each controller class by its declared letter case.

A controller it cannot load (a missing class, an unknown service, a service whose configured class cannot be loaded, or a name with two or more leading backslashes) gets a finding asking for an existing service or class; one outside a use case folder, a finding asking to move it there.

A controller that names a PHP function the console declares is judged by that function's namespace, and also by the service or class of that name; a function never excuses a service or class the check cannot load. A controller named through a PHP class alias, with the alias or its class under `Intakt\`, gets a finding asking for the declared class.

Routes whose controller is another vendor's class are skipped, but a numeric name is always refused: a name PHP keeps as an integer array key, like `123`, `0` or `-1` (`0123` stays a string). When the console cannot list its routes or services, the check fails with its first error line, if any ([the route-name rule](../reference/user-manual.md#when-bincheck-reports-a-route-name)).

With a pass of the same tree recorded today, `bin/check --reuse` runs only the audit, otherwise every gate ([details](../reference/user-manual.md#running-bincheck-again-on-an-unchanged-tree)).

`bin/check` prints each gate's line as it finishes. In a cancelled run, a gate with a line had finished; one without had not, or finished just before the cancel.

The `architecture` check refuses an event subscriber in `src/`; declare listeners with `#[AsEventListener]` ([event subscribers](../reference/user-manual.md#when-bincheck-reports-an-event-subscriber)). The `ai-pins` check wants each Symfony AI package at one exact version in `composer.json` ([pins](../reference/user-manual.md#when-bincheck-reports-a-symfony-ai-version-that-is-not-pinned)).

A reviewer's role prompt must come from the panel configuration or the sample project's roles, so the `phpstan` gate limits where `ReviewerRole`, `RoundReviewer` and `ReviewerConversation` are built; `tests/` is not checked ([details](../reference/user-manual.md#when-the-phpstan-gate-reports-a-prompt-message-finding)).

Modules hand each other typed objects: the `phpstan` gate refuses plain arrays in a public `Contract/` signature; a list of objects passes ([details](../reference/user-manual.md#when-bincheck-reports-an-array-in-a-contract)).

`addresses` refuses private addresses and host paths ([fixes](../reference/user-manual.md#when-bincheck-reports-a-machine-address)).

Every setting, option and rule is in the [complete reference](../reference/user-manual.md).

The `left-undone` check refuses a new TODO, FIXME or XXX comment in PHP, Twig, JavaScript, shell and YAML lines a change adds.

Strings, lines indented under a YAML `run: |` and shell here-document bodies do not count; a comment after such a body does.

A comment in the form `TODO(#123): <reason>` that names an issue is allowed ([examples and exceptions](../reference/user-manual.md#when-the-left-undone-gate-reports-a-todo-comment-a-skipped-test-or-a-not-implemented-throw)).

`intakt:build:task` runs these steps in order, stopping at a failure: task, mirror, clone, build job, hand-back check, pre-push check, push, pull request. A changed remote default branch stops the push or pull request step; build again to update the mirror. A refused pull request leaves the branch pushed; the task page shows why ([building one task](../reference/user-manual.md#building-one-task)).

A second run for an issue with an open Intakt pull request, on any branch, stops at the task step.

`intakt:build:rework <project> <number> --remote=<remote> --directory=<folder> --image=<image>` (all required) reworks this install's sent-back pull request, three times at most. It gathers the task, findings, failed checks and writers' reviews, then builds on the pull request's branch (read from the ledger, never typed) and pushes the new head signed, never forced, to it ([details](../reference/user-manual.md#reworking-a-sent-back-pull-request)).

A fourth request is refused with `run_limit_reached`. A head the reviewed-head budget handed over is refused with `review_budget_reached`, even after a later approval, and starts no build. Both refusals hand the task over: its issue is labelled `intakt:needs-you` and waits for you.

Config routes and commands unlike or replacing attributes fail `registration` ([fixes](../reference/user-manual.md#when-bincheck-reports-a-registration-finding)).

The `ignored` check refuses a tracked file that `.gitignore` excludes. Untrack it with `git --literal-pathspecs rm --cached -- '<path>'`, each `'` in the path written as `'\''`, or keep it with a negated rule in `.gitignore` ([how](../reference/user-manual.md#when-the-ignored-gate-reports-a-tracked-file-that-gitignore-excludes)).

It also fails on a tracked `.gitignore` you changed or deleted without staging: stage or revert that file. A file your checkout wrote differently from the commit is compared with what a clean checkout writes, so it usually passes ([exceptions](../reference/user-manual.md#when-the-ignored-gate-reports-a-tracked-file-that-gitignore-excludes)).

For a project with a `github` entry, the `--remote` of `intakt:build:task` must be that configured GitHub repository's `https://github.com/<owner>/<name>` address, or the command refuses at once ([the `intakt:build:task` options](../reference/user-manual.md#building-one-task)).

Before it hands a change back, the Developer can run Intakt's own check in the build job (`sh /input/precheck.sh`). It reports the refusals Intakt would otherwise give after the hand-back: no new commit on the task's branch, a branch that is not a fast-forward, a new merge commit, a commit git cannot write and a missing `PR.md`. The Developer fixes them in the same session. Intakt's own check after the hand-back still decides ([the builder's own check](../architecture/build-job.md#the-builders-own-check)).

A task with the `bug` label describes the bug in four parts: When, Today, Expected and Must keep working. If one is missing or empty, Intakt builds nothing and parks the task with a question that names the missing part, shown on the task's page in the dashboard ([bug tasks](../reference/user-manual.md#bug-tasks)).

When all four parts are there, the Developer writes the failing regression test first, commits it on its own, then fixes the bug. A build without that test, or whose test also passes on the base, fails before the push like a red check; otherwise the results on the base and on the head are written into the pull request's Evidence (an Evidence heading underlined with `===` or `---` gets them too; code and HTML blocks are skipped); a bug no test can reproduce goes in without the `bug` label ([bug tasks](../reference/user-manual.md#bug-tasks), [writing a bug task](../guide/writing-a-good-task.md#writing-a-bug-task)).

For a `bug` task, once the project's check has passed and only when the work adds, changes or renames a test, Intakt tries to run those tests twice before the push (a run that cannot start counts as having no result): on the old code (they should fail) and on the fixed code (they should pass). It finds them in the work itself, not in the Developer's word.

Intakt chooses tasks only from GitHub issues that carry the project's eligibility label: `intakt`, unless the project's `watch` section names another `eligibility_label`. An issue that carries only another loop's label is not a task for Intakt. `php bin/console intakt:queue:show <project>` prints the order Intakt would pick the tasks in (tasks with an open pull request, including one found only by its task branch, come before tasks not started yet, also urgent ones), then the held tasks with their reasons; no build starts from it yet ([details](../reference/user-manual.md#showing-the-queue-of-tasks)).

To see what holds your open tasks back, run `php bin/console intakt:maintainer:flow-report <project>`. It lists the tasks waiting on a session or a person, most-held first, each with the number of open tasks behind it; the milestones past their due date with open tasks, and any past-due milestone with no open item (an open pull request counts as one), which is one for you to close; and the share of open tasks per priority, with a note when more than a third are urgent (or the share you set as `maintainer.urgent_share`). Only `Waits for` lines written by someone with write access, or by Intakt itself, count, also in the comments of an umbrella task. It changes nothing and no priority label ([details](../reference/user-manual.md#showing-the-flow-report)).

When that other loop merges into the same main, give its signing key to the watchdog commands with `--peer-key`. Its merges then show as `info: peer merge <commit> peer_signed` and halt nothing ([Running beside another loop](../reference/user-manual.md#running-beside-another-loop)).

When Intakt picks a task from a project's GitHub issues, it reads the issue once more right before. If the issue changed since the listing in a way that steers the queue, nothing is picked that round, and the next round reads the issue again from scratch: its labels changed, someone without write access applied a label last, priority labels were applied in another order (the one applied last counts), or the issues its text waits for or closes changed. A change to the wording alone, the same references in another order, or two other labels applied again in the other order does not stop the pick.

The [plain-words guides](../guide/README.md) explain how Intakt works inside.

Next: [Meet Intakt](01-meet-intakt.md)

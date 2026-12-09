# Rework of a sent-back pull request

Issues #4394, #4395 and #4396, parts 1 to 3 of #1817. `intakt:build:rework <project> <number> --remote=<remote> --directory=<folder> --image=<image>` decides whether a pull request this install opened may be reworked, counts the accepted runs per pull request and records every decision in the ledger. For an accepted one it assembles the builder's input (see [The builder input](#the-builder-input)), builds on the pull request's branch and pushes the new head to it (see [The rework run](#the-rework-run)).

Nothing here opens a pull request, merges, reviews or schedules anything; the command runs only when an operator starts it. It labels an issue only to hand a task over ([Hand-overs](hand-overs.md)).

## The door

`UseCase/ReworkPullRequest/ReworkPullRequestCommand` is an invokable command whose `#[MapInput]` object `ReworkPullRequestInput` holds the arguments `project` and `number` (an integer) and the options `remote`, `directory` and `image`, which mean what they mean for `intakt:build:task`. A missing or empty option prints `The --<option> option is required.` and exits with 1 before the decision, so a run that cannot start uses up no counted run.

Before that check and before any decision, the command finishes every unfinished hand-over of the pull request (`UnfinishedHandOvers::ofPullRequest()`, see [Hand-overs](hand-overs.md#running-it-again)) and prints one `handed over: ` line for each. A `not handed over: <reason>` line ends the request there with exit 1, before the option check and the decision, so the next request tries that hand-over first again. A hand-over completed here is not reported again by a refusal at the limit.

For the same reason a `<remote>` that `PushRemoteCheck::failureOfRemote(<project>, <remote>)` refuses (a project with a `github` entry and a remote that is not its https URL) prints `rework not built: <refusal>` before the decision and records no decision (the hand-over step above may have appended its rows first).

It hands `ReworkRequest(project, number)` to `DecideRework::decide()` and prints one decision line, which an accepted decision follows with the input lines of [The builder input](#the-builder-input) and the step lines of [The rework run](#the-rework-run):

- `rework accepted: run <n> of 3`;
- `rework refused (<reason>): <reason in words>`, exit 1, the reason a `Domain/ReworkRefusal` value; for `run_limit_reached`, `ReworkDecision::limitReached()` carries the pull request, and a second line follows from the hand-over of the task: `handed over: issue <n> is labelled intakt:needs-you and waits for you`, or `not handed over: <reason>` ([Hand-overs](hand-overs.md));
- `rework not decided: <message>`, exit 1, when the forge cannot be read (`ForgeReadFailed`, `ForgeRateLimited`), the pull request closed or moved to another head during the decision, the decision lock is held or the ledger refuses the row (`ReworkNotDecided`). Nothing is recorded then, because every decision is one row.

## The checks

`DecideRework::decide()` runs these in order and stops at the first refusal:

1. **Open:** `OpenChanges::listOpen(<project>, null)` (`GitHubWatchReads` in the container); the change whose address `ChangeAddress::pullRequestNumber()` reads as `<number>` is the pull request. None: `not_open`.
2. **Opened by this install:** `OpenedByThisInstall::isOpenedHere()` looks for one of this install's own `change_opened` rows (the ones `PushRecords` appends) of the project that names the pull request (`ChangeAddress::sameChange()`) with `opening` `created`. Never the forge's author, because two installs of the same App share its bot account, and never the title, a label or the branch name. Otherwise: `not_opened_by_intakt`.

   An `updated` opening, a push to another's pull request, does not count, and neither does `updated_own`, which the GitHub opener answers for a `PATCH` of an open pull request of the App's bot account: another install of the App may have opened it. A later push of the creating install still passes through its earlier `created` row.

   Two limits:

   - A push that stopped after `POST /pulls` and before its `change_opened` row leaves no `created` row, and its retry records `updated_own`, so that pull request is refused here. The operator can rework that pull request by hand, or close it so the next build of the task opens a new one.
   - A release before `updated_own` recorded `created` for such a `PATCH` too. A `created` row of that time stays ambiguous: on an install that shared its App with another one then, it can name a pull request the other install opened.
3. **Sent back on this head:** `SentBackHead::failedChecksOf()` asks `HeadChecks::ciStateOf(<project>, <head>)` for the CI of the listed head; an answer about another head fails with `ForgeReadFailed`. Without a failed check `SentBackHead::isAskedToChange()` asks the Review contract `ChangeRequests::areAskedOn(<project>, <change>, <head>)`. Neither: `nothing_to_rework`. The CI is read once per decision: an accepted `ReworkDecision` carries these failed checks into the builder input.

   Which runs count as this pull request's CI:

   - A run that names this pull request (`ChangeAddress::sameChange()`) counts. A run that names another pull request is left out, because two pull requests can share a commit.
   - A run that names no pull request counts only when its event is not a pull request event (`CiRunOrigin::isOfAnUnnamedPullRequest()`, an event that starts with `pull_request`, so also `pull_request_target`). A push run and a check suite no run links ran on the head itself and stay.
   - A pull request run without its pull request is left out: GitHub leaves out the pull request of a run from a fork, so a fork's pull request on the same commit cannot turn this one red.
   - Of the kept runs, the newest of each workflow and event counts (`CiRun::isNewerRunOf()`), and one `failed` run is red CI. Each kept run that names the pull request is compared under the listed address, so a passed rerun replaces a failed run the forge listed under another spelling of it.
4. **Below the limit:** see Counting.

`Review/Infrastructure/StoredChangeRequests` answers `ChangeRequests`: of the change's rounds, newest first (`ReviewRounds::ofEverySpelling()`), the first judged round of exactly that head whose publication is recorded (`ReviewRound::publishedAt()`, set after a forge write that took), and the verdict the loop publishes for it (`VerdictForTheLoop::of()`): a `failure` with a comment asks for changes.

A round still queued for publication asks for nothing yet and hides no round published before it on the same head: a published send-back keeps asking until a later round of the head is published. A round whose text the publication refused, which publishes an error status and records no publication, counts as little. A `failure` without a comment is the withdrawn review of a head that no longer boots, which asks for none.

## The builder input

After the accepted line, `AssembleReworkInput::assemble()` returns a `ReworkInput`: the task, the pull request's branch and a `Rework` that holds what #4395 D2 names, and for red CI the CI feedback (T57, #4428). It reads and records only; [the rework run](#the-rework-run) builds and pushes.

- **Task:** `TaskOfChange` finds the task through the newest passed `pull_request` step row of `build_step_ended` that names the project and the pull request (`TaskOfChange::numberOf()`, which the hand-over at the run limit uses too), then reads the open issue (`ListedIssue`) through `IssueReads::readOpen()`. No such row, or an issue that is closed, ends as `rework input not assembled`.
- **Branch:** `BranchOfChange` takes the `branch` of the newest of this install's own `change_opened` rows of the project that names the pull request (`ChangeAddress::sameChange()`). No such row, or a newest one without a branch (also when an older row names one), ends as `rework input not assembled` with `No branch is recorded for pull request <n> ...`.
- **Act list:** the Review contract `HeadActList::of()`, answered by `Review/Infrastructure/StoredHeadActList`: the act list of `ReviewRounds::latestJudgedAt()` for exactly that head, as `StoredFindings::actListOf()` reads it. A head Intakt never reviewed has none.
- **Other reviews:** `Forge/Contract/HeadReviews::writtenOn()`, answered by `GitHubChangeReads`. It lists `GET /pulls/{n}/reviews` and keeps the reviews whose `commit_id` is the head, and `GET /pulls/{n}/comments` and keeps the line comments whose `commit_id` is the head; a review or comment of an older head, or of a deleted account, is left out.
  - Each line comment is written as `On <path> line <n>:` (or `On <path>:` for a comment on the whole file) and its text, and joins its review (`pull_request_review_id`) only when the same account wrote both (logins compared without case), so a review with an empty summary still counts through its line comments.
  - Any other comment (another account's reply on a kept review, or one whose review is not on the head) stands as a review of its own, under its own author. A review with no text after that is left out.
  - Only accounts whose comment would steer count: `SteeringTrustCheck::check()` (the collaborator permission API, `write` or `admin`, or Intakt's own or the maintainer App), asked once per author and read, never `AuthorTrust`, which judges the pull request's author. A reviewer with read or triage access, or a foreign bot, is left out, with its line comments.
  - A check that cannot answer (`TrustNotChecked`) leaves that author out for the whole read and logs one warning: the author is not asked again, so a later answer never lets part of their text in.
  - A review whose author is Intakt's own App (`SteeringTrust::OwnIdentity`) and that carries Intakt's hidden review or verdict marker is left out, with the line comments Intakt's own App wrote on it. A trusted writer's line comment on such a review stays and is read alone, under the writer. Any other account's review that quotes a marker stays, fenced like the rest.
  - Both listings page by 100 through `PullRequestReads::listed()` and end where the `Link` header names no next page (`NextLinks`); a tenth page that still names one fails the read. Each review is an author and a text, both untrusted.
- **Failed checks:** the decision's `ReworkDecision::$failedChecks`, from `SentBackHead::failedChecksOf()`: the names of the failed runs among the runs `SentBackHead` counts (the newest of each workflow, this pull request's), each name once. A rerun that passes after the decision does not empty them.
- **Published text:** `Forge/Contract/ChangeTexts::publishedOf()`, the title and body as the forge shows them now.

- **CI feedback:** only when the decision names failed checks, `Forge/Contract/FailedCiFeedback::of(project, change, head)` gives a `CiFeedback`, and its `text()` is the `Rework`'s CI excerpt.
  - On GitHub, `GitHubFailedCiFeedback` reads the failed jobs of the head's newest run per workflow and event among the runs that name the reworked pull request (whatever other pull requests they also name), and per workflow, event and the set of pull requests named for any other run, so a passed run of another pull request of the same head never hides this one's failure.
  - `GitHubFailedJobs` reads them with `GET /actions/runs?head_sha=` and `GET /actions/runs/{id}/jobs?filter=latest`, one page each; 100 or more entries for one head fail the read.
  - Each failed run is bound to the revision that ran (`Domain\RunRevision`): a `push` runs the head's own workflows, and a `pull_request` run that names the reworked pull request runs the head merged into the base commit it names, when every pull request the run names has that same readable base (`GitHubRunRevisions`). Any other run, such as another pull request's run of the same head or a run GitHub lists for pull requests on different bases, withholds the log.
  - Before any log is read, the workflow scan of the merge rules runs over the head's, main's and the merged workflows from the mirror (`WorkflowClearance`, `CiScan::isRisky()`), and again with each named base commit standing for main (`MirrorWorkflows::of(repository, head, base)`).
  - Only when every scan clears are the logs of at most 3 failed jobs read (`GET /actions/jobs/{id}/logs`, streamed, cut at 1 MiB and then back to its last whole line, so no credential is cut in two before redaction; a log not read within 30 seconds is not read at all). A log that names a private key anywhere (`CiLogExcerpt::namesAPrivateKey()`) withholds the log.
  - `CiLogExcerpt::stepLinesOf()` keeps the lines written while the first failed step ran (by the step's `started_at` and `completed_at`, compared with the lines' sub-second moments; a whole-second `completed_at` also admits the rest of that second up to its first failing line, so a later cleanup failure never replaces the step's own; the whole log when the step has neither), without terminal sequences, control characters or timestamps.
  - Those lines are redacted together (`Redactor`), then `failingOf()` keeps the ones that name a failure, else the last ones, at most 30 per job, under a `Failed job "<name>", step "<step>":` heading. The gitleaks scan (`SecretScan`) drops a line that still holds a credential-shaped string, and only then is each line cut to 300 characters (`cut()`) and the excerpt to 8000 characters.
  - A risky or unreadable workflow, a scan that cannot run, an unbound run, a log that cannot be read, a failed secret scan or an excerpt with no line left gives `CiFeedback::withheld()`, the one line `CI failed with <n> failed jobs; the log is withheld, ...`, never a job name; no failed job left gives its own line. A `ForgeReadFailed` or `ForgeRateLimited` of the feedback gives `AssembleReworkInput::UNREAD_CI` with the number of failed checks, so the rework never waits for the log.

`Rework` carries the act list, the published text, `failedChecks`, `otherReviews` and the CI feedback (null for a rework that a review alone asked for). `BuilderPrompt` fences the reviews under `UntrustedSource::OtherReviews`, the check names under `CheckNames` and the CI feedback under `CiLog`, through `PromptCut::fenced()`, beside the act list and the published text.

The command prints `rework input assembled: <n> findings in the act list, <n> other reviews, <n> failed checks`; with `-v` it prints the rendered prompt too (of `ReworkInput::brief()`: the task's title, a blank line, its body, the `TaskKind` of its labels and the `Rework`, the brief the build job gets), as raw output (`OutputInterface::OUTPUT_RAW`, so a reviewer's `<info>` stays text) with each control byte other than a line break or tab shown as `\xNN` and each C1 control as `\u{NN}`.

The failures (`ForgeReadFailed`, `ForgeRateLimited`, `ChangeNotFound`, `ReworkInputNotAssembled`) print `rework input not assembled: <message>` and exit 1; the accepted decision stays recorded, and no step runs.

## The rework run

After the input lines, the command calls `BuildTask::rework()` with a `BuildTaskRequest` of the project, the task's number, `<remote>`, the input's branch, `<folder>`, `<image>` and the decision's head (`ReworkDecision::$change`), with the input's task and its `Rework` (#4396).

The task, the branch and the head come from the input and the decision, never from the operator or a later read, because both were made for exactly this head of this pull request: the clone is made only when the branch is still at that head, and the build job's brief and the `-v` preview come from the same task.

The run takes the steps of `intakt:build:task` (task, mirror, clone, build job, hand-back check, pre-push check, push), on the pull request's branch, with the `Rework` in the build job's brief, and ends at the signed push; it has no pull request step ([A rework run](build-task.md#a-rework-run)).

The command prints `<step> passed` for each step that passed, then:

- `rework pushed: the new head is on <branch>, the branch of pull request <n>`, exit 0;
- `<step> failed: <message>`, exit 1, the message escaped for the console formatter;
- `build_job asked: the task is parked until its question is answered`, exit 0, never the question;
- `rework not built: <message>`, exit 1, for a step the ledger did not record (`BuildStepNotRecorded`), after the accepted decision was counted; the same line for a remote outside the configured repository is printed before the decision, which records nothing then.

The decision and the input stay recorded whatever the run does, and a run that failed counts as a run.

## Counting

`DecideRework::MAX_RUNS` is 3. Under the Symfony Lock named by `ReworkRuns::subjectOf(<pull request>)`, taken without waiting, `DecideRework` first lists the open pull requests again: when the pull request is gone or its head is not the checked head, a push or a close came during the checks, and the decision ends as not decided.

Then `ReworkRuns::countOf()` counts the `rework_accepted` rows of this pull request. Below 3 it records the next run; at 3 `ReworkRuns::recordLimitReached()` records the refusal. A held lock answers `rework not decided` and records nothing.

`ReworkRuns::subjectOf()` is `rework-` and the SHA-256 of the pull request's canonical address (`ChangeAddress::canonical()`), so the count follows the pull request, not the project name and number: a project pointed at another repository starts a new count, and another spelling of the same address shares it. Every row about a listed pull request carries it as its subject.

A `not_open` row carries `ReworkRequest::key()` instead, `rework-` and the SHA-256 of the length-prefixed project, the project and the number. Refusals are not counted, and a run counts an accepted decision, whether its rework run then pushes or fails.

## The ledger

Each decision is one row, and an assembled input adds one more, so a ledger that refuses it leaves no part of it. Each payload holds `project`, `number` (as text), `change` and `head` (both null for `not_open`), plus:

- `rework_accepted`: `run`, the run number.
- `rework_refused`: `reason`, the `ReworkRefusal` value.
- `rework_input_assembled`: the counts `act_list`, `other_reviews` and `failed_checks`, never the texts, which are outside text. Appended with the pull request's rework subject after the accepted decision, so a failed append makes the command fail with `ReworkInputNotAssembled`.
- `task_needs_person`: `reason` (`run_limit_reached`), `cause` (`review_cycles`) and `runs`. It is the owner notice and the refusal at once: `ReworkRuns::recordLimitReached()` appends it for the first refusal at the limit, while no row of that kind has the pull request's subject, and a `rework_refused` row for every later one, so a fifth request gives no second notice.

The rework run then appends the rows of a build run: one `build_step_ended` per step with a run id of its own, the push's `push_intended` and `branch_pushed` (or `push_refused`), and no `change_intended` or `change_opened`. Its passed `push` row holds `branch` and `head` and no `next` ([The ledger](build-task.md#the-ledger)).

## The test environment

`tests/Core/Build/services.yaml` gives `DecideRework` the local git forge's listing, `tests/Core/Build/LocalOpenChanges`, as its `OpenChanges`: every change a `change_opened` row of the project records is open. It gives `SentBackHead` `tests/Core/Build/RecordedCiRuns` as its `HeadChecks`, because the local git forge runs no CI.

`tests/Core/Build/RecordedChangeThread` serves the published text and the reviews of a head from the file `REWORK_THREAD` names, and the task comes from the issue recording `BUILD_RECORDING` names (`RecordedIssues`). `tests/Core/Build/RecordedCiRuns` serves the file `REWORK_RECORDING` names: a map from head to its CI runs, each with `name`, `change` (the pull request of a `pull_request` run, or null for a `push` run), `state` and `created_at`. The opening check reads the install's own ledger in every environment.

`tests/Core/Build/RecordedCiFeedback` serves the CI feedback from the file `REWORK_CI_FEEDBACK` names (a map from head to `failed_jobs` and `excerpt`, null for a withheld log); a head it does not name reads as a failed read.

The rework run's build and check jobs get `ScriptedJobRunner`, which serves the folder `BUILD_JOB_OUTPUT` names, as for `intakt:build:task` ([Build task](build-task.md#the-door)).

Tests, the first two in the `persistence` group:

- `tests/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestCommandTest.php`: each refusal with its reason; an opening that is missing, `updated`, `updated_own` or of another project, and a `created` one followed by `updated_own` accepted; red CI and a review asking for changes accepted; a passed rerun; a failed run of another pull request on the same commit; the fourth run refused with one `task_needs_person`, a fifth with no second.
- The same file: the hand-over at the run limit (label, one comment and one Needs-you item), keyed on the task's newest build step (`NewestBuildStep`), a stop before its first record completed by the next request, no second comment or item after a completed one or after a head a person pushed at the limit, and no hand-over for a pull request without a recorded task.
- The same file: a hand-over stopped after its record (the label failed) is completed first by the next request once CI is green (`nothing_to_rework`) or the pull request is no longer open (`not_open`), a second failure ends the request before its options are checked or anything is decided, a hand-over completed first is reported once though the limit refuses again, a completed one is not completed again, and one of another pull request or project is left alone.
- `ReworkPullRequestCommandTest.php` too: a failed pull request run that names no pull request (no red CI) beside a failed push run or unlinked suite (red CI), and a passed rerun of a failure listed under another spelling.
- The same file: a limit row the ledger refused leaving nothing; refusals not counted; other pull requests and projects apart; a project pointed at another repository; a head that moved or a pull request that closed while its CI was read; a forge or ledger failure and a held lock recording nothing.
- The same file: the input's counts and ledger row, a head Intakt never reviewed, another reviewer's text reaching the rendered prompt only between its fence lines (also a forged closing marker), a refusal assembling nothing, a task the ledger cannot name and an input the ledger refuses.
- The same file: a failed check named once (also a failed push and pull request run of one workflow) and a passed rerun not, the decision's failed check kept though a rerun passes before the input is assembled, and a preview that shows markup as text and escapes control bytes.
- The same file, the run: an accepted rework cloning and pushing the pull request's branch with no pull request step, the job's prompt with the reviews fenced, the `-v` preview of a `bug` task equal to the job's prompt, a refused push, a refused decision or an unassembled input starting no build.
- The same file, the run's input: the newest opening naming the branch, one without a branch (also after an older one that names one), each missing option and a remote outside the configured repository refused before any decision is recorded (and the configured one going on), the clone asked for the decision's head, and the job briefed with the assembled task though the issue was edited after it.
- The same file: the issue read once, and a branch name holding console tags printed as its text.
- The same file, red CI: the CI log excerpt reaching the prompt only inside its `ci log` fence, a withheld log as the one line with the number of failed jobs, a feedback read that fails or is rate limited giving `UNREAD_CI` while the rework goes on, and a rework a review alone asked for carrying no CI log.
- `tests/Plugin/GitHubForge/GitHubFailedCiFeedbackTest.php` (a local git mirror, recorded GitHub answers): a cleared head gets the cleaned excerpt of its failed step only; a self-hosted runner on the head or on main, a symlinked workflow, a head the mirror lacks and an unreadable log give the job count with no log read.
- The same file, runs: another pull request's run of the same head, a run naming pull requests on two bases and a pull request run on a risky base give the job count; a newer passed run of another pull request leaves this one's failure, and a newer passed run naming this and another pull request replaces it; a passed rerun leaves no failed job; a failed runs listing fails the read.
- The same file, the log: a credential redacted, a line still holding one dropped, a credential across the 300-character cut redacted whole and a private key anywhere in the log withholding it; a log cut at 1 MiB, back to its last whole line, leaving no fragment of a credential the limit cut.
- `CiLogExcerptTest.php` covers the step's lines (a cleanup failure in the step's last whole second, a sub-second end), the line choice, cleaning and the cut, `tests/Plugin/Forge/Contract/CiFeedbackTest.php` the one line.
- `tests/Core/Build/UseCase/HandOverTask/UnfinishedHandOversTest.php`: the ledger read and the rows it skips (a row without `build_step` included).
- `tests/Core/Build/UseCase/HandOverTask/NewestBuildStepTest.php`: the newest build step row of the project's task, none for a task without one.
- `ReworkPushesOnTheContainerTest.php` (`persistence`): the container's command with a project file of its own, `ScriptedJobRunner`, a local git remote and its own signing key and mirrors, taking a sent-back head to a new signed head on the same branch with one `change_opened` row, and recording its steps up to a `push` row without `next`.
- `tests/Core/Build/UseCase/BuildTask/BuildTaskTest.php`: the rework run on a local git remote ([Build task](build-task.md#a-rework-run)).
- `tests/Core/Review/Infrastructure/StoredHeadActListTest.php` (`persistence`): the act list of exactly the head's latest judged round. `tests/Core/Build/Domain/BuilderPromptTest.php`: the new fences.
- `tests/Plugin/GitHubForge/GitHubChangeReadsTest.php`: reviews of other heads, empty ones, deleted accounts, accounts without write access and Intakt's own marked ones left out (with Intakt's line comments on them), a writer's line comment on such a review kept under the writer, a writer or another App quoting a marker kept.
- The same file: another trusted account's line comment on a writer's review read under its own author, and a comment whose login differs only in case joined to its review.
- The same file: line comments read with their review, path and line, one of another commit left out and one whose review is on an older head read alone, an unanswered trust check leaving that author out (not asked again when a later answer would pass), paging of both listings by `Link` (a full tenth page that names no next one is complete) and its limit, and the failures of both reads.
- `OpenedByThisInstallTest.php` (not in the group): through `GitHubChangeOpener` over a scripted GitHub, a `PATCH` of a pull request already open under the shared App is no local creation, and a `POST` then a `PATCH` by the same install is.
- `ReworkOnTheContainerTest.php`: the container's command on `change_opened` rows, the recorded CI runs and the SQLite ledger, and the prompt `tests/Core/Build/ScriptedJobRunner` receives as a build job's `/input/prompt.md` input when given the brief the container assembled, holding another reviewer's text only inside its fence. The same file: the container's command starting the rework run of the task the pull request step's row names.
- The same file's rows carry hosted addresses: the local opener (`tests/Core/Build/LocalChangeOpening`) writes `project:branch` ids, which have no number, so an install on the local git forge can never resolve a pull request number and every request there ends as `not_open`.
- `tests/Core/Review/Infrastructure/StoredChangeRequestsTest.php`, also a round still queued for publication asking for nothing, and a published send-back that still asks while a later approval of the head awaits publication.
- `tests/Plugin/Forge/Contract/CiRunOriginTest.php`: which events make a run without a pull request an unnamed pull request run.

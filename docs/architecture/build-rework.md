# Rework of a sent-back pull request

Issues #4394, #4395 and #4396, parts 1 to 3 of #1817. `intakt:build:rework <project> <number> --remote=<remote> --directory=<folder> --image=<image>` decides whether a pull request this install opened may be reworked, counts the accepted runs per pull request and records every decision in the ledger. For an accepted one it assembles the builder's input (see [The builder input](#the-builder-input)), builds on the pull request's branch and pushes the new head to it (see [The rework run](#the-rework-run)).

Nothing here opens a pull request, merges, reviews or schedules anything; the command runs only when an operator starts it. It labels an issue only to hand a task over ([Hand-overs](hand-overs.md)).

## The door

`UseCase/ReworkPullRequest/ReworkPullRequestCommand` is an invokable command whose `#[MapInput]` object `ReworkPullRequestInput` holds the arguments `project` and `number` (an integer) and the options `remote`, `directory` and `image`, which mean what they mean for `intakt:build:task`. A missing or empty option prints `The --<option> option is required.` and exits with 1 before the decision, so a run that cannot start uses up no counted run.

Before that check and before any decision, the command finishes every unfinished hand-over of the pull request (`UnfinishedHandOvers::ofPullRequest()`, see [Hand-overs](hand-overs.md#running-it-again)) and prints one `handed over: ` line for each. A `not handed over: <reason>` line ends the request there with exit 1, before the option check and the decision, so the next request tries that hand-over first again. A hand-over completed here is not reported again by a refusal at the limit.

For the same reason a `<remote>` that `PushRemoteCheck::failureOfRemote(<project>, <remote>)` refuses (a project with a `github` entry and a remote that is not its https URL) prints `rework not built: <refusal>` before the decision and records no decision (the hand-over step above may have appended its rows first).

It hands `ReworkRequest(project, number)` to `DecideRework::decide()` and prints one decision line, which an accepted decision follows with the input lines of [The builder input](#the-builder-input) and the step lines of [The rework run](#the-rework-run):

- `rework accepted: run <n> of 3`;
- `rework refused (<reason>): <reason in words>`, exit 1, the reason a `Domain/ReworkRefusal` value; for `run_limit_reached` (`ReworkDecision::limitReached()`), `past_split_tier` (`ReworkDecision::pastSplitTier()`) and `review_budget_reached` (`ReworkDecision::reviewBudgetReached()`, decided under the decision lock before `nothing_to_rework` and the run count ([Counting](#counting)), when `Review\Contract\ChangeEscalations::handedOverAtReviewBudget()` reports the [round budget](review-flow.md#the-round-budget)'s hand-over on the checked head) the decision carries the pull request, and a second line follows: `handed over: issue <n> is labelled intakt:needs-you and waits for you`, or `not handed over: <reason>` ([Hand-overs](hand-overs.md));
- `rework not decided: <message>`, exit 1, when the forge cannot be read (`ForgeReadFailed`, `ForgeRateLimited`), the pull request closed or moved to another head during the decision, the decision lock is held, the [run lock](#one-run-per-head) fails with an error, the ledger refuses the row, the round budget's state cannot be read or keeps changing on the checked head (`handedOverAtReviewBudget()` throws `EscalationStillPending`), or the head's size cannot be measured (`PushedHeadSizing::screen()` throws or answers `Unread`) (`ReworkNotDecided`).

  No decision is recorded then, because every decision is one row. The size screening may already have recorded a row of its own ([The ledger](#the-ledger)).

## The checks

`DecideRework::decide()` runs these in order and stops at the first refusal:

1. **Open:** `OpenChanges::listOpen(<project>, null)` (`GitHubWatchReads` in the container); the change whose address `ChangeAddress::pullRequestNumber()` reads as `<number>` is the pull request. None: `not_open`.
2. **Opened by this install:** `OpenedByThisInstall::isOpenedHere()` looks for one of this install's own `change_opened` rows (the ones `PushRecords` appends) of the project that names the pull request (`ChangeAddress::sameChange()`) with `opening` `created`. Never the forge's author, because two installs of the same App share its bot account, and never the title, a label or the branch name. Otherwise: `not_opened_by_intakt`.

   An `updated` opening, a push to another's pull request, does not count, and neither does `updated_own`, which the GitHub opener answers for a `PATCH` of an open pull request of the App's bot account: another install of the App may have opened it. A later push of the creating install still passes through its earlier `created` row.

   Two limits:

   - A push that stopped after `POST /pulls` and before its `change_opened` row leaves no `created` row, and its retry records `updated_own`, so that pull request is refused here. The operator can rework that pull request by hand, or close it so the next build of the task opens a new one.
   - A release before `updated_own` recorded `created` for such a `PATCH` too. A `created` row of that time stays ambiguous: on an install that shared its App with another one then, it can name a pull request the other install opened.
3. **Sent back on this head:** `SentBackHead::failedChecksOf()` asks `HeadChecks::ciStateOf(<project>, <head>)` for the CI of the listed head; an answer about another head fails with `ForgeReadFailed`. Without a failed check, the [owner's send-back](#the-owners-send-back) of this head counts, and `SentBackHead::isAskedToChange()` asks the Review contract `ChangeRequests::areAskedOn(<project>, <change>, <head>)`. None of them: `nothing_to_rework`, decided under the lock of Counting after the round budget's check. The CI is read once per decision: an accepted `ReworkDecision` carries these failed checks into the builder input.

   Which runs count as this pull request's CI:

   - A run that names this pull request (`ChangeAddress::sameChange()`) counts. A run that names another pull request is left out, because two pull requests can share a commit.
   - A run that names no pull request counts only when its event is not a pull request event (`CiRunOrigin::isOfAnUnnamedPullRequest()`, an event that starts with `pull_request`, so also `pull_request_target`). A push run and a check suite no run links ran on the head itself and stay.
   - A pull request run without its pull request is left out: GitHub leaves out the pull request of a run from a fork, so a fork's pull request on the same commit cannot turn this one red.
   - Of the kept runs, the newest of each workflow and event counts (`CiRun::isNewerRunOf()`), and one `failed` run is red CI. Each kept run that names the pull request is compared under the listed address, so a passed rerun replaces a failed run the forge listed under another spelling of it.
4. **Below the limit:** see Counting.

Under the decision lock, a head with a run still going is refused first ([One run per head](#one-run-per-head)). Then, before step 3, the Counting limits or a [merge of main after a blocker](#after-a-blocker) decides anything, `DecideRework` asks the Lanes contract `PushedHeadSizing::screen()` whether the whole change of exactly this head is within the review size limit ([Size screening of a pushed head](lanes.md#size-screening-of-a-pushed-head)).

A head past it is refused with `past_split_tier`: no run is spent, no job starts and no hold is set, and the command hands the task over with the cause `split_tier`, because the Maintainer splits it. A head whose change the watched clone could not give whole is `rework not decided` with the reason, never accepted unmeasured.

`Review/Infrastructure/StoredChangeRequests` answers `ChangeRequests`: of the change's rounds, newest first (`ReviewRounds::ofEverySpelling()`), the first decided round of exactly that head whose publication is recorded (`ReviewRound::publishedAt()`, set after a forge write that took), and the verdict the loop publishes for it (`VerdictForTheLoop::of()`): a `failure` with a comment asks for changes.

Two exceptions send nothing back:

- `Review/Domain/BuilderFeedback::waitsOnlyOnTheOwner()` finds the round's act list holds no entry for the builder and an owner P1 or P2. That round waits on the owner as a Needs-you card ([Rework feedback](review-flow.md#rework-feedback)).
- The round's recorded budget is `merge` and its hand-off to landing is still open, or landing has the head, waiting or holding the slot ([The round budget](review-flow.md#the-round-budget)). Once the head is left out, or landing gives it up without landing it, the round asks for changes again.

A round still queued for publication asks for nothing yet and hides no round published before it on the same head: a published send-back keeps asking until a later round of the head is published. A round whose text the publication refused, which publishes an error status and records no publication, counts as little. A `failure` without a comment is the withdrawn review of a head that no longer boots, which asks for none.

### The owner's send-back

A comment `changes <sha>` by the owner's account that nobody edited, or its review requesting changes on that head, sends a task's head back also with green CI and approving reviews (issue #6024, [design](../design/05-architecture/08-merge.md)).

- **Read from the watcher's record:** `SentBackHead::ownerNoteOn()` asks `Watcher\Contract\WatchedHeads::ownerDecisionOn()` for the standing decision on exactly the listed head ([Owner approvals and send-backs](review-flow.md#owner-approvals)). It reads no forge, so a decision counts from the watcher pass that records it. Null means no send-back; an empty note is one without words.
- **One rule for both:** the pick (`SentBackHead::reworkOwedOn()`) and the decision ask the same method. `DecideRework::runOwedOn()` reads the note once, under the decision lock, so an approval recorded after the pick refuses the rework, and one recorded after the decision changes nothing.
- **With whichever run starts:** `ReworkDecision::answering()` carries the note also into a rework for red CI and into the [merge of main after a blocker](#after-a-blocker). Each of these pushes a new head, and the send-back counts for the old one only.
- **What still comes first:** the split tier, the review budget and a standing hold refuse an owner's send-back like any other, and an accepted one counts toward the run limit.
- **Task heads only:** a pull request this install did not open is refused before this check. The Maintainer's own go [another way](maintainer.md#the-owners-send-back) (issue #6025).

## The builder input

After the accepted line, `AssembleReworkInput::assemble()` returns a `ReworkInput`: the task, the pull request's branch, a `Rework` that holds what #4395 D2 names and the owner's note, and `sentBack`, a `Build/Contract/PullRequestHead` of the decided pull request's `ChangeId` and head `CommitId`. It reads and records only; [the rework run](#the-rework-run) builds and pushes.

- **Task:** `TaskOfChange` finds the task through the newest passed `pull_request` step row of `build_step_ended` that names the project and the pull request (`TaskOfChange::numberOf()`, which the hand-over at the run limit uses too), then reads the open issue (`ListedIssue`) through `IssueReads::readOpen()`. No such row, or an issue that is closed, ends as `rework input not assembled`.
- **Branch:** `BranchOfChange` takes the `branch` of the newest of this install's own `change_opened` rows of the project that names the pull request (`ChangeAddress::sameChange()`). No such row, or a newest one without a branch (also when an older row names one), ends as `rework input not assembled` with `No branch is recorded for pull request <n> ...`.
- **Act list:** the Review contract `HeadActList::of()`, answered by `Review/Infrastructure/StoredHeadActList`: the act list of `ReviewRounds::latestJudgedAt()` for exactly that head, as `StoredFindings::actListOf()` reads it (one entry per place, merged across reviewers), narrowed by `BuilderFeedback::actListOf()` to the entries with `fixable_by` `developer`, P1 first, then P2, then P3, in panel order within a severity. A head Intakt never reviewed has none.
- **Other reviews:** `Forge/Contract/HeadReviews::writtenOn()`, answered by `GitHubChangeReads`. It lists `GET /pulls/{n}/reviews` and keeps the reviews whose `commit_id` is the head, and `GET /pulls/{n}/comments` and keeps the line comments whose `commit_id` is the head; a review or comment of an older head, or of a deleted account, is left out.
  - Each line comment is written as `On <path> line <n>:` (or `On <path>:` for a comment on the whole file) and its text, and joins its review (`pull_request_review_id`) only when the same account wrote both (logins compared without case), so a review with an empty summary still counts through its line comments.
  - Any other comment (another account's reply on a kept review, or one whose review is not on the head) stands as a review of its own, under its own author. A review with no text after that is left out.
  - Only accounts whose comment would steer count: `SteeringTrustCheck::check()` (the collaborator permission API, `write` or `admin`, or Intakt's own or the maintainer App), asked once per author and read, never `AuthorTrust`, which judges the pull request's author. A reviewer with read or triage access, or a foreign bot, is left out, with its line comments.
  - A check that cannot answer (`TrustNotChecked`) leaves that author out for the whole read and logs one warning: the author is not asked again, so a later answer never lets part of their text in.
  - A review whose author is Intakt's own App (`SteeringTrust::OwnIdentity`) and that carries Intakt's hidden review or verdict marker is left out, with the line comments Intakt's own App wrote on it. A trusted writer's line comment on such a review stays and is read alone, under the writer. Any other account's review that quotes a marker stays, fenced like the rest.
  - Both listings page by 100 through `PullRequestReads::listed()` and end where the `Link` header names no next page (`NextLinks`); a tenth page that still names one fails the read. Each review is an author and a text, both untrusted.
- **Owner's note:** the decision's `ReworkDecision::$ownerNote`, the text the watcher recorded with secrets removed. `DeveloperPrompt` puts it before the act list, fenced under `UntrustedSource::OwnerNote` through `PromptCut::fenced()`; for an empty note one literal sentence says that the owner left none. The counts below do not include it.
- **Failed checks:** the decision's `ReworkDecision::$failedChecks`, from `SentBackHead::failedChecksOf()`: the names of the failed runs among the runs `SentBackHead` counts (the newest of each workflow, this pull request's), each name once. A rerun that passes after the decision does not empty them.
- **Published text:** `Forge/Contract/ChangeTexts::publishedOf()`, the title and body as the forge shows them now.
- **Failed jobs:** the `failed_jobs` and `cause` of the newest `red_ci_sent_back` row of the project whose head is the listed head and whose change is this pull request under any spelling (read as `RedCiSentBack` through `LedgerPayloads`, matched by `RedCiSentBack::isOfHead()`) ([Sending red CI back](lanes.md#sending-red-ci-back)); null when the review lane recorded none for this head.
- **CI excerpt:** the `excerpt` of that same row, as "Failed step: <step>", a blank line and the redacted lines; null when the row has none, which the review lane records whenever the forge's workflow scan did not clear the head, and for rows written before #4788. A newer count-only row of the head thus withholds an older excerpt.

`Rework` carries the act list, the published text, `failedChecks`, `otherReviews`, `failedJobs`, `redCiCause`, `ciExcerpt`, `ownerNote` and `mergeMain` ([Red CI behind main](#red-ci-behind-main)). The excerpt adds one part, "The excerpt of the failed CI log:", fenced under `UntrustedSource::CiLog` through `PromptCut::fenced()`; the step name stays inside that fence, since the workflow names it.

A `failedJobs` count adds one part, "The review lane sent this head back for red CI before any review; the number of CI jobs that failed:", with the number fenced under `UntrustedSource::CheckResult`, since a prompt lead stays Intakt's own literal. `DeveloperPrompt` fences the reviews under `UntrustedSource::OtherReviews` and the check names under `CheckNames`, through `PromptCut::fenced()`, beside the act list and the published text.

When the newest runs `SentBackHead` counts fold to `cancelled` (`CiState::decidingState()`), their cancelled runs are failed checks too. With `RedCiCause::CiCancelled` the count's lead says instead that the CI run was cancelled and not replaced ([Sending red CI back](lanes.md#sending-red-ci-back)).

The command prints `rework input assembled: <n> findings in the act list, <n> other reviews, <n> failed checks`; with `-v` it prints the rendered prompt too (of `ReworkInput::brief()`: the task's title, a blank line, its body, the `TaskKind` of its labels and the `Rework`, the brief the build job gets), as raw output (`OutputInterface::OUTPUT_RAW`, so a reviewer's `<info>` stays text) with each control byte other than a line break or tab shown as `\xNN` and each C1 control as `\u{NN}`.

The failures (`ForgeReadFailed`, `ForgeRateLimited`, `ChangeNotFound`, `ReworkInputNotAssembled`) print `rework input not assembled: <message>` and exit 1; the accepted decision stays recorded, and no step runs.

## The rework run

After the input lines, the command calls `BuildTask::rework()` with a `BuildTaskRequest` of the project, the task's number, `<remote>`, the input's branch, `<folder>`, `<image>` and the input's `sentBack` as its `pullRequest` (#5177), the decision's pull request and head and the request's only head, with the input's task and its `Rework` (#4396).

The task, the branch and the head come from the input and the decision, never from the operator or a later read, because both were made for exactly this head of this pull request: the clone is made only when the branch is still at that head, and the build job's brief and the `-v` preview come from the same task.

The run takes the steps of `intakt:build:task` (task, mirror, clone, build job, hand-back check, pre-push check, push), on the pull request's branch, with the `Rework` in the build job's brief, and ends at the signed push; it has no pull request step ([A rework run](build-task.md#a-rework-run)).

The command prints `<step> passed` for each step that passed, then:

- `rework pushed: the new head is on <branch>, the branch of pull request <n>`, exit 0;
- `<step> failed: <message>`, exit 1, the message escaped for the console formatter;
- `build_job asked: the task is parked until its question is answered`, exit 0, never the question; the stored question names the decided pull request and head ([The parked-task record](build-task.md#the-parked-task-record));
- `rework not built: <message>`, exit 1, for a step the ledger did not record (`BuildStepNotRecorded`), after the accepted decision was counted; the same line for a remote outside the configured repository is printed before the decision, which records nothing then;
- after `build_job failed: the build made no commit on the task's branch`, `rework held (<reason>): the head of pull request <n> waits for a change outside it until main moves, which releases it into a rework that merges main first`, exit 0, for a held head ([Holds](#holds)); `rework not held: <message>`, exit 1, when the hold was not recorded (`HoldNotRecorded`: main cannot be read, or the ledger refused the row).

The decision and the input stay recorded whatever the run does, and a run that failed counts as a run.

The watcher measures the pushed head again before it reads its CI. Past the review size limit the head is handed to the Maintainer, with no review, send-back, further rework or hold. The hand-back check before the push does not rule that out, because its size measure [counts differently](review-flow.md#the-screening-and-the-builders-size-measure).

## One run per head

While an accepted run is still going, every other request for its head is refused with `already_running` (issue #6101), and so is one for a head that run pushed (issue #6190). The refusal counts no run, starts no build and hands nothing over.

- **The locks:** `RunningReworks::start()` takes one Symfony Lock per pull request and head, without waiting. Its name is `ReworkRuns::subjectOf()` and the head's hash, so a run does not block a head that someone else pushed.
- **Pushed heads:** a [hand-off at a limit](build-task.md#a-build-at-its-accounts-limit) moves the pull request to a new head while the run goes on. The build therefore carries the run's `ReworkHeadLocks` as a `Git\Contract\PushedHeadClaim`, and [every push](branch-push.md#steps) takes the signed head's lock first. A lock it cannot take pushes nothing.
- **Taken first:** `DecideRework` takes the head's lock under the decision lock, before the size, the round budget, a hold and the run count are read. A request during the third run is therefore refused as running, and the task is not handed over while its last run still builds.
- **Held until the end:** an accepted decision carries them (`ReworkDecision::$headLocks`), also for a [merge of main after a blocker](#after-a-blocker), and the command releases them after the push, failure, hold or hand-over. A refused or undecided request gives its lock back at once.
- **Apart from the decision lock:** that one ends with the decision, because recording a [hold](#holds) at the end of a run takes it again.
- **A killed run:** its locks end with the run's process, so the next request takes its head at once and meets the ordinary checks. The killed run stays [counted](#counting), because its `rework_accepted` row was recorded before the build; only a [merge of main after a blocker](#after-a-blocker) counts as no run. After a killed third run, a request that would start a fourth is therefore refused with `run_limit_reached` and handed over.
- **Its own store:** `Infrastructure/CloseOnExecFlockStore` locks a file in `%kernel.share_dir%/rework-runs` that it opens close-on-exec. With Symfony's `FlockStore`, a git command the run had started inherits the open file and keeps the lock after the run was killed.

A lock that cannot be taken for another reason, such as a directory that cannot be written, ends as `rework not decided`.

## Holds

A rework that changes nothing while a finding needs something outside the pull request holds its head instead of sending it to another review (issue #5320, [design](../design/05-architecture/09-maintainer-agent.md)).

- **When:** `BuildRun::holdAfter()` asks `BuildJobOutcome::holdIn()` for a rework run whose build job ended on its own (`BuildVerdict::NoCommits`, no stop cause) and handed back a `PR.md` with a line that starts with `Needs outside change:` and has words after it (`Domain/HoldReason::ofUnchangedRework()`). A stopped, killed or refused job, a first build, or a mention of the words inside a sentence holds nothing.
- **Trust:** `DeveloperPrompt` tells the Developer to write that line and make no commit. The line decides two things: without it a rework that makes no commit fails and holds nothing, and with it the head waits for main, whose next move releases it into a run that merges main first.
- **Hold lock:** a steered Developer can only make its own head wait. A hold is written under the decision lock, so no concurrent rework counts a run on it.
- **Reason:** `red_ci` when the `Rework` carries failed checks, otherwise `outside_change`. `BuildTaskOutcome::$hold` carries it, and `$pullRequestHead` the head to hold: after a [hand-off at a limit](build-task.md#a-build-at-its-accounts-limit) the one the run pushed. The build job's row stays `failed`.
- **Record:** `HeldHeads::hold()` reads main's commit through `MainHead` (the default branch of `ProjectForgeBranches`) and appends `rework_held` with the pull request's rework subject. It pushes nothing, so the unchanged head gets no new review.
- **Refusal:** under the decision lock, after the round budget's check and before `nothing_to_rework` and the run count, `HeldHeads::isHeld()` refuses a head with a `rework_held` row of exactly that head and no `rework_hold_released` row naming it: `rework refused (held)`, no run used. A new head of the pull request, a real code change, is not held.
- **Release:** every watcher tick calls `Build\Contract\ReworkHolds::releaseWhereMainMoved(<project>)` (`WatchPullRequestsHandler`), also when the listing did not change. With no standing hold of the project in the ledger it reads nothing from the forge.
- **Release under the lock:** otherwise it reads main once, and for each hold whose `main` differs it takes the decision lock without waiting, checks again that no release names the hold, and appends `rework_hold_released` with `route` `merge_main`. An unreadable main, a lock that fails with an error or a refused append logs a warning and leaves the hold to the next tick; a lock that is only busy, or a project without a default branch, leaves it silently.
- **After the release:** under the decision lock, the next accepted rework of that head spends the release: `HeldHeads::unspentReleaseOf()` names the release of the newest hold of the head that no `rework_accepted` row names yet, and `ReworkRuns::recordAccepted()` writes its id as `release`. Only that run merges main for the hold (`MergeMainCause::HeadHeld`); a later run of the unchanged head is an ordinary rework, unless its [CI is red behind main](#red-ci-behind-main).
- **The merge-main run:** `DeveloperPrompt::MERGE_MAIN` asks it to merge main first, and `BuildTaskRequest::$mergeMain` lets both hand-back checks (`HandBackFile`) accept that one merge of main. The merge after a blocker and a rework of [red CI behind main](#red-ci-behind-main) use the same allowance.

### After a blocker

A [held head](lanes.md#holding-red-heads-for-an-open-blocker) gets one merge of main. Its red audit alone starts no other rework. Any other failure (`SentBackHead::failsUnexcused()`, with `CiGateEvidence::soleFailedGateOf()`) goes first, as a counted run that leaves the hand-over unspent. A change request waits until the merge is spent; an [owner's note](#the-owners-send-back) goes into the merge run itself.

Its decision line is `rework accepted: a merge of main ..., counted as no run`. The `rework_accepted` row spends the hand-over (`release`) and names the commit (`blocker_merge`). Without a push, hand over for `blocker_merge` and exit 1; the lane hands over a killed run.

## Red CI behind main

By default, the check before the push leaves a PHP project's tests to CI, and CI checks the head merged with main. When CI is red on a head that passed that check, the failure can therefore be the branch's own, such as a failing test, or come only from the two together, which a build of the branch alone does not show (#5861).

When such a head lacks main's newest commit, its rework merges main first, because CI judges the merged result.

- **When:** `RedHeadBehindMain::mergesMainFirst()` asks four questions in this order and stops at the first no, so main is read only for a red head that passed its own check:
  1. Did the decision read failed checks?
  2. Does the ledger hold a passed `push` row of the project with exactly this head, and a passed `pre_push_check` row of the same run?
  3. Does `MainHead::branchOf()` name a main?
  4. Does the head lack main's newest commit? The query `Lanes\Contract\HoldsBaseAt` answers it in the project's watched clone (`LocalGitForge::holdsBaseAt()`), after a fetch of the branch.
- **When main moves meanwhile:** the head holds main only when it contains both the commit the clone reads and the one the forge named. A main that moves between the two reads, or a clone older than the forge, therefore still counts as behind.
- **Where:** `DecideRework::nextRun()` asks under the decision lock, after the run limit and before the `rework_accepted` row. The run counts like any other rework.
- **Unreadable:** when main or the clone cannot be read, the decision ends as `rework not decided` and counts no run.
- **Cause:** `ReworkDecision::mergeMainCause()` gives `Rework::$mergeMain` its `Contract\MergeMainCause`: `red_ci_behind_main`, or `head_held` for a released hold and a merge after a blocker. A released head that is also red behind main still spends its release and gets `red_ci_behind_main`.
- **Prompt:** `DeveloperPrompt::MERGE_MAIN_FOR_RED_CI` says that CI checks the head merged with main, and asks for `git merge main` first and never a rebase. The lead of the fenced check names says that these checks failed on the head merged with main.
- **Hand-back:** either cause sets `BuildTaskRequest::$mergeMain`, so both hand-back checks accept that one merge of main.
- **Any other red head** (it holds current main, or the ledger shows no passed check of it) gets an ordinary rework unless it spends a hold release. The hand-back of an ordinary rework refuses a merge commit.
- **Review cycles:** a separate question decides the count: a send-back counts only when the head held main as its CI ran, passed own check or not ([Sending red CI back](lanes.md#sending-red-ci-back)).

## Counting

`DecideRework::MAX_RUNS` is 3. Under the Symfony Lock named by `ReworkRuns::subjectOf(<pull request>)`, taken without waiting, `DecideRework` first lists the open pull requests again: when the pull request is gone or its head is not the checked head, a push or a close came during the checks, and the decision ends as not decided. A head whose run is still going, or that a running rework pushed, is refused with `already_running` ([One run per head](#one-run-per-head)).

Next `ChangeEscalations::handedOverAtReviewBudget()` reads the round budget for the checked head: a hand-over refuses with `review_budget_reached` whatever the CI and reviews say, and a budget that cannot be read ends the decision as not decided. Then a held head is refused with `held` ([Holds](#holds)). Only then does a head without red CI, a request for changes or an owner's send-back get `nothing_to_rework`.

Then `ReworkRuns::countOf()` counts the `rework_accepted` rows of this pull request without a `blocker_merge`. Below 3 it records the next run; at 3 `ReworkRuns::recordLimitReached()` records the refusal. A held lock answers `rework not decided` and records nothing.

`ReworkRuns::subjectOf()` is `rework-` and the SHA-256 of the pull request's canonical address (`ChangeAddress::canonical()`), so the count follows the pull request, not the project name and number: a project pointed at another repository starts a new count, and another spelling of the same address shares it. Every row about a listed pull request carries it as its subject.

A `not_open` row carries `ReworkRequest::key()` instead, `rework-` and the SHA-256 of the length-prefixed project, the project and the number. Refusals are not counted, and a run counts an accepted decision other than a [merge of main after a blocker](#after-a-blocker), whether its rework run then pushes or fails.

## The ledger

Each decision is one row, and an assembled input adds one more, so a ledger that refuses it leaves no part of it. Each payload holds `project`, `number` (as text), `change` and `head` (both null for `not_open`), plus:

- `rework_accepted`: `run`, the run number; `release`, only on a run that spends one, the id of the `rework_hold_released` or `blocker_merge_handed_over` row; and `blocker_merge`, only on a merge of main after a blocker, the blocker's merge commit.
- `rework_refused`: `reason`, the `ReworkRefusal` value.
- `rework_input_assembled`: the counts `act_list`, `other_reviews` and `failed_checks`, never the texts, which are outside text. Appended with the pull request's rework subject after the accepted decision, so a failed append makes the command fail with `ReworkInputNotAssembled`.
- `task_needs_person`: `reason` (`run_limit_reached`), `cause` (`review_cycles`) and `runs`. It is the owner notice and the refusal at once: `ReworkRuns::recordLimitReached()` appends it for the first refusal at the limit, while no row of that kind has the pull request's subject, and a `rework_refused` row for every later one, so a fifth request gives no second notice.
- `rework_held` (a row of the rework run, not of a decision): `project`, `number`, `change`, `head`, `main` (main's commit when it was held) and `reason` (`outside_change` or `red_ci`), never the Developer's text.
- `rework_hold_released`: `project`, `change`, `head`, `hold` (the id of the `rework_held` row), `main` (the moved commit) and `route` (`merge_main`).

The size screening a decision asks for (`SizePushedHead`) can append a row of its own before the decision's, with the project as its subject: `head_sized` for a head within the limit, or `head_split_requested` together with the hand-over of the head's review lane entry. A head already recorded within the limit at the same merge base, or already waiting for its split, gets no second row ([The ledger](ledger.md)).

The rework run then appends the rows of a build run: one `build_step_ended` per step with a run id of its own, the push's `push_intended` and `branch_pushed` (or `push_refused`), and no `change_intended` or `change_opened`. Its passed `push` row holds `branch` and `head` and no `next` ([The ledger](build-task.md#the-ledger)).

## The test environment

`tests/Core/Build/services.yaml` gives `DecideRework` the local git forge's listing, `tests/Core/Build/LocalOpenChanges`, as its `OpenChanges`: every change a `change_opened` row of the project records is open. It gives `SentBackHead` `tests/Core/Build/RecordedCiRuns` as its `HeadChecks`, because the local git forge runs no CI.

`tests/Core/Build/RecordedChangeThread` serves the published text and the reviews of a head from the file `REWORK_THREAD` names, and the task comes from the issue recording `BUILD_RECORDING` names (`RecordedIssues`). `tests/Core/Build/RecordedCiRuns` serves the file `REWORK_RECORDING` names: a map from head to its CI runs, each with `name`, `change` (the pull request of a `pull_request` run, or null for a `push` run), `state` and `created_at`. The opening check reads the install's own ledger in every environment.

The rework run's build job gets `ScriptedCliJobRunner` and its check jobs get `ScriptedJobRunner`. Both serve the folder `BUILD_JOB_OUTPUT` names, except that the build job runs the scripted CLI when `BUILD_JOB_CLI` is set, as for `intakt:build:task` ([Build task](build-task.md#the-door)).

Tests, those of `UseCase/ReworkPullRequest` that use SQLite in the `persistence` group:

- `tests/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestCommandTest.php`: each refusal with its reason; an opening that is missing, `updated`, `updated_own` or of another project, and a `created` one followed by `updated_own` accepted; red CI and a review asking for changes accepted; a passed rerun; a failed run of another pull request on the same commit; the fourth run refused with one `task_needs_person`, a fifth with no second.
- The same file's red-CI cases: a recorded excerpt reaches the prompt once inside the `ci log` fence beside the fenced count; an excerpt of an older head, or one a newer count-only row of the head replaced, does not; a row written before #4788 gives the fenced count alone.
- The same file: the hand-over at the run limit (label, one comment and one Needs-you item), keyed on the task's newest build step (`NewestBuildStep`), a stop before its first record completed by the next request, no second comment or item after a completed one or after a head a person pushed at the limit, and no hand-over for a pull request without a recorded task.
- The same file: a hand-over stopped after its record (the label failed) is completed first by the next request once CI is green (`nothing_to_rework`) or the pull request is no longer open (`not_open`), a second failure ends the request before its options are checked or anything is decided, a hand-over completed first is reported once though the limit refuses again, a completed one is not completed again, and one of another pull request or project is left alone.
- `ReworkPullRequestCommandTest.php` too: a failed pull request run that names no pull request (no red CI) beside a failed push run or unlinked suite (red CI), and a passed rerun of a failure listed under another spelling.
- The same file: a head the round budget handed over refused with `review_budget_reached` and handed over once, also with green CI and no request for changes, and an unreadable budget leaving it undecided.
- The same file: a head past the split tier refused with `past_split_tier` and handed over without a run, also when a merge of main after a blocker was due, and an unmeasured head left undecided.
- The same file: a limit row the ledger refused leaving nothing; refusals not counted; other pull requests and projects apart; a project pointed at another repository; a head that moved or a pull request that closed while its CI was read; a forge or ledger failure and a held lock recording nothing.
- The same file: the input's counts and ledger row, a head Intakt never reviewed, another reviewer's text reaching the rendered prompt only between its fence lines (also a forged closing marker), a refusal assembling nothing, a task the ledger cannot name and an input the ledger refuses.
- The same file: a failed check named once (also a failed push and pull request run of one workflow) and a passed rerun not, the decision's failed check kept though a rerun passes before the input is assembled, and a preview that shows markup as text and escapes control bytes.
- The same file, the run: an accepted rework cloning and pushing the pull request's branch with no pull request step, the job's prompt with the reviews fenced, the `-v` preview of a `bug` task equal to the job's prompt, a refused push, a refused decision or an unassembled input starting no build.
- The same file, the run's input: the newest opening naming the branch, one without a branch (also after an older one that names one), each missing option and a remote outside the configured repository refused before any decision is recorded (and the configured one going on), the clone asked for the decision's head, and the job briefed with the assembled task though the issue was edited after it.
- The same file: the issue read once, and a branch name holding console tags printed as its text.
- The same file, the owner's send-back: an approval recorded between the pick and the decision, one recorded after the decision, a red head that gets both its failed checks and the note, the note in the merge of main after a blocker, and the run limit.
- `tests/Core/Build/UseCase/ReworkPullRequest/OwnerSendBackOnSqliteTest.php`: recorded GitHub answers through the watcher's record to the command on a green head: a comment and a review as send-back, a forged closing marker, another account or head, an edited comment, a later approval of the owner, and approvals by helpers.
- `ReworkPushesOnTheContainerTest.php` beside it takes such a head to a new head on a temporary remote.
- `tests/Core/Build/UseCase/HandOverTask/UnfinishedHandOversTest.php`: the ledger read and the rows it skips (a row without `build_step` included).
- `tests/Core/Build/UseCase/HandOverTask/NewestBuildStepTest.php`: the newest build step row of the project's task, none for a task without one.
- `ReworkPushesOnTheContainerTest.php` (`persistence`): the container's command with a project file of its own, `ScriptedJobRunner`, a local git remote and its own signing key and mirrors, taking a sent-back head to a new signed head on the same branch with one `change_opened` row, and recording its steps up to a `push` row without `next`; a rework that asks storing its question with the decided pull request and head, and a later rework whose build job built clearing it.
- The same file, holds: an unchanged rework that names an outside change held without a push, a held head refused without using a run, a move of main releasing the hold once into a rework whose prompt asks to merge main, a failed run after the release leaving the next run an ordinary rework, and an unchanged rework without the line, or whose main cannot be read, not held.
- The same file, one run per head: a second request forced into the build job of a run in another process, refused with one accepted row and one started build, and a run killed there with SIGKILL whose head is reworked by the next request, though a command the killed run started still runs.
- `ReworkPullRequestCommandTest.php`, one run per head: a request during the third run handing nothing over, one during a merge of main after a blocker, a run of another head, the lock given back after a failed run, a refusal and an undecided request, and a lock that cannot be taken.
- `tests/Core/Build/UseCase/BuildTask/BuildLoginOnSqliteTest.php` (`persistence`), one run per head: a second request at the start of the second session, after the first session's head was pushed, refused with no run counted, and during the third run handing nothing over. Also a rework after one that ended at the limit: the hand-off note in its prompt names its own finding and not the earlier one.
- `tests/Core/Build/UseCase/ReworkPullRequest/ReworkHeadLocksTest.php` (not in the group): a claim of a head the run already holds, every claimed head taken until the release, and a claim refused for a head another run holds or a failing lock store.
- `tests/Core/Build/Infrastructure/CloseOnExecFlockStoreTest.php` (not in the group): one owner at a time, a command started under the lock not keeping it, and a directory or lock file that cannot be opened failing.
- `ReworkPushesOnTheContainerTest.php`, red CI behind main: a red head behind main whose own check passed pushed with one merge of main, also when main moved after the forge named a commit the head holds, the same head on current main reworked without one, and a released hold still spent when its red head is also behind main.
- `tests/Core/Build/UseCase/ReworkPullRequest/RedHeadBehindMainTest.php` (not in the group): each of the four questions answered no, each ledger row that proves no passed check of the head, and an unreadable clone, a missing answer and a project without a watched clone failing the read.
- `tests/Plugin/LocalGitForge/UseCase/SizePushedHead/HoldsBaseAtHandlerTest.php` (not in the group): a head that holds both commits, one that lacks only the clone's or only the named one, and a named commit the clone lacks.
- `ReworkPullRequestCommandTest.php`, red CI behind main: the prompt's request to merge main, an unreadable clone leaving the rework undecided with no run counted, and a head only a review sent back not merging main.
- The same container test, size: a first rework pushes a head past the review size limit, measured by the production `SizePushedHead` on the remote's commits, and the next request is refused with `past_split_tier`: the task is handed over, with no second accepted run, build step, push or hold.
- `tests/Core/Build/UseCase/ReworkPullRequest/HeldHeadsTest.php` (`persistence`): one release per move of main, none while main stays, a new head not held, a release offered to one run and spent by its `rework_accepted` row, none offered once the head is held again, a busy lock leaving the hold, an unreadable main, another project, and a hold whose main or ledger write fails.
- `WatchPullRequestsHandlerTest::testEveryTickReleasesTheReworkHoldsOfItsProjectAlsoWhenTheListingIsUnchanged`: the tick's release call.
- The same file, with `HeldHeads` on the SQLite ledger wired into the tick: a reviewed head held for an outside change starting no further review while main stays, a move of main released once over two ticks with `route` `merge_main` and no review of the unchanged head, and a new head of the held pull request starting its own review while the old head stays held.
- `tests/Core/Build/UseCase/BuildTask/BuildTaskTest.php`: the rework run on a local git remote ([Build task](build-task.md#a-rework-run)).
- `tests/Core/Review/Infrastructure/StoredHeadActListTest.php` (`persistence`): the act list of exactly the head's latest decided round, without the owner's entries and P1 first. `tests/Core/Review/Domain/BuilderFeedbackTest.php`: the order and both sides of the owner-only rule. `tests/Core/Build/Domain/DeveloperPromptTest.php`: the new fences, and the text of each `MergeMainCause`.
- `tests/Plugin/GitHubForge/GitHubChangeReadsTest.php`: reviews of other heads, empty ones, deleted accounts, accounts without write access and Intakt's own marked ones left out (with Intakt's line comments on them), a writer's line comment on such a review kept under the writer, a writer or another App quoting a marker kept.
- The same file: another trusted account's line comment on a writer's review read under its own author, and a comment whose login differs only in case joined to its review.
- The same file: line comments read with their review, path and line, one of another commit left out and one whose review is on an older head read alone, an unanswered trust check leaving that author out (not asked again when a later answer would pass), paging of both listings by `Link` (a full tenth page that names no next one is complete) and its limit, and the failures of both reads.
- `OpenedByThisInstallTest.php` (not in the group): through `GitHubChangeOpener` over a scripted GitHub, a `PATCH` of a pull request already open under the shared App is no local creation, and a `POST` then a `PATCH` by the same install is.
- `ReworkOnTheContainerTest.php`: the container's command on `change_opened` rows, the recorded CI runs and the SQLite ledger, and the prompt `tests/Core/Build/ScriptedJobRunner` receives as a build job's `/input/prompt.md` input when given the brief the container assembled, holding another reviewer's text only inside its fence. The same file: the container's command starting the rework run of the task the pull request step's row names.
- The same file's rows carry hosted addresses: the local opener (`tests/Core/Build/LocalChangeOpening`) writes `project:branch` ids, which have no number, so an install on the local git forge can never resolve a pull request number and every request there ends as `not_open`.
- `tests/Core/Review/Infrastructure/StoredChangeRequestsTest.php`, also a round still queued for publication asking for nothing, a published send-back that still asks while a later approval of the head awaits publication, a round asking only for evidence the owner provides asking for nothing, and one that also holds a builder's finding still asking.
- `tests/Core/Review/Infrastructure/BudgetHeadInLandingTest.php`: a budget head asking once it is left out or an hour after its publication, for nothing while its hand-off is open, it waits for the slot or holds it, and again once landing refuses it; heads without that outcome still asking while landing has them.
- `tests/Plugin/Forge/Contract/CiRunOriginTest.php`: which events make a run without a pull request an unnamed pull request run.

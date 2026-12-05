# Rework decision

Issue #4394, part 1 of #1817. `intakt:build:rework <project> <number>` decides whether a pull request this install opened may be reworked, counts the accepted runs per pull request and records every decision in the ledger. It starts no build: the builder input (part 2) and the build steps and push to the same pull request (part 3) are later parts. Nothing here merges, reviews, labels or schedules anything, and no model takes part.

## The door

`UseCase/ReworkPullRequest/ReworkPullRequestCommand` is an invokable command with the arguments `project` and `number` (an integer). It hands `ReworkRequest(project, number)` to `DecideRework::decide()` and prints one line:

- `rework accepted: run <n> of 3`, exit 0;
- `rework refused (<reason>): <reason in words>`, exit 1, the reason a `Domain/ReworkRefusal` value;
- `rework not decided: <message>`, exit 1, when the forge cannot be read (`ForgeReadFailed`, `ForgeRateLimited`), the pull request closed or moved to another head during the decision, the decision lock is held or the ledger refuses the row (`ReworkNotDecided`). Nothing is recorded then, because every decision is one row.

## The checks

`DecideRework::decide()` runs these in order and stops at the first refusal:

1. **Open:** `OpenChanges::listOpen(<project>, null)` (`GitHubWatchReads` in the container); the change whose address `ChangeAddress::pullRequestNumber()` reads as `<number>` is the pull request. None: `not_open`.
2. **Opened by this install:** `OpenedByThisInstall::isOpenedHere()` looks for one of this install's own `change_opened` rows (the ones `PushRecords` appends) of the project that names the pull request (`ChangeAddress::sameChange()`) with `opening` `created`. Never the forge's author, because two installs of the same App share its bot account, and never the title, a label or the branch name. Otherwise: `not_opened_by_intakt`.

   An `updated` opening, a push to another's pull request, does not count, and neither does `updated_own`, which the GitHub opener answers for a `PATCH` of an open pull request of the App's bot account: another install of the App may have opened it. A later push of the creating install still passes through its earlier `created` row.

   Two limits:

   - A push that stopped after `POST /pulls` and before its `change_opened` row leaves no `created` row, and its retry records `updated_own`, so that pull request is refused here. The operator can rework that pull request by hand, or close it so the next build of the task opens a new one.
   - A release before `updated_own` recorded `created` for such a `PATCH` too. A `created` row of that time stays ambiguous: on an install that shared its App with another one then, it can name a pull request the other install opened.
3. **Sent back on this head:** `SentBackHead::isSentBack()` asks `HeadChecks::ciStateOf(<project>, <head>)` for the CI of the listed head; an answer about another head fails with `ForgeReadFailed`. Without red CI it asks the Review contract `ChangeRequests::areAskedOn(<project>, <change>, <head>)`. Neither: `nothing_to_rework`.

   Which runs count as this pull request's CI:

   - A run that names this pull request (`ChangeAddress::sameChange()`) counts. A run that names another pull request is left out, because two pull requests can share a commit.
   - A run that names no pull request counts only when its event is not a pull request event (`CiRunOrigin::isOfAnUnnamedPullRequest()`, an event that starts with `pull_request`, so also `pull_request_target`). A push run and a check suite no run links ran on the head itself and stay.
   - A pull request run without its pull request is left out: GitHub leaves out the pull request of a run from a fork, so a fork's pull request on the same commit cannot turn this one red.
   - Of the kept runs, the newest of each workflow and event counts (`CiRun::isNewerRunOf()`), and one `failed` run is red CI. Each kept run that names the pull request is compared under the listed address, so a passed rerun replaces a failed run the forge listed under another spelling of it.
4. **Below the limit:** see Counting.

`Review/Infrastructure/StoredChangeRequests` answers `ChangeRequests`: of the change's rounds, newest first (`ReviewRounds::ofEverySpelling()`), the first judged round of exactly that head whose publication is recorded (`ReviewRound::publishedAt()`, set after a forge write that took), and the verdict the loop publishes for it (`VerdictForTheLoop::of()`): a `failure` with a comment asks for changes.

A round still queued for publication asks for nothing yet and hides no round published before it on the same head: a published send-back keeps asking until a later round of the head is published. A round whose text the publication refused, which publishes an error status and records no publication, counts as little. A `failure` without a comment is the withdrawn review of a head that no longer boots, which asks for none.

## Counting

`DecideRework::MAX_RUNS` is 3. Under the Symfony Lock named by `ReworkRuns::subjectOf(<pull request>)`, taken without waiting, `DecideRework` first lists the open pull requests again: when the pull request is gone or its head is not the checked head, a push or a close came during the checks, and the decision ends as not decided.

Then `ReworkRuns::countOf()` counts the `rework_accepted` rows of this pull request. Below 3 it records the next run; at 3 `ReworkRuns::recordLimitReached()` records the refusal. A held lock answers `rework not decided` and records nothing.

`ReworkRuns::subjectOf()` is `rework-` and the SHA-256 of the pull request's canonical address (`ChangeAddress::canonical()`), so the count follows the pull request, not the project name and number: a project pointed at another repository starts a new count, and another spelling of the same address shares it. Every row about a listed pull request carries it as its subject.

A `not_open` row carries `ReworkRequest::key()` instead, `rework-` and the SHA-256 of the length-prefixed project, the project and the number. Refusals are not counted, and a run counts an accepted decision: part 3 makes a run happen.

## The ledger

Each decision is one row, so a ledger that refuses it leaves no part of it. Each payload holds `project`, `number` (as text), `change` and `head` (both null for `not_open`), plus:

- `rework_accepted`: `run`, the run number.
- `rework_refused`: `reason`, the `ReworkRefusal` value.
- `task_needs_person`: `reason` (`run_limit_reached`), `runs` and `cause` (`review_cycles`, see [Outcome causes](outcome-causes.md)). It is the owner notice and the refusal at once: `ReworkRuns::recordLimitReached()` appends it for the first refusal at the limit, while no row of that kind has the pull request's subject, and a `rework_refused` row for every later one, so a fifth request gives no second notice.

## The test environment

`tests/Core/Build/services.yaml` gives `DecideRework` the local git forge's listing, `tests/Core/Build/LocalOpenChanges`, as its `OpenChanges`: every change a `change_opened` row of the project records is open. It gives `SentBackHead` `tests/Core/Build/RecordedCiRuns` as its `HeadChecks`, because the local git forge runs no CI.

That double serves the file `REWORK_RECORDING` names: a map from head to its CI runs, each with `name`, `change` (the pull request of a `pull_request` run, or null for a `push` run), `state` and `created_at`. The opening check reads the install's own ledger in every environment.

Tests, the first two in the `persistence` group:

- `tests/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestCommandTest.php`: each refusal with its reason; an opening that is missing, `updated`, `updated_own` or of another project, and a `created` one followed by `updated_own` accepted; red CI and a review asking for changes accepted; a passed rerun; a failed run of another pull request on the same commit; the fourth run refused with one `task_needs_person`, a fifth with no second.
- The same file: a failed pull request run that names no pull request (no red CI) beside a failed push run or unlinked suite (red CI), and a passed rerun of a failure listed under another spelling.
- The same file: a limit row the ledger refused leaving nothing; refusals not counted; other pull requests and projects apart; a project pointed at another repository; a head that moved or a pull request that closed while its CI was read; a forge or ledger failure and a held lock recording nothing.
- `OpenedByThisInstallTest.php` (not in the group): through `GitHubChangeOpener` over a scripted GitHub, a `PATCH` of a pull request already open under the shared App is no local creation, and a `POST` then a `PATCH` by the same install is.
- `ReworkOnTheContainerTest.php`: the container's command on `change_opened` rows, the recorded CI runs and the SQLite ledger. Its rows carry hosted addresses: the local opener (`tests/Core/Build/LocalChangeOpening`) writes `project:branch` ids, which have no number, so an install on the local git forge can never resolve a pull request number and every request there ends as `not_open`.
- `tests/Core/Review/Infrastructure/StoredChangeRequestsTest.php`, also a round still queued for publication asking for nothing, and a published send-back that still asks while a later approval of the head awaits publication.
- `tests/Plugin/Forge/Contract/CiRunOriginTest.php`: which events make a run without a pull request an unnamed pull request run.

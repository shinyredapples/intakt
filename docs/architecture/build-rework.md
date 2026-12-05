# Rework decision

Issue #4394, part 1 of #1817. `intakt:build:rework <project> <number>` decides whether a pull request this install opened may be reworked, counts the accepted runs per pull request and records every decision in the ledger. It starts no build: the builder input (part 2) and the build steps and push to the same pull request (part 3) are later parts. Nothing here merges, reviews, labels or schedules anything, and no model takes part.

## The door

`UseCase/ReworkPullRequest/ReworkPullRequestCommand` is an invokable command with the arguments `project` and `number` (an integer). It hands `ReworkRequest(project, number)` to `DecideRework::decide()` and prints one line:

- `rework accepted: run <n> of 3`, exit 0;
- `rework refused (<reason>): <reason in words>`, exit 1, the reason a `Domain/ReworkRefusal` value;
- `rework not decided: <message>`, exit 1, when the forge cannot be read (`ForgeReadFailed`, `ForgeRateLimited`), the decision lock is held or the ledger refuses the row (`ReworkNotDecided`). Nothing is recorded then.

## The checks

`DecideRework::decide()` runs these in order and stops at the first refusal:

1. **Open:** `OpenChanges::listOpen(<project>, null)` (`GitHubWatchReads` in the container); the change whose address `ChangeAddress::pullRequestNumber()` reads as `<number>` is the pull request. None: `not_open`.
2. **Opened by this install:** `ChangeAuthorship::isCreatedByIntakt()` (`GitHubChangeAuthorship`), the forge's author of the pull request. Never the title, a label or the branch name. Otherwise: `not_opened_by_intakt`.
3. **Sent back on this head:** `SentBackHead::isSentBack()` asks `HeadChecks::ciStateOf(<project>, <head>)` for the CI of the listed head; an answer about another head fails with `ForgeReadFailed`. The newest run of each workflow (`CiRun::isNewerRunOf()`) counts, so a passed rerun replaces the failed run it repeats; one `failed` run is red CI. Without red CI it asks the Review contract `ChangeRequests::areAskedOn(<project>, <change>, <head>)`. Neither: `nothing_to_rework`.
4. **Below the limit:** see Counting.

`Review/Infrastructure/StoredChangeRequests` answers `ChangeRequests`: the newest judged round of exactly that head (`ReviewRounds::latestJudgedAt()`), and the verdict the loop publishes for it (`VerdictForTheLoop::of()`): a `failure` with a comment asks for changes. A `failure` without a comment is the withdrawn review of a head that no longer boots, which asks for none.

## Counting

`DecideRework::MAX_RUNS` is 3. Under the Symfony Lock named by `ReworkRequest::key()`, taken without waiting, `ReworkRuns::countOf()` counts the `rework_accepted` rows of this project and number. Below 3 it records the next run; at 3 it records the refusal `run_limit_reached` and, once per pull request, `task_needs_person`. A held lock answers `rework not decided` and records nothing.

`ReworkRequest::key()` is `rework-` and the SHA-256 of the length-prefixed project, the project and the number, so no project name runs into a number. Every row of the decision carries it as its subject. Refusals are not counted, and a run counts an accepted decision: part 3 makes a run happen.

## The ledger

Each payload holds `project`, `number` (as text), `change` and `head` (both null for `not_open`), plus:

- `rework_accepted`: `run`, the run number.
- `rework_refused`: `reason`, the `ReworkRefusal` value.
- `task_needs_person`: `runs` and `cause` (`run_limit_reached`). It is the owner notice: `ReworkRuns::recordNeedsPersonOnce()` appends it only while no row of that kind has the request's subject, so a fifth request gives no second notice.

## The test environment

`tests/Core/Build/services.yaml` gives `DecideRework` and `SentBackHead` the double `tests/Core/Build/RecordedSentBackPullRequests` as their `OpenChanges`, `ChangeAuthorship` and `HeadChecks`. It serves the file `REWORK_RECORDING` names: a `repository` and a list of `pulls`, each with `number`, `head`, `created_by_intakt` and the CI `runs` of its head (`name`, `state`, `created_at`), under GitHub's pull request addresses.

Tests: `tests/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestCommandTest.php` (each refusal with its reason, red CI and a review asking for changes accepted, a passed rerun, the fourth run refused with one `task_needs_person`, a fifth with no second, refusals not counted, other pull requests and projects apart, a forge or ledger failure and a held lock record nothing), `ReworkOnTheContainerTest.php` (the container's command on the recorded pull requests and the SQLite ledger) and `tests/Core/Review/Infrastructure/StoredChangeRequestsTest.php`.

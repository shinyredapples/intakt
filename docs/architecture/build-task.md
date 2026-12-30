# Build task

Plan task T56, parts 1 (#2037), 2 (#2025), the hand-back check (#2116), the pre-push check (#2117), its pull request text round (#2677), the push step (#2352, put into the order of steps by #2353), the pull request step (#2298, part 2 of #2016) and the refusal of a second run for an issue with an open pull request (#2299, part 3 of #2016). `php bin/console intakt:build:task <project> <issue> --remote=<remote> --branch=<branch> --directory=<folder> --image=<image>` (`BuildTaskCommand`) calls `UseCase/BuildTask/BuildTask::run(BuildTaskRequest): BuildTaskOutcome` (marked `#[NoDiscard]`) in `Core/Build`.

`BuildTask::rework()` runs the same steps on a sent-back pull request's branch and ends at the push (#4396, see [A rework run](#a-rework-run)).

The build lane calls `run()` too, once a build slot's claim committed ([Started by the build lane](#started-by-the-build-lane)); the use case itself holds no slot, queue, admission, schedule or state machine, and one run builds one task.

The remote, the folder and the job image are options the caller gives: the single commands take them as arguments, and the lane's handler reads them from the project's configuration. The branch is an option of `intakt:build:task`; `intakt:build:rework` takes none and derives it from the ledger (the newest `change_opened` row of the pull request). Only the lane's handler derives a branch and a folder by a naming scheme.

## The steps

Before step 1, `PushRemoteCheck` compares `<remote>` with the project's configured GitHub repository, read through `ConfiguredRepositories::nameOf()` (the GitHub forge's contract, implemented by `WatchedRepositories`; the forge contract carries no git detail). A project with a `github` entry needs `<remote>` to be `https://github.com/<owner>/<name>` (optional `.git` and trailing slash; host, owner and name case-insensitive; the scheme written `https` in lower case, because git matches it case-sensitively against the push's protocol allowlist and refuses `HTTPS`; user info such as a token is allowed, because Intakt supplies no git credentials of its own; no port, query or fragment; ssh, a path, a `file://` URL and another host are refused; the path is read normalized as in RFC 3986 by PHP's `Uri\Rfc3986\Uri`, so dot segments and percent-encoded letters name the same repository, and a doubled leading slash is trimmed like the outer slashes), because the ownership check and the pull request write use the configured repository while `git push` uses the remote. A mismatch throws `PushRemoteRefused` naming both, before the forge is read, with no ledger event, no step reported as passed and nothing pushed; the command prints its message and exits with 1. The remote is shown without its user info, query and fragment, and a remote without a host that holds an `@` or `:` (an ssh address) is not shown, because either can carry a token. A project without a `github` entry accepts any remote. Tests: `PushRemoteCheckTest` and `BuildTaskTest`.

1. **Task:** `IssueReads::readOpen(<project>, <issue>)` (the GitHub forge's contract) reads the one issue numbered `<issue>` with a single request, never the listing of every open issue. The caller names the issue, so the eligibility and order rules of intake do not apply. A forge read that fails (`ForgeReadFailed`, `ForgeRateLimited`) ends the run here with the failure's message, and an issue the read answers as none (closed, missing, transferred, a pull request or an answer for another number) with `project "<project>" has no open issue <issue>`. `TaskAdmission::taskOf()` does both: it reads the issue, then asks `SplitUmbrellas::of(<project>)` (the Build module's own contract), and an open issue that is the umbrella of a split (its number among the answer, [Work intake](work-intake.md#umbrellas-splitumbrellas)) ends the run here with `issue <issue> of project "<project>" is split into parts, which are built in its place`, because an umbrella is never built, also when an operator names it. The result holds the `ListedIssue` (title and body, untrusted text) for the steps that come later. `run()` reads the issue and records this step's row while it holds the task's start lock (Symfony Lock, `BuildRun::startLockKey()`: `build-run-start-` and the SHA-256 of the length-prefixed project and the issue number, no TTL), so a run that started earlier records its `task` row before a run that started later; runs of other tasks never touch it. The lock is taken without waiting (`acquire(blocking: false)`), so a stalled holder never blocks the next run: while another run of the same task holds it, this step fails with the fixed words `another run of this task is starting` (`BuildTask::START_BUSY`), and a failure of the lock store fails it with `the start of the run could not be locked` (`BuildTask::START_NOT_LOCKED`); either way the run reads no issue and runs no other step. That failed `task` row is recorded outside the lock, so the holder can record its own `task` row after it; the task page then shows the holder, which is right, because it is the run that goes on.

   After the umbrella check, `TaskAdmission::taskOf()` asks `UseCase/BuildTask/OpenPullRequestOfTask::of(BuildTaskRequest): ?ChangeId` for an open pull request of this install for the issue, because one run builds one task (see [A second run](#a-second-run)). One it finds ends the run here with `issue <issue> of project "<project>" already has an open pull request of this install: <change>`, and a forge listing that fails (`ForgeReadFailed`, `ForgeRateLimited`) with the failure's message.
2. **Mirror:** `BuildCheckout::updateMirror(<project>, <remote>)`, the Git module's contract for [`intakt:mirror:update`](mirror.md). Below a [disk floor](disk-floors.md) of the mirror (or, while no valid mirror is there, also when a folder that is no mirror is, of the mirrors folder or the nearest folder that exists above it), or on a disk whose free space cannot be read, the update throws `MirrorNotUpdated`, which `GitBuildCheckout` turns into `BuildCheckoutFailed`, so the step is recorded as failed with that reason and no clone is made.
3. **Clone:** `BuildCheckout::makeClone(<project>, <branch>, <folder>)`, the contract for [`intakt:build:clone`](build-clone.md), without a source line (whether the task's author may name one is not read here). Below a disk floor of `<folder>`'s parent (or the nearest folder above it that exists), or on a disk that cannot be read, the clone throws `BuildCloneNotMade`, so the step is recorded as failed the same way and `<folder>` is not made. A hold is recorded as an ordinary failure for now.
4. **Build job:** `RunBuildJob::run(BuildJob)`, the use case of [`intakt:build:run`](build-job.md), in `<folder>` on `<branch>` with `<image>`. The tier is the routing rules' choice: `BuildRouting::tierFor(<project>, BuildFacts::fromLabels(new Labels(<the issue's labels>), new Paths()))`, so a `model:<tier>` label of the issue counts, with no paths, no setback and no escalation outcome (a first build has no file forecast and no earlier round).

   The brief is the issue's title, a blank line and its body, with no decisions and no rework; `DeveloperPrompt` fences it.

   Before the job runs, an issue labeled `bug` (`Contract/TaskKind::fromLabels(Labels)` gives `TaskKind::Bug`) is checked by plain code, never a model: `Domain/BugReport::fromBody()` reads the four parts **When**, **Today**, **Expected** and **Must keep working**, and `missingParts()` lists the absent or empty ones in that order.

   It first removes fenced code blocks (```` ``` ```` or `~~~`), the text between `<!-- external -->` and `<!-- /external -->` and every HTML comment, so none of them starts, fills or ends a part. A four-space indented code block is not removed: it is read like any other text. It reads these in the order they open:

   - A fence counts when it is indented at most three columns past the content of the list item it is in, or at most three spaces outside a list (four or more make it indented code).
   - It ends at its closing fence, which counts only when it is indented at most three columns past the same container (a tab counts as four columns, so a closer four columns deeper is the code's own text), or, inside a list item, at the first line indented less than that item's content.
   - An external block's or a comment's closer ends it at any indentation. A fence opened inside a comment does not hide the text after the comment, and a comment opened inside a fence ends with the fence.
   - Inline code spans (backtick runs of equal length) are skipped when looking for `<!--`, so a `<!--` between backticks opens no comment. A line of three backticks followed by more backticks on the same line is an inline code span, not a fence.

   A part starts at a heading whose text is exactly the part's name (any letter case, an optional colon, optional closing `#`s, also after list markers such as `- ## When`; an underlined heading, a paragraph followed by a line of `=` or `-`, counts the same, but only outside a list).

   A part also starts at a line that starts with the part's name in bold (`**When**` or `**When:**`, also as a bulleted or numbered list item such as `1. **When:**`), whose text after the label on the same line counts. A part ends at any heading and at any line that starts with a bold label, one of the four or not; a plain `Word:` line does not end it.

   When a part is missing, no job runs: `run()` parks the task with `BuildQuestion::forMissingBugParts()`, a question that names the missing parts and offers "Add the missing parts to the task" (recommended) and "Remove the bug label", through the same `park()` below, so the step is recorded as `asked`.

   The clone has been made by then and is left alone, and a failed mirror or clone fails the run before the check as for every task. A bug task with all four parts, and a task without the label, go on.

   The step passes when the job hands back a bundle and the pull request text (`BuildVerdict::Built`) and `ParkedTasks::clear(<the run>)` removed the task's parked row, if it has one that this run or a run that started before it parked (see [The parked-task record](#the-parked-task-record)). A row the database does not remove (`ParkedTaskNotCleared`) fails the step with that exception's fixed words.

   A job can end with a question that passes the question rule (`BuildVerdict::Asked`, with its `BuildQuestion`). `AskedQuestion::checkedForTheLogin()` first looks for the login the job signed in with in its decoded text and choices, because a parked question is stored and shown. A question that holds it is not parked: the step fails with `the question holds the value of a credential mounted into the build job` and keeps the job's stop cause and usage in its row.

   Any other such question parks the task: `run()` calls `ParkedTasks::park(<the run>, <question>, <the job's outcome>)` (a `BuildRun` with the project, the issue and the run id, and in a rework its `PullRequestHead`), which records this step as `asked` (see [The parked-task record](#the-parked-task-record)), and the run ends there without a failure and runs no later step.

   A parking that fails (`TaskNotParked`) fails the step with that exception's fixed words. A question that breaks the rule (`BuildVerdict::QuestionRefused`) and any other verdict fail it with `BuildVerdict::reason()` as its message (for example `the build made no commit on the task's branch`). A job that ended unfinished at its account's limit goes on with another account first ([A build at its account's limit](#a-build-at-its-accounts-limit)).

   A project without routing rules (`BuildRoutingNotConfigured`), a tier that does not resolve or runs on no build CLI (`TierResolutionFailure`, `UnsupportedBuildProvider`), no account of the tier's provider to sign in with (`NoAccountEnabled`, `EveryAccountCoolingDown`, `EveryKeyRejected`), a Codex login that cannot be refreshed or [used through the proxy](build-job.md#the-steps) (`BuildLoginNotProtected`), a clone that is no folder, a job the runner refuses (`JobRefused`) and a filesystem error fail it with their message.

   The tier's provider is checked before a login is picked, so a tier on another provider fails with `UnsupportedBuildProvider` also without an account.

   Then the job signs in with the account ranked first, and that pick is recorded ([The account of a build start](#the-account-of-a-build-start)). The login goes to the job's proxy alone, so the commands the model runs cannot read it, but they can use the account until the job ends ([The login gateway](job-containers.md#the-login-gateway)).

   A failing engine (`DockerEngineFailed`) or a job event the ledger did not record (`JobEventNotRecorded`) after the runner was called reaches `BuildTask` as `BuildJobEndFailed`, which fails it with the original's unchanged message and the job's stop cause.

   What the job hands back (the bundle, the pull request text, the log and `usage.log`) is untrusted: only the verdict reaches the ledger, beside the job's stop cause, which Intakt's own stop record gives and the step's row names whether the step passed, failed or asked, and the session's usage parsed from `usage.log` in a separate process (`BuildJobOutcome::$usage`, recorded for the allowance only; see [The ledger](#the-ledger) and [Build usage](build-usage.md)).

   The bundle goes on to the hand-back check and the pre-push check, the pull request text to both and to the push step, and the log nowhere.
5. **Hand-back check:** `UseCase/BuildTask/HandBackCheck` has `UseCase/BuildTask/HandBackFile` write the bundle to a file of its own (`Filesystem::tempnam()` in `var/hand-backs`, made with mode `0700`), calls `HandBackChecks::check(HandBack)`, the HandBack module's contract for the check of [`intakt:hand-back:check`](hand-back.md) (implemented by `CheckHandBack`), and `HandBackFile` removes the file after the check, whatever its result, also when writing the bundle into it failed.

   The `HandBack` names the project's mirror (`BuildCheckout::mirrorOf(<project>)`), because the check needs a bare repository whose `HEAD` names main and the clone's `HEAD` names the task's branch; `<branch>`; the file; a merge of main asked only when `BuildTaskRequest::$mergeMain` is set, which only a rework [asked to merge main first](build-rework.md#red-ci-behind-main) sets; and a `JobCredentials` with every secret of the login the job signed in with (`AccountLogin::secrets()` of `BuildJobOutcome::$login`: for Codex the login file and each token and key in it).

   So the login's value in a commit message is redacted, and in a file or file name it refuses the bundle. For a bundle it accepts, `HandBackChecks::refusalOfText()` reads the pull request text, and the login or a secret in it fails the step with `failed_checks`. The pre-push check gets the same login, because it checks the original bundle again.

   An `AcceptedHandBack` leaves its objects in the mirror, named by no ref, and then `BuildCheckout::takeCheckedHead(<project>, BranchHead(<branch>, <head>), <folder>)` moves the clone's branch to the accepted head, because the job committed in a clone of its own in the container, so `<folder>` holds the checked build only after this.

   When the job handed back a `BuildRemainder`, `HandBackChecks::refusalOfRemainder(<the same HandBack>, <title, a blank line, body>)` then reads both fields, because they become an issue.

   A mounted credential's value in them, or a secret gitleaks finds, fails the step with `failed_checks` and the refusal's fixed text (`the secret scan finds a secret in the title or body of the remainder`). A scan that cannot run fails it as below. Either way nothing is filed and nothing is pushed.

   Before the clone takes the head, `UseCase/BuildTask/BuildChangeSize::checkedSize(<mirror>, <head>)` measures the accepted head against the size target (#5410). It runs `docker/job/precheck.sh size 120000 <head>` (`DeveloperPrompt::TARGET_CHARACTERS`) with `/bin/sh`, in the mirror, with `HardenedGit::callInBareRepository()`'s environment, `GIT_DIR` set to the mirror and `INTAKT_BUILD_MAIN=HEAD`, and a 60-second timeout ([The builder's size measure](build-job.md#the-builders-size-measure)). So the base is where the branch left main, and a rework counts the commits of earlier builds too.

   - **At or below:** exit 0 and the script's `at or below the target` line; the clone takes the head and the step goes on.
   - **Above:** exit 1 and its `above the target` line. The step fails with `failed_checks` and the fixed text `the change is <n> characters of diff against main, above the build size target of 120000, so nothing is pushed`. The clone keeps its branch, and no later step runs, so nothing is pushed and no pull request opens.
   - **Unmeasured:** any other exit or line fails the step with `the size of the change could not be measured, so nothing is pushed`; a timeout or a killed script fails it as the other process failures of the step do.

   The step passes once the clone took the head, and `HandBackCheck::check()` then returns the `AcceptedHandBack` (its `base` and `head`) for the push step instead of a failure text. A `RefusedHandBack` fails it with the refusal's fixed text (`HandBackRefusal::reason()`, for example `the bundle cannot be read as a git bundle`), so no text of the bundle reaches the ledger.

   These fail it with their message:

   - a check that cannot run (`HandBackNotChecked`, for example when gitleaks is missing), an invalid branch (`HandBackBranchRefused`), a head that is no object id (`InvalidArgumentException` of `BranchHead`);
   - a refused attributes file (`RepositoryAttributesRefused`), a project name that is no folder name (`BuildCheckoutFailed`), a bundle file that cannot be written (`IOException`) and a clone that cannot take the head (`BuildCheckoutFailed`).

   A bundle file that cannot be removed after the check (`IOException` of `Filesystem::remove()`) fails the step with its message, which names the file's path and nothing of the bundle, in place of the check's own result: also after an accepted bundle whose head the clone already took, because the untrusted bundle is then still on disk.

   A failure of Symfony Process during the check (git or gitleaks killed by a signal, past its timeout, or unable to run) fails it with fixed words (`the hand-back check was killed by signal <n>`, `the hand-back check timed out after <n> seconds`, `the hand-back check could not run`), never with the exception's message, which holds the whole command line.

   A failure is not sent back to the builder (that is the round of `RouteHandBack`, which this step does not run).
6. **Pre-push check:** `BuildTask` first calls `BuildCheckout::refreshMirror(<project>, <remote>)`, the mirror step's update without the disk floor check (the build is already running, and a floor does not cut running work), because main can move while the build job runs and the check job merges the branch into current main (the mirror's `HEAD`); a failed update fails this step with its message and starts no check job.

   A disk below a floor after the build job therefore does not stop this step. Then `UseCase/BuildTask/PrePushCheck` has `HandBackFile` write the same bundle to a new file and build the same `HandBack`, then calls `CheckJobs::run(CheckJob)`, the HandBack module's contract for the [check job](check-job.md) of `intakt:check:run` (implemented by `RunCheckJob`), with `<image>`.

   It passes no configured command, so the gate's own steps run: `composer install` and `bin/check --fast --skip=tests` for the PHP gate (every gate of the fast check but the tests, which CI runs on the pushed head), with an empty Composer cache. It passes no path named by the plan either, because neither a project's check command nor plan approval is configured yet.

   A saved install of the checked tree's lock files and platform ([when a check reuses one](check-job.md#in-short)), made through the gate's [dependency step](check-job.md#the-gate-plugin), may be copied in first, but it replaces neither step: `composer install` and `bin/check --fast --skip=tests` still run after the copy, and the install makes the generated files for the check's own clone.

   `RunCheckJob` runs `CheckHandBack` again on the same bundle and the updated mirror. The hand-back check moves no ref of the mirror, but neither it nor `RunCheckJob` holds the mirror's lock (`UpdateMirror` takes `git-mirror-<project>` only to publish a new mirror), so another operation on the same mirror, for example another run's update of the project's mirror, can move its refs between the two checks.

   Apart from the update this step itself runs first (its effect is described next), the second check always judges the bundle again against the mirror as it then is (main as its `HEAD` names it and the task's branch as it then stands), so it can refuse a bundle the first check accepted; any refusal fails the step as below.

   When the update fetched the task's branch (a concurrent push since the mirror step) and that fetched branch is not an ancestor of the bundle's head (the push holds other commits), the check refuses the bundle with `HandBackRefusal::NotFastForward`, and the step fails with that refusal's fixed text and starts no check job.

   When the fetched branch is an ancestor of the bundle's head (for example a branch created on the remote at the main commit the build started from), the bundle still passes and the check job runs.

   After a passed check come the lost-content check and the check job, which clones the mirror, applies the bundle itself and, when main moved since the branch last merged it, runs the steps on the branch merged into current main, as CI does.

   The step passes when the outcome is `CheckVerdict::Passed`; for a `bug` task that outcome is only the prerequisite of the regression check at the end of this step, and a regression refusal fails the step before the pull request text round, so it records no text line.

   A merge with current main that conflicts is the conflict route: `CheckVerdict::ConflictsWithMain` fails the step with `the branch conflicts with current main, so the check ran no step`, the conflicting paths stay in the check's log, and nothing is pushed, as with the push step's conflict below.

   A merge that fails without git reporting a conflict (git refused it, its commit failed or it left no merge commit) is `CheckVerdict::NotMerged` and fails the step with `git refused to merge the branch with current main without a conflict, so the check ran no step`.

   Any other verdict fails it with `CheckVerdict::reason()`, with ` (exit code <n>)` for a failed step (for example `the check command failed (exit code 2)`); the check's log never reaches the ledger or the output, because it holds what the code under test printed. A `RefusedHandBack` fails it with the refusal's fixed text.

   A check that cannot run (`HandBackNotChecked`), an invalid branch (`HandBackBranchRefused`), a refused attributes file (`RepositoryAttributesRefused`), a job the runner refuses (`JobRefused`), a failing engine (`DockerEngineFailed`), a job event the ledger did not record (`JobEventNotRecorded`), a project name that is no folder name (`BuildCheckoutFailed`) and a bundle file or check script that cannot be written or read (`IOException`) fail it with their message.

   A bundle file that cannot be removed after the check fails it as in the hand-back check. A failure of Symfony Process during the check fails it with fixed words (`the pre-push check was killed by signal <n>`, `the pre-push check timed out after <n> seconds`, `the pre-push check could not run`).

   After a passed check job, `UseCase/BuildTask/PullRequestTextCheck` runs the [pull request text round](check-job.md#the-pull-request-text-round) through the HandBack contract `PullRequestTextRound::route(PullRequestTextTask::resolved(<the project's mirror>, <branch>), <the issue's body>, <the body of the build's text>)`, the body split from the title as the push step splits it. Only a head that passed the check job is counted, so a failed check job records no text line.

   A first miss fails the step with `the pull request text is sent back to the Developer: <reason>` and `; missing: E2, E3` when items are missing (never the text), and nothing is pushed; the commits stay in `<folder>` and the mirror. A second miss in a row is `PullRequestTextRoute::ToReviewers`: the step passes and the head goes on to the push, so the Code reviewers see the gap.

   A mirror path that cannot be named (`BuildCheckoutFailed`), a task the round refuses (`InvalidArgumentException`) and a line the ledger does not take, a lock store that fails and a ledger that cannot be read (each a `PullRequestTextRoundNotRecorded`) fail the step with their message, and nothing is pushed. After a passed pre-push check, `<folder>` holds the checked head on `<branch>`, ready for the push step.

   A failure is not retried. No code re-runs the builder or resumes from the kept head yet (T56), and a second run needs a new folder.

   For a task labeled `bug`, once the check job passed, `PrePushCheck` also calls `RegressionTests::run(CheckJob)` and logs its result (the test paths and how each run ended).

   A head with no new test (`the head of a bug adds no regression test`) or whose new test also passes on the base (`the new test of a bug also passes on the base, so it proves nothing`) fails the step like a red check and nothing is pushed, and every other result leaves the verdict as the check job gave it.

   When the pair was read and the step passed (and the pull request text round did not stop the head), `PrePushCheck::resultOf()` hands the `RegressionRuns` back in its `PrePushResult`, `BuildTask` keeps them as the step's result, and the push step builds the pull request body through `Domain/RegressionEvidence`.

   `Domain/RegressionEvidence` adds three lines (`- Regression tests: <paths>`, `- On the base: <result>`, `- On the head: <result>`) at the end of the body's first `## Evidence` section, or a new `## Evidence` heading at the end of the body when it has none.

   The section starts at the first heading whose text is the word `Evidence` (any letter case, followed by a colon, a space or nothing) and ends before the next heading of the same or a higher level, so a subheading such as `### E1` stays inside it.

   `Domain/ReadableLines` finds the headings: ATX headings, and setext headings (a paragraph underlined with `=` is level 1, with `-` level 2, and the heading starts at the paragraph's first line).

   It also reads code fences, indented code, HTML blocks, thematic breaks and list item lines, so no heading is read inside a fence, indented code or an HTML block, and a `---` under a list item or after a blank line is no underline.

   Indented code is a line indented four or more columns that does not continue a paragraph, where a tab moves to the next multiple of four columns, so `\tEvidence` is code too.

   `Domain/HtmlBlock` reads the HTML blocks. Kinds 1 to 5 start at `<pre`, `<script`, `<style` or `<textarea`, `<!--`, `<?`, `<!` and a letter, `<![CDATA[`, and end at `</pre>`, `</script>`, `</style>` or `</textarea>` (any of the four), `-->`, `?>`, `>` and `]]>`. None starts inside a fence or indented code.

   Kind 6 is a line starting with a block tag name such as `<div>`, kind 7 a line holding only one complete opening or closing tag such as `<span>` (a `pre`, `script`, `style` or `textarea` tag such as `</pre>` or `<pre/>` alone on a line is paragraph text), and both end at the next blank line (only spaces and tabs, so a vertical tab keeps them open).

   Kind 7 never interrupts a paragraph (a vertical tab line does not end the paragraph either). Inside a paragraph, an ordered item whose number's value is not 1 (`2.`, `02.`) and an empty item (a marker followed only by spaces, tabs or the line's end, such as `1.` or `-`) are paragraph text, so `---` under them underlines the paragraph (`Follow-ups`, `1.`, `---` is a level 2 heading).

   An ordered item whose one to nine digits have the value 1 (`1.`, `01.`, `001)`) followed by text starts a list, so a `---` under it is a thematic break.

   A paragraph that started directly below a list item line (no blank line between) is that item's wrapped text: there an ordered item with any number ends it (`1. E1: the test`, `   passes`, `2. E2: shown`), so a `---` under that next item is a thematic break.

   Container blocks are not read: a `---` under the continuation line of a list item (`- E1: the test`, `  passes`) is still taken as an underline.

   When a kind 1 block ends at a different end tag than its own (`<textarea>` then `</pre>`), the element stays open: `ReadableLines::$openElement` holds it until its own end tag (any case, optional spaces or tabs before the `>`, such as `</TEXTAREA>` or `</textarea >`) appears outside a fence and indented code (an end tag there is shown as text).

   The lines up to where the results go (the next heading of the Evidence section's level or higher, or the body's end) are read again, and `ReadableLines::closing()` closes what is still open there before the results.

   An open fence gets its closer, an unterminated kind 2 to 5 block its end marker (`HtmlBlock::closer()`: `-->`, `?>`, `>`, `]]>`), and an open element its end tag, also when the body closes the element only after the Evidence section. Only the line breaks before a closer are dropped, so the last line keeps its trailing spaces.

   Other Markdown (block quotes, lazy continuation lines, nested HTML elements) is not read. The body is read with LF, CRLF and CR line endings alike and is written back with LF.

   A fence closes only on the same marker character repeated at least as often as the opening line, a heading inside a fence is not taken, and a fence left open at the end of the body is closed before the lines are added.

   The lines hold fixed words and the test paths read from the diff (a path with characters outside letters, digits and `_./@+ -` is not shown), never a log or the builder's text; a head of any other kind is pushed with its body as written ([regression tests of a bug](check-job.md#regression-tests-of-a-bug)).
7. **Push:** the signed push of the accepted head, described in the next section.
8. **Pull request:** the pull request of the pushed branch, its text built as in step 6, opened or updated under Intakt's GitHub App, described in [The pull request step](#the-pull-request-step).

A failed hand-back check or pre-push check records an [outcome cause](outcome-causes.md) in its row (`PrePushResult::$cause` for the pre-push check). A `RefusedHandBack` at either step, a check job verdict that is not a pass, and a regression refusal of a bug head record `failed_checks`; the verdict `conflicts-with-main` records `conflict`. Every other failure of these two steps (a check that cannot run, a mirror update that fails, a text round miss) records none.

## The account of a build start

Issue #5181. For a first build and a rework alike, `BuildLogin::of()` asks `AccountLogins::claudeCode()` for the login, or `codex()` for a `codex` tier. Both answer through `Ai\Infrastructure\LoginPick`: the accounts of that provider ranked by `Budget\Contract\AccountRanking::rank()`, without those at a ceiling or cooling down ([AI providers](ai-providers.md)).

The `AccountLogin` goes to `RunBuildJob` as `BuildJob::$login`. The ranking stays behind the Ai module's contract; Build never calls it.

- **One row per start:** `LoginPick` calls `AccountRanking::record()` once, before the job, so the ledger gets one `account_picked` row with the picked account and each left-out one with its cause and reset.
- **Every account left out:** the row names no pick, `EveryAccountCoolingDown` fails the build job step, and no job starts. The run ends there and does not wait for the reset.
- **No row:** no account to sign in with (`NoAccountEnabled`) or every key rejected (`EveryKeyRejected`).

`LoginPick` decides again after it wrote the row, so an account that another worker's limit, reading or rejected key closes during the write is not used; the row then still names the earlier pick.

**After a rejected login (#6078).** When the vendor rejects the login during the job, the proxy's login gateway tells the orchestrator ([The login gateway](job-containers.md#the-login-gateway)); nothing the CLI prints counts. `RunBuildJob` then cools the account down for 60 seconds and reports it once, as `account_error_reported`. The Team page and `intakt:team` show it as `rejected` for that time.

The build that met the rejection usually fails, because the job made no commit. The rejection itself does not change the verdict: a build that handed back valid work still succeeds. A build that starts within that minute picks another account, and its `account_picked` row lists the rejected one as `cooling-down`. After it, the account can be picked again, as after any rejected key.

**A rejected Codex login** may only hold an access token the vendor expired early, so the account stays in at first. `NextBuildAccount::refreshedAfter()` refreshes the login (`AccountLogins::codexRefreshed()`). `ContinuedBuildJob` then runs an unfinished session once more on the same account; a finished build is kept as it is. The time of both sessions counts toward the per-task total.

First the commits of the rejected session go through `StoppedWork` and `KeptHandOffs`, as [at a limit](#a-build-at-its-accounts-limit) (steps 2 and 3), so the second session starts at the pushed head with a note, and its failure cannot lose them. A session without a commit pushes and notes nothing.

The failure then starts with `BuildJobOutcome::AT_A_REJECTED_LOGIN`:

- ` and its commits are pushed, then the session with the refreshed login ended with: <reason>` when the second session does not finish the work;
- `, and its work could not be handed on: <reason>` when the check or push refuses the commits, or the second session cannot run (also a fresh token the proxy [cannot use](build-job.md#the-steps)).

A second session that stops at the account's limit fails with `AT_A_LIMIT` instead.

The account is taken out as above only when the vendor refuses the refresh or rejects the fresh token too. A refresh that fails for another reason is logged as an error and leaves the account in, and the build ends with its first session.

No further account is tried in the same run, also when an earlier session of it stopped at a usage limit. When that run fails and had already pushed commits at a limit, `BuildJobOutcome::failure()` names the limit and the push before the last session's own reason ([A build at its account's limit](#a-build-at-its-accounts-limit)).

`UseCase/BuildTask/WeeklyShareOfBuild` measures what the build used of that account's week (issue #4607, [Weekly build shares](measured-use.md#weekly-build-shares)). It takes the account from `BuildJob::$login`, never from a new pick, keeps the weekly reading just before the job, and records the share after it, for a first build and a rework alike. `ContinuedBuildJob` calls it.

- **Recorded:** whatever the verdict, because a build that failed, was stopped or asked spent its account's week too.
- **No sample:** an unknown share, a job without a gateway pass (its CLI never ran), a job that ended with an exception instead of an outcome, and a build that [moved to another account](#a-build-at-its-accounts-limit), also when it came back to the first.
- **A database failure** while it measures or records is reported through `BuildErrorLog`, and the build goes on without a sample, also when the logger fails too (#6189).

## A build at its account's limit

Issue #4169. `ContinuedBuildJob::outcomeOf()` runs the build job step. When a session ends unfinished at its account's limit (`BuildJobOutcome::stoppedAtALimit()`, [Build job](build-job.md)), another account goes on with the same step at once, in the same clone:

1. **Cooldown:** `NextBuildAccount::coolDown()` cools the account down until the reset the vendor named (`coolDownLimited()`), or as its plan's readings say when it named none or one that has passed (`coolDownUntilPlanResets()`). A job that finished at a limit cools its account down too. A cooldown that cannot be stored is logged, and the steps below go on.
2. **Commits:** `StoppedWork` takes the session's bundle through the same `HandBackCheck` and signed `PushStep` as a finished build's, without the pre-push check and without a pull request. A conflict with main, or a merge of main the rework still owes, does not stop this push (`BuildTaskRequest::ofUnfinishedWork()`); both still hold for the finished head. Then it refreshes the mirror and moves the clone to the pushed head. A session without a commit pushes nothing; uncommitted work is lost.
3. **Note:** `KeptHandOffs` keeps the [hand-off note](project-memory.md#hand-off-notes) and what the session's model said. A store that fails there is logged and never ends the build, also when the logger fails (`BuildErrorLog` then writes to PHP's error log): the next session gets both from memory, and only a later run misses them.

   A session without a commit writes neither when its job already carries a hand-off, from an earlier session or an earlier run, and nothing was pushed since. That hand-off then goes to the next session unchanged and stays in the store.

   Before the first session, `ContinuedBuildJob` reads where the run's clone starts (`CloneHead`, kept as `BuildRun::$startHead`). An earlier run's hand-off is used only when it was [stored for that head](project-memory.md#hand-off-notes) (#6230).
4. **Next account:** `ContinuationTiers` lists the providers the build may go on with (#6239): those of the tier the routing chose and of every stronger one, never of a cheaper one. A tier the project does not map, one whose provider is disabled and one no build CLI runs are left out.

   `NextBuildAccount::after()` passes them to `AccountLogins::firstFreeOf()`, which ranks the accounts of all of them together, with no preference for the limited account's vendor ([AI providers](ai-providers.md)). The limited account's key goes along as `$except` (#6194). So that account is not picked again when its cooldown could not be stored, or ended while steps 2 and 3 ran.

   An account whose login cannot be handed over (a refused or failed refresh, a lock or file error) is passed over and the next one is tried. Each try writes its own `account_picked` row, so the last row names the account that goes on, or none.

   The pick's `account_picked` row still lists the limited account in `left_out`, with its cause and reset, while its stored cooldown or a ceiling holds it. So `intakt:team` names the right earliest reset when no other account is free, also with no other account signed in.

   When nothing Intakt stored holds the limited account (its cooldown could not be stored, or has ended), the row leaves it out, and with no other account signed in there is no row. A build whose other accounts all have rejected keys writes no row either (`EveryKeyRejected`).

   Then it records the hand-off with the cause `limit` ([Account hand-offs](measured-use.md#account-hand-offs)). A hand-off that cannot be recorded, also when the logger fails too, is reported through `BuildErrorLog`, and the next session starts all the same (#6193).
5. **Next session:** it starts at the pushed head, with the note and the conversation fenced in its [prompt](builder-prompt.md). The time and tokens of the sessions before it count toward the per-task total.

   It runs on the model of its provider's cheapest tier in that list. The next hand-off starts from the tier the routing chose again, so a session on a stronger tier does not raise what the one after it needs.

The step ends as failed with `BuildJobOutcome::AT_A_LIMIT` when no other account is free, when the pick fails (logged as an error), or after `ContinuedBuildJob::MOST_HAND_OFFS` (5) hand-offs. The commits stay on the branch, and the next run of the task that starts at that head gets the note.

**When the note goes (#6189).** A session that finishes does not drop the note. `BuildTask` hands the result of the push step to `ContinuedBuildJob::afterThePush()`, which drops it only for a `PushedBranch`, in a first build and a rework alike. When the hand-back check, the pre-push check or the push refuses the finished head, the note stays for the next run.

A push or check that refuses the session's work adds `, and its work could not be handed on: <reason>` to that failure, and no other session starts. A next session that cannot run (`JobRefused`, `BuildJobEndFailed`, a login the proxy cannot use, a clone or file error) ends the step the same way, with the usage of the sessions before it and the stop cause a `BuildJobEndFailed` carries.

**Unconfirmed push (#6229).** `PushBranch` also reports `BranchNotPushed` after a `git push` that landed, when the record of the push or the release of the lock fails ([Pushing the branch](branch-push.md)). So for commits that were handed back and whose check or push failed, `StoppedWork` sets `BuildJobOutcome::$pushUnconfirmed`.

The note then says that their push is not confirmed and that the branch shows what arrived. Its text names no head, also not one an earlier session of the run pushed. A push that succeeded stays confirmed when only the refresh of the clone fails after it.

After a [rejected login](#the-account-of-a-build-start) without a limit, such commits leave no new note: the failure alone says why they could not be handed on.

`AttemptedHead` is the claim of that push (`BranchPushRequest::$headClaim`): it passes the signed head on to a rework's own claim, then keeps it as `BuildJobOutcome::$unconfirmedHead`. The note is stored for that head, so a later run gets it when the push did arrive. When it did not, the branch is at another head and the later run starts without the note.

When the vendor rejects the login of the next account and its session does not finish the work, the step fails too, no other session starts, and the note stays for a later run that starts at its head. If this run already pushed commits, the failure is `BuildJobOutcome::AT_A_LIMIT`, then ` and pushed its commits, then the vendor rejected the login of the next account, whose session ended with: <reason>`. Without a push it is the last session's reason alone.

A run records one `build_job` row, with the last session's verdict and the usage of all of them, unknown when one of them could not be read. After a hand-off or a refreshed login the head this run pushed (`BuildJobOutcome::$pushedHead`) takes the place of a rework's sent-back head, in the hand-back check and for a question the run parks or a [hold](build-rework.md#holds).

A review round may start on a rework's unfinished head; that cost is accepted, because the next push makes a new one. When no later session finishes, that head is reviewed like any other.

A [Codex build](build-job.md#a-codex-session) goes on in the same way, on a Codex or a Claude Code account. A job that [hides its own limit](../design/05-architecture/14-threat-model.md#the-login-of-a-build) fails without a hand-off.

**Change of model (#6240).** The `account_handed_off` row names both accounts but no task. The task records a change of vendor in the `model_changes` key of its `build_job` row ([The ledger](#the-ledger)).

- `RunBuildJob` puts on each outcome the model it started the session with (`SessionModel`: provider, model and tier, from the project's tier map, never from the session's output).
- `BuildJobOutcome::following()` adds a `BuildModelChange` when a session's vendor differs from the one before it, so a build that came back to its first vendor keeps both changes.
- Another account of the same vendor and a refreshed login add none, and neither does a picked account whose job is refused or whose login cannot be protected.
- A next job that reached the runner and then failed (`BuildJobEndFailed`) adds its change, because it was given to that model.
- A run killed with its worker writes no `build_job` row, so no change is on its task.

Tests: `BuildLoginOnSqliteTest`, `CodexBuildOnSqliteTest`, `BuildTaskTest`, `StoppedWorkTest`, `NextBuildAccountTest`, `FirstFreeLoginOfSeveralProvidersTest`, `KeptHandOffsOnSqliteTest` and `CloneHeadTest`.

## The push step

The push step files the build's remainder first (#5411). When the build job's outcome carries a `BuildRemainder`, `UseCase/BuildTask/FileBuildRemainder::filed(<project>, <task>, <remainder>)` calls `GitHubForge\Contract\TaskParts::fileOnce()` with a `PartIssue`: the remainder's title, its body under a line naming the task's issue, the label `ready` (`FileBuildRemainder::LABEL`, fixed in code), a marker and the task's `updatedAt` as the search bound of the first attempt.

The marker is `<!-- intakt:remainder <sha256 of [project, issue, title] as JSON> -->`. Filing runs after the hand-back, size, pre-push and text checks passed, so a head that fails one files nothing, and before `PushStep`, so a failed filing (`ForgeReadFailed`, `ForgeWriteFailed`, `ForgeRateLimited`) fails the push step with `the remainder was not filed as a follow-up issue, so nothing is pushed: <reason>`.

A retry finds an issue whose create answer was lost by the marker and files no second one, also when the task was updated in between: the search then starts at the first attempt, which the ledger keeps ([Filing split parts](forge-contract.md#filing-split-parts)). The filed issue counts as a filed part, so sizing never splits it again. A rework files its remainder the same way, then pushes onto the open pull request.

`UseCase/BuildTask/PushStep::outcomeOf(BuildTaskRequest, AcceptedChange): PushedBranch|EndedStep|string` (#2352, part 1 of #2315) pushes the task's branch signed; #2353 (part 2) made it the `BuildStep` case `push`, after the pre-push check and before the pull request step.

`run()` hands it an `AcceptedChange`: the `AcceptedHandBack` the hand-back check returned and the build job's pull request text as a `ChangeText`: the first line, trimmed, is the title, and the rest, trimmed, is the body, the form `DeveloperPrompt` asks the builder to write (a title, a blank line, the body).

For a bug head whose regression runs the pre-push check handed back, the body also gets the [Evidence lines of those runs](#the-steps) from `Domain/RegressionEvidence` (a head of any other kind keeps its body as written). A text whose first line is blank fails the step with the fixed text `the pull request text has no title on its first line`, and nothing is pushed.

It builds a `BranchPushRequest` of `<project>`, the project's mirror (`BuildCheckout::mirrorOf(<project>)`, the bare repository the hand-back check left the accepted head's objects in, where the signing writes its commits), `<remote>`, `<branch>`, the `AcceptedHandBack` and the pull request text, and calls `BranchPush::push()`, the Git module's contract (implemented by `PushBranch`, see [Branch push](branch-push.md)). It returns the `PushedBranch` when the branch is pushed, which the pull request step takes, and a failure text otherwise:

- a `RefusedPush` gives its `reason`, the outcome `PushBranch` recorded as `push_refused` (for example `the remote refused the push of task (git push exited with 1)`);
- a `MainConflicts` gives the fixed text `the branch conflicts with main, so nothing was pushed (conflicting paths: <n>)`, with the number of paths and none of their names, because the builder chose them;
- a mirror that cannot be named (`BuildCheckoutFailed`), a push that fails (`BranchNotPushed`, for example a ledger that did not record `push_intended`), an unsigned commit (`UnsignedCommitRefused`) and a branch the forge refuses before the push because it has an open pull request another account opened (`ForgeWriteFailed`) give their message.

The step writes no event of its own beyond its `build_step_ended`, because `PushBranch` already writes the push's ledger events (`push_intended`, `branch_pushed` or `push_refused`) and asks the forge (`ChangeOpening`), before the push, to refuse a branch with an open pull request another account opened; those events come before the step's `build_step_ended`. The push opens no pull request: that is the next step's.

A failure is not retried and not sent back to the Developer, also not a conflict with main; nothing here merges, reviews or labels.

## The pull request step

`UseCase/BuildTask/PullRequestStep::outcomeOf(BuildTaskRequest, AcceptedChange, PushedBranch): EndedStep` (#2298, part 2 of #2016) is the last `BuildStep` case, `pull_request`, and runs only after a passed push.

`run()` hands it the same `AcceptedChange` as the push step and the `PushedBranch` the push step returned (the text without a title cannot reach it, because the push step failed on it already).

It builds the same `BranchPushRequest` and calls `BranchPush::openChange()`, which takes the lock the push takes (a busy lock is `BranchNotPushed`, `another push of this branch is running`), and takes the head from the `PushedBranch` the push step returned (never signed again, because a main that gained one of the accepted commits since signs to another commit). It refuses:

- a head without a `branch_pushed` record (`this head of <branch> is not pushed yet, so no pull request is opened`);
- one the remote branch no longer holds (`the remote branch <branch> moved since this head was pushed`);
- one whose pull request another run wrote, or tried to, after this run's push (`a later run wrote the pull request of <branch> since this head was pushed`);
- one pushed for another main than the mirror's `HEAD` names now (`the main of <branch> changed since the push`);
- one whose main the remote no longer names as its default branch (`the remote's default branch is not the main of the repository ...`, see [Branch push](branch-push.md#steps)).

Only then does it ask the forge (`ChangeOpening`) to open or update the pull request of the branch with the title and body, writing `change_intended` and `change_opened` around it (see [Branch push](branch-push.md#the-pull-request)). The container's `ChangeOpening` is `GitHubChangeOpener`, so the pull request is opened under Intakt's GitHub App.

It returns the step's `EndedStep`: passed with the `ChangeId` `openChange()` answered (`EndedStep::ofPullRequest()`) when the pull request is open, and failed with the message of a mirror that cannot be named (`BuildCheckoutFailed`), a refusal or failed record (`BranchNotPushed`), a text that trips the secret scan (`ChangeTextHoldsSecret`) or a forge write that fails (`ForgeWriteFailed`) otherwise.

`run()` records it, so the passed step's event holds the `ChangeId` as `change`, beside the ledger's `change_opened`. `change_opened` names the branch and not the issue, so the step's event is what ties the issue to its pull request for [a second run](#a-second-run). A failure is not retried here; the branch stays pushed. Nothing here merges, reviews or labels: the pull request is reviewed like any other.

`Git/Infrastructure/GitBuildCheckout` implements `BuildCheckout` by calling `UpdateMirror::update()` (for `updateMirror()`), `UpdateMirror::refresh()` (for `refreshMirror()`, the same update without the disk floor check), `MakeBuildClone::make()` and `TakeCheckedHead::take()`, and answers `mirrorOf()` with `Mirrors::pathOf()` (`var/mirrors/<project>.git`). `Git/Contract/BranchHead` refuses a head that is no lowercase object id (`ObjectIdMalformed`, an `InvalidArgumentException`), because a refspec takes a ref name or an option as readily; `TakeCheckedHead` then runs `git fetch --quiet --no-tags --no-write-fetch-head --update-head-ok -- <mirror> +<head>:refs/heads/<branch>` over `file` only and `git reset --hard --quiet` in the clone; a failed call is a `CheckedHeadNotTaken`. Every failure of these (a refused project name or branch, `ProjectNameRefused` or `BranchNameRefused`, `MirrorNotUpdated`, `NetworkGitFailed`, `BuildCloneNotMade`, `CheckedHeadNotTaken`, `RepositoryAttributesRefused`, a filesystem error, and for the mirror a failure of Symfony Lock such as a lock that cannot be acquired) becomes one `BuildCheckoutFailed` with the same message, so Build never imports a use case of Git. A failure of Symfony Process in any of them (a local git call that is killed by a signal, runs into the 60 seconds a local call gets, or cannot run) becomes a `BuildCheckoutFailed` with fixed words (`git was killed by signal <n>`, `git timed out after <n> seconds`, `git could not run`; `BuildCheckoutFailed::stopped()`) and without the caught exception as its cause, because that exception's message holds the whole command line. The [disk floor](disk-floors.md) check of the mirror and the clone reads free inodes with `df` through Symfony Process; `UpdateMirror` and `MakeBuildClone` catch a `df` that runs past its 10 seconds themselves and throw their own failure with fixed words (`The free space of <folder> cannot be read: df timed out after 10 seconds.`), so the step names `df` and never reads as a git timeout. Each of these is therefore a failed step with its event in the ledger, never an exception that leaves the run. A Symfony Process exception that extends `InvalidArgumentException` is a failure of Symfony Process like the others and becomes `BuildCheckoutFailed::stopped()`; any other `InvalidArgumentException` from inside these calls is a programming error and passes through `GitBuildCheckout` unchanged.

`run()` reads the task first (after the remote check above), then runs the `BuildStep` cases in their declared order, so the enum is the one list of the steps.

The run stops at the first step that fails, with that step's own message in `BuildTaskOutcome` (`last`, `failure`, `task`, and `hold`, set only for a rework the build job left unchanged for a change outside it, with `pullRequestHead`, the head it belongs to ([Holds](build-rework.md#holds)); `passedSteps()` lists the steps before it), and runs no later step.

A parked task stops at the build job too, with no failure: `BuildTaskOutcome::parked()` is true for an outcome without a failure whose `last` is the build job, and `passedSteps()` then lists the steps before the build job.

The bundle and the pull request text of the build job, the `AcceptedHandBack` of the hand-back check and the `PushedBranch` of the push step reach the later steps as locals of the run, never properties, because a worker keeps the service between runs.

A run whose steps all pass ends after the pull request, with `last` the `pull_request` step and no failure. Nothing is retried here: a failure is recorded and the run ends.

## A second run

One run builds one task, so a run for an issue that already has an open pull request of this install is refused at the `task` step (#2299).

A later run's build job counts the earlier ones: just before the job starts, `BuildTask` reads `EarlierBuildJobs::of(<the run>)` and hands the `TaskSoFar` to the job on `BuildJob::$earlier`, which the watch adds to the job's own time and tokens for the per-task total ([Earlier build jobs](build-allowance.md#earlier-build-jobs)).

`OpenPullRequestOfTask` reads, in one `Ledger::readOfKindsMentioning()` in ledger order, the task's `build_step_ended` events (the task as the payload spells it) and the `branch_pushed` events (`"head":`); the decoded `project`, `task`, `step` and `outcome` decide. It takes the `change` of every passed `pull_request` event of the task, of any earlier run.

It also takes the pushes of every passed `push` event of the task: its `branch` and `head`. A row recorded before the push row named both is tied to the project's `branch_pushed` events since the previous step row of its run, only those of its `branch` when it names one. Its own push is among them, because the run records the step as soon as the push returns.

A push in that window that another task's passed `push` event names by `branch` and `head` is left to that task, whether that event comes before or after the older row. Another task's push in that window whose row names no head (also an older row) can still be taken, so such a retry can be refused with that task's pull request.

It then takes the `change` of every `change_opened` event of the project on one of those pushes (the same branch and head) or on the requested `<branch>`. So a pull request another task later opened on a branch the task pushed is not the task's.

Each branch is read as the payload spells it, invalid UTF-8 replaced, so an argument that is not UTF-8 only fails to match. This finds a pull request whose passed `pull_request` event was recorded before the step wrote `change`, and one of a run cut off after `change_opened`.

So a retry on another `--branch` is refused too while the earlier pull request is open. Without any change it asks the forge nothing.

Otherwise it asks `OpenChanges::listOpen(<project>, null)` (the forge's contract, `GitHubWatchReads` in the container), because the ledger records no closed or merged pull request. A listed change whose id matches a recorded one, compared without letter case, is the open pull request; the refusal names the recorded id. A pull request that was closed or merged lets the next run go on.

Below the GitHub reserve that listing goes through `BudgetReserve::admitListing(<project>)`, the same slot as the watcher's listing of the project. It takes that slot for the current watcher tick, so a manual run can push back the watcher's next listing, or is itself refused with the rate limit's message when the watcher took the slot first ([GitHub App identity](github-app-identity.md)).

The check runs in `TaskAdmission`, under the task's start lock, so the refusal is a failed `task` row like the other admission failures. The lock covers admission only: two runs that both pass admission before either opened its pull request are not kept apart here.

The refused run is the task's latest run, so `intakt:status` and the task page show it: `task` `failed` with the refusal (the page says `Stopped at task: <failure>`). Nothing here closes, updates, comments on, merges, reviews or labels the open pull request.

## The ledger

Each step appends one `LedgerEventKind::BuildStepEnded` (`build_step_ended`) event with this JSON payload:

- `project`, `task` (the issue number as text).
- `run`: a random UUID v4 in RFC 4122 form, taken once per `run()` by `UseCase/BuildTask/BuildRun::startedFor()` before the issue is read, so every step row of one run carries the same id and the task page can keep two overlapping runs of a task apart.

  Which run is the latest is the order of their first rows (the `task` row) in the ledger, which the start lock of the task step keeps in the order the runs recorded their `task` step, never the order of the ids or the clock; `BuildRun::stepPayload()` writes this payload for `run()` and for `ParkedTasks::park()`.
- `step`: `task`, `mirror`, `clone`, `build_job`, `hand_back_check`, `pre_push_check`, `push` or `pull_request`, a `Build/Contract/BuildStep` case.
- `outcome`: `passed` or `failed`, a `Build/Contract/BuildStepOutcome` case. Its third case, `asked`, is written only by `ParkedTasks::park()`, for the `build_job` step of a parked task, in place of the event `run()` would append (see [The parked-task record](#the-parked-task-record)).
- `failure`: the message, or null.
- `stop_cause`: for the `build_job` step of a job whose session was stopped, the `Build/Domain/BuildStopCause` value from `BuildJobOutcome::$stopCause`, or from `BuildJobEndFailed::$stopCause` for a job-end failure, whether the step passed, failed or was `asked`; otherwise null (see [When a build over its allowance stops](build-allowance.md#the-ledger-names-the-cause)).
- `cause`: only in a row that records why the outcome is not a merge, an `OutcomeCause` value (see [Outcome causes](outcome-causes.md)); absent otherwise, so readers treat a missing key as no cause.
- `usage`: for the `build_job` step of a job the runner ran, `reading` and the four token counts from `BuildJobOutcome::$usage`, read from `usage.log` in a separate process, whether the step passed, failed or was `asked`; otherwise null (see [Build usage](build-usage.md#where-it-goes)).
- `context`: only for the `build_job` step of a job that handed back `context.log`, whether the step passed, failed or was `asked`: `reading` (`read` or `malformed`) and, when read, `first_turn_tokens`, `tool_results`, `tool_result_bytes` and `largest` (each with `tool`, `shape` and `bytes`) from `BuildJobOutcome::$context`; absent otherwise (see [Build context](build-context.md#where-it-goes)).
- `model_changes`: only for the `build_job` step of a run that [went on with another vendor's model](#a-build-at-its-accounts-limit), whether the step passed, failed or was `asked`: a list in the order of the changes, each `{"from": …, "to": …}` with `provider`, `model` and `tier` on both sides, from `BuildJobOutcome::$modelChanges`; absent otherwise, so readers treat a missing key as no change. No reader uses it yet.
- `check_seconds`: only in a `pre_push_check` row whose check job ran, passed or failed: the whole seconds `CheckHeadInJob` measured around the job alone, carried as `PrePushResult::$checkSeconds`. It stays when the step failed after the job: the text round, an unrecorded job event written after the container ended, a bundle file that could not be removed. A step that failed before the job started, or in another exception during it, has none (see [Full check runs per task](check-runs.md)).
- `change`: only in a passed `pull_request` row: the id of the pull request the step opened or updated (`ChangeId::$value`, for GitHub the pull request's address), which [a second run](#a-second-run) reads.
- `next`, `branch` and `head`: only in a passed `push` row: `next` is `pull_request` (see below; a rework run's push row has none, because the run ends there), `branch` the `<branch>` the run pushed and `head` the signed head it pushed, which [a second run](#a-second-run) reads.

`UseCase/BuildTask/EndedStep` holds the step, outcome, failure, stop cause, usage, check seconds, change, branch, head, outcome cause, context figures and model changes one row records (`EndedStep::ofBuildJob()` takes the stop cause, usage, context figures and model changes from the job's outcome, `EndedStep::ofPrePushCheck()` the failure and check seconds from the `PrePushResult`, `EndedStep::ofPush()` the pushed branch and head, `EndedStep::ofPullRequest()` the opened pull request's `ChangeId`).

`EndedStep::ofFailedChecks()` and `EndedStep::ofConflict()` give a failed step its [outcome cause](outcome-causes.md). A `MainConflicts` outcome of the push makes `PushStep::outcomeOf()` return such an `EndedStep`, with the conflict cause, in place of the failure text.

`UseCase/BuildTask/AskedQuestion` pairs an accepted question with the outcome of the job that asked it, for the parked (`asked`) or refused (`failed`) row. The issue's title and body, and the pull request's, are never in the payload.

A ledger that does not record an event stops the run with `BuildStepNotRecorded` before the next step. `intakt:status` shows the latest of these events of each task's latest run in `lanes.build`, a parked task as `build_job` `asked` with its parked question (see [Status read model](status.md)), and the dashboard's task page `/tasks/<project>/<task>` shows the steps of the task's latest run and the question of a parked one (see [Dashboard](dashboard.md)).

Both show the push and pull request steps like any other: a run through the pull request as `pull_request` `passed` (the page says `Every step passed.`), a run stopped at either as `failed` with the step's failure text, redacted (the page says `Stopped at push: <failure>` or `Stopped at pull_request: <failure>`).

Only a passed `push` row of a run that goes on to the pull request step carries `next` (`pull_request`); one without it was recorded before the pull request step existed, or by a [rework run](#a-rework-run), so readers count that run as finished (the page says `Every step passed.` and the board shows no build running).

## A rework run

`BuildTask::rework(BuildTaskRequest, ListedIssue, Rework)` (#4396, part 3 of #1817) is what `intakt:build:rework` calls after it assembled the input ([Rework](build-rework.md#the-rework-run)). The request's `<issue>` is the pull request's task, `<branch>` its head branch and `<head>` the sent-back head the decision accepted (`BuildTaskRequest::acceptedHead()`, below); the `ListedIssue` is the task the input was assembled with. It refuses another remote as `run()` does, then starts with `BuildRun::reworking()`, which keeps the `Rework`, under the same start lock.

The request carries them as `pullRequest` (`BuildTaskRequest::$pullRequest`, #5177, null for `run()`): a `Contract/PullRequestHead` of the decision's `ChangeId` and `CommitId`, the pair `ReworkInput::$sentBack` carries. It is the request's only head: `acceptedHead()` is its hash, which the clone and the hand-back check use until a [hand-off at a limit](#a-build-at-its-accounts-limit). `BuildRun::reworking()` keeps the same pair as `BuildRun::$pullRequestHead`, so a question the run parks names the head the clone held ([The parked-task record](#the-parked-task-record), `BuildRunTest::testAReworkClonesTheHeadItsParkedQuestionBelongsTo`).

- **Task:** `TaskAdmission::reworkOf(BuildTaskRequest, ListedIssue)` does not read the issue again: the input already read it as open (`TaskOfChange`). It refuses an umbrella, without the open pull request check of `taskOf()`, because the open pull request is the one reworked, and returns the task it was given, so an edit after the input was assembled does not change the brief or the task kind, and no forge failure after the decision ends the run here.
- **Clone:** `BuildTaskRequest::cloned()` is a `Git\Contract\BranchHead` of the branch and `<head>` (a plain branch name without a `pullRequest`, as in `run()`), and `BuildCheckout::makeClone(<project>, <branch or BranchHead>, <folder>)` hands it to `MakeBuildClone` as a `TaskBranch` with that `head`.
- **Head check:** after the fetch, `MakeBuildClone` reads the branch in the clone. When it is not at `<head>` (the branch moved after the decision), the clone is removed and the step fails with `the branch <branch> is at <commit>, not at the head <head> the build was asked to start at`.
- **Deleted branch:** a branch the mirror does not hold (deleted after the decision, also when main now holds `<head>`) is never started at main: the step fails with `the mirror holds no branch <branch> at the head <head> the build was asked to start at`. So the build job only ever starts at the sent-back head.
- **Build job:** the tier comes from the routing rules as in step 4 (the task's labels, no paths, setback or escalation). Unlike the brief of `run()`, the brief carries the `Rework`, so `DeveloperPrompt` adds the fenced owner's note, act list, other reviews, failed check names and published text.
- **End:** `BuildRun::stepsAfterTheTask()` leaves out `pull_request`, so the run ends at a passed `push` (`BuildTaskOutcome::$last` is `push`) and opens or updates no pull request. The forge shows the new head on the open pull request; its title and text stay as they are.

The hand-back check requires the sent-back head as its base (after a [hand-off at a limit](#a-build-at-its-accounts-limit), the head this run pushed): when the base it read is not exactly `<head>` (the branch moved, or was deleted and a mirror refresh pruned it), the step fails with `the branch <branch> is not on the sent-back head the rework was accepted for, so nothing is pushed` (`BuildTaskTest::testAReworkWhoseBranchWasDeletedAndPrunedFromTheMirrorBeforeTheHandBackCheckPushesNothingAndDoesNotRecreateTheBranch`).

The push is then leased on the remote tip it read, which must be that head, and refused when the new head does not build on it (`git merge-base --is-ancestor`), so a moved or deleted branch is neither overwritten nor recreated, as [Branch push](branch-push.md) says.

## The parked-task record

Issue #2961 (part 1 of #2673) stores the question a build ends with; #2962 (part 2) has `BuildTask` call it when the build job's outcome carries an accepted question, and #3552 when a bug task misses a part (see [the build job step](#the-steps)). `BuildTask` opens no transaction around the run, so `park()` never meets one of the caller's. `UseCase/BuildTask/ParkedTasks::park(BuildRun, BuildQuestion, ?BuildJobOutcome)` writes a `Domain/ParkedTaskRecord` row to the table `build_parked_task` (mapping `Build` in `config/packages/doctrine.yaml`, migrations `Version20261120110000` and `Version20261125190000`): `project` and `task` (the issue number, an integer) as the primary key, so a task has at most one row, the accepted question's `question` (a JSON string), `choices` (a JSON list of strings) and `recommendation` (a JSON string), `parked_at` (the clock's time in UTC) and `run` (the id of the run that parked it; null only for a row parked before the column existed, which no reader shows and any run replaces or clears). The texts are stored as JSON, because `BuildQuestion` keeps a NUL character inside a text, which PostgreSQL's `text` cannot store and a JSON escape (`\u0000`) can. A task parked again replaces its row, unless a run that started later parked it: two runs of a task can overlap, so an older run's parking then leaves the newer run's question and only records its own `asked` step and `task_parked` event. Which run started later is the order of their first `build_step_ended` rows in the ledger; a stored run without such a row counts as earlier. The row and the order are read before the transaction, and the replaced row is deleted only as it was read (by its `run`), so a parking whose row another run wrote in between meets that row's primary key, rolls back, reads the row again and decides again by the same order (an earlier run's row is replaced, a later run's is kept); after three such conflicts it throws `TaskNotParked`. `park()` refuses to run inside a transaction the caller opened (`TaskNotParked`, before any write and without touching that transaction), because there its commit would only release a savepoint and the caller could still roll the question and the event back. In the same transaction it appends the `build_step_ended` event of the `build_job` step with the run's `run` id, the outcome `asked`, the failure null, the stop cause of a stopped job (null otherwise, also for a bug task parked before any job ran) and the job's usage (null for a task parked without a job outcome), then a `LedgerEventKind::TaskParked` (`task_parked`) event (#2674, part 3 of #1696) with the payload `project`, `task` (the issue number as text) and `run` (the id of the run that parked it); like every step's payload, both name the task by number and hold no question text. The row is written with one insert on the connection (`Connection::insert()`, after a `delete()` of the row it replaces), not through the entity manager, because the row then stays out of the entity manager's identity map, which `resetManager()` throws away after a failed parking (see below).

Migration `Version20261215120000` (#5177) adds two nullable columns: `change_id` (at most 255 characters) and `head_hash` (at most 64 characters), the pull request id and full commit hash of the run's `BuildRun::$pullRequestHead`. Both are null for a first build and for a row parked before the columns existed, which are not backfilled.

A parking that fails stores neither the row nor the event and throws `UseCase/BuildTask/TaskNotParked` with fixed words and no cause (`Issue <n> of project "<project>" was not parked: the database did not store its question`), because the database's message may quote the question. This covers a database that cannot be opened, a failed insert, an event the ledger did not record and a commit the database refused.

On SQLite a commit is refused (`database is locked`) when another connection holds a read transaction; DBAL then counts the transaction as ended while the driver keeps it open (`upstream/dbal-failed-commit-leaves-transaction-open/`), so `rollBackWhatTheRefusedCommitLeftOpen()` rolls back the PDO connection when it is still in a transaction (only PDO drivers) and then closes the DBAL connection, which opens again on its next use.

The close resets DBAL's count of open transactions, which can also outlive a transaction the database rolled back itself (an SQLite `RAISE(ROLLBACK)` during the ledger's insert left DBAL counting two levels with no transaction open); on a driver other than PDO, an open transaction ends with the connection the close drops.

It returns at once when the connection is not open, and swallows a failure of the rollback (`Doctrine\DBAL\Exception` or `PDOException`), so the caller always gets `TaskNotParked`.

After every failed parking `park()` calls `ManagerRegistry::resetManager()`, so nothing the rollback took back stays managed; the `asked` event record is already released by `DoctrineLedger`, which keeps no record of a rolled-back row ([Ledger](ledger.md)). The reset is an accepted trade-off: the default entity manager is shared, so it also throws away every change that another holder of that manager had not yet flushed.

`ParkedTasks::clear(BuildRun)` (#2674) deletes the task's row on the connection when the given run or a run that started before it parked it; a question of a run that started later stays, and a task without a row is no failure. `BuildTask` calls it when a later run's build job built (the question it parked with no longer says where the task stands), before that step's `build_step_ended` is appended, and writes no event of its own: the `passed` build job step records it. A delete the database refuses throws `UseCase/BuildTask/ParkedTaskNotCleared` with fixed words and no cause (`Issue <n> of project "<project>" is still parked: the database did not remove its question`), which fails the build job step.

The pull request and head come from the accepted rework decision, never from a later forge read, so the question belongs to the head the run was told to fix, or to the one it pushed itself at a limit (`BuildRun::pullRequestHeadAfter()`). A replacing parking writes the whole row, so a newer run's question on the same head keeps the pair, one on another head names that head, and one of a first build leaves both columns null.

A question stays associated until it is gone: cleared by a later run whose build job built (before its hand-back check and push), or replaced by a newer run's question that names no head or another head.

`ParkedQuestions::tasksOf(project)` gives a `Contract/ParkedTask` (the number) for each task parked in a project, lowest first, which the Maintainer's flow report reads as the tasks waiting on a session ([Maintainer](maintainer.md)).

The readers of the row go through `Contract/ParkedQuestions::of(project, task): ?ParkedQuestion`. `Infrastructure/StoredParkedQuestions` implements it: it reads the row on the connection, decodes the three JSON texts itself, to objects so that `{"0":"a"}` is no list, and uses the connection's type conversion only for `parked_at`. It gives the `question`, `choices` (a list of `Contract/ParkedChoice`, each with its `text`, in stored order), `recommendation`, `parkedAt` and `run` of a parked task, and `pullRequestHead` (a `Contract/PullRequestHead`, null when both `change_id` and `head_hash` are null).

It gives null without a row or for a row outside the shape the parking writes. `BuildQuestion::fromStored()` applies the rules an accepted question passed and refuses:

- a question or recommendation that is no JSON text, is empty or is not trimmed;
- choices that are no non-empty JSON array of such texts or name one twice;
- a recommendation that is not one of the choices;
- texts whose shortest hand-back (the three keys as JSON, escaped only where JSON must escape) is longer than `BuildQuestion::MAX_BYTES`, which no accepted hand-back can hold.

A time that does not convert, a `run` that is no UUID, and only one of `change_id` and `head_hash` or a value no `ChangeId` or `CommitId` takes (an empty id, a hash that is not full lowercase hexadecimal) give null too.

The status (`lanes.build`, see [Status read model](status.md)) and the task page (see [Dashboard](dashboard.md)) read it only for a task whose latest step is `asked`, through `Dashboard/Infrastructure/ParkedQuestionTexts`. That class takes the ledger's task text only as the plain digits of a whole number from 1 (no space, sign or leading zero), gives the question only when its `run` is the run the reader shows and redacts every text with `Platform/Contract/Redactor`, because the builder wrote them.

Tests: `ParkedTasksOnSqliteTest` (`persistence` group, the install's database, the refused commit on SQLite only: a parked task stored with its question, choices, recommendation and time, its `asked` step and its `task_parked` event; a cleared task losing its row while another task keeps its own; clearing a task that is not parked; an older run parking or building after a newer one parked leaving the newer question, and the newer run in both orders replacing or clearing the older one; an older run parking between a newer run's read and write leaving the newer question, and a row replaced at all three attempts leaving the task unparked; a row without a run; a clearing the database refuses failing with the fixed words and no cause; a task parked again keeping one row with the newer question; a question with a NUL character inside its texts stored whole; a parking inside a caller's transaction refused before it writes, leaving that transaction open; a transaction the database rolled back itself (an SQLite trigger) leaving no transaction open and the earlier question stored; a commit refused by a reader's shared lock leaving no row and no `asked` event, after which the real `DoctrineLedger` records a failed step, also when an earlier test left the file in WAL mode, because the test resets the journal mode first; a ledger that answers `AppendResult::failed` leaving the task unparked with no row, no event and no transaction open; a database that cannot be opened leaving the task unparked with the fixed words), `BuildTaskParksOnSqliteTest` (`persistence` group, the install's database: a build job that ends with a question parking the task with its row, its `asked` step and its `task_parked` event after three passed steps and running no later step; the command printing the passed steps and the parked line, never the question, and exiting with 0; a bug task with a missing or an empty part parked with a question naming it and running no job; a bug task with all four parts and a task without the `bug` label going on to the job; a build job stopped for each `BuildStopCause` that made no commit stored with the cause in its failed `build_job` row; a job stopped for `runaway_ceiling` whose end event was not recorded stored with that cause and the unchanged failure text in its failed row; for `no_progress`, a stopped job that asks a question keeping its cause in the `asked` row, and one whose question cannot be stored keeping it in the failed row, the latter on SQLite only, because its trigger that refuses the parked row is written in SQLite, so it is skipped on the other engines). `BuildRunTest` (the step payload naming each stop cause by its value, a null stop cause for a step that was not stopped and for an `asked` one). `BugReportTest` (the four parts read from headings, underlined headings and bold labels, also in a numbered list; a numbered or underlined label of another section ending an empty part; a `---` after a blank line no heading; a fence opened in a comment or a comment opened in a fence hiding nothing after it; a fence indented in a list item; a fence in a list item ending with the item; backticks in indented code and a fence indented three spaces; a closing fence four spaces, a tab or four columns past a list item's content being content, and one at zero to three columns closing, outside a list and in a list item; an external block's and a comment's closer closing at any indentation; a `<!--` in inline code opening no comment, and a comment after inline code still removed; an underlined heading in a list item no part; a bold label in four-space indented code still a part; a heading in a list item ending an empty part; a 16,000-line paragraph read in under two seconds; three backticks with more on the line no fence; a missing or empty part named in order; an empty last part before `**Acceptance:**`; a part holding only an HTML comment; parts inside a fence or an external block; `## Must keep working ##` with nothing under it; `## Must keep working assumptions` and `## When I open the page` no part; `**When** I open it` a part; a plain `Word:` line not ending a part; only the `bug` label making a bug task; the question naming the missing parts), `StoredParkedQuestionsTest` (the parked-task table alone in an in-memory SQLite database: a parked task's question, choices, recommendation and time; its choices as `ParkedChoice` objects in stored order; no question for another task or project; no question for each malformed row).

Tests of the pull request head (#5177) in `ParkedTasksOnSqliteTest`: a rework question stored with its pull request and head; a newer question on the same head keeping them, on another head naming it, and without a head clearing both and staying readable by task; an older rework run parking after a newer one keeping the newer pair; a later run that built clearing the question.

In `StoredParkedQuestionsTest`: a rework question's pull request and head; a row with a run and no pair still read by task; no question for a half or malformed pair. `ReworkPushesOnTheContainerTest` (`persistence` group): a rework that asks storing the decided pull request and head, and a later rework whose build job built clearing it.

`BuildRunTest` also covers `change` in a passed `pull_request` row and not in a failed one, and `branch` and `head` with `next` in a passed `push` row and neither in a failed one.

## Started by the build lane

Issue #4501. Once a build slot's claim of a task without an open pull request committed, the fill dispatches `Build\Contract\BuildClaimedTask` (project, issue, slot, `claimedAt`) to the `async` transport ([The build lane](lanes.md#the-build-of-a-taken-claim)). `UseCase/BuildTask/BuildClaimedTaskHandler` builds the `BuildTaskRequest` and calls `BuildTask::run()`, so the steps and the ledger rows are those of `intakt:build:task`, and the handler writes no row of its own. Builder's choices, from the project's configuration:

- The remote is `https://github.com/<owner>/<name>` of the project's `watch.github` entry (`ConfiguredRepositories::nameOf()`), the address `PushRemoteCheck` accepts.
- The image is the project's `review_job.image` (`ReviewServices::JOB_IMAGES`), because a build job, like a review job, needs the project image with the job tools.
- The branch is `intakt/issue-<issue>` (`BuildClaimedTask::branch()`, from `BuildClaimedTask::FRESH_BRANCH_PREFIX`), under the prefix branch cleanup treats as Intakt's own. The lane's claim key is derived from the same branch, so a fresh build of issue 7 and a rework of a pull request on `intakt/issue-7` cannot hold two slots.
- The folder is new for each build: `var/builds/slot-<slot>-issue-<issue>-<12 hex digits>` (the parameter `intakt.build.clones_directory`, `BuildServices::CLONES_DIRECTORY`), because the clone step refuses a folder that exists. The handler removes it in `finally` once the run ends, whether it passed, failed or threw.

A project without a `github` entry or without a `review_job` image throws `ClaimedProjectNotConfigured`. A `PushRemoteRefused` from the run, any failure after the run's first ledger step, a finished mark that cannot be written and a slot release that cannot be queued throw `ClaimedTaskNotBuilt`.

Both are an `UnrecoverableExceptionInterface`: Messenger moves the message to the `failed` transport without a retry, because a missing setting stays missing and a retry of a run would start the whole build again in a new folder. A run that ends at a failed step is acknowledged; its steps are in the ledger.

The `async` transport hands a message out again after its `redeliver_timeout` (5400 seconds), which a long build can pass.

So the handler holds the `LockFactory` lock `build-claimed-task-<sha256 of the length-prefixed project and the issue>` for the whole run, taken without waiting on the shared file lock store.

A copy handed out while the build still runs usually never reaches the handler: the consumers take messages through `Platform`'s `TrackedAsyncReceiver`, whose `holdOrSkip()` skips a row whose delivery lock the original consumer still holds, and whose `stillQueued()` skips a row that consumer settled during the fetch ([Queue recovery](queue-recovery.md)).

The per-task lock is the fallback for a copy that does reach the handler: that copy finds it held and throws `ClaimedBuildStillRunning` (recoverable, retried after ten minutes), so the transport row is not acknowledged as done. The [check for stranded claims](lanes.md#stranded-claims) holds the same lock while it decides about a claim.

Under the per-task lock the handler also holds its claim's running marker (`ClaimRunLock`, keyed by project, task, slot and claim moment) until the run ends, so a deploy can tell a running build from a slot held for parked work ([Lanes](lanes.md#a-deploy-waits-only-for-running-builds)).

With the marker taken and before the check under the lock, it asks whether a deploy found the install idle. Then, or while the round-start lock is busy, it throws `ClaimedBuildHeldBack` (recoverable, retried after ten seconds and not counted as one of the build's retries), so a queued build does not start under a deploy's command and keeps its slot ([Lanes](lanes.md#a-deploy-waits-only-for-running-builds)).

A run that returns or stops is marked in `FinishedClaims` (the `build_finished_claim` table, kept across cache clears) before the lock is freed, so a copy handed out after it builds nothing. A worker that died marks nothing and frees its lock, so its returning copy builds once. A failure before the first step (`NewestBuildStep` unchanged), a refused first append included, leaves no mark and is retried; an unreadable ledger counts as started, and the failure names its read error.

Once `run()` ended, the handler tells the lane how, before it writes the mark: `BuildTaskOutcome::parked()` is `BuildEnd::Asked`, `failed()` or a crash after a step is `Failed`, a refused push remote is `NotStarted`, anything else `Pushed`. For any other message that fails for good, the listener `ReleaseSlotOfFailedBuild` releases the slot and marks the claim, so no later delivery builds it. Either way the lane moves the task on and gives the slot its next task ([The slot after the build](lanes.md#the-slot-after-the-build)).

Before all this, and again under the lock, the handler asks `Lanes\Contract\HeldClaims::standingOf()` whether the slot still holds the claim taken at `claimedAt` and the task is still eligible by the pick's rule; a released claim or a task no longer eligible builds nothing. A claimed rework queues no build yet (#4688).

Tests: `BuildClaimedTaskHandlerTest` covers each case of the handler above, and `QueuedBuildDuringADeployTest` those of a deploy; `ReleaseSlotOfFailedBuildTest` covers the listener; `AsyncDeliveryRecoveryOnSqliteTest` covers the receiver's skips.

## The door

The command prints `<step> passed` for each step that passed, then `title <title>` once the task was read, and for a failing step an error block `<step> failed: <message>` and exit code 1. A parked task prints the steps before the build job, the title and a warning block `build_job asked: the task is parked until its question is answered`, and exits with 0, because the run did what it should; the question itself is never printed, because the builder wrote it. An issue number that is not a whole number from 1 to 999999999, a missing `--remote`, `--branch`, `--directory` or `--image`, a `--remote` outside the configured GitHub repository (`PushRemoteRefused`, printed with no `<step> passed` line) and a step the ledger did not record fail with a message and exit code 1.

The title is untrusted text, so it is never printed as it is: each control character (`\p{Cc}`: C0 such as ESC and BEL, DEL, and C1 such as CSI) is printed as `?`, because it would drive the operator's terminal, and the console formatter's tags are escaped (`OutputFormatter::escape()`). A title that is not UTF-8 keeps only its printable ASCII (`0x20` to `0x7E`), every other byte printed as `?`.

`GitHubIssueReads` is the container's `IssueReads` in `dev` and `prod`; in the test environment `tests/Core/Build/services.yaml` replaces it with `RecordedIssues`, which serves the file `BUILD_RECORDING` names (a JSON list of issues in GitHub's shape, `milestone.due_on` included; a file of the form `{"fails": "<message>"}` fails every read with `ForgeReadFailed`), so the command runs on an install without GitHub (`intakt:queue:show` lists the same file, see [Work intake](work-intake.md#the-intaktqueueshow-command)).

The same file gives `RunBuildJob` the `ScriptedCliJobRunner` instead of `ContainerJobRunner`. When `BUILD_JOB_CLI` is set, it runs the real `build.sh` on this machine with that folder's `claude`, or its `codex` for a `codex` tier, and keeps there what the job got. The proxy's entrypoint and login gateway run beside it, before a local stand-in for the vendor (`tests/Core/Job/LocalEgressProxy.php`). It needs an absolute folder without a colon; the scripted CLI is executable and starts with the line `#!/bin/sh` and a Unix newline.

`ScriptedCliJobRunner` looks at the running job's output every half second and sends the script the watch's stop, as the real runner does.

Around it, `ReadingDuringJobRunner` stores the weekly readings of the file `BUILD_JOB_READINGS` names while the job runs (a JSON list of `after` in seconds, `account`, `used` and `resets`), so a build's weekly share can be shown without a vendor; without the variable it stores none.

When `BUILD_JOB_CLI` is empty, it hands the job to `ScriptedJobRunner`, which serves the files of the folder `BUILD_JOB_OUTPUT` names as the job's output (exit code 0), so the build job step runs without a container engine or a model.

The file gives `CheckHeadInJob` and `DependencyJobs` the `ScriptedJobRunner` itself, so the pre-push check and `intakt:check:main` read `check-result` and `check.log` from that folder too, and a folder without a `platform` file leaves the check without a dependency snapshot; the review jobs keep the container runner. The hand-back check is the real `CheckHandBack` in every environment, so a scripted bundle must be one the mirror accepts.

The push is the real `PushBranch` too, so the test environment needs the signing key at `var/data/keys/signing_key` and a `<remote>` it can push to (a local git repository); only its `ChangeOpening` is replaced, by `tests/Core/Build/LocalChangeOpening`, which opens nothing, refuses no branch in `refuseForeignChange()` and answers `<project>:<branch>` as the change, opened as `Created`.

The same file gives `OpenPullRequestOfTask` and the rework decision below (and no other user, because the watcher's tests list their own recording) `tests/Core/Build/LocalOpenChanges` as its `OpenChanges`, which lists every change a `change_opened` event of the project records, because a local git remote never closes one; so a second run of the same task on such an install is refused.

It also gives the rework decision of `intakt:build:rework` the same `LocalOpenChanges` as its `OpenChanges`, and the CI runs the local git forge does not run from `tests/Core/Build/RecordedCiRuns`, which serves the file `REWORK_RECORDING` names, and the pull request text and reviews of the rework input from `RecordedChangeThread` (the file `REWORK_THREAD` names), with the task read from the `BUILD_RECORDING` issues ([Rework](build-rework.md#the-test-environment)).

Tests:

- `BuildTaskTest`, the start of a run: the task read through `readOpen()` and never the listing, a named umbrella failing the `task` step and running no other step while another task goes on, one run id for every step row of a run, the issue read and the `task` row while the task's start lock is held and the lock free after the run.
- `BuildTaskTest`, the start lock: another task's start lock not holding the run back, a start lock that cannot be taken failing the task step with fixed words and reading no issue, a start lock held by another run of the task failing the task step at once and running no other step, start lock keys of different projects and tasks never meeting.
- `BuildTaskTest`, a step that fails: a failure at each step, a mirrors folder that cannot be created, a free-space reader that throws at the mirrors folder or at the clone's parent ending the run at the mirror or the clone step, a disk that falls below a floor after the build job still reaching the check job.
- `BuildTaskTest`, the mirror and the clone: a refused attributes file in the mirror step and in the clone step, a mirror lock that cannot be acquired, a git call killed by a signal in the mirror step and in the clone step, a pull request of the number.
- `BuildTaskTest`, the build job: a ledger that does not record, a build job without a commit or without pull request text, a question that breaks the question rule failing the build job step and parking nothing.
- `BuildTaskTest`, the parked row: a question the database does not store failing the build job step with the fixed words of `TaskNotParked` and running no later step, a build job that built clearing the task's parked row and keeping another task's, a parked row the database does not remove failing the build job step with the fixed words of `ParkedTaskNotCleared` and pushing nothing.
- `BuildTaskTest`, the job and its setup: a job the runner refuses, a project without routing rules, a failed clone that runs no job, the clone, branch, image and fenced brief the job gets, a `model:strong` label choosing the tier.
- `BuildTaskTest`, a login gateway without a pass: the build job step fails with `the build job had no pass for its login gateway`, also in its row, and nothing is pushed.
- `BuildLoginOnSqliteTest`, the job's login: in nothing a command of the session can read, while the vendor gets the request signed in; redacted in a commit message, refused in a file, the pull request text and the remainder, with nothing pushed, and refused in a question's text, a choice, the recommendation and a JSON-escaped copy, with nothing parked; a question without it parked.
- `BuildLoginOnSqliteTest`, the account, on stored weekly readings of two Claude Code accounts: with the first at its ceiling, the job's one request to the vendor is signed with the second's login, and one `account_picked` row names the second as picked and the first as left out; with both at their ceiling, no job starts, nothing is pushed and the one row names no pick.
- `BuildLoginOnSqliteTest`, a limited account whose cooldown cannot be stored and that still ranks first: the build goes on with the second account. With the second at its ceiling or without a login, it ends at the limit and keeps the pushed commit and the note.
- `BuildLoginOnSqliteTest`, a build that ends at the limit with its cooldown stored, the second account at a later ceiling or without a login: `intakt:team` names the limited account's reset as the earliest. `EnvironmentAccountLoginsTest` covers the excluded account's entry and the wait, which counts the other accounts only.
- `BuildLoginOnSqliteTest`, a login the vendor rejects with a scripted 401: the next build's request is signed with the second account's login, two rejected requests leave one `account_error_reported`, the team roster shows the account as rejected, and a rejection the CLI only prints takes nothing out. `RejectedBuildLoginTest` covers a job without a login, a cooldown that cannot be stored and a logger that fails too; `RunBuildJobTest` shows that the outcome then keeps its stop cause and usage.
- `CodexBuildOnSqliteTest`, a `codex` tier: the build handed back, no token of the login readable by a command of the session, one of them refused in a file or a question, a rejected login refreshed with one more session at most, and no job when every Codex account is out or the login cannot be refreshed or protected.
- `CodexBuildOnSqliteTest`, a build at its limit: a Claude Code build goes on with Codex from the pushed commits, the note and the conversation, with no login of either vendor readable by a command of either session. A Codex build goes on with the other Codex account and never with a free vendor of a cheaper tier, also when that vendor's account ranks first.
- `CodexBuildOnSqliteTest`, the ranking at a limit (#6242), on stored weekly readings of both vendors' accounts: a Claude Code build goes on with the Codex account whose week resets first although another Claude Code account is free, and stays with Claude Code when that one resets first.
- `CodexBuildOnSqliteTest`, the model after a hand-off (#6242): a `standard` Codex build goes on with Claude Code on the model of `strong`, not of `light`. A `light` build limited on Claude Code and then on Codex goes back to Claude Code on the model of `light`.
- `CodexBuildOnSqliteTest`, what a session hands back: its usage in the `build_job` row, a stop for a repeated command, and a later run told what the limited session said.
- `CodexBuildOnSqliteTest`, the [record of a change of vendor](#a-build-at-its-accounts-limit) (#6240): one and two changes in the `build_job` row, also for a parked task, a later session that cannot run and a job that fails at its end, and none when the build stays with its vendor or the next job is refused. `BuildRunTest` holds the payload's shape.
- `BuildLoginOnSqliteTest`, a finished head refused after a limit by the hand-back check, the pre-push check or the remote: the note stays, the next run's prompt holds it, and that run's push drops it.
- `WeeklyShareOfBuildTest`, the share of the account's week: recorded for the login's account whatever the verdict, none without a gateway pass or a login, a refused write logged without failing the build. `BuildLoginOnSqliteTest` shows a finished build pushed when the logger fails with that write.
- `BuildLoginOnSqliteTest`, the recorded shares, with fixed readings during the job and a pinned clock: two builds that start on two accounts each leave one row, for their own account, although both accounts are read during both jobs. Shares of 2%, 8% and 5% on one account give a median of 0.05, and the account without a build has none.
- `BuildLoginOnSqliteTest`, no share: no reading at the start, no newer one at the end, one older than 1800 seconds at either end, and a weekly reset inside the build each leave no row and no median, while a newer reading of the same use leaves a row of 0.
- `BuildTaskParksOnSqliteTest`, a question holding the login: the failed row keeps the job's usage and names nothing of the question.
- `BuildTaskTest`, the hand-back check: an unreadable bundle and a bundle of another branch refused at the hand-back check, a scanner that cannot run, a bundle folder that cannot be made, a bundle that cannot be written leaving no file behind, a bundle file that cannot be removed after a refused and after an accepted bundle, a git call killed in the hand-back check and while the clone takes the head.
- The size stop (#5410): `HandBackCheckTest` (a head of 120001 characters failing the checks with the clone never taking it, one of exactly 120000 taken, one that cannot be measured stopping before the clone), `BuildTaskTest` (a small rework that takes the whole branch above the target leaving the published head), and `BuildSizeOnSqliteTest` (`persistence`: `intakt:build:task` on SQLite with a scripted builder and `LocalChangeOpening`, one character above the target pushing nothing and opening no pull request, exactly the target opening one).
- The remainder (#5411): `BuildTaskTest` (one ready issue filed before the push, none without a remainder, an unfilable issue pushing nothing, a secret in the title or the body filing and pushing nothing, a failed pre-push check filing nothing, a lost create answer then a retry filing once, a rework), `FileBuildRemainderTest` (a lost create answer found although the task was updated days later), `RunBuildJobTest`, `BuildRemainderTest` and `BuildScriptTest` (the hand-back of `REMAINDER.json`).
- `BuildSizeOnSqliteTest` (`persistence`): a checkout forced to 120001 characters, above the target as `precheck.sh` measures it, then the smaller head with its one ready issue, an oversized head with a remainder still stopped, a secret in the remainder's body stopping the run, and the lost-answer retry.
- `BuildTaskTest`, the pre-push check: the mirror, bundle, image and gate steps the check job gets, a failed check with its exit code and nothing of its log, a check that conflicts with current main ending at the pre-push check with fixed text and no push, the mirror updated again before the pre-push check so the check job reads main that moved during the build job.
- `BuildTaskTest`, the second mirror update: a mirror that cannot be updated then ending at the pre-push check with no check job and no push.
- `BuildTaskTest`, a check job that fails: a check job that leaves no result, one the runner refuses and one that times out at the pre-push check, a bundle file that cannot be removed after the pre-push check, a failed pre-push check that pushes nothing.
- `BuildTaskTest`, the pull request text round: a first pull request text miss ending at the pre-push check sent back with the missing items, nothing of the text recorded and the commits kept unpushed, a second miss in a row going on to the push, a body over the cap sent back.
- `BuildTaskTest`, the text round that fails: a failed check job recording no text line, a lock store that fails and a ledger that cannot be read in the text round ending at the pre-push check with fixed words and no push.
- `BuildTaskTest`, the whole run: all steps passing with the clone on the checked head, the head in the mirror and the branch on the remote signed, and the pull request in the `pull_request` row only.
- `BuildTaskTest`, a second run: a second run for an issue whose pull request is still open refused at the `task` step with nothing else built, pushed or opened, also on another branch; one whose pull request is no longer open going on past the `task` step.
- `BuildTaskTest`, a rework run: the job starting at the sent-back head, a new signed head on top of it with no second pull request, one row per step ending at a push row without `next`, the other reviews fenced in the job's prompt.
- `BuildTaskTest`, a rework run that stops: a failed pre-push check pushing nothing, a branch moved on the remote during the job (refused at the pre-push check) or after the check (refused at the push, nothing forced), a busy start lock and an umbrella ending at the `task` step.
- `BuildTaskTest`, a rework's head and task: a branch moved after the decision ending at the `clone` step with no build job; the job briefed with the task it was given.
- `MakeBuildCloneTest`: a clone asked for a head, at that head, past it (refused, no folder left) and of a branch the mirror lacks.
- `OpenPullRequestOfTaskTest`: a recorded pull request the forge still lists found in any letter case, one it no longer lists not, an earlier run's pull request counting, no forge read without a passed `pull_request` row of the task or a matching `change_opened` event (another task or project, a failed row, a row without `change`), a failing listing reaching the caller.
- `OpenPullRequestOfTaskTest`, the branches: a pull request of the requested branch, of the branch a push row names, or of the push before a push row without a branch found on a retry on another branch, also with another task's push in between; other tasks' and projects' branches asking nothing; a branch argument that is not UTF-8.
- `OpenPullRequestOfTaskTest`, the heads: another task's later pull request on a branch the task pushed not taken; an older push row tied to no push before its run's previous step row, nor to a push another task's push row names.
- `TaskAdmissionTest`: the refusal's words, an issue whose pull request closed admitted, a listing that fails giving its message, an umbrella refused before the forge is asked; a rework admitted with its given task while the issue read would fail, and a rework of an umbrella refused.
- `BuildTaskTest`, a stopped build job: a build job stopped for each `BuildStopCause` while it ran still passing the hand-back check, the pre-push check and the push, its cause named in the `build_job` row and in no other, also in the failed row of a stopped job without a commit, with a parked row the database does not remove, or whose end failed (`JobEventNotRecorded` or `DockerEngineFailed`, its failure text unchanged).
- `BuildTaskTest`, `stop_cause`: null in every row of a run without a stop and in the failed row of an unstopped job-end failure.
- `BuildTaskTest`, the push: a push the remote refuses ending at the push step with its recorded reason and no pull request, the pull request text's title and body, a text without a title pushing nothing.
- `BuildTaskTest` runs over a local git remote with the scripted job runner, a job that commits in a clone of the build clone and the real `PushBranch` with a throwaway key.
- `TakeCheckedHeadTest`: the head taken and checked out, a head that is no object id or is upper case, a head the mirror lacks.
- `GitBuildCheckoutTest`: a refused project name or branch keeping its message, an unexpected `InvalidArgumentException` passing through the mirror update, the clone and taking the checked head.
- `BuildCheckoutFailedTest`: the fixed words of a process failure.
- `BuildTaskCommandTest`: a refused second run printing its reason with no step passed and exiting with 1, the title's control characters, a failed build job, a refused hand-back, a failed pre-push check printing nothing of its log, a hand-back the pre-push check refuses, `pull_request passed` after every other step, a refused push printing its reason, a remote outside the configured repository reporting no step as passed and recording nothing, and a missing `--image` among them.
- `PushStepTest`: a branch the local git forge accepts, pushed with every commit signed, no pull request and no failure; a push it refuses giving the recorded reason and no cause; a branch that conflicts with main recording the conflict cause; a ledger that does not record `push_intended`.

  A conflict with main giving the count of paths and none of their names; an unsigned commit and a forge that refuses the branch before the push giving their message; a mirror that cannot be named pushing nothing; a lock store that fails giving the `BranchNotPushed` message and pushing nothing.
- `PullRequestStepTest`: a pushed branch getting its pull request with the text and giving its id; a branch that is not pushed getting none and giving the reason; a forge write that fails and a pull request text holding a secret giving their message; a mirror that cannot be named opening nothing.

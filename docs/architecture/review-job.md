# Review job

Plan task T58, the review job's script (#1923, part 2 of #1861) and its runner (#1862, part 2 of #1840; design: [overview](../design/05-architecture/01-overview.md), [reviews](../design/05-architecture/07-reviews.md)). A review job runs one reviewer in a [job container](job-containers.md) built from [the review job image](job-images.md#the-review-job-image), against a read-only checkout of the exact head, reaching only its vendor through the job's proxy ([Egress](job-containers.md#egress)).

`ReviewerInJob` runs `ReviewJob` on a clone of the head of its own (#2017, part A of #2012). The vendor sends it each `claude_code` and `codex` reviewer (#3401) on an install whose `INTAKT_CONTAINER_ENGINE` names an engine. The clone is removed after the job; a removal that fails leaves the clone in place and keeps the job's result and the usage it reported. Every other reviewer, and every reviewer of an install without an engine, reviews in the app's own process.

[Where a reviewer runs](review-flow.md#where-a-reviewer-runs) compares the two paths.

## In short

- **Login:** a `claude_code` login stays in the job's proxy, whose gateway signs the CLI in. A `codex` login is an input file, put into its own `CODEX_HOME`; the model gets no tool that returns it ([What a model can read of the login](#what-a-model-can-read-of-the-login)). Both are redacted from all that is stored or posted.
- **Stage:** a failure says whether it came before or after the CLI. Anything that shows the CLI (its start or exit line, or an answer) counts as after; so does an output that cannot be read.
- **Usage:** a failure after the CLI carries what the events report, so the call can be settled.
- **Reads:** `readFiles` (every successful read), `completelyReadFiles` (a read whose own result shows the whole file, uncut) and a `codex` job's whole diff reads through the diff reader (`showsAWholeDiffRead()`) come from the CLI's own events, never from the model's text.
- **Probes:** every job but a Technical writer's gets the `run_probe` tool (the docs lane has no probe tool and no probe mount), which hands a probe to Intakt through the job's output; Intakt runs it in the no-network probe sandbox within the reviewer's per-review budget and answers through a read-only folder of that job alone ([The probe tool](#the-probe-tool), #4555). The job's network is unchanged.
- **Proof of reading:** a `claude_code` job's approval needs a confirmed read of a file of the head; a `codex` job, which has no tool that reads a file of the checkout, needs a cited line that the diff in its prompt adds or removes (#3401). `JobVerdict::counted()` marks the approval it lets count with the proof it used, `ApprovalProof::CheckoutRead` or `ApprovalProof::ChangeCited`, which the review page and `intakt:review` name ([Review flow](review-flow.md#the-proof-of-an-approval), #3402).

## The job

`Core/Review/Infrastructure/ReviewJob::run(ReviewJobRequest)` (marked `#[NoDiscard]`) returns a `ReviewJobAnswer` or throws `ReviewJobFailure` or `UnreadableJobAnswer` (both `ReportableFailure`s). Only `ReviewJobFailure` is a `ReviewJobFailed`, recorded as a reviewer failure in fixed words unless the job ended on [an account error](#account-errors-of-a-job); `ReviewerInJob` turns an unreadable answer from a CLI that exited cleanly into a key-safe `VerdictUnreadable`, which the vendor tries again in a new job (see [Review flow](review-flow.md)).

The request (`Core/Review/Contract/ReviewJobRequest`) holds the project, the checkout's path, the head, the reviewer's role name, the resolved model (`ResolvedModel`: provider and model), the job's time limit (`ReviewJobRequest::$seconds`, step 5), the name of the diff file when the prompt cut the diff (`ReviewJobRequest::$diffFile`, [The cut diff as a file](#the-cut-diff-as-a-file)), the review's probes (`ReviewJobRequest::$probes`, a `JobProbes`, [The probe tool](#the-probe-tool)) and the prompt text, which is passed as it is, so its untrusted parts are fenced by whoever writes it.

`ReviewerInJob` runs a `codex` reviewer (#4488), and `JobRoute::takes()` routes one to it (#3401). The job's Codex has its shell off and reads no file of the checkout; it gets the diff of the change, fenced, in its prompt (`ReviewerPrompt::messagesFor()`), and, when the prompt cut that diff, the whole diff as a file it reads through the [diff reader](#the-diff-reader-for-codex) (#4905).

Its events show no read of the checkout, so its prompt ends with the schema of `ReviewerAnswer\CitingVerdict` instead of the plain verdict's: the same fields plus `cited`, a list of `{file, line, side}` places of the change it read. The side is `added` or `removed` (`ReviewerAnswer\DiffSide`).

For that form `JobPrompt::textOf()` also replaces the instructions' sentence on read-only repository tools (`ReviewerPrompt::READ_TOOLS`) with one that says it has no tool that reads a file, judges the diff it was given and cites the diff's lines with their side. It replaces the advice to read a cut text with tools (`ReviewerPrompt::READ_WHAT_WAS_CUT`) with one to report findings from the text given.

With a diff file (`JobPrompt::withTheDiffIn()`) the tools sentence instead names `read_diff` as its one tool that reads the change (beside the [probe tool](#the-probe-tool), which reads nothing), which returns the named file whole, the advice becomes to read the part of the diff left out with `read_diff`, and `CUT_APPROVAL_REFUSED` becomes a sentence that lifts the refusal after one `read_diff` call returned the whole file.

A `claude_code` job's prompt keeps both and replaces the sentence that refuses an approval of cut input (`ReviewerPrompt::CUT_APPROVAL_REFUSED`) with one that lifts the refusal for a cut diff after one whole read of the named file.

`ReviewerInJob` reads a `codex` answer in that form only: an answer without `cited`, with a line below 1, or with a citation whose `side` is missing or unknown, is unreadable. It sets `JobVerdict::$citedAChangedLine` through `CitingVerdict::citesALineOf()`, which keeps the two sides of the diff apart, because each side numbers its own file:

- a citation with side `added` counts when it is a line the diff in the prompt adds, at its number in the changed file (`DiffAddedLines::in()`);
- a citation with side `removed` counts when it is a line the diff removes, at its number and path in the old file (`DiffAddedLines::removedIn()`), so a change that only deletes can be approved too;
- a finding's `file` and `line` count only when they are a line the diff adds, because a finding's place is in the changed file.

A context line does not count, also when its number in the changed file is the number a removed line had in the old file.

`SymfonyAiVendor::jobReadOrRefused()`, through `JobVerdict::counted()`, counts a `codex` job's approval only then, and otherwise turns it into `Verdict::uncitedApproval()`: an unread approval with the reason that it cited no added or removed line. A `claude_code` job keeps the plain form and its proof, the confirmed read.

A job signs in with one credential: the login its request carries (`ReviewJobRequest::$login`), never another account's. `AccountLogins::claudeCode()` or `AccountLogins::codex()` gives `ReviewerInJob` the account the call runs on, which `LoginPick` chooses by the same ranking by measured room and cooldowns for both providers. The retry of a failed catch-up review leaves out the account that failed (`ReviewRequest::$accounts`, [Review rounds](review-rounds.md)).

For `codex` the pick is among the enabled accounts with a kept login. `CodexLogins::handedOver()` refreshes the login and writes the read-only copy in the app, under the account's lock, as `handOver()` does, and the job gets the contents written under that lock, never the call home read again; the job never refreshes. A refresh refused with HTTP 401 takes the account out (`coolDownRejected()`), as in the app's own process.

Tier selection counts the same accounts (#6105, [Capability tiers](capability-tiers.md)). When the only account with a login is spent, the substitute reviews, although another listed account without a login never cools down.

An access token the backend expires early is refreshed by the app and the job run once more (Expired Codex token, below).

A `claude_code` login is in no input, argument or variable of the job (#5975). `ReviewJob` puts it on the job's egress (`JobEgress::signedInWith()`), as a build does, so the job's proxy holds it and signs the CLI's requests in ([The login gateway](job-containers.md#the-login-gateway)). The CLI gets the gateway's address and a random pass that ends with the job.

A `codex` login is a read-only input file of its own, `/input/login` (mode 0600 under `var/prompts/`, removed after the job; a failed removal leaves it for the sweep in step 4), which `review.sh` puts into `auth.json` of a `CODEX_HOME` of its own (below).

Its value is redacted from the CLI's events before they are parsed, and from everything stored or posted. A `codex` login is a whole `auth.json`, so `ReviewJobRequest::withoutLogin()` redacts each string under its `tokens` and its `OPENAI_API_KEY` on its own as well as the whole text; a `codex` login that is no JSON, and every `claude_code` login, is redacted as a whole.

`ReviewJob` reads the script's start and exit lines from the raw log, because a login that is part of a line would hide it, and redacts the log before it reads the refusal reason.

The verdict's own JSON may escape any character, so `VerdictInText` writes that JSON again without escapes and redacts its keys and values (`ReviewJobRequest::withoutLogin()`) before it maps them; JSON that cannot be read or written again is refused.

1. **Provider:** `claude_code` allows `api.anthropic.com`, `codex` allows `chatgpt.com` (the host of a Codex subscription login), each alone (builder's choice): the review image installs nothing and the CLI talks to no other host. Any other provider is `No review job runs a reviewer on the provider <provider>` before anything else.
2. **Image:** `ReviewJobImages::imageFor(<project>)` reads the project's `review_job.image` from the owner's configuration (`ReviewJobConfiguration`, its own tree beside the projects tree, set by `config/packages/ai.php` as the parameter `ReviewServices::JOB_IMAGES`); a project without one is `The project "<project>" has no review job image`. The image is the one `intakt:job:build-image --kind=review` tagged ([Job images](job-images.md#the-review-job-image)); nothing checks here that it is one.
3. **Checkout:** resolved with `realpath`; a path that is no folder is an `InvalidArgumentException`. It must be a clone with a `.git` folder of its own (a worktree's `.git` file is refused by the script), made read-only by the job's mount.
4. **Prompt:** written to a file of its own, `var/prompts/review-<random>.md`, removed after the job, also when it throws, and at once when writing it fails; a failed removal leaves it. Its mode is 0600, as the login file's, under the usual umask 022; `var/prompts/` is created with mode 0700. A umask that takes the owner's read or write away leaves a file the worker cannot open, so the job fails before it starts.

   A worker that is killed removes nothing, so before a job stages its files it removes the `login-*`, `review-*`, `reader-*`, `probes-*` and `build-login-*` files in `var/prompts/` (a `probes-*` file with its `.d` folder, `build-login-*` from a build job of an earlier release) that are older than a job's longest time limit (1800 seconds) plus one minute and whose file lock is free (`removeInputsLeftBehind()`).

   The worker holds that lock until its job is over, also while the engine is still starting it, and a lock dies with its process. A file that cannot be opened counts as in use.

5. **Job** (`JobRunner::run()`): the image; read-only inputs: `/input/checkout`, `/input/prompt.md`, `/input/login` for a `codex` request with a login, the reader `/input/read-review-diff.mjs` only for a `codex` request with a diff file, and the probe folder `/input/probes` for a request with probes. Then the script's text, read from the project per job; the allowlist of step 1, the same with probes as without; 4 GiB of memory, 2 CPUs and the request's time limit.

   The command is `/bin/sh -c <docker/job/review.sh> intakt-review /input/checkout <head> /input/prompt.md <provider> <model> [/input/login] [<diff file name> [/input/read-review-diff.mjs [/input/probes [<login gateway> <pass>]]]]`. A request with probes fills the login, diff file name and reader slots, each empty when it has none ([The cut diff as a file](#the-cut-diff-as-a-file), [The diff reader for Codex](#the-diff-reader-for-codex), [The probe tool](#the-probe-tool)).
   - The job id is `review-<first 40 hex digits of the SHA-256 of the length-prefixed project, head, reviewer and provider>`, so a second run of the same reviewer on the same head while one runs is refused as already running.
   - The time limit is at most 1800 seconds (`JobReview::LONGEST_SECONDS`, builder's choice until T60). `SymfonyAiVendor` lowers it to the time left in the reviewer's hold (`ReviewCeiling::SECONDS` since the start of `review()`) minus a setup margin of 300 seconds for the clone and the work around the job, and starts no retry once only the margin is left.
   - The first attempt reads the time left once, before it reserves its usage. A retry checks it before its reservation and reads it again after it: that reading is the job's limit, and at 0 or less no job starts, the reservation is settled with no usage and the first failure stands.
   - The 300-second margin bounds nothing: the clone and checkout commands have time limits of their own and can take longer.
   - A `codex` job with a login has it as a third read-only input, at `/input/login`, which is also the script's sixth argument.
   - A `claude_code` job with a login gets `http://egress-proxy:3129` (`EgressLogin::GATEWAY`) and its pass as the tenth and eleventh arguments, behind the four slots before them, each empty when unused.

6. **Outcome**, read from the job's output only:
   - `The review job ran out of memory.` or `ran out of time.` when the engine stopped it, and `left an output the runner refuses to read.` for `JobOutputRefused`, whatever the output says. A stopped job's `ReviewJobFailure::$stage` is `before_the_cli` only when there is a `review.log` and nothing shows the CLI (the script's `<provider> started` or `<provider> exited with <status>` line, or anything in `answer`, which only the CLI writes to), and `after_the_cli` otherwise;
   - a stopped job without a log and a refused output are `after_the_cli`, because nothing shows whether the CLI ran, and a call taken as free could have been paid (a refused output is never read, so a refusal in its log is not reported);
   - every line of the script counts only as a whole line with its line end, so neither a line cut off nor one glued to other text is read;
   - an exit code other than 0 is `The review job refused to run the reviewer: <reason>.`, with the text of the last `refused: ` line of `review.log` (or `it exited with <code>`): the script sets that code before the CLI ran, or when it cannot write its exit line, and the CLI cannot set it;
   - that code with one of these signs of the CLI, or a code above 128 (a signal) without a log, is `The review job ended with <code> and may have run the reviewer's CLI <provider>.`, `after_the_cli`, with the usage reported;
   - otherwise the last `<provider> exited with <status>` line of `review.log`, which the script writes after the CLI ended, must say 0 (`The reviewer's CLI <provider> exited with <status>.`, or `did not report how ...` without one);
   - then `ReviewJobAnswer::read()` reads `answer`: for `claude_code` an event stream (`--output-format stream-json`) whose every line is an event (a JSON object with a non-empty string `type`) or blank (only spaces, tabs and `\r`, which JSON allows), and whose answer is the last event with `type` `result`, when it has `is_error` false and a non-empty text `result`.

     For `codex` it is such an event stream, whose answer is the text of the last completed `agent_message` item, and only when the turn holding that item ended with `turn.completed` (a `turn.failed`, a new `turn.started` or the end of the stream before it refuses the answer, and a later turn's `turn.completed` does not count). Anything else is `The reviewer's CLI <provider> gave no answer the review job can read.`

     The answer's text is untrusted: only its shape is checked here. Beside the text, the answer holds what the CLI's own events show, never the model's text: `readFiles`, the paths of `claude_code`'s reads, `completelyReadFiles`, those of its complete reads, and `usage`. A `codex` answer holds neither kind of read, only the digests of its whole diff reads through the diff reader ([The cut diff as a file](#the-cut-diff-as-a-file)).

     `readFiles` holds the path of a `Read` call under `/input/checkout` with no `..`, `.` or `.git` segment that got a `tool_result` whose `is_error` is missing or `false` (a string such as `"true"` does not count), one entry per such call, so a path can repeat. Whether such a path is a regular file of the head is for whoever counts the read, because a read follows a committed link.

     `ReviewerInJob` counts a read only when one of these paths is a regular file (mode `100644` or `100755`) in the head's tree (`HeadClones::holdsARegularFileOf()`), so a link, a submodule or a path the head does not hold does not count.

     A successful `Read` may show only part of a file (an `offset` or `limit`, or a page the CLI cut at its token cap), so `completelyReadFiles` (`ClaudeCodeJobEvents::completelyReadFiles()`, #4795) holds only the `readFiles` calls whose result proves a whole, uncut read.

     That proof (`ClaudeCodeWholeFileResults`) is the CLI's own `tool_use_result` on the user event that holds the call's `tool_result`, in the shape of the pinned Claude Code: `type` `text` and a `file` whose `filePath` is the call's path, whose `content` is text, whose `startLine` is 1, whose `numLines` is an integer equal to `totalLines`, and whose `truncatedByTokenCap` is missing or `false`.

     The event must hold that one `tool_result` alone, and the call must get exactly one `tool_result` in the stream. Any other result, and partial reads that add up, prove nothing. `ReviewerInJob::readWhole()` looks for the named diff file here, and a hit lifts the cut-diff refusal. The checkout-read check still needs a regular file of the head. `ReviewJobAnswerTest` covers each case.

     `usage` is that of `claude_code`'s final `result` (without one, or with one that counts nothing, the last valid `message.usage` of each message id in the `assistant` events, because a CLI killed by its time or memory limit writes no `result`) or of each `codex` `turn.completed`, read by the bridges' own extractors.

     An event whose usage has no figures, or a token count (`input_tokens`, `output_tokens`, `cache_creation_input_tokens`, `cache_read_input_tokens`, `cached_input_tokens`) that is not a whole number of zero or more, or whose counts add up to more than PHP's largest integer, counts as no usage, so its call stays unsettled instead of being settled as zero or below what it spent.
   - A failure after the CLI ran (out of memory, out of time, no exit line, a failing exit, an unreadable answer) carries the usage the events report (`ReviewJobFailure::$usage`, read after the login is redacted), which settles the call; with none, the call stays unsettled with `JobReportedNoUsage`.

     Only here may the last line be cut off mid-write: it is one only without its line end, and every line with a line end must be an event (a JSON object with a non-empty string `type`) or blank, or there is no usage.

     A refusal, a missing CLI or an output the runner refuses keeps its own reason in its message. When the read check itself fails, the read counts as not confirmed and the usage still settles the call.

     Each failure also has fixed words, `ReviewJobFailure::keySafeInWords()` (from `Review/Contract/ReviewJobFailed`), such as `the review job ran out of time` or `the review job refused to run the reviewer`, which name no project, exit code or log text. For a failure without an account error, the review flow records only these words as the reviewer's failure, also while offline, and runs no second job ([Review flow](review-flow.md#where-a-reviewer-runs)).

**Claude Code errors.** When a `claude_code` job ends in a `ReviewJobFailure` or an `UnreadableJobAnswer` after a result, and the last `result` event of `answer` has `is_error: true` and a `result` text that is not blank, `ReviewJobWarnings` logs that text at warning level: `reason`, with the `project`, the `reviewer` and the failure (`ReviewJobAnswer::claudeCodeErrorIn()`, the login redacted). The failure's message and recorded words stay as they are, so only the log tells a missing login from an outage.

What counts as such a text is `Ai/Contract/ClaudeCodeErrorReason`, the same rule as for a call in Intakt's own process ([AI providers](ai-providers.md)). As for Codex below, a line that is no event is skipped, and a logger that throws is ignored.

### Container engine errors

When the runner throws a `DockerEngineFailed` (a proxy that did not get ready, a refused call), `ReviewJob` throws a new one in its place (#6054). Its message and `keySafeReason` are the original message without the login, the gateway's pass and any other secret shape `Redaction` knows. The original is not kept as the previous exception, because a log prints that one's message too.

`ReviewJobRequest::withoutAnySecret()` looks for all of these in the original message at once, so a longer secret that starts with the login is hidden whole.

When the engine also refuses to remove the proxy or the job's container, PHP throws that refusal and keeps the first failure as its previous exception. The reason then holds the message of every `DockerEngineFailed` in that chain, each redacted the same way, the first failure first and joined with ` Then: `. A previous exception of another class is left out. `refusedTheContainer()` still answers for the last failure alone.

`ReviewJobWarnings` logs it at warning level as `The container engine failed the review job of {project}: {reason}`, with the `reviewer` and the new failure. A logger that throws is ignored, so the engine's failure still reaches the caller.

`UsageLedger` and the review round write only `keySafeReason` to the ledger, never the message. It is null on a failure no caller made key-safe, which is then recorded by its class alone ([Vendor](vendor.md), [Review rounds](review-rounds.md)).

### Account errors of a job

**Spent Claude Code plan** (#5990). When a `claude_code` job with a login ends in a `ReviewJobFailure` or an `UnreadableJobAnswer` after a result, `JobAccountErrors::after()` asks `ReviewJobAnswer::showsASpentClaudeCodePlan()`, which reads the last `result` event of `answer`. Only `is_error` true together with `api_error` `usage_limit_reached` counts, as in a captured result (`tests/Core/Review/Infrastructure/fixtures/claude-code-spent-plan.jsonl`). The text, the `subtype` (`success` here too) and the HTTP status alone decide nothing.

It then logs `Account {account} failed.` at warning level, cools the account until the plan resets (`AccountCooldowns::coolDownUntilPlanResets()`) and adds a `RateLimitExceededException` to the job's failure. It hands on the result's text, which can name the reset. Any other error of that CLI, a lost login too, cools nothing and fails the reviewer.

**Codex account errors.** When a `codex` job with a login ends in a `ReviewJobFailure` or an `UnreadableJobAnswer` after a result, `JobAccountErrors::after()` reads the messages of the CLI's own `error` and `turn.failed` events (`ReviewJobAnswer::codexErrorsIn()`, redacted, never an agent message). It hands each distinct message to `Ai/Contract/CodexAccountErrors::coolDownAfter()` until one counts.

**A spent plan is no failed reviewer** (#5982). For both CLIs the error is typed as the platform's own (for Codex by `coolDownAfter()`), and `ReviewJobFailure::onAccountError()` adds it to the job's failure (`ReviewJobFailed::accountError()`) beside the job's usage and stage. An `UnreadableJobAnswer` becomes a failure here too, so the vendor tries no new job on the same account.

`SymfonyAiVendor` first settles the call, then throws that error instead of the job's failure (`TypedProviderFailure`). `AccountLimitedVendor` handles it as for a call in the app's own process ([Vendor](vendor.md)):

- **Spent plan:** with a substitute on the tier or another free account of the provider, the reviewer starts again at once in the same round; a substitute waits for the other reviewers' answers, is skipped beside a rejection ([Review rounds](review-rounds.md)) and owes a catch-up review. Otherwise it waits until an account is free, and the round stays open.
- **Lost login, or a model outside the plan (Codex only):** `EveryKeyRejected` when every Codex account is rejected, `KeyRejected` when another account is free, or `EveryAccountCoolingDown` when another one only cools down. So the reviewer goes to a substitute or the free account, or waits; with neither, it fails as `ProviderRejectedTheKey`.
- **No stored cooldown:** when the cooldown cannot be stored, the failure carries no account error and fails the reviewer in its fixed words, because a new start would meet the same account at once.

**How long a spent plan cools the account** (#5983). `AccountCooldowns::coolDownUntilPlanResets()` gets the CLI's message and the moment `ReviewJob::run()` started the job. The cooldown lasts until the reset of a window the measured readings show as spent, else until the date in that message, else 60 seconds, and at most a day.

Both CLIs can leave the day out, and the job may be read after midnight or after the time itself. So the day is taken from the job's start, not from the reading (#6086). Only Claude Code's 5-hour limit is dated by the reading, because its reset is never further ahead than five hours.

Another Claude Code time that passed while the job ran may be the reset that came or tomorrow's; then the account cools down for ten minutes. [AI providers](ai-providers.md) has the rules and what they cost.

A date that cannot be read, or that is not ahead, counts as missing. Codex names its date without a zone, so `review.sh` runs the CLI in UTC and Intakt reads it as UTC. Claude Code names the zone itself. [AI providers](ai-providers.md) lists the forms that are read.

**Expired Codex token.** The backend can expire an access token about 50 hours after its refresh, well before the seven-day age rule. When one of those messages is `unexpected status 401 Unauthorized: ` followed by a JSON body whose `error.code` is `token_expired` (`ReviewJobAnswer::anExpiredCodexTokenAmong()`), `ReviewJob` cools nothing down and throws `CodexTokenExpired`. It holds the job's failure, the login, the redacted messages and the job's start. Any other 401, a nested code or a body that is no JSON stays a lost login.

**Refused Codex refresh.** A CLI whose token expired tries to refresh it itself, and the job's egress refuses that `CONNECT`. Whatever the CLI's messages say, `JobAccountErrors::after()` first asks `JobResult::refusedATunnelTo()` for `CodexAccountErrors::refreshTarget()` (`auth.openai.com:443`, derived by `CodexTokenRefresh::connectTarget()` from its endpoint; the host compared without case).

The job's spec carries the login's secret values (`ReviewJobRequest::heldLogin()`, for Codex each token of its `auth.json` too), so a refused request that holds one is recorded without it ([Egress](job-containers.md#egress)).

A refused refresh throws `CodexTokenExpired` with the same four parts, because the CLI's message after that refusal can read as a lost login. Claude Code jobs and jobs without a login ignore refusals.

An `UnreadableJobAnswer` (the CLI exited with 0) becomes `ReviewJobFailure::tokenExpired()` with its usage, so neither end below lets the vendor try again in a new job.

`ReviewerInJob` then asks `AccountLogins::codexRefreshed()` for the same account's login. `CodexLogins::handedOverAfterExpiry()` refreshes the kept login under the account's lock whatever its age, unless its access token already differs from the expired copy's, because another caller refreshed it first; then it hands that one over unrefreshed. The reviewer runs the same request once more with the new copy (`ReviewJobRequest::withLogin()`), on the same clone and with the same time limit, and redacts the answer by the new login.

A refresh refused with HTTP 401 takes the account out as at the pick, and no other job runs on the login. `ReviewJob::failureAfterARefusedRefresh()` asks `CodexAccountErrors::rejectionOfTakenOut()` for the account error, typed as for a lost login above. So the first job's failure moves the reviewer or lets it wait by the same rules, and carries none when the cooldown was not stored.

A second `CodexTokenExpired` goes through `ReviewJob::failureAfterARepeatedExpiry()`, which cools the account down as for any account error and returns that job's failure with the error. The job's egress stays `chatgpt.com`; only the orchestrator refreshes.

As in the app's own process, a line of the answer that is no event is skipped, and once a `turn.completed` event reported its usage no error counts. A cooldown that cannot be written is logged at warning level and not thrown, and a logger that throws on that warning is ignored, so the job's own failure, with its usage and stage, still reaches the caller.

`CodexCliAccountErrors` matches them against `CodexAccountFailure`, as `CompletedCodexTurn` does in the app's own process, and logs `Account {account} failed.` at warning level. A spent plan cools the account until the plan resets (`coolDownUntilPlanResets()`); a lost login or a model outside the plan takes it out (`coolDownRejected()`). Any other message cools nothing.

## In the container

`docker/job/review.sh <checkout> <head> <prompt file> <provider> <model> [<login file> [<diff file name> [<diff reader> [<probe folder> [<login gateway> <pass>]]]]]` (POSIX `sh`, with `env`, `sed`, `grep`, `find`, `git` and `claude` or `codex`, and `node` for a `codex` job given a diff file and for a job given a probe folder) runs as the job's command after the [start check](job-containers.md#start-check).

It writes `review.log` (each refusal as `refused: <reason>`, git's errors, `<provider> started` just before the CLI runs, the CLI's errors, then `<provider> exited with <status>`) and `answer` (the CLI's standard output as it wrote it) into `INTAKT_JOB_OUTPUT`.

Each of the script's lines starts after a line end of its own, because git or the CLI may have left its last error without one.

Any refusal exits with 1 before the CLI runs, and leaves no `answer`; otherwise the script exits with 0 whatever the CLI's status (with 1 when its exit line cannot be written), so the CLI can never end the job with the code of a refused checkout. Five to eleven arguments are needed (`refused: usage: ...` otherwise).

When the log cannot be opened or the `<provider> started` line cannot be written, the script exits with 1 too and runs no CLI; the log then holds no reason.

The start line is the last step before the CLI. After the checks below and before it, the script refuses a job without `HOME` (`the job has no HOME`), opens the prompt, enters the checkout (`the checkout cannot be entered`), looks for `claude` or `codex` (`the image has no <cli>`), sends errors to the log (`the log cannot be written`) and opens `answer` (`the answer cannot be written`).

The prompt and `answer` are opened once, and the CLI gets what was opened; the script appends to the log for each of its lines.

The sixth, `<login file>`, is optional and for `codex` alone (`a login file is given to codex alone`); it may be empty only when a seventh, `<diff file name>`, follows. `ReviewJobRequest` refuses a login unless both the reviewer's model and the login's account have the same provider, `claude_code` or `codex`. After the checkout checks the script reads the file with `cat` into an unexported variable; a failed or empty read is `the login cannot be read`, before the CLI runs.

The last two, `<login gateway>` and `<pass>`, are for `claude_code` alone (`a login gateway is given to claude_code alone`) and come together: `the login gateway has no address` or `has no pass` otherwise, before the CLI runs. The CLI's own command gets the address as `ANTHROPIC_BASE_URL`, the pass as `CLAUDE_CODE_OAUTH_TOKEN` and the gateway's host as `NO_PROXY` and `no_proxy`, because Squid opens tunnels to the allowlist only.

For `codex` the script makes the folder `codex-home` under the job's tmpfs work area (mode 0700) and writes the content there as `auth.json` (mode 0600), refusing with `the codex login cannot be placed` before the CLI runs.

The `codex` CLI gets `CODEX_HOME`, pointing at `codex-home`, in its own command's environment only. The login's contents stay in `auth.json`, never in an argument or an environment variable, and an image's `OPENAI_API_KEY` is dropped. The job never refreshes the login: egress stays `chatgpt.com`. Every feature `run_codex` switches off stays off, the shell included.

The script first turns off every shell option that is on, because bash as the image's `sh` takes its options from `SHELLOPTS` and `BASHOPTS`: tracing would write the login to the log, `allexport` would export it to every command, and `errexit`, `noclobber` or `lastpipe` would end the script without its reason or its exit line. Only `posix` and bash's default `globasciiranges` stay.

It also drops the functions bash took from the environment and the variables that steer a shell. `SHELLOPTS`, `BASHOPTS`, `POSIXLY_CORRECT` and `BASH_XTRACEFD` are no longer exported (unset where the shell has no `export -n`, such as dash). `BASH_ARGV0`, `BASH_COMPAT`, `BASH_ENV`, `BASH_LOADABLES_PATH`, `CDPATH`, `ENV`, `EXECIGNORE`, `FUNCNEST`, `GLOBIGNORE`, `GLOBSORT`, `HISTFILE`, `HISTFILESIZE`, `HISTSIZE` (bash with `history` and `allexport` on exports the last two before the script's first command), `IFS`, `OPTERR`, `PS4`, `TIMEFORMAT` and `TMOUT` are unset.

So no shell that the script or the CLI starts gets any of them, under bash or dash. A function bash cannot drop, because posix mode takes no such name, is refused (`the image exports a shell function`). A value with a line that starts with `BASH_FUNC_` is refused too, because `env` cannot tell such a line from a name; refusing is the safe side.

Then the script sets `nounset` and `noglob`. A shell with `noexec`, or with `onecmd` in the start check, runs none of it: the job ends with 0 without a log, which counts as after the CLI.

What the CLI itself writes to its errors stays in the raw log, of which `ReviewJob` reports a refusal's reason only, redacted.

1. **Environment.** Every exported `GIT_*` variable is unset before the first git call (the image may set `GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE`, `GIT_CONFIG_COUNT` and the like), and so is `NODE_OPTIONS`, which would load code into the CLI (`BASH_ENV` is unset above). Only `GIT_CONFIG_GLOBAL=/dev/null`, `GIT_CONFIG_NOSYSTEM=1` and `GIT_ATTR_NOSYSTEM=1` are set, so git reads no global or system settings and no system attributes file. `TZ` is set to `UTC` whatever the image sets, because a Codex limit names its reset in local time.
2. **Proxy only.** `NO_PROXY`, `no_proxy`, `ALL_PROXY` and `all_proxy` are unset, so only the requests to the login gateway, in the same proxy container, bypass Squid.

   `HTTPS_PROXY` must be set, and `https_proxy`, `HTTP_PROXY` and `http_proxy` must equal it (`the job has no egress proxy`); `INTAKT_JOB_EGRESS` must not be empty (`the job has no egress allowlist`); and a job in its reduced mode is refused (`the start check failed: <INTAKT_REDUCED_MODE>`). The job's internal network has no way out but its proxy, which lets through only the allowlist.
3. **Provider and prompt.** `claude_code` or `codex`; any other value is `no reviewer CLI for the provider <provider>`. The prompt file must be a readable regular file (`the prompt cannot be read`), and a given login file a readable one that is not empty (`the login cannot be read`); with a login gateway, `ANTHROPIC_API_KEY`, `ANTHROPIC_AUTH_TOKEN`, `ANTHROPIC_BASE_URL` and `CLAUDE_CODE_OAUTH_TOKEN` of the image are unset before the CLI (for `codex` with a login, `OPENAI_API_KEY`, `CODEX_API_KEY`, `OPENAI_BASE_URL` and `CODEX_HOME`).
4. **Git 2.40 or later.** `git --version` must print `git version <major>.<minor>...` with 2.40 or later (`the checkout checks need git 2.40 or later, found: <what it printed>`), because step 8 runs `status --attr-source`, which an older git refuses as an unknown option. Debian 12 (git 2.39) and Ubuntu 22.04 (git 2.34) install an older git, so a review image whose last stage is one of them is refused for every review; Debian 13 and Ubuntu 24.04 install 2.40 or later.
5. **Read-only.** `<checkout>` must not be a link (`the checkout is a link`), because `find` does not descend into a link it is given, so a link to a folder would hide every writable entry in it; the job mounts a real folder. `<checkout>/.git` must be a folder, not a link (`the checkout has no .git folder of its own`), and no file or folder in the checkout, its `.git` included, may be writable for the job's user (`the checkout is writable`), as on a read-only mount: `find <checkout> -exec` tests each entry with `[ -w ]`, which follows a link to its target, and an entry `find` cannot read refuses the checkout too. A writable file stays writable inside a read-only folder, so checking the two folders alone is not enough.
6. **Clone settings only.** `.git/commondir`, `.git/config.worktree`, `.git/objects/info/alternates` and `.git/info/attributes` are refused (`the checkout has .git/<file>`); `git clone` writes none of them, and attributes such as `ident` would let a changed file compare equal to the head. And `.git/config` must be a regular file. `git config --file .git/config --list` may hold only what `git clone` or `git init` writes on Linux: `core.repositoryformatversion` 0 or 1, `core.filemode=true`, `core.bare=false`, `core.logallrefupdates=true`, `extensions.objectformat` `sha1` or `sha256`, `remote.origin.url`, `remote.origin.fetch`, `branch.<name>.remote` and `branch.<name>.merge`; any other setting or value (an fsmonitor, a hooks path, a filter, an include, `core.filemode=false`) is `the checkout has a setting a clone does not write`, and git never runs it. A non-empty `.git/info/exclude` is not refused, because `git clone` writes one with comment lines.
7. **Exact head.** `<head>` must be a full commit id (40 or 64 lowercase hex digits, `the head is not a commit id`), and `rev-parse --verify --quiet HEAD^{commit}` of the checkout must print it (`the checkout is not at <head>`).
8. **No change.** Every git call on the checkout is pinned to it (`checkout_git`: `git --git-dir=<checkout>/.git --work-tree=<checkout> --no-replace-objects --no-optional-locks -c core.untrackedCache=false -c core.hooksPath=$TMPDIR/review-hooks -c core.attributesFile=$TMPDIR/review-attributes`), so a replace ref (`refs/replace/<head>`) cannot make git compare the checkout against another commit's tree, and nothing is written into the checkout. Before the first of these calls the script makes `$TMPDIR/review-hooks` an empty folder and `$TMPDIR/review-attributes` an empty file, anew (`the job folder cannot hold the empty hooks folder and attributes file` if it cannot): so no hook in the checkout's `.git/hooks` runs (`read-tree HEAD` would run a `post-index-change` hook), while the `*.sample` files `git clone` writes there are not refused; and git reads no attributes file outside the repository (`core.attributesFile` otherwise defaults to `$XDG_CONFIG_HOME/git/attributes` or `$HOME/.config/git/attributes`, read even with `GIT_CONFIG_GLOBAL` set), where `* text eol=lf` or `* ident` would let a changed tracked file compare equal. Its index is not trusted either, because flags such as `skip-worktree` or crafted file times could hide a change: `read-tree HEAD` writes a fresh index to `$TMPDIR/review-index`, which every check below uses (through `GIT_INDEX_FILE` on those calls only) and which is removed afterwards.
   - Every folder the head holds as a submodule (a gitlink: mode `160000` in `-c core.quotePath=false ls-files --stage` of the fresh index) must be a real folder, not a link, with no entry in it (`find <folder>/. ! -name . -prune -print` prints nothing), which is what a clone leaves there (`the checkout has a submodule folder that is not an empty folder`). This is checked before `status` runs, because `status` starts git inside a repository it finds in such a folder, and that git runs the nested repository's own settings (an fsmonitor), which step 6 does not read; and neither `status` nor `ls-files --others` looks at a file in such a folder, so a planted one would stay hidden. A submodule path git prints quoted (one with a control character, a double quote or a backslash) is refused (`the head has a submodule path with a character git quotes`), because the quoted form is not the folder's name and an empty folder with the quoted name could stand in for the real one.
   - `status --porcelain --untracked-files=no --ignore-submodules=none` must print nothing: a changed, deleted or added tracked file is `the checkout differs from the head`. It runs with `--attr-source=<empty tree>` (the id `hash-object -t tree --stdin` gives for the repository's object format), so the head's `.gitattributes` cannot normalize a change away either (`ident` hiding text inside `$Id: ... $`, `eol` hiding carriage returns). In turn a head whose attributes rewrite content on checkout (`ident` with a `$Id$` keyword, `eol=crlf`, `working-tree-encoding`, or a `filter` such as a Git LFS smudge filter that rewrote the files when the checkout was made) is refused even when unchanged; `text` with `eol=lf` on Linux is not, as it writes the content unchanged.
   - `ls-files --others --exclude-per-directory=.gitignore` must print nothing (`the checkout has untracked files`), or, with a diff file name, nothing but that name. It reads only the `.gitignore` files in the checkout, never `.git/info/exclude` or a global excludes file, so `*` in `info/exclude` hides nothing; a file the head's `.gitignore` ignores, such as `vendor/`, is allowed.
   - With a diff file name (see [The cut diff as a file](#the-cut-diff-as-a-file)), `<checkout>/<name>` must be a regular file and not a link (`the diff file is not a regular file`), and `ls-files --others -- <name>`, with no ignore rule at all, must print exactly the name (`the diff file is a path the head holds`), so a path the head tracks is refused also when the head's `.gitignore` hides the name.
   - A `.gitignore` the head does not hold could ignore itself and what it hides, so `ls-files --others --ignored --directory --exclude-per-directory=.gitignore` must list no `.gitignore` (`the checkout has a .gitignore the head does not hold`, or `the ignored files cannot be searched` when `grep` fails). An ignored folder such as `vendor/` is listed as one entry, so a package's own `.gitignore` in it is allowed.

9. **The CLI** runs in the checkout (entered after the prompt is opened and the output folder's path is made absolute, so relative paths keep naming the same files) with the prompt file on its standard input:
   - `claude_code`: `claude -p --model <model> --output-format stream-json --verbose --tools Read,Grep,Glob --permission-mode dontAsk --allowedTools 'Read(//input/checkout/**)' --disallowedTools <rules> --setting-sources '' --strict-mcp-config --no-session-persistence`, with `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1`: only reads of the checkout, and no user, project or local settings and no MCP server but the probe tool when a probe folder is given (`--mcp-config` naming `intakt_probe` alone and a second allow rule, `mcp__intakt_probe__run_probe`, [The probe tool](#the-probe-tool)).

     A read rule covers `Grep` and `Glob` too, and `dontAsk` refuses what no rule allows, a committed link out of the checkout included. The `--disallowedTools` rules are `Read` rules for `/input/login` (which this job does not have) and the prompt file, the output folder, `HOME`, `/proc`, `/dev` and `/sys`. The CLI enforces them on itself, so they are the second fence.

     `stream-json` with `--verbose` writes each event as a line, so the answer shows the CLI's `Read` calls and their results, and the usage of its final `result`.
   - `codex`: `codex exec --json --sandbox read-only --ephemeral --ignore-user-config --ignore-rules --disable <feature>... --model <model> --config web_search="disabled" -`, the same features switched off as for the in-process Codex reviewer (`IsolatedCodexCli`): `shell_tool`, `unified_exec`, `apps`, `plugins`, `browser_use`, `in_app_browser`, `computer_use`, `multi_agent`, `image_generation`, `view_image` and `hooks`.

     With a diff file, four `--config` settings before the `-` add the diff reader as an MCP server ([The diff reader for Codex](#the-diff-reader-for-codex)); with a probe folder, five more add the probe tool ([The probe tool](#the-probe-tool)); with neither it has no MCP server.

`HOME` and `TMPDIR` are the job's own tmpfs work area.

## What a model can read of the login

The rule is the build job's: nothing the model runs may read the login of the account the job runs on (#5975). Each way a model has into a file or a process:

| Path | Where the login is | What the model gets of it |
|---|---|---|
| Claude Code's `Read`, `Grep`, `Glob` | in the proxy container, not in the job | nothing; the job's pass is behind the deny rule for `/proc` |
| The probe tool under Claude Code | the same | nothing; it takes a name and a content, never a path to read |
| Codex's own tools | `/input/login` and `auth.json`, readable by the CLI's user | no content: the shell and every tool that shows a file are off |
| The diff reader and the probe tool under Codex | the same, readable by their process | nothing; neither takes a path to read |
| The code of a probe | in no place its sandbox shows | nothing |

**What is not closed.** A Codex login is in the job, so only the CLI's switches keep it from the model. A command it started would find it. The gateway does not help here: it signs in the Codex CLI of a build job only, not of a review job.

Beyond the switched-off features, Codex 0.179.0 still offers `apply_patch`, `tool_search` and three tools for MCP resources, which neither server has. `apply_patch` opens the file a patch names. It refuses every change here and never returns content, but its error tells whether a line the model guessed is in the file.

Both CLIs ran through the real script outside the tests, at the versions below, with a made-up login and a local stand-in for the vendor that asked for these reads:

- Claude Code 2.1.354 signed in through the gateway. It refused `Bash`, `/proc/self/environ`, `/input/login`, the prompt, `HOME`, a `Grep` in `/proc/self` and a `Glob` outside the checkout, and read a file of the checkout.
- Codex 0.179.0 answered `shell`, `shell_command`, `exec_command` and `view_image` with `unsupported call`, and refused to update, move, delete or overwrite `auth.json`. It ran with a made-up API key as its login, because the stand-in does not serve its ChatGPT account check.

The login was in no tool's result, answer or log, and in the environment of neither probe tool.

## The cut diff as a file

For a `claude_code` or `codex` reviewer whose lane diff is over `PromptCut::CEILING_BYTES` (`ReviewerPrompt::cutsTheDiffOf()`), `ReviewerInJob::review()` calls `HeadClones::placeTheDiffIn()` after the clone is made and inside the `try` whose `finally` removes it.

That method creates `intakt-diff-<32 random hex digits>.diff` at the clone's root with `fopen(..., 'x')`, so it never opens a file that exists. It writes the whole diff inside the same untrusted-diff fence the prompt uses (`ReviewerPrompt::fencedWholeDiffOf()`), so the CLI's `Read` gets it as data, and throws `IOException` when the file cannot be created or the write is short; the review then fails as a failed clone does.

The prompt is built after that, through `ReviewerPrompt::withTheDiffIn()`: its diff message goes through `PromptCut::fencedWithCopyIn()`, whose note (`FencedText::cutWithCopyIn()`) follows the closing marker and names the file. The name reaches the script as its seventh argument (`ReviewJobRequest::$diffFile`, `ReviewJob::lastArgumentsOf()`), after the login slot, which is empty when there is no login.

Before the checkout checks, the script refuses any name but `intakt-diff-`, 32 lowercase hex digits and `.diff` (`the diff file name is not one Intakt gives`); step 8 then checks the file, for `claude_code` and `codex` alike. A review whose task alone is cut gets no file.

`ReviewerInJob::checked()` turns an approval into `Verdict::cutApproval()` while the review is still cut (`stillCut()`): when `ReviewerPrompt::cutsTheTaskOf()` holds, or the diff is cut and `readWhole()` finds no whole read of the file Intakt named. For `claude_code` that is the name in `ReviewJobAnswer::$completelyReadFiles`. For `codex` it is `ReviewJobAnswer::showsAWholeDiffRead()` with the text Intakt wrote into the file: the reader takes no path, so the text itself must match.

`ReviewJobAnswer::read()` takes that proof from the raw events, before redaction, because a redacted copy is no longer the file's text.

`CodexDiffRead::digestOf()` keeps the SHA-256 of each `item.completed` event of type `mcp_tool_call` whose `server` is `intakt_diff`, `tool` is `read_diff`, `status` is `completed` and `error` is null, and whose `result.content` is one block of type `text`, logged before the agent message that answers. A started or failed call, a result marked `isError` or split into several blocks, a call logged after that message, and an agent message keep nothing.

A result cut short keeps a digest, but it cannot match the whole file, so it shows no whole read. Only the digest is kept, not the text.

The note and the plain form's instructions say that the whole read is what lets the approval count. The read of a regular file of the head (`readFiles`) is a separate check and still applies to `claude_code`; a `codex` approval still needs its cited changed line (`JobVerdict::counted()`).

## The diff reader for Codex

The job's Codex has no tool of its own that reads a file, so the script gives it the diff file through `docker/job/read-review-diff.mjs`, a stdio MCP server with no dependency but Node.js. `ReviewerInJob` names a diff file for a `codex` reviewer whose lane diff the prompt cuts ([The cut diff as a file](#the-cut-diff-as-a-file)), and that request starts the reader.

1. **Mount.** For a `codex` request with `ReviewJobRequest::$diffFile`, `ReviewJob` copies the reader from beside `review.sh` into `var/prompts/reader-<random>.mjs` (mode 0600, removed after the job and by the same sweep as the prompt), mounts it read-only at `/input/read-review-diff.mjs` (`ReviewJob::DIFF_READER`) and passes that path as the script's eighth argument.

   A copy, because the engine resolves a mount's source on its own host, where only the folders the manual lists are at the same path. A `claude_code` request never gets it.

2. **Refusals before the CLI.** Before the checkout checks:
   - a `codex` diff file without the eighth argument is `a diff file for codex needs the diff reader`;
   - an eighth argument for `claude_code` is `a diff reader is given to codex alone`;
   - a reader that is a link or no readable regular file is `the diff reader cannot be read`.

   After them, `command -v node` must give an absolute path (`the image has no node`). The paths of node, the reader and `<checkout>/<diff file>` (made absolute) become TOML strings, so a double quote, backslash or control character in one is refused (`the diff reader cannot be given a path with a quote, a backslash or a control character`).

3. **Codex settings.** `mcp_servers.intakt_diff.command` (node's path), `args` (the reader and the diff file), `enabled_tools=["read_diff"]` and `required=true`, so a reader that cannot start fails the run. `tool_output_token_limit=262144`, because the CLI logs a tool result whole up to 1 MiB but cuts it in the model's context to its model's smaller default; at the CLI's four bytes a token, a result logged whole reaches the model whole. `--ignore-user-config` keeps any other server out, and every switched-off feature stays off.
4. **The tool.** `read_diff` takes no argument (`additionalProperties` false) and returns the whole file as one text block. Another tool, or any argument, is the JSON-RPC error -32602. The reader opens the file once at its start with `O_NOFOLLOW`, checks that it is a regular file, and does not start on a missing file or a link. Each call reads that handle from position 0, never the path, so a rename, link or pipe at the path later changes nothing.

The file holds what Intakt wrote into it, and the reader adds nothing. The proof of a read is the CLI's own event for the call, checked against that text ([The cut diff as a file](#the-cut-diff-as-a-file)). It lifts only the cut-diff refusal: a `codex` approval still counts only by its citation.

## The probe tool

A reviewer in a job can run a probe (#4555, part of T58). The job reaches only its vendor and has no channel to the app for review tools (Claude Code reads its checkout itself; Codex reads the diff in its prompt and, when the prompt cut it, the diff file through the diff reader, a server inside the job).

So the tool uses the one way the app already sees the running job: its output folder, which `ContainerJobRunner` reads at each look of a `JobWatcher` (every 30 seconds). The job's network, proxy and allowlist are the same as without probes ([Threat model](../design/05-architecture/14-threat-model.md)).

1. **Per review.** `JobReviews::of()` gives each reviewer's `JobReview` a `JobProbes` of its own: one `ProbeBudget::forOneReview()` (10 runs, 300 seconds), the canary's outcome once it ran, and the runs recorded. `JobReview::within()` keeps the same object, so a retry in a new job spends what is left.

   Its `ProbeTarget` pins the round's head as `BootAt` and the round's base commit as the harness, as the canary after a boot runs with main's; the repository comes from the round's `review_started` (`ReviewStarted::$repository` and `$base`).

   A round without one gets no target, and neither does a round whose head's author is not trusted (a trust check that throws counts as untrusted), because a probe runs the head's code as a boot does: a review job never probes an untrusted author's head. Every probe is then refused as unavailable.

   A catch-up review gets its `JobReview` from `JobReviews::ofLanded()`: at the landed commit, with main before the landing as the harness and a `JobProbes` of the run's own. Trust is still asked for the head the round reviewed.

   An install without an engine has no `JobReview`, so its reviewers in the app's own process have no probe tool.

2. **Mount.** For a request with probes, `ReviewJob` makes `var/prompts/probes-<random>` (held under its file lock while the job runs, as the other inputs). `ProbeFolder` makes the folder beside it, `probes-<random>.d` (mode 0700), and copies `docker/job/run-review-probe.mjs` into it; a copy that fails removes both and fails the review.

   The folder is mounted read-only at `/input/probes` (`ProbeFolder::MOUNTED_AT`) and passed as the script's ninth argument, after the login, diff file and diff reader slots, which stay empty when unused. Both are removed after the job and by the sweep of step 4. A request without probes gets `ProbeFolder::none()`, which makes, mounts and passes nothing.

3. **The script.** Before the checkout checks it refuses a folder that is a link or no folder, and a tool in it that is a link or no readable regular file (`the probe tool cannot be read`), and a diff reader without a diff file (`a diff reader needs a diff file`).

   Then `command -v node` must give an absolute path (`the image has no node`) and the paths must be free of quotes, backslashes and control characters (`the probe tool cannot be given a path with a quote, a backslash or a control character`).

   Claude Code gets `--mcp-config` with the one server `intakt_probe` (node, the tool, the folder and the output folder) and the allow rule `mcp__intakt_probe__run_probe`, under `--strict-mcp-config`, with `MCP_TOOL_TIMEOUT=1800000`. Codex gets `mcp_servers.intakt_probe.command`, `args`, `enabled_tools=["run_probe"]`, `required=true` and `tool_timeout_sec=1800`. Both limits are the job's longest time limit, because a probe waits for its install and run.

4. **The tool.** `run_probe` takes exactly `name` (a file name `bin/probe` accepts) and `content` (at most 65,536 bytes); anything else, or another tool, is the JSON-RPC error -32602 and hands nothing over. A call writes `probe-<n>.json` into the job's output and waits for `answer-<n>.json` in the read-only folder, which it returns as text.

   A job's tool takes at most 30 requests, a limit apart from the reviewer's ten-run budget: the 31st call is the JSON-RPC error -32602 and writes no file, where a spent budget is an answer that says no probe ran.

   Requests and answers stay for the whole job, and the CLI may restart the server, so `<n>` is the lowest number above the server's last one for which neither `probe-<n>.json` nor `answer-<n>.json` exists. The request is written to a `.part` file of a fresh name, never through a part file left behind, and hard-linked into place, which fails on a taken name, so Intakt never reads half a request and no number is claimed twice.

   A request that cannot be written is the JSON-RPC error -32603 `the probe could not be handed to Intakt, so no probe ran`; any other failure of a call is -32603 `the probe tool failed, so no probe ran`.

   Either way the server keeps answering later calls.

5. **The answer.** `ReviewJob` runs the job with `ProbeRequests` as its watcher, one per job. At each look it reads the `probe-<n>.json` files in number order and hands each number it has not handled yet, once, to `ReviewProbes::answer()`, after checking it again (a JSON object of exactly a name and a text content, the same byte limit, a `ProbeFile` name). One look answers one request after the other, so two calls never spend the same budget.

   `ReviewProbes` refuses, without running anything: no target (`Probes are unavailable in this review: ...`), a spent budget (`The review's probe budget is spent ...`), no time left in the job, and a failed canary (`... Intakt's canary probe failed at this head, so the probe path is broken.`), which runs once per review with a budget of its own. Every refusal ends with `No probe ran, and there is no output.` (`ReviewProbes::NOTHING_RAN`); the spent-budget wording is `ProbeBudget::spent()`, shared with the sandbox.

   A canary that fails is kept for the review (later jobs of it too) unless it did not finish (a state other than `Ran`) and was given fewer than 840 seconds, because then the job's own time limit may have cut it short.

   A canary stopped at its own limit with that much time given is kept as a failure, and every later probe is refused with the failed-canary answer. A canary that is not kept is answered with `Intakt's canary probe was cut short by the job's time limit, so the next probe tries it again.`, and the next probe runs the canary again.

   Otherwise it dispatches `RunProbe` on `query.bus` (the sandbox of [Instance and probes](instance-and-probes.md)), charges the outcome to the budget, records the run under a new identifier (`run-1`, `run-2`, ... across the review's jobs), and answers with the exit code, that identifier and the output fenced as an untrusted tool result. A query that throws is a broken path.

   The job's seconds left are read before the canary and again after it, so a canary that used them up starts no probe (the no-time refusal). The canary and the probe each get `RunProbe::$withinSeconds` set to what is left minus a reserve of 60 seconds for the job's own end, so a job with 60 seconds or fewer left refuses with the no-time answer. The probe runs inside the look, so the job's own time limit is checked after it.

   `ProbeRun` holds the install to the lesser of its own 600 seconds and what `withinSeconds` has left after reading the harness and exporting the commit, and the run to what the install left. If the harness read and the export took all of it, the probe is a broken path:

   `The harness read and the export took all of the <n> seconds.` If the install then took all of it, the broken path is `The install took all of the <n> seconds the probe was given, so the probe did not run.`

   The answer is written with `Filesystem::dumpFile()`.

   One that cannot be written is kept and written again at each later look, without running or charging the probe again; while no write succeeds, the call waits until the job's time limit.

6. **Evidence.** Each answer of a probe that ran to its end and printed something names its run (a stopped probe is no evidence, and an answer never repeats the probe's name), and the prompt (`JobPrompt::PROBE_TOOL`) tells the reviewer to name that run in a finding's evidence (`{"probe": "run-1", "output": ""}`).

   `ReviewerInJob` replaces that evidence with the probe's content and the output Intakt recorded for that run, if it ran to its end and printed something (`JobProbes::shownBy()`), and drops evidence that names no such run (also a probe's file name), so a finding never carries output the reviewer wrote itself, nor the output of another run of the same file.

   Before a run is kept or answered, held credentials and the job's login are redacted. When `ProbeRun` cut the output to its last 8,192 bytes, it hands up to 16 KiB kept before the cut with the outcome, unshown (`ProbeOutcome::cutAfter()`).

   `ProbeOutcome::redactedBy()` redacts the tail alone and the kept bytes together with the tail; it shows only the redacted tail, or, when a secret lies across the cut, only what follows that secret's redaction marker, so no byte kept before the cut and no part of a secret the cut fell in is shown.

   A cut output is withheld whole, the marker and a fixed note in its place, when a held value or a secret of the job's login can be spelled past those 16 KiB (`Redaction::LONGEST_HELD`): longer than that, or holding a character JSON may escape, since any number of backslashes may spell it (`HeldCredentialSpans::spelledWithin()`). The job's login is a `Redactor` itself (`ReviewJobRequest::loginRedaction()`), so the secrets it redacts are the ones this check weighs.

   A cut output is withheld too when the kept bytes and the tail together hold a private key's end line with no begin line before it, or cannot be matched, since a key cut before its begin line is no shape Redaction finds.

   A watcher canary passes or fails on its raw outcome; only a failure's reason is redacted or withheld, so withholding never turns a passing canary into a failed one.

   `Redaction` builds its views (the text, and the text with held credentials masked), then finds private-key blocks in the original text before it looks for headers in each view, so a header whose value starts a key cannot mask the begin line and leave the key's body.

The probe runs in the sandbox's throwaway export of the head, so nothing it writes reaches the branch or the job's read-only checkout.

## Open

These are decided by the runner's issue (part 2 of #1650), not here: whether `--setting-sources ''` keeps a `CLAUDE.md` or `.claude/` folder of the head out of Claude Code's prompt; how far Claude Code's `Read` tool reaches outside the checkout; and the statement that the review image is built from main's tree, not from the head under review.

## Tests

`tests/Core/Review/ReviewScriptTest.php` runs the real `docker/job/review.sh` with `sh -c` on a temporary clone made read-only by removing every write permission bit (skipped for the superuser, who ignores them), with scripted `claude` and `codex` on the path. It covers the CLI's arguments, folder, input and answer for each provider (the Codex features compared with `IsolatedCodexCli`'s list), each refusal above with the CLI not running, a stand-in `git` reporting 2.39.5, 1.50.0 or no version (refused) and 2.40.0 or 3.0.1 (allowed), a writable tracked file and a writable folder inside a read-only checkout, a link to a read-only checkout holding a writable tracked file, `* ident` in `info/attributes`, carriage returns under `* text eol=lf` in `$XDG_CONFIG_HOME/git/attributes` and a changed `$Id: ... $` under `* ident` in `$HOME/.config/git/attributes`, executable `post-index-change` and `post-checkout` hooks in `.git/hooks` that never run (the review allowed), a changed `$Id: ... $` under the head's own `* ident` and carriage returns under its own `eol=lf` (an unchanged checkout under `eol=lf` allowed, one under `* ident` refused), a replace ref for the head pointing at a commit whose tree matches a changed checkout, `*` in `info/exclude` with a planted untracked file, a planted self-ignoring `.gitignore`, a `skip-worktree` flag hiding a change, a head with a submodule (an unchanged clone allowed, also with a space and a non-ASCII letter in the submodule's path; refused: a repository planted in the submodule folder, whose fsmonitor command never runs, a planted file, a link in place of the folder, a missing folder, and a path git quotes), an fsmonitor whose command never runs, exported git variables that do not reach git, and the CLI's environment without `GIT_*` variables (but the three settings), `NODE_OPTIONS` or a proxy bypass.

For the login it covers a Claude Code CLI that gets the gateway, its pass and no login of the image, and the refusal of a login file for `claude_code`, a gateway for `codex` and a gateway without its address or pass. The real diff reader and probe tool, in a Codex job with a login, answer no call with any of it.

For the diff file it covers the file read by the CLI, also with a login gateway behind it and under a head whose `.gitignore` hides `*.diff`.

It refuses a name Intakt does not give (a tracked path, `../`, uppercase, too few or too many digits, another suffix, a line break, an empty name), a missing file, a link (also hidden by `.gitignore`), a folder, a tracked path of that name, a second untracked file, a file of another valid name, an untracked diff file the job was not told about, and an empty login slot without a name.

For the diff reader it runs the real `docker/job/read-review-diff.mjs` with the machine's `node` under a scripted `codex` (`tests/Core/Review/fixtures/scripted-codex.mjs`), which starts each MCP server its `--config` settings name, as the CLI does, with a bare environment, makes the scripted tool calls, writes every answer to `mcp.json` in the record folder, and prints its calls as `mcp_tool_call` events, then a scripted agent message and `turn.completed`. It takes the record folder, the calls as JSON (`[[tool, arguments], ...]`) and then the CLI's own arguments.

In the record folder, `agent-message.txt` replaces the agent message, and `cut-results` holds a length each logged result text is cut to after the reader returned it.

`tests/Core/Review/Infrastructure/ReviewerInJobTest.php` runs that scripted `codex` with the real reader behind `ReviewerInJob` and the real script on an oversized diff. A cited approval counts after a whole read; it stays `cut-approval` with no read, with a result the log shows cut, and when the task was cut too. `ReviewJobAnswerTest` covers which events give the proof.

`tests/Core/Review/DiffReaderScriptTest.php` drives the reader alone over its standard input. `arguments` absent or `{}` is served; `null`, a path or `[]` is refused with -32602.

A diff file swapped at its path after the start (by a named pipe from `mkfifo`, or another file renamed over it) still gives the file the reader started with, without blocking, under a 5-second limit. A diff of over 500,000 bytes is returned whole. The tests skip without `node` (that case also without `mkfifo`).

It covers the whole file read through `read_diff`, the four server settings and the output limit with every feature still off, a call with a path, the prompt, an array or another tool refused, no server without a diff file, and the refusals of step 2 (no reader, a reader for `claude_code`, a missing, linked or folder reader, a quote in its path, no `node`).

The checkout checks refuse a missing, linked, tracked, misnamed or accompanied `codex` diff file before the reader starts, and the reader does not start on a link. These tests skip without `node`, which the tests gate fails.

For the probe tool it runs the real `docker/job/run-review-probe.mjs` under the scripted `codex`: a call hands `probe-1.json` over and returns the answer Intakt wrote, a content of exactly 65,536 bytes is handed over, and a path as the name, a missing or extra field, a content one byte over and another tool are refused with nothing handed over.

`tests/Core/Review/ReviewProbeToolTest.php` talks to the tool alone over its standard input and answers each request as Intakt does. A restarted server with `probe-1.json` and `answer-1.json` already there hands its call over as `probe-2.json` and returns that answer; a number with an answer but no request is skipped too; and an output folder that cannot be written gives -32603 while a later `ping` is still answered. The tests skip without `node`.

It also covers Claude Code's `--mcp-config`, allow rules and `MCP_TOOL_TIMEOUT`, Codex's five settings, a diff file beside a probe folder, and the refusals of step 3 (a missing, empty or linked folder, a linked tool, a reader without a diff file, no `node`).

`ProbeRequestsTest` covers the order of requests, a request never run twice, the second of two requests in one look refused once the first spent the last run, each refused request shape (also one byte over the limit, and exactly at it allowed), a file of another name ignored, no time left, and a canary that spends the job's last seconds.

An answer that cannot be written is not run again at later looks, and is written at a later look once the folder is back (`ProbeRequestsTest`).

`ProbeFolderTest` covers the folder's mount and tool copy, the arguments after the empty slots, a folder that cannot be made (the held file removed), the sweep's folder for a `probes-*` file alone, and a job without probes (no held file, no input, argument or watcher).

`ProbeInReviewJobTest` runs the whole way through `ReviewerInJob` and `ReviewJob`: the real script and `run-review-probe.mjs` under the scripted `codex` (which writes the verdict in `agent-message.txt` of its record folder as its last message), a loop that looks at the job's output every 50 milliseconds in place of the container runner, and a stand-in for the sandbox's `RunProbe` handler.

There the canary and the reviewer's probe run at the pinned head, the tool returns the answer, and the finding carries the probe and the output Intakt recorded, not the output the reviewer claimed. Over a spent budget the tool returns the refusal, nothing runs, and the finding carries no evidence.

`ReviewProbesTest` covers the pinned head and harness, the fenced output and run identifier, one budget across runs with one canary, a spent budget, a failed canary (nothing run, nothing charged), no target, no time (and one second past the reserve still runs), the cap on seconds and `withinSeconds` for the canary and the probe, the seconds read again after the canary, a query that throws, a timed-out run and a run identifier never handed out.

It also covers a canary the job's time limit cut short and one stopped at its own limit: only the first is not kept, so a later probe with time left runs the canary again and then runs; the second is kept as a failure and refuses every later probe.

`ProbeRunTest` covers an install stopped at `withinSeconds` and an install that used it up, which runs no probe. `ReviewerInJobTest` covers evidence naming the first of two runs of one file, a broken run, and a file name instead of a run.

`ReviewJobInContainerTest` runs a job with probes through the real runner: its allowlist and Squid configuration still name its vendor alone, the probe folder and the checkout are read-only mounts, and a request the running job writes reaches `RunProbe` and is answered in its folder, which is removed afterwards.

`ReviewerInJobTest` covers evidence replaced by the recorded run and evidence naming no run that showed the head dropped; `ReviewInJobOrInProcessTest` covers the target from the round's repository, none without one, a budget per reviewer and the same budget after `within()`.

`ReviewJobTest` covers the reader's mount: its copy under `var/prompts/` while the job runs and its removal, the eighth argument after the name, none for `codex` without a file or for `claude_code`, and the sweep of an old `reader-*` file. It also shows an old `build-login-*` file removed, a fresh one kept, and an old one kept while its lock is held.

`tests/Core/Review/Infrastructure/ReviewerInJobTest.php` runs a `claude_code` review over the ceiling through the real script: the clone's root holds the whole lane diff (the docs diff for the Technical writer) under the name the cut notice gives, the command names it, and an approval counts after a whole read of that file but is `Verdict::cutApproval()` after a partial read, a whole read of another file, no read of it or a cut task too.

A diff at the ceiling (for `claude_code` and `codex`) and a cut task alone get no file. A `codex` reviewer over the ceiling gets the file, the diff reader as the command's argument before the probe folder's, and a prompt that names `read_diff`.

`HeadClonesTest` covers the name's form, two names in one clone and a clone the file cannot be created in; `PromptCutTest`, `FencedTextTest` and `ReviewJobTest` cover the note and the command.

`tests/Core/Review/Infrastructure/ReviewerInJobTest.php` also runs a scripted `codex` through the real script for a `codex` reviewer: its command, the account's login in its `CODEX_HOME` and not in its arguments, the account and usage handed on, an `approve` with no read, and the fenced diff and the citing schema in its prompt.

It also searches from the CLI's own place, with a dummy login: its environment, every process, the job's inputs and its work area. A command of a `claude_code` review finds the login nowhere, while the local stand-in for the vendor gets the request signed in through the proxy's real gateway. The same search in a `codex` review finds it in the input and in `CODEX_HOME`, and the CLI is started with its command tools off.

`ReviewJobInContainerTest` shows a `claude_code` job's container definition without the login and its proxy's with it. `ProbeInReviewJobTest` shows that the sandbox is asked to run nothing that holds the login, and `ProbeRunTest` that a probe finds neither provider's login of the install.

For the citation it covers a cited added line and the removed line of a deletion-only diff (counted), a cited context line or none (not counted), and an unchanged line cited or named by a finding under the number of a removed line (not counted).

It also covers the three proofs as the vendor counts them from a scripted answer (a Codex approval citing a changed line, one citing nothing, a Claude Code approval with and without a confirmed read), and an answer without `cited`, with line 0 or with a citation without a known `side` (unreadable), and the prompt's advice for a cut text.

A `claude_code` job's prompt keeps the plain schema, and its answer with `cited` is unreadable. `CitingVerdictTest` covers the citation check itself.

`tests/Plugin/SymfonyAiVendor/JobReviewVendorTest.php` covers each kind's proof: a `codex` approval with a cited line counts, one without is `Verdict::uncitedApproval()` also after a read, and a `claude_code` approval with only a citation stays `Verdict::unreadApproval()`. A `claude_code` job that approves unread is asked once more: a read approval on the retry counts (`testAClaudeCodeJobThatApprovesUnreadIsAskedOnceMoreAndItsReadApprovalCounts`), and a second unread one is `blocked` (`testAClaudeCodeJobThatApprovesUnreadTwiceIsBlockedAsAnUnreadApprovalAfterTheRetry`).

A `codex` job that approves uncited is asked once more, told to cite: a cited approval on the retry counts (`testACodexJobThatApprovesUncitedIsAskedOnceMoreAndItsCitedApprovalCounts`), and a second uncited one is `blocked` (`testACodexJobThatApprovesUncitedTwiceIsBlockedAsAnUnreadApprovalAfterTheRetry`). It also covers the routing: with a job a `codex` reviewer runs in it, without one in the app's own process.

`EnvironmentAccountLoginsOfCodexTest` covers the pick and hand-over of a Codex login, `CodexLoginsTest` that the job gets the contents written under the lock though the call home changes afterwards. `CodexCliAccountErrorsTest` covers a spent plan, which waits for the plan's reset, and a lost login or a model outside the plan, which takes the account out.

`tests/Core/Review/Infrastructure/ReviewJobTest.php` runs `ReviewJob` with a stubbed `JobRunner`, because the build sandbox has no Docker daemon: the inputs, command, image, allowlist per provider, job id (also that `ab`/`c` and `a`/`bc` give two ids), the prompt file's removal, and each failure above. `ReviewJobInContainerTest` runs `ReviewJob` through the real `ContainerJobRunner`, `DockerEngine` client and `EgressProxy` against the scripted engine `tests/Core/Job/FakeDockerEngine.php`: the checkout is a read-only bind mount under a read-only root, the job sits only on its internal network, its proxy's Squid configuration allows `api.anthropic.com` alone and denies the rest, and a refused tunnel to another host in the proxy's log is recorded as `JobEgressRefused`. `ReviewJobAnswerTest` covers each answer shape refused for both CLIs, `ReviewJobConfigurationTest` the configuration tree and the images, and `tests/Application/ProjectTiersTest.php` the `review_job` section through the booted container. No review job has run against a live engine yet.

With probes, `ReviewJobInContainerTest` also shows that the proxy still allows the vendor alone and the probe folder is a read-only mount, and that a probe the running job writes is handed to the sandbox and answered in that folder.

For Claude Code errors, `ReviewJobTest` shows the reason logged with the project, the reviewer and the unchanged failure, also with a line that is no event beside it and when the CLI exited with 0. The login is redacted from it, a result without a reported error logs nothing, and the failure keeps its usage and stage when the logger throws.

For container engine errors, `ReviewJobTest` shows the reason logged and thrown without the login or the gateway's pass, none of it in the cause or the trace, and the failure kept when the logger throws. It also shows a chain's engine messages in order, without secrets or another class's words.

`SpentPlanInReviewJobTest` runs a whole round over the scripted engine: a proxy still starting after 30 seconds leaves the same reason in the log, the `reviewer_failed` row and the unsettled usage row, also when the engine refuses its removal. A login of either CLI that a failure echoes, the first of a chain included, is in none of them.

For a spent Claude Code plan, `ReviewJobAnswerTest` recognizes the captured result and refuses each near miss (the limit's text alone, another API error, an error flag that is not true, an earlier result). `ReviewJobTest` shows the cooldown and the limit beside the unchanged words, usage and stage, also when the CLI exited with 0. A job without a login, another error and a cooldown that was not stored carry no limit.

For the reset a CLI names, `CliPlanResetTest` covers each form of both CLIs and the texts that name none. `AccountCooldownWindowsTest` covers the end of the cooldown: a date ahead, one past the cap, one in the past, an unreadable one, none, and a measured reset beside it. `ReviewScriptTest` shows the CLI in UTC under an image that sets another zone.

`PlanResetPassedDuringAReviewJobTest` moves the clock while the job runs: past midnight for a Codex time, and past a Claude Code time of the weekly and of the 5-hour limit. It reads the end of the cooldown from the ledger.

For Codex account errors, `ReviewJobTest` uses usage-limit messages only: one in the CLI's events cools the login's account down, also with a line that is no event beside it; an agent message quoting one, or a turn that completed after it, cools nothing; a cooldown that cannot be written is logged, and the job's failure keeps its usage and stage, also when the warning fails too, and carries no account error.

It also shows that a stopped job and one whose CLI exited with 0 carry the limit. `CodexCliAccountErrorsTest` covers the lost login, the model outside the plan and the type each gets with one account, a free second one and a limited second one.

`tests/Core/Review/UseCase/RunReviewRound/SpentPlanInReviewJobTest.php` runs whole rounds with only the job runner (or the engine under it) and the substitute's model scripted. For both CLIs: a spent plan with a substitute, one without that waits until the reset the CLI names, and a CLI failure that is no account error. For Codex also a reviewer that waited and then gives its own verdict, and a lost login with a substitute.

With a spent Codex account beside a listed one without a login, the substitute reviews at the next delivery (#6105). `JobReviewVendorTest` covers the settled usage and the thrown types.

For an expired token, `ReviewJobTest` shows that a `token_expired` 401 throws `CodexTokenExpired` and cools nothing, that another 401 still cools the account, and that an agent message quoting the expiry asks for no refresh. `ReviewJobAnswerTest` pins which messages count.

For a refused refresh, `ReviewJobTest` shows that a refused `CONNECT` to the refresh target throws `CodexTokenExpired` and cools nothing, whatever the case of its host. Another host, another port or a plain request still cools the account, and a Codex job without a login or a Claude Code job fails as before. `JobResultTest` pins which refusals match.

`ReviewerInJobTest` runs the real script with a scripted `codex` and a mocked token endpoint: one refresh and a second job with the new copy that approves (`testACodexReviewerWhoseAccessTokenExpiredRunsOnceMoreWithTheRefreshedLogin`), a second expiry that ends the job as failed and cools the account once, and a refused refresh that starts no second job. After a refused refresh the failure names the rejection by the other accounts (one free, one cooling down), and names none when the cooldown is not stored.

With a stubbed runner that adds the egress refusal to the job's result, the same holds for a refresh the job's egress refused: one refresh and an approving second job, and a second refusal that ends the job as failed and cools the account once (`testACodexReviewerWhoseRefreshTheJobEgressRefused...`).

Both ends are also run with a `codex` that exits with 0 and are still a job failure, not an unreadable verdict. `CodexLoginsTest` covers the forced refresh under the lock and the second caller that gets the login the first one refreshed.

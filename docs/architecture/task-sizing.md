# Task sizing

Plan task T48, part 1 (#4062): the readiness check and the size estimate of one new task; part 2 (#4063): the split of an oversize task into two to four parts, once, and its lower tier on a small account pool (#4098) and the measured split tier per project (#4602); part 3 (#4064): closing the umbrella once every part is closed.

## In short

`intakt:build:size` asks a model once, with no tools, whether a trusted task is ready and how big it is. Plain code checks the typed answer. A task that is not ready is parked with one comment. A ready task of size `split` is split. So is one estimated at the project's split tier or more (700 changed lines by default, at most 400 on a pool of at most one account), after one more call for its parts.

Plain code checks the two to four part lines, records the plan in the ledger, files each part once with a hidden marker, the original's labels and `Waits for` lines for the parts it builds on, and leaves the original open as their umbrella. Intake closes it once a complete listing shows every part closed.

A run that stopped finishes from the plan and finds a part whose create answer was lost by its marker. A task is split once, and a part is never split again.

## The call

`intakt:build:size <project> <issue>` runs `SizeTask`, in the Build module. It takes the `LockFactory` lock `SizingRecords::keyOf(project, task)` (a length-prefixed hash of project and number) without waiting and with no TTL; a run that finds it held fails with "another sizing of it is running" and makes no call.

Under the lock it reads the task and first looks for a split plan of it (see [The split](#the-split)): a task with one is finished from it and never sized again. Otherwise it looks for the latest verdict (a `parked` one on the same text only has its comment ensured).

Otherwise it asks `SizingVendor::size()` once. When the answer says the task is not ready it parks it, records the answer and comments. When it says ready it removes an earlier readiness question and records the answer, or, for size `split` or an estimate at the [split tier](#the-split-tier), splits the task. An invalid answer is only recorded.

`EligibleTasks` reads the open issue through `IssueReads::readOpen()` and applies intake's rule before any call: the issue carries the project's eligibility label (`EligibilityLabels`) and not the `idea` label (`WorkLabels::IDEA`), its author has write access (`SteeringAccounts`), its history (`IssueHistories`, as of the read's update time) holds the same body, the same set of labels and a last editor with write access, and the label was applied by an account with write access. The label set is compared because the history lists every application of a label, also of one removed since. A refused or unreadable issue fails the command with the reason and spends no tokens. The labels the issue holds go into `SizingRequest::$labels` (a `Labels` of the Review contract) for a split's parts and never into the prompt.

`SizingVendor` (`Plugin/Vendor/Contract/`) is its own interface, so the other implementations of `Vendor` need no sizing stub. `SymfonyAiSizingVendor` implements it: it resolves the standard tier for `SizingRequest::$project`, reserves a usage row that names the task, runs `SizingAgent` on a `TierRoutedPlatform`, then settles the row, or leaves it unsettled and rethrows the failure typed (`TypedProviderFailure`), as the judge does.

`SizingAgent` calls an agent with no tools and `PlatformSubscriber::RESPONSE_FORMAT => SizingVerdict::class`. `SizingPrompt` builds the messages only through `PromptAssembly`; the title and the body of the task are fenced as untrusted (`UntrustedSource::Task`). The prompt asks for the size the task earns by itself, never a decision to split, and for size `split` the parts in the split line form of [Choosing work](../design/05-architecture/03-choosing-work.md) (step 3). `SplitTask` splits every ready task of size `split`, and plain code applies the split tier (below).

Both system messages share one parts paragraph, `SizingPrompt::PARTS`. It asks for each part as a vertical slice: every class, method, option, column, dependency or extension point a part adds has its production caller in the same part, and a split that would leave one without a caller moves the caller into that part or merges the two parts. The rule is an instruction to the model only: `SplitLines` checks the line form of a part, not what it adds.

## The split tier

`SplitThreshold` (`UseCase/SizeTask/`) applies the measured tier of [Choosing work](../design/05-architecture/03-choosing-work.md) (step 3). A project's tier is its `build.split_lines`, a whole number of at least 1 that `BuildRoutingConfiguration` checks at boot, defaulting to `SplitThreshold::DEFAULT_LINES` (700). `config/packages/ai.php` passes it per project in the parameter `BuildServices::SPLIT_LINES` and keeps it out of `BuildServices::ROUTING`. A project missing from the map gets 700.

The tier is lower when the pool is small: the enabled accounts of every `Provider` case, counted through `EnabledAccounts::of()` (`Core/Ai/Contract/`), are at most one, the one-account install of the [Budget and model planner](../design/05-architecture/06-budget-and-model-planner.md). There the tier is the lower of the project's and `SplitThreshold::SMALL_POOL_LINES` (400, the top of size M in the plan's size scale).

A ready verdict below `split` whose `estimated_lines` reach the tier forces a split, unless the task is a part. The tier compares the model's estimate only, in changed lines and before any build.

The [size screening of a pushed head](lanes.md#size-screening-of-a-pushed-head) is another check with a limit of its own. It measures the pushed change in characters, counts prose by words and compares the sum with the project's `review_size_limit`, never with `split_lines`. A head past that limit goes to the Maintainer for a split; this command does not split it.

Because that verdict has no part lines, `SizeTask` calls `SizingVendor::size()` once more with `SizingRequest::askingForParts()`. For that call `SizingPrompt` sends `SizingPrompt::PARTS_INSTRUCTIONS` as the system message instead of `SizingPrompt::INSTRUCTIONS` (which the first call sends unchanged): the same text, except that the paragraph on the size says plain code has already decided the split and asks for size `split` and its parts; the fenced title and body are the same. A second answer of size `split` (so with parts `SplitLines` accepts) is split as usual, its size and estimate in the plan, whatever its `ready` says, because the first answer already found the task ready. Any other second answer, invalid or below `split`, keeps the task whole: the first verdict is recorded as `ready` and the task is never parked. The next run on the same text ends with `already_sized` and makes no call.

## The verdict

`SizingVerdict` holds `ready`, `missing` (a list of `ReadinessGap`: `observable_result`, `acceptance_condition`, `single_outcome`), `size` (a `SizeTier`: `small`, `medium`, `large`, `split`), `estimated_lines`, `reason` and `parts` (a list of `PartLine`, each holding one part in the split line form in its `line`, so the model answers `"parts": [{"line": "..."}]`). The Validator refuses a negative line count, an empty or overlong reason, more than four parts and an empty or overlong part line (`#[Valid]` on `parts` checks each `PartLine`); plain code (`agreesWithItself()`) refuses a verdict that is not ready with nothing missing, a ready one that names a gap, a repeated gap, size `split` without parts and another size with parts. `SizingAgent` also checks the answer's JSON text against the constructor's parameters, because the mapping drops a field it does not know, keeps the last of a field written twice and takes an object for the list: an extra or a missing field, a field written twice (the field names in the text are counted, nested ones too, so the count allows one `line` per part), a `missing` or `parts` that is not a JSON list, and a part that is not an object holding only `line` are no verdict. Last, it reads the parts with `SplitLines::partsIn()` (`Domain/`): a split that check refuses is no verdict either.

`SplitLines::partsIn()` takes two to four lines. Each line holds the markers ` | done-when: `, ` | verify: `, ` | files: ` and ` | depends on: ` exactly once and in that order, so a field runs to the next marker and a ` | ` inside a field (a `verify` of `php app.php | wc -l`) stays in it; no field is empty. `depends on` is `none` or `part <n>` references separated by `, `, each naming an earlier part once. No part may start a chain longer than two (part 3 on part 2 on part 1 is refused, part 3 on parts 1 and 2 passes). A line with a line break (`\r`, `\n`, U+2028, U+2029), a NUL byte, bytes that are not UTF-8 or `<!--` is refused, because model text in a filed part must not start a `Waits for` line, open an external block or forge a part marker. A title longer than 256 characters (GitHub's limit) is refused before the plan is recorded, so no plan holds a part GitHub cannot file.

An answer that is not JSON, that the mapping or the Validator refuses, or that contradicts itself is no verdict: `Sizer::size()` returns `null`. A failed call (a rate limit, an unreachable endpoint) is not an answer and stays a typed provider error.

## What plain code does with it

| Verdict | Task | Recorded after |
| --- | --- | --- |
| ready | the readiness question of the latest verdict, if that one parked the task, is removed through `ParkedTasks::clear()` | `task_sized`, outcome `ready`, size and estimated lines |
| not ready | parked with one question through `ParkedTasks`, then one issue comment through `TaskComments::postOnce()` | `task_sized`, outcome `parked`, the missing items (after the park, before the comment) |
| ready, size `split` | an earlier readiness question is removed, then the task is split (see [The split](#the-split)); a part of an earlier split is kept whole instead | `task_split_planned` before any part, `task_split` last; for a kept part `task_sized`, outcome `ready`, size `split` |
| ready, below `split`, at the project's split tier or above | an earlier readiness question is removed, then the parts are asked once and the task is split; a part, or an answer without valid parts, keeps it whole | as for size `split`; kept whole: `task_sized`, outcome `ready`, the first verdict's size and lines |
| none (invalid) | not parked, not split, no comment, an earlier question stays | `task_sized`, outcome `invalid` |

The question and the comment are worded by `BuildQuestion::forMissingReadiness()` from the closed list of gaps, never from the model's text; the comment is `asComment()`: the question and its choices. The parking is the one that a builder's question and a bug task missing a part use (see [Build task](build-task.md#the-parked-task-record)).

A ready verdict clears the question as the run that parked it (the `run` of the latest `parked` line), so a question a build run stored later stays. A question that cannot be removed fails the command and records no `task_sized`.

## One comment per text

`TaskComments::postOnce()` (`Plugin/GitHubForge/Contract/`) takes a `KeyedComment` (the text and a key); `SizeTask` passes `sizing-` and the `text` hash of the record as the key. `GitHubTaskComments` first reads every comment of the issue through `GitHubIssueComments::of()`. When a comment posted through this App (`IssueComment::$byThisApp`, which GitHub alone sets) holds the line `<!-- intakt:once <key> -->`, nothing is posted. Otherwise it posts the comment with that line appended through `GitHubIssueComments::post()`. A read that fails posts nothing and fails the command. A key with other characters than lowercase letters, digits and hyphens is refused before any request.

The read comes first because GitHub can store a comment and still answer the post as failed (a 502, or an answer the forge code cannot confirm). The `parked` verdict is already on record by then, so the retry on the same text makes no model call: it words the comment again from the recorded missing items, calls `postOnce()` with the same key, finds the stored comment by its marker and posts nothing, or posts the comment when the failed run did not store it. It records nothing new and ends with `already_sized`; a failed read or post fails it as before. The issue holds one comment, and the parked question and the comment name the first verdict's items. The match is on the marker and not on the wording, so an edited task that still lacks the same item gets a comment of its own.

## The record

`task_sized` has the lock's key as its subject. For a `parked` verdict it is appended right after the park and before the comment, so `parked` means the task is parked, and the comment is ensured on every run on the same text. For `ready` and `invalid` it is appended last, so `ready` means the earlier readiness question is gone. A task that is split gets no `task_sized` line: its `task_split_planned` line holds the verdict's size, estimated lines, text and run. A failed park fails the command and records no `task_sized`; a failed comment fails the command after the `parked` record. The payload holds the project, the task number as text, the outcome, the missing items, the size, the estimated lines, `text` (a hash of the title and body) and `run` (the id the sizing parked the task under). It never holds the title, the body or the model's reason, because they are untrusted text.

## One verdict per text

Before the call, `SizingRecords::latestVerdictOf()` reads the `task_sized` lines of that subject and keeps the last one with outcome `ready` or `parked` (`RecordedSizing`; a `parked` line whose missing items are not all known gaps does not count). When its `text` hash is the task's, the run ends with outcome `already_sized` and no call; a `parked` one first ensures its comment (see [One comment per text](#one-comment-per-text)). Only the latest verdict counts: a task whose text was sized ready, edited into a text that was parked and then restored is sized again, so the restored text releases the parked question. An `invalid` line does not count, and an edited title or body is sized again. One `ready` line of size `split` on the same text is the exception: it was recorded before the split existed (#4062) and has no part lines, so a task with no plan that is not a part is sized once more and split from the new verdict (`RecordedSizing::awaitsItsSplit()`); after that its plan ends every run.

## The split

`SplitTask` runs under the sizing lock, in this order:

1. **Plan.** It appends `task_split_planned` (subject: the sizing key) and reads it back. The payload holds the project, the task number as text, the size, the estimated lines, `text`, `run`, `parts` (the part lines as the model wrote them, as a JSON list of texts) and `labels` (the original's labels as read, as a JSON list of texts); never the title, the body or the reason. No part exists before this record.
2. **Parts.** In the plan's order, each part goes through `TaskParts::fileOnce()` (`Plugin/GitHubForge/Contract/`) as a `PartIssue`: the part's title; a body `Part <n> of <m> of #<task>, split by sizing.` with its done-when, verify and files lines and one `Waits for #<number>` line per part it depends on; the marker `<!-- intakt:part <sizing key> <n> -->`; the original's labels; and the plan's moment.
3. **Umbrella.** The original stays open, and intake never offers it for a build once its plan is on record ([Work intake](work-intake.md#umbrellas-splitumbrellas)). `TaskComments::postOnce()` posts `This task was split into #a, #b. It stays open as their umbrella.` under the key `split-<sizing key>`.
4. **Record.** It appends `task_split` with the project, the task, the run and the part numbers in order. The command prints `outcome split`. This record is what later closes the umbrella ([Work intake](work-intake.md#closing-an-umbrella)).

`GitHubTaskParts` files each part once by its marker, as [Filing split parts](forge-contract.md#filing-split-parts) describes. A failed read creates nothing.

**Resume.** A run that finds a `task_split_planned` line skips the model: with a `task_split` line it ends with `already_sized`, without one it repeats steps 2 to 4. The resume starts like any sizing run, so the original must still be open, carry the eligibility label and pass the steering check. A part whose create GitHub stored but answered as failed is then found by its marker, and the comment by its key, so each part exists once and later parts wait for the first part's real number. `SplitPlan::of()` decodes the plan with JSON objects kept apart from lists. A plan line whose project or task is not the task being sized, whose parts are not a JSON list or no longer pass `SplitLines`, or whose labels are not a JSON list of texts fails the command (`planUnreadable`) and splits nothing. A failed part filing or umbrella comment (steps 2 and 3) fails the command with `notSplit`; a refused append of `task_split_planned` or `task_split` fails it with `notRecorded`.

**Once.** The plan is read whatever the task's text, so an edited original is never sized or split again. A task is a part (`SplitTask::isPart()`) when its body holds `<!-- intakt:part `, when the forge kept its number for a part of the same project and the project's current repository (`TaskParts::isFiledPart()`, read from the `part_issue_created` lines, so from the moment a part is filed, before the split is finished), or when a `task_split` line of the same project lists its number. So an edit that removes the marker from a filed part does not make it a split candidate, also while its split is unfinished, and the same number in another project, or in another repository after the project was remapped, is not a part. A `split` verdict on a part keeps it whole and records `task_sized` with outcome `ready` and size `split`. One limit stays: whenever a part's number was not recorded (its create answer was lost, or the ledger refused the `part_issue_created` line with the number), the marker is its only identifier until a later run of the split finds it by that marker and keeps its number. A trusted author who copies the marker into a task only keeps that task whole.

## Tokens

The `started` row of the call carries the project and the task number (`UsageStarted::$task`), so a task's sizing cost is read from the ledger by its number. The call is settled when it answered, valid or not, and left unsettled when it failed.

## Not built here

Copying the original's own `Waits for` lines into its parts, the brief check, the check of Evidence items and the validity check against main.

Tests:

- `SplitTaskTest`, the split: parts in order with `Waits for` lines, markers and labels, the plan before any part, the umbrella, never split twice, a split interrupted at each step and resumed, an unreadable plan or label list, a plan with an object for a list or of another task.
- `SplitTaskTest`, what counts as a part: a part kept whole, a part whose marker an edit removed, also a part of a split that stopped before its end, the same number in another project still split, a task sized as `split` before the split existed.
- `SplitThresholdTest`, the call: a one-account pool at the boundary splits from the second answer, two accounts or one at each of two providers keep it whole with one call, a part and an estimate one line below keep it whole, a second answer without parts keeps it ready and unparked, a second answer with parts that says not ready still splits.
- `SplitThresholdTest`, the tiers: the default tier and a project's own tier split at their value and keep one line below whole, another project's tier does not apply, a one-account pool caps a higher tier at 400 and keeps a lower one.
- `SizeTaskTest`: overlap forced by a re-entrant run inside the vendor call, failed park and comment, a comment stored but answered with 502 and its retry, an edit that makes the task ready, repeat sizing.
- `SizingRetryTest`: a retry after a comment stored but answered with 502 asks no second model call, whatever that call would answer.
- `SizingASampleTaskTest`: the whole path over a scripted platform. Its split case and its cases one line below and at the default tier, a project's tier and the one-account tier are in the `persistence` group, on `DoctrineLedger`.
- `SizingAgentTest`: the first call sends the unchanged instructions, the call for parts its own; both carry the vertical-slice sentence.
- `SplitLinesTest`, `GitHubTaskPartsTest`, `EligibleTasksTest`, `SizeTaskCommandTest`, `SymfonyAiSizingVendorTest`, `GitHubTaskCommentsTest`.

The umbrella's close is tested with intake ([Work intake](work-intake.md#closing-an-umbrella)).

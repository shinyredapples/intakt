## Review flow

### In short

A review starts from one of three doors: the `intakt:review` command, the MCP `start_review` tool or the dashboard button. Intakt opens a round with one reviewer per panel member and queues each as its own message, so workers review in parallel. Each reviewer reads the change with read-only tools and returns a verdict.

When all are in, the verdict step sorts the findings into the act list and follow-ups, and the quorum policy decides the outcome from the counted votes. Every step is a ledger event, and the dashboard's review page is rendered from those events.

Worth knowing:

- A round is refused before it opens when a tier it needs is not mapped.
- While the network is offline, the start gate refuses a new round with the cause `offline`, and a queued reviewer waits in the queue instead of starting; a reviewer already running goes on ([Network outages](network-outages.md#starts-wait-while-offline)).
- While the engine lacks this release's egress proxy image, a round with a reviewer that would run in a container is refused before it opens, and such a queued reviewer waits ([The proxy image](job-containers.md#the-proxy-image)).
- A finding that quotes code is dropped before the verdict step when none of its quoted code fragments is in the change (the quote check). A finding without a checkable quote, or with at least one quote that is in the change, is kept, and so is a moved claim ([A repeated claim on a new head](#a-repeated-claim-on-a-new-head)).
- A finding of any severity is kept too when the head's version of the file it names holds one of its quotes. In a file the change does not touch it is marked as about an unchanged line (a P1 or P2 only when it does not also quote the change beyond that file), and the verdict step keeps it only when the change makes that line wrong ([Findings about an unchanged line](#findings-about-an-unchanged-line)).
- A finding whose `search_target` is set (kind `name`, `file` or `test`) skips the quote check, because its quote is the target it says is absent; the declaration check runs on it instead ([Declaration check](#declaration-check)). A moved claim skips both.
- `Domain\ReviewersAgree` tells when the Code reviewers' verdict step needs no model call: the same decision, P1 and P2 findings, each passing the quote check. Findings are the same when severity, file and text match; case counts; white space collapses only before the first backtick and after the last. A text with a fence or an indented line is compared exactly. A P3, follow-up, failed review, empty round or changes without findings prevents it.
- `ReviewersAgree::sharedBlocking()` returns the P1 and P2 findings every reviewer raised under one decision. It returns none when a reviewer failed or requests changes without a finding.
- `DecideRoundHandler` asks `ReviewersAgree` once every reviewer of the round has a stored verdict, but never agrees in plain code in a round with a finding about an unchanged line, because only the model can tell whether the change makes that line wrong. When they agree, `VerdictStepCall::agreed()` marks every finding `act` in plain code (a moved claim still `defer`, see [A repeated claim on a new head](#a-repeated-claim-on-a-new-head)), with no model call, and the round records `judge_done` with `path` set to `plain_code`.
- Otherwise the shared blocking findings are `act` in plain code, one about an unchanged line apart. One model call gets only the other findings the quote check kept (P3, unshared and unchanged-line ones); with none left, no call runs. Both sets of marks form one `VerdictStepCall`, which keeps the fallback flag of the model's answer and records `path` `model`, because a model call ended the step; with no call, it records `plain_code`. A row without `path` reads as `model`.
- Plain code links shared findings of one hunk: `ReviewersAgree::sameCauses()` gives each later one the nearest earlier one with its severity, file and words as `same_cause_as` (a tie goes to panel order); `CausesInOneHunk` and `OnePerPlace` keep links at most five lines apart.
- A mark the model returns for a finding it was not asked about is ignored, and so is its link to one.
- A reviewer's follow-up item is never sent to the model.
- Every kept P1 and P2 reaches the act list, whatever the verdict step marked it, a gate gap too. One about an unchanged line follows its mark instead: `defer` makes it a follow-up and `reject` rejects it.
- A gate-gap P3 never reaches the act list: marked `act` or `defer` it is a follow-up, marked `reject` it is rejected. An owner's proposal (a P3 the owner fixes, requirement starting with `Proposal:`) is routed the same way ([Technical writer lane](technical-writer.md)).
- A P1 that recurs on another head gets an escalation review, and its verdict is kept and reused.
- No round opens on red CI: the review lane sends the head back first, unless its one failed job shows a transient failure, which reruns that job once before the head can go back ([Red CI before a round](#red-ci-before-a-round)).

The rest of this page is the detailed reference.

One review from a door to the act list. The pages [Review rounds](review-rounds.md), [Verdict step](vendor.md#judge) and [Quorum policies](quorum-policies.md) hold the details; this page only shows how they connect. The round's states (collecting, complete, judged) are the `review_round` state machine, declared by the Workflow attributes on `src/Core/Review/Infrastructure/ReviewRoundStateMachine.php`; each reviewer's states (queued, running, interrupted, verdict, failed, blocked) are the `reviewer` state machine, declared the same way on `src/Core/Review/Infrastructure/ReviewerStateMachine.php` ([Review rounds](review-rounds.md)).

```mermaid
flowchart TD
    cli["intakt:review"] --> start
    mcp["MCP start_review"] --> start
    btn["Dashboard button"] --> start
    start{"Every tier the round needs mapped?"} -->|no| refused["RoundTierNotMapped: refused, no round opened"]
    start -->|yes| run["RunReviewRound on command.bus"] --> gate{"Start gate: decideRound()"}
    gate -->|offline| refusedOffline["StartRefused: refused, no round opened"]
    gate -->|start| open["Open the round: ReviewRound, one RoundReviewer per panel member, review_started in the ledger"]
    open --> queue[("async queue: one ReviewWithReviewer per reviewer")]
    queue --> askAgain{"Start gate, before the lease"}
    askAgain -->|"offline: queued again after 60 s"| queue
    askAgain -->|start| w1["Worker: reviewer 1 reads the snapshot with the read-only tools"]
    askAgain -->|start| w2["Worker: reviewer 2"]
    w1 --> verdicts["Verdicts: approve or changes with findings (a reviewer's blocked with findings is recorded as changes, an answer naming a reserved failure id is unreadable), or blocked from Intakt"]
    w2 --> verdicts
    verdicts --> complete{"Every reviewer in?"}
    complete -->|no| wait["The round stays collecting"]
    complete -->|yes| collected["Round complete: findings join the change's finding list"]
    collected --> verdictStep["DecideRound: the quote check drops findings with a checkable quote when none of their quoted fragments is in the change nor in the file they name at the head, and the declaration check drops a claim that a name, file or test is missing when the head holds it, never a moved claim; plain code marks act every P1 and P2 finding all reviewers raised under one decision, one about an unchanged line apart, and the verdict step marks the rest act, defer or reject, with no model call when none is left (a P3 that is a local edit in a touched file is act, a finding about an unchanged line of a file the change does not touch only when the change makes that line wrong); every other P1 and P2 reaches the act list whatever its mark; a P1 or P2 marked defer or reject keeps the verdict step's note, if it gave one; an act list entry that merged findings keeps its own note, or else the first note of a finding it merged"]
    verdictStep --> act["Act list (every kept P1 and P2, one about an unchanged line only unless marked defer or reject, and the P3s marked act that are neither a gate gap nor an owner's proposal), follow-ups (the P3 and unchanged-line findings marked defer, and a gate-gap P3 or an owner's proposal marked act), the quote check's dropped findings, of any severity, with their reasons and the changed lines nearest to each quote, each reviewer's counted vote, the P2s a split approval leaves open and a key for each P1 in judge_done"]
    act --> recurring["recurring_p1_found for each round on another head than the first that flagged the same P1 key"]
    recurring --> ledger
    act --> quorum["The quorum policy decides from the counted votes"]
    act --> ledger[("Ledger")]
    open --> ledger
    verdicts --> ledger
    ledger --> dash["Dashboard review page"]
    w1 --> updates["RoundUpdates: Mercure publish"]
    w2 --> updates
    verdicts --> updates
    verdictStep --> updates
    updates --> live["Dashboard live updates"]
    quorum --> out["intakt:review prints the decision and the act list"]
    verdictStep -->|failed for good| failed[("DispatchOnFailureStamp: RecordFailedVerdictStep, round stays complete")]
    failed --> outFailed["intakt:review ends blocked: the judging failed"]
    wait -->|upper wait passed| outLate["intakt:review ends blocked: no outcome in time"]
    verdictStep --> publish["PublishVerdict: a reviewer-for-loop round, or one of a pull request handed to Intakt, publishes its status and comment on the head (nothing without a GitHub App or once the pull request is merged or closed); an approved head handed to Intakt that needs the owner is pending, and the owner is asked on the first head that shows the decision, else once it needs nothing else"]
```

A built head reaches this flow only after its hand-back round ([Hand-back checks](hand-back.md#the-round)): `intakt:hand-back:check` checks the bundle and the pull request text, and a refusal goes back to the builder once with its fixed reason (`hand_back_sent_back`) and hands the task over the second time in a row (`hand_back_handed_over`), so no review is spent on it. Today nothing connects the two: the build lane (T56) will run the round, push an accepted head and send the reason to the builder or the hand-over to the maintainer agent. Before a push, `intakt:build:task` updates the project's mirror again, then runs the pre-push [check job](check-job.md) on the head merged into current main whenever main moved since the branch last merged it, with main as the first parent as in CI's merge. Current main is the mirror's `HEAD` when the job clones the mirror: the commit that update fetched, or a newer one when another update of the same mirror ran between that update and the clone. So while main stays at the commit the job cloned, the pre-push check and CI check the same merged tree; main that moves after the clone (while the check runs, or before CI starts) is not in the check, and CI checks the merge with the newer main. A conflict with current main ends the build at that check, and so does a merge that fails without git reporting a conflict, with a reason of its own.

A pushed head waits in the review lane's queue. Before reading its CI, the lane asks the forge whether the head conflicts with main. A conflicting head never waits for CI, which the forge does not run on it, and leaves the queue at once: back to its builder to merge main, or, for a pull request no build of this install opened, with one comment naming the files both sides changed ([A head that conflicts with main](lanes.md#a-head-that-conflicts-with-main)).

Every arrow into the ledger is an append of one event (`review_started`, `verdict_received`, `judge_done`, ...); the dashboard pages are rendered from the ledger (apart from the forge budget on `/reviews`, which comes from the forge's recorded readings, see [Dashboard](dashboard.md)), while the live updates reach the page through the Review module's `RoundUpdates` contract, which the Dashboard publishes to Mercure.

The workers stream each tool call and the narration before it as they go and each reviewer's answer once read, as a typed `ReadAnswer` (verdict, then each finding's severity, file, line, kind and title) or the marker of an answer that could not be read, never as the reviewer's raw text, which the Dashboard never publishes to Mercure (`MercureRoundUpdates::answerRead()` publishes the `answer_read` stream, #2252) (`LiveProgress`, see [Live updates](live-updates.md)).

The round's latest state (`RoundProgress`: reviewers started and finished, both counted from the stored round) is published after each verdict, after a reviewer is handed back to the queue (a rate limit, a busy or exhausted account) and after the verdict step (`LiveRoundProgress::publishLatest()`).

A reviewer a worker takes and starts is announced once its lease is committed, followed by the round's latest state (`LiveRoundProgress::publishStartOf()`, `RoundUpdates::reviewerStarted()`), and the Dashboard publishes the board's headline after each start and each round change (see Board headline in [Live updates](live-updates.md)).

Opening the round queues `RoundOpened`, whose `PublishRoundStartHandler` publishes the round's latest state from the queue after the round is committed (0 started of N unless a reviewer started first).

**Who can fix a finding, old and new name** (#4472, #1728 decision 2). A reviewer names who can fix a finding as `developer` or `owner`; `FixableBy` has no `builder` case, so an answer naming the old `builder` cannot be read as a verdict (`VerdictInText`), like any other answer that breaks the verdict's rules.

The stored verdicts, round findings and ledger rows are read through `StoredFindingNormalizer`, which reads a stored `builder` and a stored `developer` both as `FixableBy::Developer`. A round stored before the rename loads, and its findings compare equal to the same finding reported again. Every write through it stores `developer`. A release with part 1 (#4472) reads the rows this release writes; an older release does not, so a rollback past part 1 cannot read a new row.

The `review_verdicts` MCP tool answers `developer` for a stored `builder` row and a stored `developer` row alike (`tests/Core/Mcp/Contract/StoredFixableByReadContractTest.php`). The findings resource, written through the same `stored` serializer, shows `developer`.

**The outcome and the act list agree** (issue #2643, D4 of #1860). A round that ends as `changes` always has a finding of a reviewer voting `changes` on its act list. No reviewer holds a round at `changes` only for P3 findings, or findings about an unchanged line, that the verdict step deferred or rejected.

The votes are counted once, when the verdict step is done: `DecidedRounds::record()` passes each reviewer's stored verdict through `Domain\CountedVote`. It is built from the round's reported findings (`StoredFindings::reportedIn()`, under the ledger's ids), the ids the ledger gave before the round (`StoredFindings::recordedBefore()`) and the round's `DecidedFindings`.

`RoundLedger::judgeDone()` records the counted decision of each reviewer that gave a verdict under `votes` in `judge_done` (reviewer id to `approve`, `changes` or `blocked`).

<a id="a-kept-decision"></a>**A kept decision** (#6338). On a [clean merge of main](handed-to-intakt.md#intakts-review-counts) the verdict step is skipped when every reviewer's stored verdict still says what it said on the head before, its class of the protected part aside. `UseCase\DecideRound\KeptDecisions` then records that round's decision again, and `judge_done` names the round as `kept_from`. It carries no P1 keys and settles no rejected finding a second time.

A kept round holds what the round it keeps holds: while a [hand-over for a recurring P1](#the-third-time) stands over that round, it stands over the kept one too. `KeptReviews` keeps nothing when two reviewers of the round share a role name, because only the name tells whose vote is whose, or when a judged round of the change has no readable identity. The merged head then gets a full review.

It also keeps nothing while something newer stands against the round (`SettledHeads`), because the kept decision would undo it:

- **The owner sent the head back.** Its newest owner decision is a send-back.
- **A recurring P1 of the head was escalated.** A `recurring_p1_found` names one of its rounds, answered or not, and no hand-over covers the head. Under a hand-over the decision is kept and the hand-over stands.
- **The head has a later round.** An open, failed or withdrawn one can hold an objection no judged round shows.
- **The round's own verdict was withdrawn.**

Each is asked of every round that holds the same decision: the one that gave it and every clean merge that kept it. So a send-back of one merge, or a later review of it, also counts when a newer main is merged into the head under it.

`ReviewChange` (the console and JSON output), `VerdictForTheLoop` (the verdict the loop reads) and the dashboard's review page (`LedgerRounds`) all count those votes for the quorum through `ChangeDecision`, so the three get one quorum result. It also holds the vote of a reviewer without a verdict, and `publishedFromRows()` gives the [task report](task-report.md#the-other-loops-tasks) a round's published verdict from its rows.

The Review callers (those two and the round budget in `DecidedRounds`) decide a round through `UseCase\ReviewChange\RoundDecision`: `votesOf()` turns each reviewer into a vote (blocked without a verdict, the counted vote else, the given verdict for a round judged before votes were counted) and `of()` gives `blocked` for a replay or a round without a quorum, else `ChangeDecision` over the quorum.

`ReviewChange` passes the panel's quorum; the others read the one `review_started` recorded. The readers read the round's votes once (`RoundLedgerReading::votesOf()`), not once per reviewer; `DecidedRounds` passes the votes it is counting instead.

The console and the review page show that result as the outcome. The published verdict differs from it in one case: `LoopReviewComment::verdict()` publishes an approval whose act list holds a P1 as `changes`, through `ChangeDecision::published()`. So two approvals beside one reviewer's P1 under a majority quorum show `approve` on the console and the page, and are published as `changes` naming the P1.

A reviewer without a verdict still votes `blocked`. A reviewer missing from `votes` (a row written before votes were counted) votes as its verdict was given.

A `changes` verdict is a failed review when one of its findings carries a reserved failure id such as `no-tools`, which a model can name itself in its answer (`Verdict::isFailedReview()`). It counts as `blocked` because `FindingLedger::recordVerdict()` records none of its findings, so nothing of it can be on the act list. An `approve` or `blocked` verdict keeps its decision.

Any other `changes` verdict counts as `changes` when one of its findings is on the act list. It counts as approval when each of its findings is one of these, and otherwise as `blocked`, so the Developer is never sent back with nothing to act on:

- a P3 the verdict step marked `defer` or `reject` (or `act` for a gate gap or an owner's proposal);
- a P1 or P2 [about an unchanged line](#findings-about-an-unchanged-line) marked `defer` or `reject`, only when the verdict carries an [approval proof](#the-proof-of-an-approval), because a reviewer that read nothing or cut input must never count as approving;
- a finding the declaration check refuted.

A refutation sets a finding aside only for the reviewer whose finding it is: the reviewer's finding must carry the same text, the same search target (kind and value) and the same file as the reported finding, and the refuted finding's text and file must match too, because the file's namespace and imports decide which name the target resolves to. Another reviewer repeating the id with a different claim, or citing another file, still counts.

`Verdict::mayCountAsApproval()` treats a `changes` verdict whose findings are each a P3 or a search target (`name`, `file` or `test`) as one that may become approval, so the guards that refuse an approval (such as the required read guard) refuse it before it is stored.

It does so for every finding with a search target, of any severity and also one the declaration check will keep, because the guards run before that check: such an unread `changes` is then shown as `unread-approval` rather than as `changes`, which still never approves.

That rule decides only the vote. Deferred findings, and gate gaps or owner proposals marked `act`, become follow-ups (`DecidedFindings::$followUps`). Rejected findings stay rejected (`DecidedFindings::$rejected`) and are not follow-ups.

That covers a verdict whose finding the quote check dropped: the verdict step never saw it, so a dropped P3 never approves and a dropped P2 does not send the round back; only a refuted finding, never a quote drop, sets a vote aside.

It also covers a P3 finding the verdict step gave no mark (an unreadable answer marks nothing, so it approves nothing) and a finding that matches no reported one. A `changes` verdict without findings is never approval.

A reviewer's finding is matched to the reported findings by id when it is a repeat of an id the ledger gave before the round, of an open or closed finding. Otherwise it is matched by the fields `Domain\CountedVote` compares, because the ledger gives a new finding an id of its own.

Those fields are severity, file, line, symbol, text, requirement, who can fix it (`fixable_by`), `regression`, `gate_gap`, evidence (probe and output, compared by value; no evidence matches only no evidence) and the search target (kind and value). Other stored fields, such as the title and the kind, are not compared.

The change's finding ledger does not keep which reviewer reported which id. The `reviewer_findings_recorded` rows of the event ledger, written when the round completes, are read by the dashboard's Trends page and by [a scoped re-review](#a-scoped-re-review), not by the vote. So every match counts: a reported finding alike in all those fields that is on the act list keeps a new finding's vote at `changes`, but never a repeat's.

Another reviewer's finding of the same text that differs in any of those fields (another severity, requirement, evidence, `regression` or `gate_gap`) never counts for it. The severity that counts is the ledger's, which a new finding's stored verdict already holds, because `GoalpostRule` is applied before the verdict is stored.

Only the counted vote changes. The verdicts `ChangeReview` shows, the stored verdict JSON and each `ReviewerOutcome` keep the reviewer's own decision, and a replay, stale verdicts and a missing quorum end as before. The approvals count in the comment `VerdictForTheLoop` publishes (`N of M Code reviewers approve`) counts such a reviewer as approving.

Because a `changes` verdict of only P3 and search target findings can count as approval, the guards that refuse an approval refuse it too (`Verdict::mayCountAsApproval()`, which treats a reviewer's `blocked` with findings as the `changes` it is recorded as).

A `changes` with a P1 or P2 can count as approval too, when each is about an unchanged line and set aside. The verdict is not refused for that, because its findings would be lost: it keeps them and only gets no proof when it read nothing or saw cut input (`Verdict::needsReadProof()`), so its vote then stays `blocked`.

A subscription CLI that read nothing through the review server gets `unread-approval`, and a reviewer shown cut input gets `cut-approval`. There are two exceptions, both only when the cut input is the diff alone.

A review job's own events show a whole read of the diff file before the answer: a `Read` of it for `claude_code`, a `read_diff` result that matches it for `codex` (`ReviewerInJob::stillCut()`). A `codex` reviewer in Intakt's own process shows, in its CLI's events, a read through the round's review server of every file the diff changes that the head still holds, each small enough for the server to answer whole (`ReviewerAgent::stillCut()`, see [Reviewer agent](reviewer-agent.md)). A cut task still gets `cut-approval`.

Both guards see the severities the round will store. `ReviewerAgent` applies `GoalpostRule` to the answer, with the round's number (`ReviewBrief::$round`, set by `ReviewWithReviewerHandler`) and the open and closed findings, before its cut-input guard, and returns that verdict to `SymfonyAiVendor`. So a `changes` whose P2 the second round lowers to P3 is refused like a P3-only one.

Tests: `tests/Core/Review/Domain/CountedVoteTest.php` covers both sides of each rule:

- Deferred or rejected P3s approve; a P3 on the act list or a P2 gives `changes`. A deferred or rejected P2 about an unchanged line approves a proven verdict and blocks an unproven one.
- A dropped P2, a dropped P3, an unmatched P3 or a P3 without a mark gives `blocked`; a dropped finding beside an act one gives `changes`.
- A refuted finding approves for its own reviewer, also as an exact repeat of its id; a repeat with other text, another search target or another cited file, a quote drop of a name claim, and a refuted finding beside an act one do not. Through a real `FindingLedger`, a refuted new finding approves beside another reviewer's finding on the act list that differs only in its search target, and that one gives `changes`.
- A repeat of an earlier id is matched by that id only; a repeat of any other id is matched by content, because the ledger gives each new finding an id of its own.
- A deferred P3 approves beside another reviewer's P2 of the same text, and that P2 still gives `changes`.
- Through a real `FindingLedger`, a deferred P3 approves beside another reviewer's P3 on the act list that differs only in its evidence, or only in `regression`, or only in `gate_gap`, and that one gives `changes`.
- Two findings alike in every field give `changes` when either is on the act list.
- A failed-review `changes` counts as `blocked`, while an approval, a blocked verdict and `changes` without findings count as given.

The other tests:

- `ReviewChangeTest`, with the scripted vendor: P3s all deferred, or rejected, approve with an empty act list while the shown verdict stays `changes`. A P3 marked act, or a P2 beside a deferred P3, gives `changes` with that finding on the act list. A dropped P2 or P3, a P3 the verdict step left without a mark and a `changes` verdict naming a reserved failure id are `blocked` with an empty act list.
- `DecidedFindingsTest`: only a P3 marked `reject` is among the rejected.
- `FindingsAcrossRoundsTest`: every reviewer is told its round's number.
- `PublishVerdictTest`, for a `reviewer-for-loop` project: a deferred P3 is published as `2 of 2 Code reviewers approve; findings to act on: 0.` with `success`, and a P2 beside a deferred P3 is published as changes naming only the P2.
- `LedgerRoundsTest`: the page counts the recorded vote, and an older row without votes decides as given.
- `RoundLedgerPayloadsTest` and `RoundLedgerReadingTest`: the `votes` written and read back.
- `VerdictTest`, `SymfonyAiVendorTest` and `ReviewerVerdictTest`: a P3-only `changes` from a blind CLI or on cut input is refused, and so is one whose P2 names no requirement in round 2. A `changes` with a P1, with a P2 that names a requirement, or with that P2 in round 1 is kept.

**A split vote converges from the second reviewed head** (#4609, D1 of #4601; design: [Reviews](../design/05-architecture/07-reviews.md#review-convergence)). After the counted votes, `JudgedRounds` passes them to `Domain\CountedVotes::withSplitApproval()` with the round's reviewed-head position, each Code reviewer's verdict as given and the act list.

The position (`ReviewedHeads::positionOf()`) is 1 plus the distinct heads of earlier judged rounds of the change on which at least one Code reviewer gave a counted vote that is not `blocked`. A retry or a second round on the same head adds none. Neither does a round that [kept an earlier decision](#a-kept-decision).

From position 2, exactly one Code vote short of approval becomes `approve`: a `changes` whose findings are all P2 or P3 and none tagged (`Finding::isTagged()`: a `tags` entry or the `security` kind). It needs a Code reviewer whose own verdict is `approve`, every Code reviewer voting and no P1 or tagged finding on the act list.

The dissenting `changes` must meet the same guards as an approval: a confirmed read, complete input and no cut input. A dissent that fails any of them never converges. The split admits a `changes` of only untagged P2 and P3 findings, P3s alone included, because the judge may act on every P3 and that dissent then stands in for an approval as well.

The split also needs every reviewer outside the Code lane to have voted and approved, so a Technical writer that failed before its verdict keeps the dissent as `changes`.

The P2 entries of the act list, merged one per place and cause by `OnePerPlace` as publication reads it, are recorded as `open_p2s` in `judge_done` beside `votes`, so the console, the page and the loop count the same approval. The Technical writer's vote is left to `ChangeDecision`. `VerdictForTheLoop` hands the P2s to `LoopReviewComment::openP2Section()`, which `GitHubForge` writes into the pull request text through `PullRequestOpenFindings` (see [Forge contract](forge-contract.md)).

Tests: `CountedVotesTest` covers both sides of each condition, each tag and the `security` kind. `OpenFindingsSectionTest` and `PullRequestOpenFindingsTest` cover the section appended, replaced or left alone, markers in a fenced example ignored, an unclosed fence closed before the appended section (at the opener's indent inside a list item), a push right after the write that leaves the text alone, a text overwritten right after the write on the same head that fails, and a refused or unreachable write that fails.

`PullRequestOpenFindingsTest` also covers an edit, a push or a person's own copy of the section right before the write: each stops the write, and none leaves a record that the section is Intakt's.

`PublishVerdictTest` covers the split asking for changes on the first head and approving on the second, with the P2 in the text read back through `ChangeTexts`. It also shows that a second round on one head does not converge, that a retry replaces its section and that a head the pull request moved past leaves the text alone.

<a id="the-round-budget"></a>**The round budget** (#4610, D1 of #4601; design: [Reviews](../design/05-architecture/07-reviews.md#review-convergence)). After the split, `DecidedRounds` decides the round's outcome through the same `RoundDecision` as `VerdictForTheLoop`, over the votes it is counting.

Only the outcome the loop publishes as `changes` spends the budget, with at least one Code vote that is not `blocked`: a `changes` decision, or an approval whose act list holds a P1 (published as `changes`, for example under a majority quorum). Both decide it through the one `ChangeDecision::published()`. Any other approval, a blocked round (a replay too) and a head no Code reviewer judged record nothing, and an earlier replay round is no reviewed head (`ReviewedHeads::codeReviewerVoted()`).

For such a rejection, `Domain\ReviewedHeadBudget::outcomeOfRejection()` takes the same reviewed-head position as the split. Below the budget it gives null. The budget is 3, or 5 when an open finding of the round is tagged: one on `DecidedFindings::$actList` or wrapped in `$followUps` (the deferred ones), with the tags a repeat inherits. A P3 the verdict step marked `reject` or left unmarked is on neither list, so its tag does not extend the budget.

At or past the budget it gives `Contract\BudgetOutcome::HandOver` when a P1 on the act list is tagged and has `evidence`, else `Merge`. The tag and the evidence must be on the same P1.

Evidence means the finding's `evidence` field (a probe file and its output): the probe is the reviewer's test or script run against the head, so it is the failing test or reproducing input the design asks for, and the verdict schema keeps its shape. Both the probe file and its output must be non-blank: a finding without evidence was only read, and a probe that printed nothing showed nothing.

`CountedVotes::withBudget()` carries the outcome, and `RoundLedger::judgeDone()` records it as `budget` (`merge` or `hand_over`) in `judge_done`, under the round's and the change's locks with the votes. A null budget is left out of the row (`SKIP_NULL_VALUES`), so the rows a release before #4610 wrote and reads stay byte for byte the same.

A `hand_over` stops the next build like the [recurring-P1 hand-over](#the-third-time): `EscalationsOfChange::outcomeAtLatestHead()` (through `BudgetHandOvers::refusalIn()`) throws `Contract\TaskHandedOverAtReviewBudget` while a judged round on the latest head holds it, from the same settled read, so `intakt:build:tier` and `intakt:build:model` choose no tier ([Model choice](model-choice.md)).

`ChangeEscalations::handedOverAtReviewBudget()` reads the same rows for the head `intakt:build:rework` checked, from a settled read like the outcome's (rounds, ledger, then both again; a round opened meanwhile on that head is read on the next pass, and a change still moving after three passes throws `EscalationStillPending`), so that command refuses the rework with `review_budget_reached`, counts no run and hands the task over to the Maintainer ([Rework](build-rework.md)). A round on a newer head releases it.

That read fails closed, as the recurring-P1 check does: when the latest round's head cannot be read, or a `judge_done` row of a round on the latest head does not decode, it throws `EscalationStillPending`. `DecideRework` turns that into `ReworkNotDecided`, so the command prints `rework not decided: ...` and records no run.

A `merge` hands its head to landing by itself (`UseCase\HandBudgetHeadToLanding`, #6056). The judging queues `HandBudgetHeadToLanding` on `async` in its own transaction. The handler holds the change's publication, round and change locks and calls `Merge\Contract\LandingQueue::handListedHead()` with the pull request as `ListedHeads::lastReadOf()` gives it: the address the forge lists, the head and the update time. It passes the round's id too, for the follow-up task below. Landing then makes every check it makes of an approved head.

It leaves a head out when:

- the project is reviewer-for-loop, or the round's verdicts were withdrawn;
- the listing holds another head or none, or a newer round exists;
- an owner P1 or P2 is open and no approval of the owner stands on the head, the owner sent the head back ([Owner approvals](#owner-approvals)), or the change is with the Maintainer;
- an escalation still has no outcome an hour after the judging;
- the message is handled 55 minutes or more after the publication, because the send-back may be about to start;
- nothing was published, and the owner's decision on the newest listed change is still unread (asked last, so any other reason is the one recorded). The limit is an hour after the judging and after that change, and at the latest three hours after the judging, however often the pull request changes.

Owner findings come from two places: the head's `owner_findings_published` line and the round's own act list, because a verdict that is not published writes no line. A standing approval settles both, so `LandingExclusions` reads it first. An approval the forge voided settles neither, and no approval lifts another exclusion.

The head is ready as of the watcher's last read of the pull request, not as of the hand-over (#6113), so landing refuses every change that read did not see ([The landing step](merge.md#the-landing-step)). `Watcher\Contract\LastRead` holds that read. The message comes back every minute (`HandOffNotDue`) until the read is far enough:

- **The verdict is in it.** A published verdict's comment and label are changes too. So where verdicts are published, the watcher's listing must begin a minute or more after the publication (`LastRead::beganAtOrAfter()`). When nothing is published an hour after the judging, the handler stops waiting for a publication. A later one counts as an edit.
- **The owner's decision is in it.** A listing shows that something changed, not what. So the status pass must have read the owner's decision at exactly the listed update time (`LastRead::coversTheOwnersDecision()`), in a read that began two minutes or more after it: a send-back can share the listed second. One it finds leaves the head out.

An edit of the text that this read did see does not stop the landing. The watcher stores both times with its [listing](forge-contract.md#what-the-watcher-last-read).

One `budget_head_settled` ledger line per round records `handed_to_landing` or why the head was left out, so a repeated delivery does nothing, also after landing refused the head. A queue that refuses the hand-over writes no line, and Messenger retries the message.

Each wait raises Messenger's own retry count, so failures have one of their own. `RetryFailedHandOff`, a `command.bus` middleware, counts them in a `FailedHandOffs` stamp and asks `CountedRetries` for the `async` transport's next delay ([Review rounds](review-rounds.md)). However long a hand-over waited, a failure (a refusal of the landing queue, a database lock) gets all of `max_retries`; then the message is parked in `failed` with its own cause.

`HandOffRetried` carries that count too, and `KeepFailedHandOffsForRetry` puts it back on the message, because a parallel worker process (`--concurrency`) loses the stamp. Tests: `HandOffRetryInParallelWorkerTest` and `RetryFailedHandOffTest`.

`StoredChangeRequests::areAskedOn()` answers no for a `merge` head in two cases: its hand-off has no line yet, for at most an hour after the publication, or landing has it, waiting or holding the slot. It reads the `budget` of the head's newest published round and the project's board (`Merge\Contract\LandingBoards`, [Merge](merge.md)). The pull request matches by `ChangeAddress::sameChange()`, the commit exactly.

A head left out, or one that leaves the queue while its pull request stays open (refused, released, past the wait ceiling), is sent back as before. A rejected head without the `merge` outcome is sent back also while landing has it. Tests: `HandBudgetHeadToLandingTest` and `BudgetHeadInLandingTest`, on SQLite.

**A later round on a queued head** (#6156). The newest judgment of a commit decides, also before its verdict is published. `Infrastructure\StoredHeadJudgments` implements `Contract\HeadJudgments::mergeWithdrawnAt()`. It takes the judged rounds of exactly that commit, newest first, in every spelling of the change, and returns the time of the newest `judge_done` row when that judgment:

- is a `hand_over`, whoever handed the head to landing;
- has any other outcome than `merge` (also an approval or a blocked round), and an earlier round of the commit had `merge`, or its judgment is lost or cannot be read;
- cannot be decoded, because it may be the `hand_over`.

When no `judge_done` row names the newest judged round (the row is lost, is not valid JSON or has no readable `round`), the judgment counts as made at the moment of asking. So it refuses the head also after a person hands it over again, until a later round of the commit can be read.

A round whose recorded identity cannot be read is passed over, because it cannot show which commit it judged.

Landing then [refuses the head](merge.md#a-head-a-newer-judgment-no-longer-merges) as `review_changed`. Tests: `NewerJudgmentTest`.

Once a `merge` head lands, `UseCase\FileBudgetFollowUp\FileBudgetFollowUpHandler` files one follow-up task. It takes `Merge\Contract\ChangeLanded`, reads the round that message names in `sentByRound` and does nothing unless that round's `budget` is `merge`. A refused landing announces nothing, so it files nothing.

That is the round that sent the head to landing (#6157), so a round that judges the head again before the message is handled changes nothing, whether it approves or merges.

The handler reads the latest decided round of the reviewed head when the landing names no round (a person handed the head over, or the release before queued it or [started its attempt again](merge.md#the-tables) after a rollback), or names a round of another head.

The task lists every finding on the act list and every deferred one, by severity, each redacted on one line inside an `<!-- external -->` block. Lines that together pass 60,000 characters are each shortened to an equal share. The secret scan also reads them before that cut, and a hit files nothing (#6147). The key is the project, the pull request and the reviewed head, so a repeated delivery finds the first task.

The task goes only to the repository whose pull request landed (#6158). On every delivery, before any forge call, `LandedRepository` compares `ConfiguredRepositories::nameOf()` with the pull request's `ChangeAddress::repository()`, case aside. When the project names another repository by then, or none, the handler files nothing and fails with `Project "alpha" names acme/gadget now, not the repository <pull request> landed in.` A repository renamed since the landing counts as another one.

A rate limit brings the filing back at the reset. Any other failed call and a repository that does not match bring it back every minute for an hour after the landing, with the reason in the worker's log; then the message reaches the failure transport with that reason. Tests: `FileBudgetFollowUpTest`.

The owner reads the completed merges on the dashboard's `/reviews` ([Dashboard](dashboard.md)). `Contract\LandedBudgetMerges` takes the changes of the rounds whose `judge_done` says `merge` and picks their landings from `Merge\Contract\CompletedLandings::in()`: the project's `landing_attempt` rows with the outcome `landed`, each with the commit the reviewers saw. A landing is listed when the latest judged round of that commit is one of those rounds. So a later round that approves the landed head takes it off the list, although its follow-up task is filed.

The list has no limit, because the owner sees every such merge. So each project's landings, merges of main and judged rounds are read once, however many merges it has. `LatestJudgedRounds::idsAt()` picks the latest rounds from columns, in the order of `ReviewRounds::latestJudgedAt()`, and loads no diff (`LatestDecidedRoundTest`).

The listing does not wait for the follow-up task, and it writes nothing. Tests: `BudgetMergesPageTest`.

Tests: `ReviewedHeadBudgetTest` covers both boundaries (3 and 5), a tagged deferred P3 (a rejected or unmarked one does not extend), the `security` kind, a tag and evidence on two different P1s, and blank probe output or file.

`ReviewedHeadBudgetRoundTest` runs scripted verdicts on SQLite: an untagged P1 records `merge` on the third reviewed head only, also under a majority approval with a P1 to act on. A demonstrated tagged P1 records `hand_over` on the fifth and refuses the build (also after a later approving round on that head).

In it, a second round on one head, a head every Code reviewer was blocked on, a replay rejection and an earlier replay spend nothing, an approval records nothing, the stored row leaves out an unset `budget`, and a newer head releases the hand-over. An unreadable latest head, or an undecodable `judge_done` on it, leaves the rework pending; one on an older head does not.

`ShowBuildTierCommandTest`: no tier is printed; `ChooseBuildModelCommandTest`: no model is chosen or recorded; `ReworkPullRequestCommandTest`: the rework is refused and the task handed over once, also on a head a later round approved with green CI, where an unreadable budget leaves the rework undecided instead of `nothing_to_rework`.

**One entry per place and per cause in the act list.** The act ids (every P1 and P2 finding the quote check kept, whatever the Code reviewers' verdict step marked, except one about an unchanged line that it marked `defer` or `reject`, and the P3 findings it marked `act`, gate gaps apart, from `DecidedFindings::of`) name findings.

The class and test names in this section are the ones in the code: #4458 and #4625 renamed the verdict step's types to `Contract\DecidedFindings`, `Contract\VerdictStepDone`, `Infrastructure\VerdictStepAgent` and `UseCase\DecideRound\DecideRoundHandler` (with `DecidedRounds` and `DecideRoundTest`). Stored values such as `judge_done` keep their names.

`StoredFindings::actListOf()` turns them into the act list with `Domain\OnePerPlace` (the rule of `Finding::$merged`, see [Review verdicts](review-verdicts.md)), so `ReviewChange` (the console and JSON output), `VerdictForTheLoop` (the verdict the loop reads) and `RoundActListTool` (the MCP tool) all hold the same list. An act list entry can carry one optional note of the verdict step (`Finding::judgeNote()`, null by default, set with `withJudgeNote()`), its reason for a rejected or deferred P1 or P2.

`actListOf()` takes the round's `judge_done` record (`RoundLedgerReading::judgeDoneOf()`, null before the verdict step has answered, which gives an empty act list) and sets each reported finding's `verdict_note` from it (`VerdictStepDoneFinding::$verdictNote`, already redacted when it was recorded) before `OnePerPlace` groups them, so a P1 or P2 the verdict step rejected or deferred (one [about an unchanged line](#findings-about-an-unchanged-line) apart, which leaves it) stays on the act list with its note and one without a verdict step answer has none.

A merged entry keeps its own note, or else the first note of a finding it merged. The `review_act_list` and `start_review` answers show it as `verdict_note`, fenced (see the note of a `Finding` in [Review verdicts](review-verdicts.md)).

The text output of `intakt:review` (`ReviewReport::asLines()`) prints it on the line after the entry as `verdict step: <note>`, escaped like the finding's text, and each `act_list` row of its JSON carries it as `verdict_note` (listed in `ReviewOutput::FIELDS`, unfenced, as console output for the owner and not a prompt), only when the entry has one (`ReadRoundToolsTest`, `OnePerPlaceTest`, `RoundLedgerReadingTest`, `ReviewReportTest`, and `tests/Plugin/LocalGitForge/VerdictStepNoteInReviewOutputTest.php`, which decides a scripted round through `ReviewChange` and prints it).

Reported findings at one file and line, both among the act ids, become one entry: the highest severity, the id and text of the first reviewer in panel order (when that finding is a P3, of the first P1 or P2 that joins it, so a P3's text never shows under a higher severity), and the ids of the others in `merged`, each listed once and never the entry's own id (a finding reported twice with one id merges nothing).

So do two act findings the verdict step gives one cause: it may name, per finding, `same_cause_as`, the id of another finding it was given with the same cause in the same file (`DecidedFinding::$same_cause_as`, asked for by `VerdictStepPrompt`). `VerdictStepAgent` treats an answer whose `same_cause_as` names the finding itself or an id it was not given like any invalid answer (every blocking finding acts, no links).

`DecideRoundHandler` keeps only the links whose two findings are in one hunk of one file of the round's diff and at most `CausesInOneHunk::NEARBY_LINES` (five) lines apart (`Domain/CausesInOneHunk` over `Infrastructure/DiffHunks`, read through `DecidedRounds::hunksOf()`; a dropped link leaves the mark and the verdict step's `note`). `DecidedFindings::of()` keeps the links between findings the verdict step was given as `sameCause` (finding id to the id it names).

`RoundLedger::judgeDone()` records them under `same_cause` in `judge_done` (a row written before reads with none, through the default of `VerdictStepDone::$sameCause`), `RoundLedgerReading::judgeDoneOf()` reads them back with the rest of the row, and `actListOf()` passes them to `OnePerPlace` for every caller. `OnePerPlace` groups the act findings by place and by recorded link before it builds any entry, so a finding linked to one entry while it sits at the place of another joins the two into one entry in either panel order.

`OnePerPlace` tries the links in the panel order of the linking finding and applies one only when the joined group stays in one file and at most `CausesInOneHunk::NEARBY_LINES` from its lowest line to its highest. A link that would stretch the group further is ignored, though it stays recorded, so of a chain of links at lines 3, 8 and 13 the finding at line 13 stays an entry of its own with its text (see [Review verdicts](review-verdicts.md)).

A P3, or an unchanged-line finding, that the verdict step marked `defer` or `reject` never joins an entry, so it stays apart from an act finding at its place, while another P1 or P2 it marked `reject` still joins; findings at different lines or files stay apart, and a finding without a place is never merged. The ids and their persistence across rounds are unchanged, and `judge_done` records the act ids under `act`.

The text output of `intakt:review` (`ReviewReport::asLines()`) prints a merged entry's ids joined with `+` in the id slot (`F1+F2 P1 src/Cart.php:12: ...`), and each `act_list` row of its JSON (`ReviewOutput::FIELDS`) carries `merged`, the list of the other ids (empty for an entry that merged nothing).

**The stored findings of `judge_done`.** `RoundLedger::judgeDone()` applies `OnePerPlace` to the decided findings, so the `findings` of `judge_done` hold each act entry as the act list holds it, beside the findings it merged, each as reported. The entry keeps its higher severity and its `merged` ids on `VerdictStepDoneFinding::$merged`.

Each finding also records its `file` and `line`, and its `title` and `kind` as the reviewer gave them (`VerdictStepDoneFinding::$title` and `VerdictStepDoneFinding::$kind`). A merged entry has the survivor's title and kind, because `OnePerPlace` builds the entry on the surviving finding. A row written before these were recorded reads null for them, with no back-fill.

The review page shows the entry as one card named by its own id, with the merged ids as secondary text (`Also reported as F4`), and no card for a finding it merged (see [Dashboard](dashboard.md)).

Tests: `ReviewChangeTest` (one entry naming both ids, a rejected P3 apart and a rejected P1 joined at one place, different lines), `OnePerPlaceTest` (also a link into an entry from the place of another, in either panel order, a chain within five lines, and a chain of links past five lines that keeps the far finding apart, an owner entry a developer P1 or P2 turns `developer`), `ReviewReportTest` (the joined ids) and `ReviewOutputTest` (the `merged` field).

`RoundLedgerPayloadsTest` covers the recorded entry, its survivor's title and kind, and an older row read with null for both. `tests/Core/Mcp/Contract/FindingTitleAndKindContractTest.php` covers title and kind in `review_verdicts`, `review_act_list`, the findings resource and the `judge_done` event read back from SQLite.

`tests/Core/Dashboard/UseCase/MergedActEntryPageTest.php` runs one round through `ReviewChange` with two reviewers reporting one place and finds the same entry in the text output, the JSON and on the page. In a round with three reviewers the page entry (ids, severity, text) equals the one `StoredFindings::actListOf()` returns for the round.

In a third round the verdict step links two findings of one change at lines 12 and 14 of one hunk (one entry at the higher severity in the text output, the JSON and on the page) or in two hunks (two entries).

The cause links are covered by `VerdictStepAgentTest` (a kept link, a link to an id not given or to the finding itself), `CausesInOneHunkTest`, `DiffHunksTest`, `DecideRoundTest` (the recorded entry and `same_cause`, two findings without a link stay two entries, no link across hunks or to a dropped finding, the far finding of a chain of links past five lines kept as its own entry) and `RoundLedgerReadingTest` (read back, none in an older row).

Each call a reviewer makes goes out with the output limit of the reviewer's tier (`max_output` in the project's tier mapping, set by `TierPlatform`), so a full verdict fits; see [Capability tiers](capability-tiers.md).

A review the provider stops at that limit (`MaxOutputTokensException`) is run once more by `SymfonyAiVendor` with twice the limit (twice `Tier::defaultMaxOutput()` when the mapping carries none), in a new conversation, because the stored one refuses a second start under its id; the stopped call is left unsettled and the retry reserves its own usage row.

A second stop reaches `ReviewWithReviewerHandler` as the exception, which records `reviewer_failed` with `MaxOutputTokensException` as its failure. Tests: `tests/Core/Review/UseCase/RunReviewRound/OutputLimitRetryTest.php` and `tests/Plugin/SymfonyAiVendor/SymfonyAiVendorTest.php`.

An answer that cannot be read as a verdict (`VerdictUnreadable`, see [Reviewer agent](reviewer-agent.md)) takes the same retry, except that its call is settled with its tokens. A second one is recorded as `reviewer_failed` with `VerdictUnreadable::keySafeInWords()` as its failure ([What an unreadable answer records](#what-an-unreadable-answer-records)).

So it reaches neither the verdicts nor the judge and never counts as `changes` or `approve` (`tests/Core/Review/UseCase/RunReviewRound/UnreadableAnswerTest.php`: a readable retry, a failed reviewer blocking a panel of one, and panels of two under the `all` policy).

A verdict that withholds approval names at least one finding: a `changes` or `blocked` verdict with none (`Verdict::withholdsApprovalWithoutFinding()`) is not a valid verdict, so `SymfonyAiVendor` settles its call, throws `Review\Contract\ChangesWithoutFindings` and runs the review once more at the same limit in a new conversation marked `ReviewerConversation::$askedToNameFindings`.

For it, `ReviewerPrompt` adds `ReviewerPrompt::NAME_FINDINGS_OR_APPROVE` as the last user message (Intakt's own fixed text, so it is not fenced). It says the earlier answer's `findings` list was empty, shows one complete finding object (`ReviewerPrompt::EXAMPLE_FINDING`, with every field the schema asks for) and asks the reviewer to put every problem into `findings` or approve.

A second such verdict reaches `ReviewWithReviewerHandler` as that exception and is recorded as `reviewer_failed`, so it never reaches the judge as a rejection that names nothing, and a `blocked` verdict without findings reads as a failed reviewer like a `changes` one instead of as an answered `blocked` with 0 findings.

An approval without findings and a `changes` verdict with one are not asked again, and a retry stopped at the output limit fails the reviewer with `MaxOutputTokensException` without a third call at twice the limit. Tests: `tests/Core/Review/UseCase/RunReviewRound/ChangesWithoutFindingsRetryTest.php` and `tests/Plugin/SymfonyAiVendor/ReviewerRetryVendorTest.php`, which replays the recorded verdict-only answer `{"verdict":"changes","findings":[],...}` and reads the example finding as a finding.

A reviewer call that cannot reach the model endpoint (an HTTP client `TransportExceptionInterface`: a failed DNS lookup, a refused or dropped connection, a timeout) is left unsettled, typed by `SymfonyAiVendor::typed()` as `Plugin\Vendor\Contract\ProviderUnreachable` (the judge's calls are typed the same way) and run once more at the same limit in a new conversation.

The retry reserves its own usage row, so it counts against the review's budget like any call, and a second unreachable call reaches `ReviewWithReviewerHandler` as `ProviderUnreachable` and is recorded as `reviewer_failed` (`tests/Plugin/SymfonyAiVendor/ReviewerRetryVendorTest.php`, which also covers the request to name findings).

A reviewer call whose stream ends before its answer is complete (`IncompleteStreamException` without a previous `RetryableExceptionInterface`) is left unsettled and run once more by `SymfonyAiVendor` without streaming, in a new conversation, on a `TierRoutedPlatform` that answers with `UnstreamedModelCatalog`, so `ReviewerAgent` sends no `stream`; the retry reserves its own usage row.

A second cut keeps the first cut's reason and ends the reviewer as `Verdict::incompleteStream()` (blocked), as before the retry, with the first cut's provider, model, raiser, chunk count and last chunks as the finding's evidence (see [Vendor](vendor.md)); a rate limit or a server error of the retry reaches `AccountLimitedVendor` as `ProviderRateLimited` or `ProviderFailedTransiently`.

The retry is not retried in turn, because `retriedOnce()` catches only the first try's failure: a retry stopped at the output limit fails the reviewer at once with `MaxOutputTokensException` (no call at twice the limit), and a retry whose answer is no verdict or a `changes` or `blocked` verdict without findings fails it with `VerdictUnreadable` or `ChangesWithoutFindings` (`CutStreamRetryVendorTest`).

Every retry runs in a conversation marked `ReviewerConversation::$askedAgain`, so the live view shows where it starts (see [Live updates](live-updates.md)). A transient error or a limit after the first answer delta, which `StreamedAnswer` turns into an `IncompleteStreamException` with the provider's exception as the previous one, is not retried: the account has cooled down by then, so the reviewer ends blocked at once, as before the retry rule.

A provider whose `Provider::streams()` is false (the subscription CLIs) never streams, so its cut is not retried (`tests/Core/Review/UseCase/RunReviewRound/CutStreamRetryTest.php` and `tests/Plugin/SymfonyAiVendor/SymfonyAiVendorTest.php`).

`ReviewChange` turns the recorded failure into plain words through `Review\Contract\FailureInWords`, so the round's `reasons` hold `<role> reviewer failed, <words>`, the console prints it as a `reason:` line, and no class name reaches the console. A failure recorded in words, as an unreadable answer is, passes through.

A recorded class has words of its own: the output limit reads "stopped at its output limit", a `changes` or `blocked` verdict without findings "gave no approval without naming a finding", an unreachable endpoint "the model endpoint could not be reached", and an unknown class "failed with an unexpected error".

A reviewer in the `blocked` state (no provider left, a stopped worker, a failed message) is named `<role> reviewer blocked, <reason>` instead, and so is one whose recorded verdict is a `blocked` verdict Intakt gave, with `Verdict::blockedReason()` (the text of its one finding) as the reason, so every blocked reviewer has a `reason:` line (#2758, `ReviewChangeTest`, `BlockedReviewerReasonPageTest`).

A reviewer without a verdict still votes as blocked in `Review\Contract\ChangeDecision`, so a failed reviewer never helps a quorum: beside a reviewer asking for changes the round is `changes`, beside an approval it is `blocked` (`ReviewChangeTest`).

The dashboard's review page uses the same two classes, `FailureInWords` and `ChangeDecision`. The failed reviewer's note is the same words, and a judged round shows the outcome `ChangeDecision` gives for the `quorum` recorded on `review_started`, over all the round's reviewers, a failed or unstarted one voting as blocked, beside how many failed.

`tests/Core/Dashboard/UseCase/FailedReviewerPageTest.php` runs a round through `ReviewChange` with a reviewer stopped at the limit and finds the console's decision on the page (see [Dashboard](dashboard.md)).

The output limit above and its retry at twice the limit are only for providers that take one. The subscription CLIs (`claude_code`, `codex`) get no output limit, because `Provider::limitsOutput()` is false for them.

An `approve` from a `claude_code` reviewer in a review job counts only when the job CLI's own events show a successful `Read` of a regular file of the head (`SymfonyAiVendor::jobReadOrRefused()`, see [Review job](review-job.md)); otherwise it is `Verdict::unreadApproval()`. On the first try that refusal is not returned: the same reviewer is asked once more, told to read first, and only a second unread approval is returned (`ApprovalWithoutRead::askedAgainIfFirst()`, see [Vendor](vendor.md)).

One from a `codex` reviewer in a review job, which reads no checkout file but can read the supplied diff file through the reader, counts only when a typed `cited` place of its answer names, with its side, a line the diff in its prompt adds or removes (a removed line at its place in the old file), or a finding names a line that diff adds; otherwise it is `Verdict::uncitedApproval()`, an unread approval with that reason (#3401, `tests/Plugin/SymfonyAiVendor/JobReviewVendorTest.php`).

On the first try that refusal is not returned either: the same reviewer is asked once more, told to cite a changed line, and only a second uncited approval is returned (#4791).

The rule below is for a reviewer in the app's own process.

An `approve` from a reviewer in Intakt's own process that does not read the checkout (`claude_code`, `codex`) counts only when its own call shows a read through the round's review server (for a call a limit moved to another account of the provider, only the read of the account that answered counts, `Ai\Infrastructure\AnsweringRawResult`); otherwise `SymfonyAiVendor::readOrRefused()` turns it into `Verdict::unreadApproval()`, a `blocked` verdict.

A `claude_code` reviewer is asked once more after that first refusal, as in a job; a `codex` one in Intakt's own process is not (only a `codex` job is, above).

For `claude_code` that means the CLI's stream reports the server `connected` in its `init` event and holds at least one answered call of the server's tools (#1407); the exact events are in [AI providers](ai-providers.md). Tests: `tests/Plugin/SymfonyAiVendor/ClaudeCodeReviewerTest.php`, `CodexReviewerTest.php`.

## What an unreadable answer records

A reviewer whose second answer cannot be read either is recorded as failed with `the reviewer's answer could not be read as a verdict: <reason>` (`VerdictUnreadable::keySafeInWords()`). `RoundReviewer::recordFailure()` cuts that text to the 255 bytes of the `failure` column, ending in `...` when cut. The model's own text is never in it, because it can echo a key.

`VerdictUnreadable::becauseKeySafe()` records its reason as it is, because the reason is Intakt's own wording:

- a malformed tool call, the round limit, or a review job that left no answer Intakt can read;
- ids marked both resolved and repeat (all ids the ledger gave), or finding ids reserved for failed reviews (Intakt's own constants, `Verdict::claimedFailureIds()`);
- ids [the reviewer's brief does not hold](#ids-a-verdict-may-name), when each has a ledger id's shape (a capital letter and at most 9 digits);
- a Technical writer's finding outside the docs pages, or a repeat of its that names a proposal for a finding that was none;
- a broken constraint in `VerdictParser`, when its path holds only property names and list positions and its message template keeps no placeholder once numbers are filled in.

`VerdictUnreadable::because()` takes any other reason, one that can quote the model's answer. That reason stays in the exception's message, and only a fixed text is recorded, the stage it is given (`VerdictUnreadableStage`, #5120):

| Stage | Recorded text | When |
|---|---|---|
| `BrokenJson` | the answer's verdict JSON did not parse | prose, broken JSON, an empty answer, or a `json` block Intakt does not accept |
| `NotOneText` | the answer was not a single text | a tool call read as the answer, or several parts with two texts or none |
| `WrongType` | a verdict field had the wrong type or an unknown value | a value of another type, or one outside the field's set, such as a decision Intakt does not know; not the class of the protected part, which then reads as none |
| `UnknownField` | the verdict had an unknown field | a field the schema does not name |
| `MissingField` | the verdict left out a required field | a left-out field, also when the JSON is a string or `null` |
| `NotMapped` | the answer's JSON could not be mapped to a verdict | any other failure of the serializer |
| `FailedValidation` | a field failed validation (path withheld) | a broken constraint whose path or message can hold the model's text |
| `NotLedgerIds` | the verdict named ids that are not ledger ids | ids the brief does not hold, at least one without a ledger id's shape |

`VerdictParser` tells the mapping stages apart by the classes in the exception's chain of causes, never by a message. `OpenFindingIds` gives `NotLedgerIds`. A round stored before the stages existed holds the class name `VerdictUnreadable` instead, which `FailureInWords` reads as the same words without a reason.

Tests: `VerdictParserTest` (every stage but the last, each with no text of the model), `ReviewerVerdictTest` (the last one, and the ids' reasons), `VerdictUnreadableTest`, `UnreadableAnswerTest` (the stage in the ledger and in the round's `reasons`), `LongRunTest` and `RoundReviewerFailureTest`.

## The proof of an approval

The check that lets an approval (or a changes verdict of only P3 and search target findings) count also names its proof (#3402): `Contract\ApprovalProof`, `checkout-read` ("read the checkout") or `change-cited` ("cited the change"). Every `changes` with findings is checked the same way (`Verdict::needsReadProof()`), because a split vote or a set-aside unchanged-line finding can count it as approval; one that fails keeps its findings and only gets no proof.

- A `claude_code` job's confirmed read and a confirmed read through the review server in Intakt's own process (`claude_code`, `codex`) give `CheckoutRead`; a `codex` job's cited changed line gives `ChangeCited` (`JobVerdict::counted()`, `SymfonyAiVendor::readOrRefused()`).
- A provider that reads the checkout through its own tools (an API-key reviewer) passes no check for its approval, so that verdict has no proof; its `changes` with findings gets `CheckoutRead`, unless its input was cut.
- `Verdict::provedBy()` sets it on the vendor's verdict, in a property the serializer ignores, so no answer can claim one. `RoundLedger::verdictReceived()` writes it as `proof` into the `verdict_received` row, no key when there is none.
- `RoundLedgerReading::proofsOf()` reads a round's proofs by reviewer (the latest row decides) for `StoredVerdicts::of()`, which puts each on its `PanelVerdict`; `ReviewReport` prints it after the decision (`approve (read the checkout)`) and as `proof` in the JSON verdict row.
- `LedgerRounds` sets it with `Dashboard\Domain\ReviewerOutcome::provedBy()`, and `proofInWords()` gives the words only while the reviewer's latest row is its answer.

Tests: `tests/Plugin/SymfonyAiVendor/JobReviewVendorTest.php`, `tests/Plugin/LocalGitForge/ApprovalProofInReviewOutputTest.php`, `tests/Core/Dashboard/UseCase/ReviewApprovalProofPageTest.php`.

## Where a reviewer runs

A reviewer answers in one of two places. The detail of the job path is in [Review job](review-job.md); this section says which path a review takes and what differs on each.

**The install decides first.** `JobReviews::of()` (`Core\Review\UseCase\RunReviewRound\JobReviews`) returns a `JobReview` only when `ContainerEngine::isConfigured()` is true, that is, when `INTAKT_CONTAINER_ENGINE` (`ContainerEngine::VARIABLE`) is `docker`, the only engine it accepts. An unset or empty value makes it false, and every review of that install then runs in the app's own process. Any other value makes it throw, so a misconfigured install does not fall back to in-process review.

**A reviewer in a job can run probes** (#4555). Each `JobReview` carries the reviewer's `JobProbes`: a budget, the canary's outcome and the runs, pinned to the round's head with its base as the harness. The job's `run_probe` tool hands a probe to the app, which runs it in the probe sandbox and answers, and a finding naming a run carries the recorded probe and output as its evidence ([Review job](review-job.md#the-probe-tool)).

A reviewer in the app's own process has no probe tool.

**The output says whether probes are available** (#2013). After the review, `intakt:review` and `intakt:demo` ask `HeadProbes::at()` (`Plugin\LocalGitForge\UseCase\ReviewChange`) for a `ProbeAvailability`, which `ReviewReport` prints as the `probes:` line and writes as `probes` in the JSON. An empty or unset `INTAKT_CONTAINER_ENGINE` (`ContainerEngine::isLeftEmpty()`) is `unavailable` and runs nothing.

For any set value `HeadProbes` runs Intakt's canary (`ProbeCanary`) at the head the review read with the `bin/probe` of the base the review read (both resolved once by `LocalChangeReview::changeOf()`, so a push during the review changes neither), within its own `ProbeBudget::forOneReview()` ([Instance and probes](instance-and-probes.md#how-a-probe-runs-at-a-commit)): `available` when it passed, `canary_failed` otherwise, so a broken path is never read as a finding.

A head or base it cannot read is `canary_failed` with a logged warning; `isLeftEmpty()` never throws, so a refused value still prints the review. Tests: `ProbesInReviewOutputTest`, `HeadProbesTest`, `ContainerEngineTest`.

**The provider decides next.** `JobRoute::takes()` (`Plugin/SymfonyAiVendor/Infrastructure`) is true only for a `JobReview` request answered by a provider in its `PROVIDERS`, the one switch the vendor and `ApprovalWithoutRead` share, which holds `Provider::ClaudeCode` and `Provider::Codex` (#3401, added together with the citation rule, because the job's Codex reads no file). An API-key provider never runs in a job, because the review image holds no CLI for it.

**The job path** is `SymfonyAiVendor::jobVerdictOn()`, which calls `JobReview::answerTo()` and so `ReviewerInJob::review()`. That class gets the ranked account's login from `AccountLogins::claudeCode()` (or `codex()` for a Codex reviewer) and takes a clone of the head from `HeadClones::cloneAt()`. It then runs `ReviewJob::run()` on the clone and removes the clone in a `finally`. A removal that fails keeps the result.

A `codex` job whose access token the backend expired early runs once more on the same clone with the login `AccountLogins::codexRefreshed()` gives, before the reviewer counts as failed ([Expired Codex token](review-job.md)).

For a `claude_code` or `codex` reviewer whose diff the prompt cuts, it first writes the whole diff into a file at the clone's root (`HeadClones::placeTheDiffIn()`) and names it in the prompt's cut notice ([The cut diff as a file](review-job.md#the-cut-diff-as-a-file)).

**Reading the answer.** `ReviewerInJob` reads the job's text through `VerdictInText` in the form `AnswerForm::ProseAroundBlock`, because the job's CLI cannot hold its answer to a schema; a `codex` answer is read as `ReviewerAnswer\CitingVerdict` (`VerdictInText::citingVerdictOf()`), the verdict plus its `cited` places. It then validates the answer with `ValidatorInterface` in code, as no platform's validator sees it. After that it applies the same rules as `ReviewerAgent`: `OwnerProposals` on the docs lane, the cut-approval refusal through `Verdict::cutApproval()`, and `OpenFindingIds`.

**A read is confirmed from the head, not from the text.** `HeadClones::holdsARegularFileOf()` checks that the CLI's own `readFiles` name a regular file of the head. `SymfonyAiVendor::jobReadOrRefused()` turns a verdict that `Verdict::mayCountAsApproval()` accepts (an approve, or `changes` with only P3 and search target findings) from a `claude_code` job into `Verdict::unreadApproval()` when that read is missing. A part of a file counts as such a read. The answer's `completelyReadFiles` tells a whole read apart ([Review job](review-job.md)).

`ReviewerInJob::readWhole()` uses that list to lift the cut-diff refusal when the named diff file was read whole; for a `codex` job it uses `ReviewJobAnswer::showsAWholeDiffRead()`, a completed `read_diff` call, logged before the answering message, whose result is exactly the file's text. That untracked diff file does not replace this check: a `claude_code` approval also needs a read of a regular file of the head, and a `codex` approval its cited line.

It decides through `JobVerdict::counted()`, by the answering provider: for a `codex` job it checks `JobVerdict::$citedAChangedLine` instead, which `ReviewerInJob` sets from the answer's typed places, each matched on its own side of the prompt's diff (`DiffAddedLines`), and gives `Verdict::uncitedApproval()` without it.

**Failures are settled.** A `ReviewJobFailure` with the stage `ReviewJobStage::BeforeTheCli` is rethrown typed, and the vendor calls `UsageLedger::leaveUnsettled()` with that failure, so the call stays unsettled and names it. A later failure, and an answer that cannot be read, is kept in a `JobVerdict` with the usage the CLI reported and the login's account. The vendor settles the call with that usage (`UsageLedger::settleReported()`) before the failure reaches `ReviewWithReviewerHandler`; a call with no reported usage stays unsettled (`JobReportedNoUsage`).

**An empty answer is an unreadable verdict.** `ReviewJob` throws `UnreadableJobAnswer` when a CLI that exited cleanly left no answer it can read. `ReviewerInJob` keeps it as a key-safe `VerdictUnreadable` (`UnreadableJobAnswer::asUnreadableVerdict()`: Intakt's words and the provider's name, never the answer). The vendor's retry of an unreadable verdict then runs a new job while one still fits the reviewer's time, and a second one fails the reviewer with those words (`ReviewerInJobTest`, `FailedReviewJobTest`).

When the `codex` events of such an answer show an expired token, the job runs once more with the refreshed login first (above). If that refresh is refused or the token expires again, the job ends in `ReviewJobFailure::tokenExpired()` and no new job is tried on that login. It carries the rejected login as its account error when the account's cooldown was stored.

**A job that ended on an account error does not fail its reviewer at once** (#5982, #5990). When a job's failure carries an account error (`ReviewJobFailed::accountError()`), the vendor throws that error typed, after the usage is settled. A spent `codex` or `claude_code` plan moves the reviewer to another account or the tier's substitute in the same round, or lets it wait; a rejected `codex` login takes the path of a rejected key ([Account errors of a job](review-job.md#account-errors-of-a-job)).

**Any other failed job fails its reviewer.** `ReviewJobFailure` implements `Review/Contract/ReviewJobFailed`, which without an account error passes through the vendor unchanged and is never retried there. `ReviewWithReviewerHandler` catches it and calls `ReviewerLeases::recordFailure()` with `keySafeInWords()`: fixed words for each way a job ends, such as `the review job ran out of time`, never the job's log. It does not ask `Connectivity`, so a job that timed out fails also while offline (`FailedReviewJobTest`).

**The in-process path** is `SymfonyAiVendor::verdictOn()` after the job check: `ReviewerAgent` through a `TierRoutedPlatform`. A provider with `Provider::readsTheCheckout()` true reads the checkout through its own toolbox. `ClaudeCode` and `Codex` are given the round's review server through `serverOptions()`, and `SymfonyAiVendor::readOrRefused()` counts a verdict that `Verdict::mayCountAsApproval()` accepts only when their own call shows a read through it. Without access to the server the vendor returns `Verdict::noTools()`.

**Time.** `JobReview::LONGEST_SECONDS` (1800) is the most a job gets. `SymfonyAiVendor::jobSecondsLeft()` takes the reviewer's hold (`ReviewCeiling::SECONDS`) less the time used and `JOB_SETUP_SECONDS` (300), and `JobReview::within()` lowers the job to that. At 0 or less no job starts: `within()` refuses it, and a retry rethrows the first failure.

## Checks a reviewer runs

A head Intakt builds keeps its gating checks: the pre-push [check job](check-job.md) runs `bin/check --fast --skip=tests` (`PhpGateSteps::CHECK`), every gate of the fast check but the tests, and CI runs the whole check, tests included, on the pushed head. A local change has none; its author checks it.

The check job records its result for the head it checked: the verdict, the duration and, when the output of its last step holds `bin/check`'s result line, the passed gates and the optional test count ([The recorded result](check-job.md#the-recorded-result)). Only the last step's output is read; a readable result line followed by other output still counts.

`CheckResults::ofHead()` reads the result for that exact head only; a newer head has none. A failed or missing result blocks no review.

The check runs on the accepted head, and the push signs it into another commit, the one the round reviews. So `PushBranch` calls `CheckResults::carryToSigned(accepted, signed)` after verifying the signatures: the signed head gets a copy of the accepted head's result, a signed head that already has a result of its own keeps it (a retried push does not overwrite it), and a head without one gets none ([Branch push](branch-push.md)).

`ReviewWithReviewerHandler` puts that result into `ReviewBrief::$check` (#4310); `HeadCheckOfRound` looks it up by the round's head (`ReviewRound::identity()`), and a round stored before identities were recorded gets none. `ReviewerPrompt` shows it fenced (see [Reviewer agent](reviewer-agent.md)). Tests: `tests/Core/Review/UseCase/RunReviewRound/CheckResultInBriefTest.php`.

A reviewer does not repeat the check: the instructions of both lanes (`ReviewerPrompt::CHECKS`, #2602, see [Reviewer agent](reviewer-agent.md)) say never to run the whole check or the whole test runner, and allow a probe the reviewer wrote or a single test file to prove a finding.

They also say to read the report file a check names, never to pipe a check through `tail`, `head` or `grep`, and never to run a check again only because of a commit.

## Ids a verdict may name

`OpenFindingIds::checkedAgainst()` is the one home of this rule (#6279). `ReviewerAgent`, `ReviewerInJob` and `ReviewWithReviewerHandler` call it. The handler does so for every vendor's verdict on both lanes, except Intakt's own failure verdicts.

`ReviewBrief` holds `open`, the round's stored list, and `closed`, the findings that were closed when the round started, both cut to the docs pages for the Technical writer. `resolved` and `repeat` may name an id of either. Any other id, or one under both, is refused.

Both lists are stored with the round when it opens (`review_round.open_findings` and `closed_findings`). An overlapping round may open a finding again, or move it to another file, between two reviewers of a round. The second one is still given it closed, on the file it had when the round started. A finding the overlapping round recorded first is in neither list.

A closed id under `resolved` is dropped from the verdict. A `repeat` of a closed id opens the finding again under it: it keeps its severity, tags and owner routing, the scope rule applies to it, and `CountedVote` matches it by id. Tests: `ClosedFindingNamedAgainTest`, `OpenFindingIdsTest`, `ScopedFindingsTest` and `TechnicalWriterLaneTest`.

## A scoped re-review

A reviewer's later review of a change judges only the delta from the head it last reviewed (#5319, [Reviews](../design/05-architecture/07-reviews.md)). `ReviewWithReviewerHandler` asks `ScopedReReviews::scopeOf()` for the diff of the reviewer's lane; the result is a `Domain/ReReviewScope` with the diff and, when it is a delta, a `Contract/ScopedReReview` (the reviewed head and the reviewer's earlier `Verdict`) that goes into `ReviewBrief::$since`.

`ScopedReReviews` reads the change's stored rounds (`ReviewRounds::ofChange()`) and keeps the newest one before this round, with a recorded head, in which a reviewer of the same role name stored a verdict that is not one of Intakt's failure verdicts (`Verdict::isFailedReview()`). So a reviewer that missed a round, or failed in it, is scoped from its own last reviewed head, and a stored verdict only chooses what is shown: it is never a vote on the new head.

The earlier verdict's findings are shown under the ledger's ids (`RoundLedgerReading::reportedIdsOf()`), because two reviewers can give different findings the same id. `ReReviewMessages` marks each `open now` or `closed now`. When those ids are not recorded, or one is neither open nor closed in the brief, the reviewer gets the whole diff and no earlier verdict.

`Infrastructure/DeltaSinceReview::of(checkout, reviewed, commits)` makes the delta in the round's checkout through `HardenedGit`, each call bounded to 60 seconds. It returns `null`, and the reviewer gets the whole diff, when:

- the reviewed head is not an ancestor of the head under review (`merge-base --is-ancestor`), as after a rebase;
- the round's base and head share no history (`merge-base <base> <head>`); otherwise that merge base is the part of the base the head holds, so what main gained without a merge into the branch stays out of the delta;
- merging the reviewed head with that merge base conflicts (`merge-tree --write-tree --no-messages`); that merged tree is the delta's old side, so what a merge of main brought in drops out;
- a changed path is generated, vendored or a lock file (`Domain/FullReviewPaths`);
- any git call fails, a lost commit included, or the round's identity cannot be read.

`ReReviewScope::of()` also keeps the whole diff when the lane's part of the delta is empty, because an approval must cite a changed line, or not shorter than the whole diff. The Technical writer's docs part is cut from the delta the same way as from the whole diff.

The options git writes the delta with are `Plugin/Forge/Contract/GitDiffFormat::PATCH`, the ones the local forge writes the whole diff with and a [catch-up review](review-rounds.md) reads the landed change with, so a reviewer reads one form.

A delta shorter than the whole diff stays scoped, even when it is close in size. The delta has no size limit of its own: `ReviewerPrompt` cuts whichever diff the reviewer is shown with the same `PromptCut`.

`ReviewerPrompt`, through `ReReviewMessages`, then names the diff "The delta since your last review:" and adds `RE_REVIEW_INTRO` with the earlier verdict fenced as `UntrustedSource::EarlierVerdict` ([Reviewer agent](reviewer-agent.md)).

A re-review of a protected head has two scopes (#6089). Findings are judged on the delta, while [the class of the protected part](review-verdicts.md#the-class-of-the-protected-part) is of the whole change. So `ProtectedParts` adds a `Contract/ProtectedPart` to the brief of every code reviewer. It asks `ProtectedHeads`, as the owner's request does, so every protected path the project configures counts.

- **Whole diff shown uncut:** the prompt names the protected paths.
- **Delta shown, or a whole diff over the prompt's limit, which is cut:** it also holds the files of the whole diff that touch them (`ProtectedPartOfDiff`).
- **Paths unreadable:** the whole change counts as protected, so the whole diff is the part.
- **Not handed to Intakt, no protected path, or the docs lane:** nothing is added. Only a [handed-over pull request](handed-to-intakt.md#a-request-a-verdict-raises) raises a request by its class.

The paths, as JSON, and the part share one limit of 100000 bytes (`ProtectedPart::untrustedText()`, `PromptCut::cuts()`). A longer text is never shown cut, and never changes the diff the findings are judged on: a re-review keeps its delta and its earlier verdict.

A note (`ProtectedPartMessages::TOO_LONG`) takes the text's place. It asks for `loosens` when the reviewer sees the rules weakened, else for no class, which sends the head to the owner. A review job that also has the cut diff as a file gets the same note.

After the reviewer's own approval, `Infrastructure/UntouchedAfterApproval` (called from `ScopedFindings::counted()`, so the in-process reviewer and the review job count alike) stores a new P2 whose file and line is not a line the delta adds (`Infrastructure/DiffAddedLines`) as a P3; a hunk's context lines count as untouched. A P1, a repeat and a finding without a file and line keep their severity. The lowered P3 is judged by the verdict step like any other P3.

Tests: `tests/Core/Review/UseCase/RunReviewRound/ScopedReReviewTest.php` (`persistence` group, real git repositories), `tests/Core/Review/Infrastructure/DeltaSinceReviewTest.php`, `UntouchedAfterApprovalTest.php`, `ProtectedPartOfDiffTest.php`, `ReviewerPromptReReviewTest.php`, `tests/Core/Review/Domain/ReReviewScopeTest.php` and `FullReviewPathsTest.php`.

## A caller in a later split part

A class, method, option, column or extension point the change adds without a production caller breaks No overengineering, and the code lane's instructions (`ReviewerPrompt::INSTRUCTIONS`, #4902) ask for a finding. One exception lets the parts of a split converge: when the change is a split part whose task text names the later part that adds the caller, the reviewer leaves the missing caller out of `findings` and writes a note naming that part under `follow_ups`.

A whole task, and a split part whose task names no such part, keep the rule, also when the task only promises the caller for later. The task reaches the reviewer fenced as always, so the exception reads it as data. The follow-up note takes the path of any reviewer's follow-up item: it is no finding, so it never reaches the act list. The quorum and the reviewers' roles are unchanged. Test: `ReviewerPromptWiringTest`.

## Scope a decision moves to a successor

The task's recorded decisions extend the same exception (#4990, part 1 of #4935). When a Decisions section of the task text moves a piece of work out of the task to a successor issue it names by number, the code lane's instructions call that work the successor's accepted scope: the reviewer leaves its absence out of `findings` and writes a `follow_ups` note naming the successor issue and the work.

A decision that names no successor issue, or only promises the work for later, moves nothing. The exception covers only missing work: a defect in the code the change adds or touches (a bug, a security or data-loss risk) stays a finding until the code is fixed, also when a decision defers its fix.

When the diff changes that boundary (it does part of the moved work, adds the production caller the decision left to the successor, or removes or changes the link to the successor), the exception ends: the reviewer judges that work by the ordinary rules and reports only the problems that remain, so a caller the diff adds answers the missing-caller rule.

From round two, an open finding only about moved work goes under `resolved` with the same note while the boundary holds; an open finding about a defect stays open until the code is fixed.

Nothing new is stored: the decisions reach the reviewer only as part of the task text, inside its one task fence, and the reviewer reads them as data. Test: `tests/Core/Review/Infrastructure/ReviewerPromptDecisionsTest.php`.

### A repeated claim on a new head

Plain code keeps a moved missing-caller claim from blocking again (#4991, part 2 of #4935). `ReviewWithReviewerHandler` reads every finding the change's ledger recorded before the round, open or resolved (`ReviewRounds::recordedFindingsBefore()`), and `ScopedFindings::outOfScope()` keeps those whose claim stays out of scope, judged on the round's whole diff on both lanes. The result goes into `ReviewBrief::$scoped`.

A recorded finding stays out of scope when all four hold:

1. `MissingCallerClaims::keyOf()` reads it as a missing-caller claim: requirement No overengineering, a symbol, no risk tag, a kind other than `logic`, and a finding text that is one whole sentence of a few fixed forms with the symbol right beside the absence: "nothing calls Cart::total" (or "no production code calls"), "no production caller of Cart::total", "Cart::total has no production caller", "Cart::total is never called", "Cart::total is unused", followed by nothing but "in production", "at line 14" or "yet".
2. `SuccessorDecisions::successorsOf()` names an issue: an item of a section whose heading names Decisions (`## Decisions`, `## Maintainer decisions`), outside fenced code blocks, has one sentence "The caller of `Cart::total` moves to #12" ("is deferred to #12", "goes to #12") that ends there. The item holds no word that keeps the work (not, never, keep, stays, here, this change).
3. That issue number is the one the latest earlier round's task named for the symbol, when it named any (`ScopedFindings::previousOf()`), so a decision that changes `#12` to `#13` ends the exception.
4. `ProductionCallers::addedFor()`: no hunk that adds code outside the root `tests/` and `docs/` folders, `*Test.php` and `.md` files mentions the symbol's last part, in any letter case, once comments and its own declaration are cut out, and no hunk there uncomments such a mention. The whole new side of the hunk counts, context lines too, so an added receiver whose `->total()` is on a context line is a caller; a same-name method that forwards to it is one too.

   In a `.php` file, PHP's tokenizer reads each hunk's new side as a whole, so a `#` inside a string starts no comment, a docblock line counts as a comment only where the hunk shows its opener, and a block comment the hunk leaves open counts as code. In any other file every added line is code.

   A `.php` hunk with deleted lines also counts when it uncomments the symbol, though it adds no line (#5066): the tokenizer reads both sides with every comment cut out, a block comment the hunk leaves open too, and a mention that is code on a context line's new side, at the same column as a comment on its old side, is a caller.

   Git splits the deleted delimiters of a long comment into two hunks, so a side that ends inside a block comment starts the file's next hunk inside it. Git does not show the lines between the two hunks, so a call there is not seen and the exception holds; uncommenting lines that do not mention the symbol keeps it too.

   So a hunk that deletes only the `/*` and `*/` lines around `$cart->total();` ends the exception, while a deletion beside a mention that was already code, or one that leaves it inside a comment, does not.

Any other wording keeps the reviewer's severity. A second sentence ("Nothing calls Cart::total. It also drops the discount."), "Nothing uses Cart::total", "Cart::total output is never used", "The result of Cart::total is unused" and "nothing calls Invoice::total" are no such claim.

In the decisions, `Invoice::total`, a bare `total()`, "Wiring `Cart::total` into checkout goes to #12", "`Cart::total`'s caller moves to #12", a sentence inside a code fence, `Sales\Cart::total` for a claim on `Billing\Cart::total` or on a `Cart::total` without a namespace, and "The caller of Cart::total is required now, but rounding moves to #12." move nothing.

A code fence opens only on a line indented at most three spaces from its container's content (a fence under a list item such as `10.` or a nested bullet is measured from that item's content column, in `ExampleFences`), and ends where Markdown ends it (#5065): at a line indented at most three spaces that holds only the opener's character, at least as many times as the opener, and blanks.

A backtick opener holds no backtick after its run, while a tilde opener may. A list marker counts only when a blank or the line end follows it, so `---` is a thematic break and opens no item. Markers that start nested items on one line (`- - `) each open their own content column. An item with nothing after its marker ends at a blank line right after it, so a later fence is measured from the column around it (#5099).

A fence left open under a list item ends when that item ends: at the first non-blank line indented less than the item's content column (`ExampleFences::leftItem`). Only a top-level fence left open runs to the end of the task.

A marker indented four spaces or a tab, a shorter one, one of the other character or one followed by text stays inside the example, so a decision after it moves nothing; a decision after a longer valid closer counts. Tests: `tests/Core/Review/Infrastructure/ScopedFindingsTest.php`, `tests/Core/Review/UseCase/RunReviewRound/ScopedFindingsAcrossHeadsTest.php`.

`ScopedFindings::counted()` turns into P3 every finding of a verdict with the same claim key as one in `ReviewBrief::$scoped`: the file and the symbol without its namespace (`App\Cart->total()` reads `Cart::total`), length-prefixed. The line, the wording and the id play no part.

A `repeat` of an id of the brief counts only when the finding under it has the same claim key, so a reviewer that repeats a defect's id in a moved claim's words leaves the defect blocking. Such a repeat of a finding stored at P1 or P2 becomes a new finding, and an open one's id goes under `resolved`, because the ledger keeps a finding's first severity and the counted vote reads it.

A repeat of an id the brief does not hold, or that the verdict also resolves, stays as it is, so `OpenFindingIds::checkedAgainst()` still refuses it.

The handler applies it after `GoalpostRule` and before storing; `OpenFindingIds::asTheRoundCounts()` applies it for both reviewer paths before the read and cut-input guards. So the panel, the guards and the ledger count the same P3, and a `changes` of such P3s only may count as approval like any other.

The verdict step goes by the same rule: `DecideRoundHandler` first reads the ids of every P3 of the round with the claim key of a finding still out of scope (`DecidedRounds::movedClaimIdsOf()`, `ScopedFindings::movedClaimIdsOf()`), from all the reported findings.

The quote check skips those ids, because a moved claim often quotes a symbol the new head leaves alone. After the judgement it marks them `defer`, whatever the model or the agreeing reviewers marked. So the claim is a follow-up, never on the act list or among the dropped, and a `changes` vote of only such P3s counts as approval.

A head whose diff adds a caller, or whose task loses or changes the successor's number, leaves `$scoped` empty, and the finding counts as the reviewer gave it. A claim no earlier round recorded is left to the prompt.

`ScopedFindings::backInScope()` puts into `ReviewBrief::$backInScope` the P3 claims, open or closed, whose scope ended and that the scope lowered when the ledger first recorded them. That is read from the rounds already stored (`ReviewRounds::changesUnderReviewBefore()`): on the task and diff of the claim's first round, a claim of the same key recorded before that round was out of scope.

A P1 or P2 repeat of such a claim starts again under a new id at the reviewer's severity, an open one's old id resolved. A P3 whose first round is no longer stored keeps it. A P3 a reviewer gave by itself on a round the scope also held reads as lowered: nothing stored tells the two apart, and that reading only lets the claim block again once the scope ended (maintainer decision on #4991). Tests: `tests/Core/Review/UseCase/RunReviewRound/ScopedFindingsAcrossHeadsTest.php`, `tests/Core/Review/Infrastructure/ScopedFindingsTest.php`.

## The review size limit

`SizePushedHead` compares the size of every pushed head, in characters, with the project's `review_size_limit` ([Size screening of a pushed head](lanes.md#size-screening-of-a-pushed-head)). It asks `Contract\ReviewSizeLimits::for(<project>)`, which returns the default for a project without a limit of its own.

A head at the limit proceeds. A head past it is handed to the Maintainer for a split: no round starts for it, it is not sent back and it is not held. Where Intakt publishes its reviews, the head gets the [published size hand-over](lanes.md#the-published-size-hand-over). A head that a rework pushed is measured again like any other.

The setting is split off in `config/packages/ai.php` like `review_job` and validated by `Infrastructure\ReviewSizeLimitConfiguration`: a whole number of at least 1, by default `Contract\ReviewSizeLimit::DEFAULT_CHARACTERS` (200000). Anything else stops boot with a message naming the key.

The limits of all configured projects are the parameter `ReviewServices::SIZE_LIMITS`, plain whole numbers because a container parameter cannot hold objects. `config/services.yaml` builds `ReviewSizeLimits` from it with `ReviewSizeLimitConfiguration::sizeLimits()`: one `Contract\ProjectSizeLimit` per entry, with the project name as text, because PHP keeps a name of digits such as `2024` as an integer key.

`ReviewSizeLimitConfiguration::keyOf()` gives the key a limit is filed under, the one the projects tree gives the project: its `name` attribute when that is set (a text or an integer as is, a float as the tree exports it, a boolean as 0 or 1), else the outer key.

`limitsOf()` validates each project's limit alone, under a fixed placeholder key. So a project named `0`, or a name equal to another project's outer key, cannot change how another limit is read.

Tests: `ReviewSizeLimitConfigurationTest`, `ReviewSizeLimitsTest` and `tests/Application/WiredReviewSizeLimitTest.php` (the booted container).

### The screening and the builder's size measure

The builder's [size measure](build-job.md#the-builders-size-measure) (`precheck.sh size <target>`) counts the same change differently, so a head that passes one can fail the other. The numbers they compare with differ too: Intakt gives the script `DeveloperPrompt::TARGET_CHARACTERS` (120000), and the screening uses the project's limit.

| Part of the change | `precheck.sh size` | The screening (`PushedHeadSize`) |
| --- | --- | --- |
| Code | the diff as text: file headers, hunk headings, unchanged context lines, change signs and line ends too | the text of the removed and added lines only |
| Prose | `.md` files, as the text of a word diff: headers and unchanged words too | `.md` and `.txt` files, the removed and added words only |
| Lines moved between pages under `docs/` | as removed and added, unless git sees a renamed file | left out in pairs; the lines that enclose them count whole |
| A renamed file elsewhere that stays `.md`, or stays not `.md` | its header lines and its edits | all its lines, as removed and as added |
| A binary file | its bytes as text | nothing |

The script diffs `.md` paths apart from all others. A rename between the two, such as `README.txt` to `README.md`, therefore reaches it as a deletion and an addition, and both count with all their lines, under `docs/` too.

Example: the head `d21035a879` of #5347 changes 61 files against its merge base `f9cf541e1`. The script counts 200065 characters (with object IDs of ten digits), the screening 107790. No text moved in it. The other way round, a code file that is only renamed, and not to or from `.md`, costs the script a few header lines and the screening twice its length.

[Size screening of a pushed head](lanes.md#size-screening-of-a-pushed-head) says how a change too large for this count is treated. Tests: `PushedHeadSizeTest` and `ReviewSizeScriptTest`.

## Quote check

`DecideRoundHandler` checks each reported finding but a moved claim ([A repeated claim on a new head](#a-repeated-claim-on-a-new-head)) with `Domain\QuotesInChange::reasonToDrop()` before the `VerdictStepRequest` is built, and passes only the findings it keeps to the verdict step and to `DecidedFindings::of()`. So a dropped finding is neither decided on, nor on the act list, nor among the `findings` of `judge_done`, and `OnePerPlace` never merges a real finding under it.

One finding is not dropped by it: one that quotes the head's version of an untouched file it names ([Findings about an unchanged line](#findings-about-an-unchanged-line)).

The change it checks against is `Infrastructure\ChangeText::of()`, reached through `DecidedRounds::changeOf()`: the round's diff and the content of each file `DiffPaths` names in it, read under the round's checkout through `Contract\Checkout`. A file gone from the checkout or a path outside it is skipped, and a checkout that is gone leaves the diff alone.

The checked quotes are the inline backtick quotes of `Finding::$text` (single or double backticks; a quote may wrap onto the next line but never runs across a blank line) after fenced blocks are removed. A quote that is a path (holding a slash) or a file name (`name.ext`), a number, or one with no name in it is left out.

A fenced block opens at a line starting with three or more backticks or tildes, at any indentation by spaces or tabs and after any number of blockquote markers (`>`, each followed by optional spaces or tabs, so `> >` too), so a fix under a list item or in a blockquote counts.

After a backtick fence the rest of the opening line holds no backtick, as in Markdown, so a line starting with an inline triple-backtick quote that closes on the same line opens no block, while a tilde fence's line may hold any text.

A block closes at a line holding only a fence of the same character at least as long, at any indentation and after any blockquote markers too, or at the end of the text. Backticks inside a fenced line close nothing. A line may end in LF, CRLF or a lone CR, because the text's line ends are read as LF before the check.

The quotes are read in two steps. First come the quotes that neither start nor end with white space, so a lone backtick or a lone pair in prose is not paired with a quote's backticks. Then, in the text those quotes leave (each one is replaced by a blank line, so nothing later runs across it), come the double-backtick quotes with white space at one or both edges.

The white-space rule holds for single-backtick quotes only, because Markdown pads a double-backtick quote whose code starts or ends with a backtick. Every two neighboring double-backtick runs there are read as one such quote, so a lone pair before a padded quote does not hide it.

What is then still left between two runs of backticks (a single-backtick quote with white space at an edge, a quote between runs of three or more backticks or of unequal length, or prose between two lone backticks, which plain code cannot tell apart) is not a checked quote: such a span never drops a finding, and it keeps one when it is found.

A quote between runs of two or more backticks that holds shorter backtick runs (``` `` customerName + `suffix` `` ```, or the same between runs of three backticks) is read whole from the text before the first step too, up to the next run of the same length, because the first step cuts it apart at its inner single-backtick quote.

A run of the same length in prose may pair with its run, so it is such a span as well. A quote or such a span is found when any of its names occurs in the change as a whole name. A finding is dropped only when it has a checked quote and neither a checked quote nor such a span is found; it is kept when one quote is found, also when another is absent.

`Finding::$symbol` is never read: it is place, like file and line, so a finding without a checked quote goes to the verdict step whatever its symbol. A round whose every finding is dropped is recorded as decided (state `judged`) without a verdict step call. `ReviewRound::reportedFindingsJson()` keeps every finding as reported.

The handler keeps the reason `reasonToDrop()` returns (such as `none of its 1 quoted code fragments is in the change`) with the finding as a `Contract\DroppedFinding` (`id`, `severity`, `text`, `file`, `line`, `reason`, `nearest`, `gateGap`, and `kind` `quote`) and hands the list to `DecidedFindings::of()` as `dropped`.

`RoundLedger::judgeDone()` writes it under `dropped` in the round's `judge_done` event (empty when nothing was dropped; a row written before the key existed reads with none, through the default of `VerdictStepDone::$dropped`).

`nearest` holds, per counted quote, the changed lines that come closest to it, worked out while the change text is still at hand, so no reader of the ledger needs the change. For the first finding it drops, the handler reads the lines the round's diff adds once per round, through `DecidedRounds::addedLinesOf()`.

`Infrastructure\DiffAddedLines` gives each added line's file (the new path of a rename) and its number in the changed file, and `Infrastructure\AddedLinesInCheckout` takes each line's text from the file in the round's checkout, read through `Contract\Checkout` as `ChangeText` reads it (`Infrastructure\CheckedOutFile`).

Each file is read once. Its raw bytes (carriage returns included, so a held credential holding CRLF still matches) are redacted in one call by the platform `Redactor` (credential shapes and the credentials the install holds, because the `judge_done` row is printed and served as it is stored), and the result is split at line feeds.

A line is the one at its new-side number, with one trailing carriage return taken off. Redacting the whole file finds a private key by its `BEGIN` line wherever that line is.

A file gives no line when it cannot be read from the checkout (gone, not in it, outside it, or the checkout is gone, also when it goes while the lines are read: `AddedLinesInCheckout` catches `CheckoutNotADirectory` instead of checking first), or when its path is a symbolic link or lies under one (`CheckedOutFile::contentBehindNoLinkOf()`: the link's target is another file, which the diff may not touch).

It gives none either when it is not a regular file, or when the file it opens is not the one it checked: the path is resolved once, `lstat` must show a regular file, and the file is opened once and read from that handle only when `fstat` gives the same device and inode, so a file swapped for a link between the check and the read gives no line.

The quote check's `contentOf()` reads through the same single open. A file also gives no line when its redacted text has another number of lines than the file (a redacted part ran across a line break, as a private key does). Lines of other files may then take its place.

`Domain\NearestChangedLines::forQuotesOf()` scores each such line by the word parts its names share with the quote's names (split at underscores, digits and case changes, lower-cased, parts of at least 3 letters, whole parts only). It scores the redacted text with every redaction marker (`Redaction::MARKER`, `[redacted]`) taken out first, so the marker is not counted as a name and a line that only holds a redacted credential does not come close.

The stored text keeps the marker. A line comes close when it shares at least half of the quote's parts. The closest come first, lines sharing as many keep their diff order, and at most 3 are kept per quote (`NearLine`: `file`, `line`, `text`), for every counted quote of the finding, a quote the finding repeats only once.

A stored text is scrubbed to UTF-8, trimmed and cut to 160 characters only after the redaction, so a credential across the cut is redacted whole and a held credential with bytes that are not UTF-8 still matches. The quote is redacted and scrubbed the same way but kept whole, never cut, because it is the key the dashboard finds the lines by and a cut one would equal another quote's key.

A line of a file whose path is not valid UTF-8 (a Git-quoted name with other bytes) is left out, because the row is JSON and a scrubbed path would name another file, and so is a line of a file whose path the redaction changes (a token-shaped part of a file name).

A quote with no close line is left out, so `nearest` is empty when nothing comes close; a row written before the key existed reads with none, through the default of `DroppedFinding::$nearest`.

Tests: `tests/Core/Review/Domain/NearestChangedLinesTest.php`, `tests/Core/Review/Infrastructure/DiffAddedLinesTest.php` and `tests/Core/Review/Infrastructure/AddedLinesInCheckoutTest.php` (a key body under a `BEGIN` line outside the hunk, a held credential with CRLF on two lines, a file missing from the checkout, a path outside it, an added symbolic link, a file under a linked folder and a checkout that is gone give no line).

`tests/Core/Review/Infrastructure/CheckedOutFileSwappedForALinkTest.php` covers a file swapped for a link after its resolve or between its check and its open (it gives no text), and `tests/Core/Review/UseCase/RunReviewRound/RoundLedgerPayloadsTest.php` the round trip.

`RoundLedgerReading::droppedOf()` reads the list back from the round's `judge_done` row, found by the same lookup as `judgeDoneOf()` (none when the verdict step has not answered), and the MCP tool `review_status` returns it as `dropped` once the round is `judged` (see [MCP server](mcp-server.md)). The review page reads it through `Dashboard\Infrastructure\RoundPayloads::droppedOf()` and shows each drop with its reason (see [Dashboard](dashboard.md)).

Another module reads the quotes the check counts through `Contract\CountedQuotes::of()`, which returns a `Contract\QuotesCounted` (ordered, repeats kept) read by `QuotesInChange::countedQuotes()` from a finding's text: the sure and padded quotes, trimmed, in the order the check reads them, without fenced blocks, file names, numbers or unsure spans, so their number is the one in `none of its N quoted code fragments`.

The dashboard's `Infrastructure\LedgerRounds` calls it for each dropped finding it shows.

Tests: `tests/Core/Review/Domain/QuotesInChangeTest.php` (also what `countedQuotes()` returns for a stray backtick, a fenced block, file names and numbers, a padded quote and an unsure span, and that it returns as many quotes as the drop reason names), `tests/Core/Review/Contract/CountedQuotesTest.php` and `tests/Core/Review/Infrastructure/ChangeTextTest.php`.

`DecideRoundTest`: a dropped finding is not asked about and is stored under `dropped` with its reason, a finding without a quote and an absent symbol is asked about and not stored as dropped, and a real finding at the dropped one's place is not merged. `RoundLedgerPayloadsTest`: the `dropped` list is written and read back, and an older row reads with none.

`RoundLedgerReadingTest`: the drops of the round's row are read with their reasons, an older row reads with none and keeps its act ids, and another round's drops are not read.

`ReadRoundToolsTest`: `review_status` of a `judged` round lists a finding quoting a name absent from the change with its reason, lists none for a finding without a quote and an absent symbol, which is on the act list, and none before the verdict step answers.

### Findings about an unchanged line

Before the quote check, `DecideRoundHandler` asks `Infrastructure\UntouchedFileQuotes::holds()` which findings (a moved claim and a set `search_target` apart) quote code of a file the change does not touch (#6276, #6277), whatever their severity. All must hold:

- The file it names is not among the files of the round's diff (`DiffPaths`).
- The head's version of that file holds one of its checkable quotes, by the same `reasonToDrop()`. It reads the file from the round's checkout with `CheckedOutFile::contentBehindNoLinkOf()`, the read of the declaration check.
- For a P1 or P2, no quote is about the change beyond that file (`QuotesInChange::quotesTheChangeBeyond()`): each quote or unsure span the change holds a name of stands whole in the file. White space may differ, and `Cart` does not stand in `CartTest`.

The marker takes away a P1's or P2's sure place on the act list, so one shared name is not enough. A P2 on an untouched `tests/CartTest.php` saying that the added `Cart::applyDiscount()` has no test stays unmarked and is `act`, also when it quotes `CartTest` too.

A P3 has no such place to lose, so the change text plays no part for it: a common name it shares with the quote, such as `this` in `$this->total()`, does not lose the marker.

A finding without a file, a gone checkout, a path outside it or in the git directory, a missing file, a link or a path under one, and anything but a regular file give no content. The quote check then decides alone: it drops the finding when the change holds none of its quotes, and otherwise keeps it without the marker. A quote that only another file of the head holds does not count.

A finding picked this way goes to the verdict step in `VerdictStepRequest::$aboutUnchangedLines`, and `VerdictStepPrompt` marks it `[P1, unchanged line]`, `[P2, unchanged line]` or `[P3, unchanged line]`. The model is told to mark it `act` only when the change makes that line wrong, and `defer` when it is an old defect the change does not affect or when unsure, also for a small local edit.

Plain code carries the same set on the `VerdictStepCall` (`withUnchangedLines()`, a private property the answer cannot claim), and `DecidedFindings::of()` applies the marks to it:

- `defer` makes a follow-up and `reject` rejects, a P1 or P2 included;
- `act`, or no mark (the fallback for an unreadable answer marks every P1 and P2 `act`), keeps it on the act list;
- the act list, the follow-ups, the counted votes and the published outcome follow from that list.

Every such finding needs the model, so reviewers who agree on it do not skip the call. A blocking finding all reviewers raised is not `act` in plain code when it is one of these. `CertainRejection` asks `UntouchedFileQuotes` too, so a finding that may be deferred does not skip a waiting reviewer's substitute.

A finding in a file the change touches never carries the marker: the change text holds each touched file whole, so the quote check keeps it, and the ordinary rules judge it, where a small local P3 edit is `act` and a P1 or P2 stays on the act list.

Tests, with the marker and the rule in the prompt in `VerdictStepAgentTest` and the rest in `DecideRoundTest` (published outcome in `PublishVerdictTest`, the list rules in `DecidedFindingsTest`, the vote in `CountedVoteTest`, the substitute in `SubstituteTurnsTest`, whole quotes in `QuotesInChangeTest`):

- Marked: both reviewers raise it and it is acted on; deferred, both votes count as approval; the change holds one of its names (a P1 or P2: and the file the whole quote).
- Kept without the marker: in a touched file, for a quote only the change holds, for a P1 or P2 about added code whose untouched file shares one name, without a sure quote, with a `search_target`.
- Dropped: the quote is in no file, only in another file, outside the checkout or behind a link; the checkout is gone.

### When every finding is dropped

A judged round can end `blocked` because each finding was dropped, by the quote check or the declaration check (issue #6274). `VerdictForTheLoop::dropsThatLeftNoVerdict()` recognizes it from the round's `judge_done` row and the stored verdicts when all three hold:

- `findings` is empty, so no finding was kept;
- `dropped` is not empty;
- at least one reviewer's stored `changes`, not a failed review, was counted as `blocked`.

The last condition keeps the drop of an approving reviewer's own note from being blamed for a round that a failed reviewer left without a verdict. The same holds for a `changes` whose every finding the declaration check refuted: it counts as `approve`, so beside a failed reviewer the round keeps the bare `Error`.

When all three hold, the `Error` status keeps its description (`Intakt could not review this head.`), and `LoopReviewComment::allDroppedTextOf()` writes the comment before it. It never says that no reviewer could give a verdict:

```text
**Review by Intakt** (head aaaaaaaaaaaa)

Intakt dropped every finding the reviewers reported on this head, so this round has no verdict. The dropped findings, each with its reason:

- [P1] src/Thing.php:3: `missingProbeSymbol` runs without a guard.
  - Dropped: none of its 1 quoted code fragments is in the change
```

The comment comes also when another reviewer approved but the quorum was missed. When a reviewer also failed, `Reviewers without a verdict:` follows with one line per reviewer that has a reason. Finding and reason are redacted apart, each on its own line with `<!--` broken. There is no `json` block, so the loop reads no verdict, and a retry posts no second comment.

Tests: `PublishVerdictTest` (every finding named with its reason, a refuted one beside a quote drop, beside an approval, beside a failed reviewer, one comment on a retry, and four rounds that must not say it: a failed review beside an approval's dropped note or beside refuted claims alone, a kept finding without a vote, and a finding to act on) and `LoopReviewCommentTest` (the protected lines).

## Declaration check

`DecideRoundHandler` sends a finding whose `search_target` has the kind `name` (a moved claim apart) past the quote check to the declaration check. `claimOf()` reads the claim with `Domain\MissingNameClaim::of()` and turns it into an `Infrastructure\SoughtName`.

Only the reviewer's own plain statement that the name is undeclared counts: a quoted error or diagnostic, a text that also says the name exists, a text that calls the name not implemented, and a missing call ("Authorization bypass: `Thing::guard()` is missing, so any user may save") give no claim, and the finding stays for the verdict step.

For a claim, `DecidedRounds::declarationOf()` asks `Infrastructure\DeclaredNames::find()` in the round's checkout, with the finding's file as the cited path. Only `DeclarationSearch::Declared` refutes the finding; `Uncertain` (also when the checkout is gone) and `NotFound` keep it for the verdict step, where it is judged like any other finding.

A refuted finding is recorded as `DroppedFinding::refuted()`: no `nearest` lines, `kind` `declared_name`, and a reason such as ``the head declares the class `VerdictStepDone` that the finding says is missing``, redacted by the platform `Redactor` because the name comes from the reviewer's text. A quote drop has `kind` `quote` (`Contract\DropKind`), and a row written before the key existed reads as `quote`. The vote rule for a refuted finding is under **The outcome and the act list agree** above.

The review page shows a refuted finding's card as "Refuted by the head's code" with its reason, without the **Quoted code** disclosure (`RoundFinding::isRefuted()`).

For a `file` or `test` target (#4805), `refutedByTargetOf()` reads the claim with `Domain\MissingFileOrTestClaim::of()`: only the bare statement that the exact target is absent counts, so any added cause, consequence, diagnostic, question or another target gives no claim. 

`DecidedRounds::targetOf()` then asks `CheckedOutFile::existenceOf()` for a file (`Declared` for a regular file at exactly that path, `NotFound` when nothing is there, `Uncertain` for a folder, a link or a path under one, or a path outside the checkout).

For a test it asks `DeclaredTests::find()` (`Declared` for one certain declaration of a class named `…Test`, `…Tests` or `…TestCase` whose `extends` names a parent ending in `TestCase`, such as PHPUnit's `TestCase` or `KernelTestCase`, or of a public, non-abstract method of such a class whose name starts with a lowercase `test`).

An abstract test class counts for a class target; only its abstract methods do not. A reference, a comment, a helper, an interface or trait of that name or its method, or a name declared twice is no declaration.

A class of a test name with no parent or another parent (a production `SpeedTest` with a `testConnection()` helper, or a test under a base class not named `…TestCase`) is `Uncertain`, so the finding stays (`TestCaseParents::lackedByAnyOf()`).

A bare target starting with a lowercase `test` is read as a method, any other bare target as a class; a bare target shaped like both, or one with an empty part around `::`, is `Uncertain`. When the finding's words name the kind (`test class` or `test method`, kept as `MissingFileOrTestClaim::$testKind`), a target read as the other kind is `Uncertain`, and wording that names both gives no claim.

A method counts only when a class of its own file declares it, and its class is declared as a class-like only once across the files that mention the class: a class of the same name in another file, or a trait of that name, leaves it `NotFound` or `Uncertain`.

A short class name in the target (`CartTest::testSaves`) must name one class-like in any namespace, so a second `CartTest` elsewhere leaves it `Uncertain` even when only one declares the method; a qualified name (`B\CartTest::testSaves`) is matched whole.

For a bare method target the files are found by the method's name, so the class found is searched again by its own name (`DeclaredNames::declarationsMentioning()`). Each file is read into its declarations before the next one is read (`DeclaredNames::readSourcesMentioning()`), so a common name does not keep the checkout's text in memory.

A test target starting with `\` names a global class. Any private, protected or abstract method of that name in a file read leaves the test `Uncertain`, because a declaration carries no visibility. 

Only `Declared` refutes, with a reason such as ``the head contains the file `config/services.yaml` that the finding says is missing`` or ``the head declares the test `ThingTest::testGuards` that the finding says is missing``, and the same `declared_name` kind, votes and card as a name. The head's code is only read, never run. A file or test that is genuinely missing reaches the verdict step, and skips the quote check too.

Tests: `tests/Core/Review/UseCase/DecideRound/RefutedFindingTest.php` (a refuted class and its reviewer's approve vote; an uncertain lookup, a quoted error, a text saying the name exists, a missing call and an undeclared name each stay), `tests/Core/Review/Domain/CountedVoteTest.php`, `tests/Core/Review/Contract/VerdictTest.php`, `RoundLedgerPayloadsTest` (the kind round trip and an older row) and `tests/Core/Dashboard/UseCase/MergedActEntryPageTest.php` (a replayed round that approves on a declared class and one that still requests changes on a class the head only references; the same pair for a file and a test), `MissingFileOrTestClaimTest` and `DeclaredTestsTest`.

## P1 keys

The first part of plan task T61 (escalation of a recurring P1, issue #2735): `RoundLedger::judgeDone()` gives each P1 finding of the decided round a key. It records the keys under `p1_keys` in `judge_done`, finding id to key, `null` for a P1 that gets none. A row written before reads with none, through the default of `VerdictStepDone::$p1Keys`.

`RecurringP1s` reads the keys to find a P1 that recurs on another head (see [A recurring P1](#a-recurring-p1)). The kept verdict is reused for a recurrence (see [A kept escalation verdict](#a-kept-escalation-verdict)), and the escalation review that writes one comes with a later part of T61. A P1 is the severity the finding was reported and decided with, before `OnePerPlace` raises a merged act entry.

`Infrastructure\FindingKeys::of()` builds the key from the finding and the round's checkout (`ReviewRound::checkoutRoot()`). `Domain\FindingKey::of()` hashes, with SHA-256 and length-prefixed parts:

- the finding's text, with white space runs made one space outside backtick spans and double quotes (`normalized()`; single quotes keep no spacing, because a single quote is also an apostrophe);
- sorted by path, each named file's checkout-relative path and SHA-256 content hash.

The files a finding names come from its `file` field and from its text:

- The `file` field is taken as written: the line number has its own field, so a `:12` there is part of the name.
- Every backtick span is read whole as one possible path (`codeSpansOf()`). A span closes only at a run of as many backticks as opened it (``` ``a`b.md`` ```), and a trailing line number (`:12`, `:12-14`) or full stop is taken off.
- Every word between white space outside those spans counts too, with wrapping brackets, quotes, trailing punctuation and a line number taken off (`wordsOf()`).

A backslash in a span or word counts as `/`. A candidate counts when each of its `/`-separated parts is a non-empty `FRAGMENT` (any characters but `/` and control characters, matched as Unicode). Each path is resolved through `Contract\Checkout::resolve()`, so a path outside the checkout or into `.git` is never read. A candidate with a `/` is resolved from the checkout root.

A candidate without a `/`, with or without a file extension (`B.php`, `Dockerfile`), stands for every file of the checkout with that name. `CheckoutFileNames` lists the files and directories of the checkout without `.git`, once for each finding. One such file is hashed, several give no key, and none means it is not a file (`e.g.`, `8.5`).

Such a candidate that starts with the name of a file of the checkout and goes on with a character that is no letter or digit (`B.php::run()`, `B.php#L12`, a span `B.php line 12`) gives no key (`startsWithAFileName()`).

The finding gets no key when:

- the checkout is gone or any directory of it cannot be listed;
- no candidate is a regular file of the checkout, or the `file` field is not one;
- a named file cannot be read or is a link out of the checkout;
- a path with a directory and a file extension names no regular file (missing, a directory, outside the checkout);
- a path with a directory names nothing while its parent is in the checkout (`fileAtPath()`: `src/B.php::run()`, `src/B.php#L12`, `src/B.php(12)`, `src/B.php:L12`, a span `src/B.php line 12`, a word left by an unclosed backtick, `src/Gone`), because it most likely cites a file there in a form the key cannot read;
- a name without a directory is carried by several files;
- a word is the start of a name with a space (`NamesCutAtASpace`), because the rest of that name is another word and an edit of that file would not change the key.

For that last case, a word with a `/` is checked against the directory it points into (`docs/Release` while `docs/` holds `Release Notes.md`, or a directory that cannot be listed). A word without one is checked against the names of the files and directories anywhere in the checkout (`Release` while `docs/` holds `Release Notes.md`).

A path with a `/` is skipped only when it names nothing and its parent is not in the checkout (`and/or`), or when it is an existing directory named without a file extension.

Last, the closing rule (`NamesOutsideCitations`): a finding that mentions the name of a checkout file anywhere outside a citation the key could read gets no key. Every place the text holds a file's name (any case, no letter or digit right before or after it) must lie inside a citation that resolved to a hashed file.

Such a citation starts where a word starts and ends, after an optional line number, at closing punctuation, white space, a backtick or the end. So `Core/B.php::run()`, `Infra/Dockerfile`, `file=B.php`, `@B.php`, `src/B.php:Intakt\Core\X` and `/src/B.php` give no key without a tokenizer case of their own, and the reading only decides which files are hashed.

Tests of `tests/Core/Review/Infrastructure/FindingKeysTest.php`:

- The key changes when any named file is edited, also for a backticked path with a space with and without a line number, a non-ASCII path in backticks, in plain text and with no directory, a backticked name with characters a plain word does not hold, and a backtick inside a double-backtick span.
- It changes too for a backslash path, a root file without an extension in backticks or in the `file` field, a bare name without an extension of a file in a directory, a `file` field with a literal `:12`, and a bare name of one file with a line number.
- No key for no file, a missing path, a `file` field that is no file, a directory with an extension, an unreadable file, a path outside the checkout, a removed checkout, a bare name several files carry, and a path that names nothing in a directory of the checkout (the suffix citations above).
- No key for a bare name that starts with a file's name and goes on, a checkout or directory that cannot be listed, and a plain-text path with a space, also after an existing directory or file of the same first word and for a bare name whose file is in another directory.
- Spacing in backticks and double quotes changes the key, and in single quotes it does not.

Also `RoundLedgerPayloadsTest` (a key for a P1 naming a file, `null` for one naming none, none for a P2; read back, none in an older row) and `DecideRoundTest` (the recorded `p1_keys`).

## A recurring P1

The next part of plan task T61 (issue #3077): `DecidedRounds::record()` locks the round row and then the change's `ChangeFindings` row (`StoredFindings::lockChangeOf()`). That is the lock a completing round takes after its own, so two verdict steps of one change run in turn and each reads the other's `judge_done`.

After `RoundLedger::judgeDone()`, `record()` calls `RecordRecurringP1s::of()`, which asks `RecurringP1s::foundWith()` for the recurrences and appends them through `RoundLedger::recurringP1Found()` in the same transaction. They are `recurring_p1_found` events (`Contract\RecurringP1Found`: `round`, `finding`, `key`, `first_round`).

`foundWith()` reads the change's rounds (`ReviewRounds::ofChange()`, in round-number order); a round stored before identities were recorded names no head and is left out. It makes one scan of the `judge_done` events and keeps the rows of those rounds. From each row it takes the places it flags: each act id with a non-null key in `p1_keys`.

A P1 that names no regular file gets no key and is decided again; a row written before keys were recorded flags nothing.

Only settled rounds are decided: the rounds of the change up to the first one without a `judge_done` that still waits for its verdict step. An event is never taken back, and an older round decided later could be the first to flag the place.

A round waits when it is `complete`, kept its reported findings and its verdict step has not failed (`RecurringP1s::waiting()`). `FailedVerdictSteps::failedRounds()` names the rounds whose `judging_failed` is in the ledger and the rounds whose `DecideRound` is parked in the failure transport (`messenger.transport.failed`). Both are read once each, because the change's lock is held.

The failure transport is listed once per call and in full, not bounded by `FailedVerdictSteps::PARKED_MESSAGES_READ` as the poll of one round is, so a backlog of parked messages never hides a parked verdict step here. A transport that cannot be listed parks none.

Every other round without a `judge_done` flags nothing and holds up no later round:

- a `collecting` round;
- a `complete` round with no reported findings (completed before migration `Version20261101120000`, never queued for its verdict step);
- a `complete` round whose verdict step failed or is parked;
- a `judged` round without a `judge_done`.

A failed or parked verdict step must not count as waiting, because nothing would ever end that wait. A `collecting` round does not wait either: it has no end state that would release what it held back, so letting it wait would bring the open-ended hold back.

So late collection decides early. When round 1 (head A) is still collecting while round 2 (head B) and round 3 (head A) are decided, round 3 gets an event (its first round is round 2). When round 1 completes and is decided later, round 2 gets one too (its first round is round 1). The event for round 3 stays, because an event is never taken back, so A, B and A then give two events.

When `RecordFailedVerdictStepHandler` records a failed verdict step, it records, in the same transaction, the recurrences the failed round held back. A verdict step parked because its failure message could not be dispatched releases them at the next verdict step of the change.

For each key a settled round flags, the first round is the lowest-numbered round of the change that flags it. Every settled round flagging it on another head than the first round's head gets one `recurring_p1_found`, unless one for that round and key is recorded already (one scan of the `recurring_p1_found` events).

Each call scans every settled round, not only the one just decided, so a round decided before an older round of the change gets its event when the older round is decided. Rounds on heads A, B and B record two events, decided in order or in reverse. Rounds on heads A, B and A record one, for the round on B, also when decided as round 2, round 3, round 1.

A recurring P1 records one event per round that flags it again on another head than the one that first flagged it, so a count of recurrences counts distinct heads, not events. Only an older round whose verdict step waits holds back the events of every later round. What acts on the events is the reuse of a kept verdict, or else the queued escalation review (below).

`lockChangeOf()` locks the existing row without the plain existence read `StoredFindings` does before creating a row. Under MySQL's `REPEATABLE READ` the first plain read fixes the snapshot, and one taken before the wait would hide the other verdict step's `judge_done`.

Tests of `tests/Core/Review/UseCase/DecideRound/RecurringP1sTest.php`:

- one event for the same key on a second head, naming the round's finding and the key of its `judge_done`;
- none on the same head, for a P1 without a key, for another change, for an earlier P1 not on the act list or a row without keys;
- heads A, B, B in order and in reverse give the same two events; heads A, B, A decided second, third, first give one event, for the round on B;
- a round decided before an older one that is complete and waiting for its verdict step finds nothing until the older one is decided;
- a legacy complete round without reported findings, a `judged` round without a `judge_done`, a round whose verdict-step failure is recorded and a round whose verdict step is parked in the failure transport hold nothing up;
- recording the failed verdict step of a waiting round records the recurrence it held back;
- a collecting round 1 on A with rounds 2 on B and 3 on A decided gives round 3 its event, and deciding round 1 later adds round 2's;
- one scan of `judge_done` per call; three rounds over two heads print the `judge_done` keys and one `recurring_p1_found` through `intakt:ledger:events`.

Also `RoundLedgerPayloadsTest` (the payload as written) and `FailedVerdictStepsTest` (`failedRounds()` names recorded and parked rounds, none for a transport that cannot be listed).

Since issue #1760, `foundWith()` returns the recurrences of `RecurringP1s::judgingOf()`, from the same read of the settled rounds as the hand-overs (see [The third time](#the-third-time)), over every spelling of the change's address.

For a round left under an old spelling, `lockChangeOf()` also locks the canonical row, because the verdict steps for both sequences read each other's rounds, and creates it only when that lock found none (`RoundsAcrossSpellingsTest`).

## A kept escalation verdict

Part 2 of the escalation of a recurring P1 (issue #1767). `Domain\KeptVerdict` is the stored verdict of one finding (table `kept_verdict`, migration `Version20261121100000`): the finding key (column `finding_key`, the primary key, so a finding on unchanged files never holds two verdicts), the `Contract\EscalationOutcome` (`confirmed` or `rejected`), the reasons, the round whose escalation review gave it and when it was kept (UTC, from the clock, in column type `utc_datetime_immutable`, so it reads back in UTC whatever PHP's default zone). `Infrastructure\KeptVerdicts::keep()` inserts one inside the caller's transaction, in a savepoint and without a lookup first, and throws `Domain\VerdictAlreadyKept` when the primary key refuses the insert, also when another writer inserted the key meanwhile; the entity manager stays open. `ofKey()` reads the row through the connection, past Doctrine's identity map (with `recorded_at` converted as `utc_datetime_immutable`), so a lookup always reflects what the database holds, also on the same entity manager after a transaction that read the verdict rolled back. `EscalateRecurringP1Handler` calls `keep()` (see [The escalation review](#the-escalation-review)).

`UseCase\DecideRound\RecordRecurringP1s::of()` is the one place that records the recurrences of a round, for `DecidedRounds::record()` and for `RecordFailedVerdictStepHandler`, under the locks both already hold. For each `RecurringP1Found` it appends the `recurring_p1_found` event, then looks the key up with `KeptVerdicts::ofKey()`.

When a verdict is kept, it appends `escalation_verdict_reused` in the same transaction (`Contract\EscalationVerdictReused`: `round`, `finding`, `key`, `outcome`, `verdict_round`, the round that gave the verdict). The round itself is decided as usual. The kept verdict is the separate escalation verdict of that finding, and its reuse stands in for asking for an escalation review again. It asks no model.

The match is on the exact key, which holds the finding's text and the content of every file it names. So an edit of a named file gives another key and the old verdict is not reused. A finding that names no regular file gets no key, never reaches the lookup and is decided again.

Tests:

- `RecurringP1sTest`: reuse with its outcome and verdict round, the event after `recurring_p1_found` in `intakt:ledger:events`, no kept verdict, another key after an edit, a recurrence under the new key that reuses nothing, no key, the recurrence released by a recorded failed verdict step.
- `KeptVerdictsTest` (group `persistence`): found by key, unknown key, UTC time also read back from the database in another default zone, a second verdict for a key refused.
- `KeptVerdictsTest` also: a second insert refused as `VerdictAlreadyKept` with the entity manager open, and a verdict kept and read in a transaction that rolled back no longer found.
- `RoundLedgerPayloadsTest`: the payload as written.

A recurrence on a head covered by a hand-over skips the verdict lookup and the dispatch below (see [The third time](#the-third-time)). When no verdict is kept for the key, `RecordRecurringP1s` dispatches `EscalateRecurringP1` (`round`, `finding`, `key`, and `codeHash`, the hash a rejection is settled with, see [Project memory](project-memory.md)) in the same transaction instead (see [The escalation review](#the-escalation-review)).

## The third time

Part 3 of the escalation of a recurring P1 (issue #1760). `RecordRecurringP1s` takes `RecurringP1HandOvers` from the same `RecurringP1s::judgingOf()` as the recurrences: heads count per key in the order of their first flagging round, so an earlier head decided late still makes a later head the third.

Every head from the third on is handed over once per key: `RoundLedger::recurringP1HandedOver()` appends `recurring_p1_handed_over` (`Contract\RecurringP1HandedOver`: its first round, `finding`, `key`, `earlier_rounds`) after the `recurring_p1_found` rows, in the verdict step's transaction.

A recurrence on a handed-over head (`RecurringP1HandOvers::covers()`) reuses no kept verdict and queues no `EscalateRecurringP1`, also in a later round on that head and whatever its key.

The hand-over stops the next build: `EscalationsOfChange::outcomeAtLatestHead()` throws `Contract\TaskHandedOverOnRecurringP1` instead of an outcome, so `intakt:build:tier` and `intakt:build:model` choose no tier.

A decided round that flags a handed-over key counts like a handed-over round, even before its own hand-over is written. The hand-over stands until a head first seen after the newest such round is decided without the key, so returning to an earlier commit never releases it.

A round that [kept its decision](#a-kept-decision) across a clean merge of main holds what its source round holds: `StandingHandOvers` counts its head as the head that decision was made on, through every such merge in a row. So the hand-over stands and the merged head does not go to landing. The kept round is no new recurrence and starts no escalation. Only a later head decided anew without the key releases the hand-over.

Rounds from before the address migration have no order between spellings: a waiting round holds only later rounds of its spelling; when a key's flagging rounds lie under two spellings and three heads flag it, every flagging head is handed over; while a round flagging a handed-over key lies under an old spelling, nothing releases it.

A decided round whose head cannot be read still names its keys, so it holds the hand-over the same way, also after a release. When it flags none, it is skipped and the newest decided round with a readable head settles it. Without any readable decided head the hand-over stands.

The decided rounds and hand-overs are read until two reads in a row agree (three at most), as a verdict step can commit between the parts of one read. A moving change keeps the hand-over; one without throws `Contract\EscalationStillPending`.

An escalation review can be queued before its head becomes the third. `EscalateRecurringP1Handler` asks `EscalationsOfChange::handedOver(round)` (`StandingHandOvers::coverHeadOf()`) before it settles, and again under the round's and the change's locks before every write.

A handed-over round then asks no model, records nothing and starts no re-review. A call that fails after the hand-over (`EscalationLimited`, `EscalationCallFailed`) is checked under the same locks and dropped: no retry, no `escalation_failed`.

Tests: `RecurringP1sTest`, `VerdictStepAfterHeadHandOverTest`, `StandingHandOversTest`, `EscalationAfterHandOverTest`, `EscalateRecurringP1Test` and `EscalationRecordTest`.

## The escalation prompt

Part 2a of the escalation of a recurring P1 (issue #3300). `EscalationAgent` calls it (see [The escalation call](#the-escalation-call)).

`Infrastructure\EscalationPrompt::messagesFor()` builds the messages for one `Contract\EscalationRequest` (one `Finding` and the round's diff) through `PromptAssembly`: the fixed instructions (one finding alone, an outcome `confirmed` or `rejected` with reasons, no tools), the finding fenced as `escalated finding` (`Finding::listEntry()`), and the diff fenced as `diff`.

`findingFirst()` splits the diff at its `diff --git` headers and puts first every section whose path (`DiffPaths`) equals a name `FindingKeys::citedIn()` gives, or whose last path part equals it.

`citedIn()` gives the finding's `file` field and every citation of its text, read as for the key (`codeSpansOf()`, `wordsOf()`), without the checkout; a plain word of the text counts only with an extension or a directory, so "check" never matches `bin/check`; a citation written as `./src/Z.php` matches nothing.

The cited sections are always shown whole; the other sections follow and are cut at `PromptCut::CEILING_BYTES` together with them, with the cut note after the fence (`FencedText::omitted()`, which does not point to tools, because the review has none).

When no section matches, or the cited sections alone are over the ceiling, it throws `CitedCodeNotShown` with Intakt's own reason, and no prompt is built.

Tests: `tests/Core/Review/Infrastructure/EscalationPromptTest.php` (the `file` field's section first, a path cited in the text, a bare name, the rest cut while the cited sections stay whole, no cut under the ceiling, cited sections right at the ceiling shown whole, no cited file in the diff, cited sections over the ceiling, both inputs fenced, the instructions and the three messages, the names `citedIn()` gives).

## The escalation call

Issue #3301. `EscalateRecurringP1Handler` calls it (see [The escalation review](#the-escalation-review)).

`Infrastructure\EscalationAgent` is the `Contract\EscalationReviewer`: `review(project, round, EscalationRequest)` returns `EscalationReviewed` or `EscalationFailed`.

It builds the messages with `EscalationPrompt::messagesFor()` and calls `EscalationReviews::escalate()` on the strong tier (see [Vendor](vendor.md#escalation-review)), with no tools.

`EscalationReviewed` holds the `EscalationVerdict` with its reasons passed through `trim()` of the `Platform` `Redactor`'s redaction, so a held credential quoted in them reads `[redacted]`.

`EscalationFailed` holds Intakt's own reason, never the model's text, and no verdict:
- a `CitedCodeNotShown` from the prompt gives its message, and no model is called;
- a strong tier the project maps no model to (`Vendor::mapsAModelTo()`) gives `project "<project>" maps no model to the "strong" tier, which the escalation review needs`, and no model is called;
- an answer that is no escalation verdict gives `EscalationAgent::UNREADABLE`.

A provider error from the call is thrown unchanged by the agent, as the vendor's typed error (see [Vendor](vendor.md#escalation-review)), so the queue tries the escalation again.

`EscalateRecurringP1Handler` records these results as `escalation_reviewed` and `escalation_failed`.

Tests: `tests/Core/Review/Infrastructure/EscalationAgentTest.php` (a confirmed answer, redacted and trimmed reasons, an unreadable answer, an unmapped strong tier and cited code not in the diff without a call, the strong tier, the round and the prompt of the call, a provider error thrown unchanged).

## The escalation review

Issue #3302. `UseCase\EscalateRecurringP1\EscalateRecurringP1Handler` (`#[AsCommandHandler]`) handles `EscalateRecurringP1`, which `config/packages/messenger.yaml` routes to the `async` transport.
`RecordRecurringP1s` queues it in the verdict step's transaction, so it commits with the recurrence and the strong-tier call holds none of the verdict step's locks.

The handler takes a Symfony Lock per key (`review-escalation-` and the key's SHA-256) without waiting; when it is held, it throws `EscalationBusy`, a `RecoverableMessageHandlingException`, so Messenger brings the message back later.

The lock has Symfony Lock's default time to live of 300 seconds, so a longer call can overlap a second delivery of the key; the round's lock then decides (see below).

It reads `EscalationsOfChange::recordedFor(round, key)`: when the ledger holds an `escalation_reviewed`, `escalation_verdict_reused` or `escalation_failed` for that round and key, it asks no model and records nothing, so a redelivery, also after a failure, skips the model call and a second ledger write; after a rejection it can still start the re-review (see below).
When a verdict is kept for the key, it records `escalation_verdict_reused` and asks no model.

That `escalation_verdict_reused` also carries `settled_queued` `true` (it settled a queued escalation); the verdict step's reuse in `RecordRecurringP1s` leaves the field out, so a record without it counts as a reuse at the verdict step and uses up no re-review. Queued reuses recorded before the field existed lack it too.

Otherwise `EscalationRequests::of()` builds the `EscalationRequest` from the one finding the round reported under that id and the round's diff; an id the round did not report records `escalation_failed` with `EscalationRequests::FINDING_GONE`, and no model is asked.
It calls `EscalationReviewer::review()` (the `EscalationAgent`).
An `EscalationFailed` records `escalation_failed` (`Contract\EscalationReviewFailed`: `round`, `finding`, `key`, `reason`, Intakt's own reason) and keeps nothing.

An `EscalationReviewed` is kept with `KeptVerdicts::keep()` under the round's lock (`ReviewRounds::withLockedRoundAndChange()`), with `escalation_reviewed` (`Contract\EscalationVerdictKept`: `round`, `finding`, `key`, `outcome`, `reasons`, redacted) in the same transaction.
When another round kept a verdict for the key first (`VerdictAlreadyKept`), this round records `escalation_verdict_reused` with that verdict instead, so a key holds one verdict and the answer this round paid for is dropped.

After keeping, when the key's kept verdict is `rejected` and the finding has a recorded file hash (`codeHash` of the message), the handler queues the finding to be settled in project memory with that verdict's reasons (see [Project memory](project-memory.md)).

Every write (`escalation_reviewed`, `escalation_verdict_reused`, `escalation_failed`) runs under the round's lock and reads `recordedFor()` again there first, so a second delivery of the same message that settled the round and key while the key's lock had expired leaves them one outcome.

The handler's writes also take the change's lock after the round's (`ReviewRounds::withLockedRoundAndChange()`) and read `handedOver()` there, so a round whose head is handed over during the call, for any key, gets no write (see [The third time](#the-third-time)).

Any other exception from the call is thrown on as `EscalationCallFailed`: its message holds the key, Intakt's words for the failure (`FailureInWords`) and the failure's class, never the provider's message or its chain, so the worker's log and a failed message hold no provider text.
The queue retries it like any other failure (the `async` transport's `max_retries`, two).

`ProviderRateLimited` and `VendorAccountBusy` become `EscalationLimited::untilFree()`, a `RecoverableMessageHandlingException` with `forceRetry` on: the rate limit's reset is the delay, a busy account names none, so the transport's `max_delay` caps the wait; they are never parked.
`ProviderFailedTransiently` becomes `EscalationLimited::bounded()`, with `forceRetry` off.

`BoundTransientEscalationFailures`, a middleware of `command.bus` (`#[AsMessageMiddleware]`), counts those failures in its own stamp, `TransientEscalationFailures`, because the `RedeliveryStamp` also counts the forced retries.

Through `CountedRetries`, which the locked reviewer retries share ([Review rounds](review-rounds.md)), it asks the `async` transport's retry strategy (injected as `messenger.retry.multiplier_retry_strategy.async`) as if that count were the only retries: below the bound the failure becomes `EscalationLimited::retriedIn()`, forced, with the strategy's delay (about 1 and 2 seconds); at the bound it becomes an `UnrecoverableMessageHandlingException`, so the message is parked.

`RecordRecurringP1s` queues each `EscalateRecurringP1` with a `DispatchOnFailureStamp` (Messenger 8.2) carrying `RecordFailedEscalation` (`round`, `finding`, `key`), routed to `async`.

When the escalation is parked after its retries, for any error, `RecordFailedEscalationHandler` takes the key's lock (`EscalateRecurringP1Handler::lockNameOf()`; held, it throws `EscalationBusy` and comes back), then the round's lock, and records `escalation_failed` with `RecordFailedEscalationHandler::PARKED` only while `recordedFor()` holds nothing for the round and key, then logs an error.

It takes the change's lock after the round's, as the escalation's writes do, and reads `handedOver()` there too: a round whose head was handed over, for any key, records no `escalation_failed` and logs no error.

Once the key's lock is free again, the handler reads `EscalationsOfChange::outcomeFor(round, key)`; on `rejected` it calls `HolderReReviews::startAfterRejectionIn(round)` (issue #1759), so a redelivery whose first delivery stopped before the start still starts it. A handed-over head starts none.

It asks `handedOver()` first without locks, then under the round's and the change's locks, and starts the re-review while holding them. The verdict step that writes a hand-over takes the change's lock, so none commits between the second check and the start.

`HolderReReviews` dispatches `Contract\StartReviewAtHead` for the change's next round number on the rejected round's head, with the task of the round and the repository, base and left-out reason of its `review_started`. A start that stops because the pull request is merged or closed (`PullRequestClosed`) starts nothing more ([A closed pull request](#a-closed-pull-request)).

`EscalateRecurringP1Handler` runs that start, together with the round's and the change's locks and their transaction, inside `Budget\Contract\DeployReviewAdmission::startWhileOpen()`, so the round-start lock is given back only after the re-review has committed. While a deploy that found the install idle holds rounds back, or the round-start lock is busy, it starts nothing and throws `ReReviewHeldBack`, a recoverable failure, so the escalation comes back later and starts the re-review once the drain is lifted ([Lanes](lanes.md#a-deploy-closes-review-admission-at-its-final-idle-check)).

When the re-review's own panel needs the release's proxy image and the engine lacks it, the round's start refuses. `ReReviewHeldBack` then holds the re-review back the same way ([The proxy image](job-containers.md#the-proxy-image)).

It starts nothing for a round without a source or a readable head, and nothing when the start is refused as `RoundNotNext` (another rejection or a newer head started it).
It also starts nothing when an earlier round of the change on the same head already had a rejection this handler settled, because that rejection started the head's re-review. An `escalation_reviewed` rejection recorded before re-reviews existed started none, but it still counts and uses up the head's re-review.

Such a rejection is an `escalation_reviewed` with outcome rejected, or an `escalation_verdict_reused` with outcome rejected and `settled_queued`. An ordinary earlier round and a rejection the verdict step reused do not count.
Any other failure of the start reaches the queue, which tries the message again.

The started round gets the labels that steered the rejected round's panel (`RequestedRound::$labels`, recorded as `labels` in `review_started` and left out when there are none), so its panel is not weaker.

A round whose verdicts were withdrawn starts none; when the round is found withdrawn after the start, also on a redelivery, `MarkVerdictsStale` is sent again. `MarkVerdictsStaleHandler` marks the round first, under its lock, and then every later round of the change on the same head (`ReviewRounds::laterOnItsHead()`), so the re-review's approval falls with the head's.

With that order, a re-review opened before the mark is in the list, and one opened after it finds the round marked and sends `MarkVerdictsStale` again.
A verdict the verdict step reused queues no message and starts no round of its own.

A confirmation starts no round: the next build runs on the strong tier, and the finding stays open for the reviewer that raised it.
`EscalationsOfChange::ofOpenFindings(round)` gives the kept verdict of each open finding that an earlier round of the change escalated.

It reads the verdict by the key of the finding's newest recurrence (highest round number), so a verdict on old code is not shown once the finding recurs under a new key.
`ReviewWithReviewerHandler` puts the verdicts of the lane's own open findings into `ReviewBrief::$escalations`, and `ReviewerPrompt` shows them (see [Reviewer agent](reviewer-agent.md)).

Re-review tests, same file: the started command, no start after a confirmation or a failure, redeliveries, a round without a repository, a reused rejection, a head reviewed before, a hand-over committed right after the first check, and the next round's brief; `EscalationRecordTest` records three rounds.

Tests for the limits and failures, in the same file: a busy account and a rate limit retried with `forceRetry` on, a transient failure after forced retries still retried, a busy account after the transient retries ran out still retried, a vendor that keeps failing transiently or rejects the key ending in one `escalation_failed`, and a record that finds the round and key settled or the key's lock held.

`EscalationsOfChange` implements `Contract\ChangeEscalations::outcomeAtLatestHead(project, change)` for the build routing (issue #3287, see [Model choice](model-choice.md)).

It reads only the change's own spellings (`ReviewRounds::ofEverySpelling()`: an exact match on the stored address, or for a GitHub pull request a substring search for `/pull/<n>` in SQL (not `LIKE`, whose SQLite form stops at a NUL byte) followed by the match by canonical form in PHP, which drops `/pull/123` for `/pull/12`), takes the latest (the canonical sequence's highest number, else the highest number left under an old spelling) and every round on that round's head.

It reads those rounds again after the ledger; while they changed (a round opened in between), it reads again, at most three times, then throws `Contract\EscalationStillPending`.
A `recurring_p1_found` of those rounds without an `escalation_reviewed`, `escalation_verdict_reused` or `escalation_failed` for its round and key throws `Contract\EscalationStillPending`.

Otherwise the outcome is `confirmed` when any verdict of those rounds confirmed, else the first verdict's outcome, else null (no recurrence, or only failed escalations).
Beside the standing recurring-P1 hand-over, a judged round on the latest head with budget `hand_over` throws `Contract\TaskHandedOverAtReviewBudget` (`BudgetHandOvers::refusalIn()`, [the round budget](#the-round-budget)); a later round on that head keeps it, and only a round on a newer head releases it, whatever that round finds.

Tests in the same file: queued and not yet handled, confirmed, rejected, failed, another round on the confirmed head, a round on a newer head, and a change without rounds.
Also: a round opened on a newer head during the ledger read (forced with `BeforeEachReadMentioning`), a change moving at every read, the forge's spelling, and rounds left under an old spelling.

Each pass reads every event naming a round of the change and takes the latest head's from that read; `StandingHandOvers` then decides whether a hand-over stands (see [The third time](#the-third-time)). When none does, `BudgetHandOvers` looks in the same read for a `judge_done` with `budget` `hand_over` on a round of the latest head ([The round budget](#the-round-budget)); a `judge_done` of such a round that does not decode throws `Contract\EscalationStillPending`.

Then the events are counted and the rounds read again. Anything new means another pass, so the refusal and the outcome come from one state (`StandingHandOversTest`).

Only then does a standing hand-over throw `Contract\TaskHandedOverOnRecurringP1`, also after the last pass.

Tests: `tests/Core/Review/UseCase/EscalateRecurringP1/EscalateRecurringP1Test.php` (group `persistence`: one escalation queued without a kept verdict and none with one, the finding alone with the round's diff in the call, confirmed and rejected verdicts kept and recorded, an unreadable answer, a finding the round did not report, a finding whose cited code is over the ceiling, a kept verdict reused without a call, a later round reusing at its verdict step).

The same file covers redeliveries after a review, a failure and a reuse, the race of two rounds forced during the call, a busy key retried, a redelivery after the key's lock expired (a review and a failure), a provider failure without its message in the log or the failed message, and a later reuse.

It also shows both outcomes in `intakt:ledger:events`, answered by the application's handler behind a queue worker on a Doctrine queue in SQLite. `RoundLedgerPayloadsTest` covers both payloads as written.

## One address per pull request

A pull request has one round sequence whatever letter case names it (issue #3238, part 1 of #3191). `Contract\ChangeAddress::canonical()` gives the canonical form of a change address: every address the GitHub forge accepts as a pull request becomes `https://github.com/<owner>/<repository>/pull/<number>` with owner and repository lowercased.

The forge accepts what `GitHubForge/Infrastructure/PullRequestAddress::of()` checks: surrounding white space trimmed, `https` on `github.com` in any letter case, no credentials, no port, the path `/<owner>/<repository>/pull/<number>` with an optional trailing slash, any query or fragment. Owner and repository are lowercased because GitHub does not tell them apart by letter case (`acme/widgets` and `Acme/Widgets` are one repository). The forge reads only those three parts, so `.../pull/7#discussion` and `.../pull/7/` are the same pull request.

Any other change name, such as a local branch, stays as written, because git tells `feat/Widget` and `feat/widget` apart, so they keep two round sequences. That holds on SQLite and PostgreSQL; MySQL and MariaDB compare the address with a case-insensitive collation, so there two addresses that collation folds together, letter case or any other difference it ignores, share one row, as they did before.

An address the forge refuses, such as one with a percent-encoded owner or repository, is not a pull-request address to `canonical()`, so it keeps its spelling and a round sequence of its own.

`StoredFindings::openRound()` takes the canonical address before it creates or locks the change's `change_findings` row. So two spellings of one pull request lock one row, number one sequence (rounds 1 and 2), share one finding ledger, and the round stores the canonical address in `review_round.change_ref`.

`ReviewRounds::judgedAfter()` and `ReviewRounds::ofChange()` compare the address as the round stored it, which is canonical for every round opened since and every round the migration moved, so they read both spellings as one sequence.

`ChangePublications::lockOf()` keys the publication lock by `strtolower(ChangeAddress::canonical($change))`. The canonical form comes first, so an old round that still names its pull request with a fragment, a query or a trailing slash takes the same lock as a round under the canonical address.

The key is then lowercased, so a change name that is not a pull request keeps the key without letter case it had (two local branches differing only in letter case share one lock, which only makes them publish in turn).

The review page (`/reviews/<round id>`) groups rounds by `Dashboard/Domain/ReviewedRound::reviewKey()`, which joins the rounds `ChangeAddress::sameChange()` joins, because the ledger is append-only: the `review_started` rows of a pull request's rounds from before the migration keep the spelling they named, and the rounds after it name the canonical one.

When two of the grouped rounds have the same number, the spellings were stored apart with a numbering each (a collision the migration leaves, below). Then `Dashboard/Infrastructure/LedgerRounds::oneSequenceOf()` keeps only the rounds of the asked round's exact spelling: the new rounds of the canonical row stay one review whose latest round and next number match storage, and a longer old sequence cannot displace them.

A legacy review kept apart this way (its spelling differs from its own canonical form) is history only: `LedgerRounds::timelineOf()` gives it `Domain/Timeline::HistoryOnly`, so `Review::nextNumber()` returns null, and its page offers no Start round. Storage numbers every new round of the pull request on the canonical row and would refuse a number counted from the old spelling (`RoundNotNext`); new rounds start from the canonical review, whose page offers the number storage gives.

`ReviewedRound::reviewKey()` is the project, prefixed by its length, and the canonical change, or the round alone when it names no change. It is equal for exactly the rounds `sameChange()` joins within one project, so `LedgerRounds` files each start under its key as it is added and groups a board's rounds in one pass instead of comparing every round with every other (#5268).

Rounds stored before the change keep working through a migration, chosen over a lookup without letter case so that opening a round needs only the exact lookup on the row's primary key: `Version20261122100000` reads the spellings of each project's changes in `change_findings` and `review_round` and sets `change_ref` in both tables to `ChangeAddress::canonical()` for every change stored under one spelling only, so only a GitHub pull-request address moves and a local branch keeps its spelling.

A change stored under two or more spellings is left as it is, because each spelling holds a numbering and a finding ledger of its own that cannot be merged without renumbering rounds already published. Such a change is possible on SQLite and PostgreSQL, which compare the address byte for byte; MySQL and MariaDB compare it with a case-insensitive collation, so there spellings it folds together already shared one row.

An old round of such a spelling still finds its own row and its own sequence, and new rounds continue the lowercase row, or start one at round 1 when no old spelling was lowercase. The migration's `down()` changes nothing, because the earlier spelling is not kept anywhere.

`ReviewRounds::latestJudgedAt()` (issue #3239, part 2 of #3191) looks the change up in its canonical form and picks, of the decided rounds at the head, the highest round number of the one sequence, as `judgedAfter()` orders them. It never picks by id, because an id follows a clock that can go back.

A round of an old spelling kept apart is looked up only when no round of the one sequence decided that head, so its verdict is not lost. It is found by the canonical form of its stored address (an alias with a suffix is found, a local branch differing only in case is not), and `judgedAfter()` counts any decided canonical round of the same head as superseding it.

Tests of that lookup: `tests/Core/Review/UseCase/RunReviewRound/LatestDecidedRoundTest.php` and `HandedOverRoundLookupTest.php`; the cases with an old spelling stored apart in letter case and the local branch differing only in case are skipped on MySQL and MariaDB.

Tests of the address: `tests/Core/Review/Contract/ChangeAddressTest.php` (a pull-request address lowercased; a fragment, a query, a trailing slash, a trailing newline and surrounding spaces dropped; a local branch, another host, an issue address, a path after the number, a repository of only dots, a port, credentials and plain `http` kept as written; the forge reads the same pull request from each accepted form and its canonical form, and refuses every address kept as written).

`tests/Core/Review/UseCase/RunReviewRound/RoundsAcrossSpellingsTest.php` (group `persistence`: two spellings numbered 1 and 2, also with a fragment, the round stored under the canonical address, `judgedAfter()` across spellings, `ofChange()` as one sequence, two local branches differing in letter case numbered apart, skipped on MySQL and MariaDB) and `tests/Core/Dashboard/Domain/ReviewedRoundTest.php` (two spellings of a pull request in one review, two branches in two).

`tests/Application/ChangeAddressMigrationTest.php` (group `persistence`) covers the migration: a round stored under another spelling continues its numbering after it; the review page shows the round before the migration, with its old spelling in the ledger, and the round after it as one review; a local branch keeps its spelling.

In the same test, spellings that would collide keep their rows, the new round continues the canonical one, and the old round's `ofChange()` reads its own sequence; the review page keeps the new canonical round the latest, with next number 3, beside a colliding old spelling of three rounds. The collision cases are skipped on MySQL and MariaDB.

`tests/Application/LegacyTimelineNextNumberTest.php` (group `persistence`, skipped on MySQL and MariaDB: a legacy review kept apart offers no next round, beside a lowercase row and when no old spelling was lowercase and storage starts the canonical sequence at round 1) and `tests/Core/Dashboard/Domain/ReviewTest.php` (a history-only review offers no next round).

`tests/Core/Review/UseCase/PublishVerdict/PublicationAliasTest.php`: an old alias with a fragment, a query or a trailing slash and the canonical address share one publication lock; two letter cases of a local branch share one; another pull request does not wait.

## Refused before it starts

`ReviewChange::start()`, which `review()` calls too, so the console, the MCP tool and the dashboard button all pass through it, first collects the tiers the round needs: each panel reviewer's `ReviewerModel::$tier` and the verdict step's tier, `Plugin/Vendor/Contract/Vendor::VERDICT_STEP_TIER` (the light tier, on which the verdict step calls `judge()`). For each, in that order, it asks `Vendor::mapsAModelTo(project, tier)`.

The first tier answered false throws `Review/Contract/RoundTierNotMapped` (a `ReportableFailure`, declared on `ChangeReviews::start()` and `review()`) with the message `Project "<project>" maps no model to the "<tier>" tier, which this round needs: map a model to it in the project's tiers and review again.`

It throws before `RunReviewRound` is dispatched, so no round is stored, no `review_started` is appended and no reviewer is queued. `intakt:review` prints the message and ends with `Command::FAILURE` (1). The answer covers only the mapping (see [Vendor](vendor.md)): a tier whose provider is disabled passes, and its call fails later as before.

Tests: `ReviewChangeTest` (no light tier, no reviewer tier, both mapped) and `tests/Plugin/LocalGitForge/ReviewChangeCommandTest.php` (the message and exit code).

<a id="a-judging-that-failed-for-good"></a>

## A verdict step that failed for good

`ReviewChange::review()` waits on the stored round. `QueueVerdictStepOfCompletedRound` dispatches `DecideRound` as an `Envelope` with a `DispatchOnFailureStamp` (Messenger 8.2) carrying `RecordFailedVerdictStep(roundId)`. When that message fails after the `async` transport's retries, Messenger dispatches the stamp's message instead of parking the verdict step in the failure transport. It parks the verdict step there only when the stamp's message cannot be dispatched.

A `DecideRound` queued before the stamp existed gets it when a worker receives it. `StampFailureOfEarlierVerdictStep`, a middleware of `command.bus` (`#[AsMessageMiddleware]`, Messenger 8.2) placed ahead of the handler, adds the same stamp to a `DecideRound` envelope that has none, so the envelope Messenger reports failed carries it.

`RecordFailedVerdictStepHandler` runs under the round's lock and then the change's `ChangeFindings` row lock (`StoredFindings::lockChangeOf()`, taken in the order a deciding round takes them). It acts only if the round is still `complete` and no failure is recorded in the ledger (`FailedVerdictSteps::isRecorded()`; a parked copy of the verdict step does not count, since it says nothing about the publication).

Then, in one transaction, it appends the ledger event `judging_failed` (`Contract\VerdictStepFailed`, the minimal record the status read must keep, part 2 of #1848 builds on it). It appends the `recurring_p1_found` events the failed round held back, and the reuse of a kept verdict or the queued escalation review for each (`RecordRecurringP1s::of()`, see [A recurring P1](#a-recurring-p1)). It dispatches `PublishVerdict`, so the publication is queued once, also when a restarted worker gives the verdict step up again.

It logs the failure at error level after that transaction commits, so a log that cannot be written takes nothing back. `RecordFailedVerdictStep` has no transport route, so Messenger handles it synchronously while dispatching it. The logger's error then fails that dispatch, and Messenger parks the original `DecideRound` in the failure transport, as it does whenever the stamp's message cannot be dispatched. The failure record and the queued publication stay.

The round stays unjudged. `DecidedRounds` asks the model nothing for a round whose failure is recorded, and checks the record again under the round's lock before it marks the round judged. So a verdict step that comes back after a worker restart and succeeds queues no second publication. `DecideRoundHandler` dispatches `RoundDecided` only when that check let the round be marked judged, so a round left unjudged keeps its kept snapshot.

The success path is unchanged: the `judge` transition queues `PublishVerdict` (`QueuePublicationOfDecidedRound`). `ChainStamp` was not used: it dispatches the next message once the handler has returned, outside the verdict step's transaction, so a worker stopping in between would lose the publication, while the `judge` transition queues it with the verdict step's record.

**Retrying an unpublished verdict** (issue #5351, part 1 of #5193). The same listener also calls `ReviewRound::armPublicationRetry()` in the judging transaction, so the round stores `publication_retry_at` (the clock plus 5 minutes) and `publication_retries` (0) with its judgement; migration `Version20261220110000` adds both columns, and a round judged before it has no deadline and reads as due.

Every watcher pass calls `Review/Contract/VerdictPublicationRecovery::recoverFor()` for each open change (`StatusMirrors`, apart from the label, the early owner question and the three hand-over recoveries, so one failure stops none of the others).

`RecoverVerdictPublication` acts on every pull request Intakt publishes on (`PublishedReviews`: `reviewer-for-loop` mode, or handed to Intakt in any mode). A round published as `pending` without a recorded request to the owner is retried too, five minutes after each look (`ReviewRounds::lookAgainSoon()`), until that request is recorded or a later round of the head is marked stale ([Handed to Intakt](handed-to-intakt.md#intakts-review-counts)).

After both kinds of retry (the lost withdrawal is below) it posts the request to the owner that a stored verdict of the head still owes ([A request a verdict raises](handed-to-intakt.md#a-request-a-verdict-raises)).

It takes the newest judged round of the listed head (`ReviewRounds::latestJudgedAt()`), skips a replay round and any other round whose publication is recorded, and when the deadline has passed claims the retry under the round's row lock (`withLockedRound()`): it checks again, calls `ReviewRound::claimPublicationRetry()`, which stores the next deadline (15, 45, then 60 minutes, and 60 for every later one), and dispatches `PublishVerdict(roundId, retry)` in the same transaction, which the Doctrine queue shares.

Two passes at one deadline therefore queue one retry, and a crash leaves either both the entry and the next deadline or neither.

`PublishVerdictHandler` drops a retry (a command with a retry number, `PublishVerdict::isRetry()`) under the change's publication lock when the round's publication is recorded and its wait for the owner needs no further look (`OwnerAsks::isStillOwedFor()`), or when `ListedHeads::headOf()` no longer names the round's head, besides the `judgedAfter()` guard every publication has.

The check runs once, on entry: the re-publication that follows a stale mark committed during the write skips it, because it would see the publication that write just recorded and leave the approval on the forge.

`isRetry()` first asks `ReflectionProperty::isInitialized()` whether the number was set, so a `PublishVerdict` the release before queued (unserialized without its constructor, so without the property) counts as a first publication.

Only a recorded publication counts: a refused write, or the `error` status of an unreviewable head, leaves a live round retried. A replay round is never retried, although its publication stays unrecorded too.

Nor is an approval that published nothing because a later round of its head is marked stale. `ReviewRound::endPublicationRetries()` stores -1 as `publication_retries`, and the round is due again only once it is marked stale itself.

Tests: `tests/Core/Review/UseCase/PublishVerdict/RecoverVerdictPublicationTest.php` (a refused status after the comment, a restart after judgment, the 5, 15, 45, 60, 60 minute schedule on a pinned clock, a replacement head, a retry after another worker's record, a stale mark during a retried approval, a message from the release before, an accepted `error` status, the queue entry inside the claim's transaction and a refused one, two passes, an unjudged round, a replay, live mode).

The same file builds the application's Doctrine transport (`doctrine://default`) and shows the queue entry and the claim stored together, and both rolled back by a failure after the entry was queued.

Also `WatchPullRequestsHandlerTest` (every open pull request on every pass) and `tests/Application/ReviewRoundPublicationRetryMigrationTest.php`.

**Retrying a lost withdrawal** (issue #6176, part 1 of #6173). A round that ended without a judgment is never the newest judged round, so `RecoverVerdictPublication` looks for its withdrawal apart, after the verdict. A withdrawal the forge refused on every delivery is retried on the same schedule, by the same claim. Without it, a `pending` status of an earlier approval would go on saying that the owner will be asked.

It takes the newest round of the listed head (`ofEverySpelling()`) that was judged or whose withdrawal is final. Final means marked stale, and either recorded as published or given up on (`UnjudgedRounds::endedUnjudged()`: the judging's failure is recorded, or the wait ceiling passed). It queues `PublishVerdict` only when that round is unjudged, its withdrawal is not recorded, it is no replay and its deadline has passed.

All of this is checked again under the row lock, also that the round is still the newest such round of the head. When a newer one was judged or withdrawn for good between the read and the claim, the older round's deadline is not claimed and nothing is queued for it.

So a newer judgment, or a newer recorded withdrawal, leaves an older lost one alone. A newer round that still runs does not, because it has not changed the status yet. Neither does one whose judging failed for good: its `error` is no recorded publication, so the withdrawal's `failure` replaces it.

When the verdict before the withdrawal is due in the same pass, it is queued first, so the withdrawal's `failure` is meant to stay.

A stale round that can still be reviewed or judged is left out, and its deadline is not claimed. `RecoverReviewRound` below shares that deadline and would otherwise find it taken. Such a round's judging queues the withdrawal again; a round that never gets there is taken here once its wait ceiling passed. A round past its ceiling is claimed here first, and goes back to `RecoverReviewRound` once the withdrawal is recorded.

Tests: `RecoverVerdictPublicationTest` (two passes and an earlier one, live mode, a round one second before its ceiling, a round not withdrawn, a replay, a newer judgment, a newer recorded withdrawal, a newer running round, another head, and, forced between the read and the claim, its withdrawal recorded, a newer round judged, withdrawn or only started) and `FinalAskTest` ([Handed to Intakt](handed-to-intakt.md#intakts-review-counts)).

**Recovering a round stranded before judgment** (issue #5352, part 2 of #5193). `ReviewRounds::open()` arms the same deadline (`armPublicationRetry()`) when the round opens, and the judging arms it again, so one deadline and one counter serve a round until its verdict is published. Every watcher pass also calls `Review/Contract/ReviewRoundRecovery::recoverFor()` for each open change (`StatusMirrors`, a failure of its own).

`RecoverReviewRound` acts only in `reviewer-for-loop` mode. It takes the newest round of the listed head (`ofEverySpelling()`), skips a replay and a judged round (the publication recovery's), and when the deadline has passed claims it under the round's row lock and its change's lock (`withLockedRoundAndChange()`, a judging's order), checks again that it is due and still the newest round of the head, and queues in the same transaction.

A round opening holds the change's lock until it commits, so a round of the same head opened after the first read is seen there and the older round is left alone.

A collecting round completes when every reviewer is in (`ReviewRounds::completeLocked()`, which queues the judging), unless one ended with its replaced head ([Review rounds](review-rounds.md)). Otherwise each queued reviewer, and each running one whose hold ended or ran out, gets a `ReviewWithReviewer`, but only when the async queue holds no message for it (`ReviewerMessagesInQueue::holdsOneFor()`).

The read is `Platform\Contract\QueuedMessages` (`AsyncQueuedMessages`), which the [check for stranded build claims](lanes.md#stranded-claims) uses too.

On the Doctrine queue it reads every queue row whose body holds the reviewer's id, also a delayed row (a start gate's wait) and one a worker took and has not settled, because the transport's own listing leaves both out. A body stored as base64 (a retry that keeps bytes that are not UTF-8) is searched once decoded. A row that does not decode counts as the reviewer's message; a message parked in the failure transport is gone.

A complete round gets the stamped `DecideRound` again (`QueueVerdictStepOfCompletedRound::verdictStepOf()`), unless its judging failed for good (recorded in the ledger or parked, `FailedVerdictSteps::hasFailed()`) or still waits in the async queue, delayed by a retry or taken by a worker (`ReviewerMessagesInQueue::holdsJudgingOf()`, the same row read).

A judging has no lease, so a copy beside a waiting one would call the judge model twice.

An interrupted reviewer is left to the outage poll, and a reviewer inside its hold to its worker. A reviewer delivery that comes twice is harmless: the lease decides on the locked row. A replacement head leaves the old round alone, because only the listed head's round is asked.

Tests: `tests/Core/Review/UseCase/RunReviewRound/RecoverReviewRoundTest.php` (forced restarts after one reviewer, after the last result, after the completion; the 5, 15, 45, 60, 60 schedule; two passes; a refused queue entry; a held reviewer; reviewer messages still queued at every deadline, and one of two; an interrupted reviewer beside a queued peer; a recorded and a parked failed judging; a replacement head; a replay; live mode; a judged round) and `WatchPullRequestsHandlerTest`.

`RecoverReviewRoundTest.php` also forces a judging still queued at every deadline, and a round of the same head opened between the read and the claim (`ClockThatOpensARoundWhenFirstRead`).

`ReviewerMessagesInQueueTest.php` covers a ready, a delayed, a taken, a settled and a parked message, another reviewer's, another message with the same id, a delayed and a settled judging, an undecodable row and the in-memory queue.

On its next poll `review()` finds the failure through `Review/UseCase/DecideRound/FailedVerdictSteps`: the ledger event, or a parked verdict step in the failure transport. It ends at once as `blocked` with the reason `the judging failed` and an empty act list, so `intakt:review` exits with 11 instead of waiting for its upper wait (see [No outcome in time](#no-outcome-in-time) and the review command in [Forge contract](forge-contract.md)).

The poll lists at most `FailedVerdictSteps::PARKED_MESSAGES_READ` (500) parked messages with `all(500)`, which the Doctrine transport reads in no set order. They are read in a bound rather than filtered by class because `PhpSerializer` stores no message type a query could select on, so a parked verdict step past the bound leaves its round to the upper wait, which ends it as `no outcome in time`.

The status lookup, `FailedVerdictSteps::parked()`, is capped at `PARKED_MESSAGES_READ` (500) too (see [No outcome in time](#no-outcome-in-time)). `failedRounds()` for [A recurring P1](#a-recurring-p1) is not bounded: it lists the whole transport, because that wait has no upper end.

Tests: `tests/Core/Review/UseCase/DecideRound/VerdictStepPublicationTest.php`: a verdict step that fails for good records and queues the publication once and is not parked, one still retried does nothing, a restart gives it up again, a restart after the record where the verdict step then answers, a parked copy of the verdict step, a log that cannot be written, a verdict step queued without the stamp, another worker decided meanwhile, a successful verdict step queues one publication, also after a restart.

`ReviewChangeTest`: a parked verdict step of the round ends the wait after one poll; one of another round leaves it to the upper wait.

`tests/Core/Review/UseCase/DecideRound/FailedVerdictStepsTest.php` (group `persistence`, on the Doctrine transports): a parked verdict step of the round, of another round, another parked message, a verdict step still queued on `async`, a read that leaves the message in place, a transport that cannot be listed, a poll of one round bounded by `PARKED_MESSAGES_READ`, which on a backlog of 501 parked messages lists 500 and leaves all 501 parked.

It also covers a parked verdict step behind 500 parked publications that `failedRounds()` still finds, and a parked row that cannot be decoded, which neither breaks the read nor is deleted.

After that transaction commits, `RecordFailedVerdictStepHandler` publishes the round's latest progress (`LiveRoundProgress::publishLatest()`), also when the log write fails.

## No outcome in time

`ReviewChange::review()` waits no longer than its upper wait, `UseCase/ReviewChange/UpperWait::secondsFor()` of the request's panel: `RoundReviewer::REVIEW_CEILING_SECONDS` (3600, the hold one reviewer may keep) for each reviewer, added up because one worker runs them one after another, plus `UpperWait::JUDGE_SECONDS` (the same 3600) for the verdict step's one call, so 10800 for a panel of two.

The deadline is set from `ClockInterface::now()` before the first read of the round, and the last read happens at the deadline, so a round judged by then counts. A round that is neither judged nor failed in its verdict step by then, whatever held it up (no worker, a provider that keeps limiting the calls, a reviewer redelivered again and again), ends as `blocked` through `ChangeReview::blockedFor()`.

Its reason is `no outcome in time` (`RoundEndReasons::NO_OUTCOME_IN_TIME`) and its end `RoundEnds::NoOutcomeInTime` (`ChangeReview::$end`). `RoundEnds`, in the Review contract, is the one set of ends: `judged`, `judging_failed`, `no_outcome_in_time` and `head_replaced`, worded through `RoundEndReasons`. `ReviewChange` returns the first three; `head_replaced` is read only from a stored round (below).

The reason is followed by `: the round did not end within <seconds> seconds; if no worker runs, start one with "messenger:consume async", then review again`, and the act list is empty, so the command always ends, with exit code 11. Tests: `ReviewChangeTest` (a round that never reports ends at the upper wait with the reason; one the workers finish at the last poll is judged) and `UpperWaitTest` (the sum for a panel).

The dashboard's review page reads a stored round's end through `Contract/RoundEndings::lookup()` (`UseCase/ReviewChange/StoredRoundEndings`, one lookup per ledger read). A round without a verdict step call is `JudgingFailed` when `FailedVerdictSteps::recordedTimes()` finds its verdict step recorded as failed in the ledger; the ledger is read once per lookup.

That record is `judging_failed`, which `RecordFailedVerdictStepHandler` writes when the `DispatchOnFailureStamp` dispatches `RecordFailedVerdictStep` for a verdict step that fails for good (#2701, part 2 of #1848).

Without a record, the round is `JudgingFailed` when `FailedVerdictSteps::parked()` finds it parked in the failure transport: a verdict step parked before that stamp, or one whose failure message could not be dispatched, so it still counts after an upgrade. The lookup lists the transport once, on the first round the ledger holds no record of, and only `FailedVerdictSteps::PARKED_MESSAGES_READ` (500) parked messages, so with more such a round can show `NoOutcomeInTime` instead.

A round whose verdict step did not fail is `HeadReplaced` when one of its reviewers ended with its replaced head (#5958, [Review rounds](review-rounds.md), On the dashboard). The lookup reads those rounds once, on the first round that needs them.

Any other round is `NoOutcomeInTime` once its start plus `UpperWait::secondsForReviewers()` has passed, with the same `RoundEndReasons` words (see [Dashboard](dashboard.md)).

The `RoundEnding` carries `endedAt`: the record's time (the round's first record in `FailedVerdictSteps::recordedTimes()`), the end of the upper wait, or `null` for a parked verdict step without a record and for a replaced head, whose time is not stored. The status lists such a round under `last_outcomes` with its `end` (see [Status read model](status.md)).

Tests: `StoredRoundEndingsTest` (a recorded failure and its time, one of another round, a parked verdict step without a record, the time of no outcome in time, one ledger read for a recorded and for a parked-only failure, one ledger read and one transport listing for many unjudged rounds, no transport listing when the ledger records every failure).

For a replaced head it covers the end within and past the upper wait, a reviewer that is running, failed or blocked for another reason, another round's replaced head, and one read for many rounds.

## A replay

A project whose rounds are a recording played back is flagged as a replay (issue #2091, part 1 of #2083). `Review/Contract/FlagProjectAsReplay(project)`, handled on the command bus by `UseCase/MarkReplay/FlagProjectAsReplayHandler`, stores one row in `review_replay_project` (the project name as primary key; migration `Version20261115100000`); a project already flagged stays flagged and nothing is stored again. The handler inserts the row through the entity manager's DBAL connection without a lookup first, in a savepoint (`Connection::transactional()`), and ignores the `UniqueConstraintViolationException` of a project already flagged, so two flags at the same moment leave one row and neither closes the entity manager (an `INSERT` that ignores a duplicate key has no form MySQL, MariaDB, PostgreSQL and SQLite all accept). Tests: `tests/Core/Review/UseCase/MarkReplay/FlagProjectAsReplayHandlerTest.php` (`persistence` group: a new flag, a project another worker flagged first, the forced order where that row commits after any lookup, another project's flag). `ReviewRounds::open()` sets a new round's `replay` column (same migration, default false) when its project has that row, so a round keeps the mark it opened with: a round opened before its project was flagged stays live. Other modules read the marks on the query bus: `ReplayMarkOfProject(project)` and `ReplayMarkOfRound(roundId)` both answer a `ReplayMark` (`Live` or `Replay`); `ReplayMarkOfRound` reads the round's `replay` column through `ReviewRounds::replayMarkOf()` without clearing the entity manager, because a reviewer's handler reaches it through the board's live update while it still holds its round. An unknown round is `RoundNotFound`, which implements `Review/Contract/UnknownRound` so another module can tell it from other failures inside Messenger's `HandlerFailedException`. A replay never counts as a verdict (issue #2092, part 2 of #2083): each of the three places that count a verdict ([Mode per project](capability-tiers.md#mode-per-project)) reads the round's mark. `VerdictsOfRoundHandler` returns no `counting` verdicts for a round whose mark is `Replay`, with the standing `ReviewRound::standingAt()` gives; `ReviewChange` (`intakt:review`) decides such a round `blocked` without asking `ChangeDecision` and puts `RoundEndReasons::REPLAY` first in its reasons; `VerdictForTheLoop` publishes it as `HeadStatus::Error` with the description `Intakt does not count a replay as a review of this head.` and no comment; it checks the replay mark before the stale mark, so a replay round marked stale keeps that `error`, because a replay was never published as a review and has nothing to withdraw. A round opened before its project was flagged stays live, so its verdicts count. Tests: `tests/Core/Review/UseCase/ReadVerdicts/VerdictsOfRoundTest.php` (a reviewed round of a flagged project counts none; one of a live project beside a flagged one counts both), `tests/Core/Review/UseCase/ReviewChange/ReviewChangeTest.php` (two approvals in a flagged project are `blocked` with the replay reason; beside a flagged project they approve) and `tests/Core/Review/UseCase/PublishVerdict/PublishVerdictTest.php` (an approved round of a flagged `reviewer-for-loop` project publishes only the `error` status). Only `intakt:demo:create` sends `FlagProjectAsReplay`, for the demo project on the compose demo ([The demo recording](demo-recording.md#the-demo-project)). `Review/Contract/UnflagReplayProject(project)`, handled by `UseCase/MarkReplay/UnflagReplayProjectHandler`, deletes the project's `review_replay_project` row, and does nothing for a project that has none; only `intakt:demo:remove` sends it, after the project's replayed ledger rows are removed ([The demo recording](demo-recording.md#removing-the-demo-project)). Tests: `tests/Core/Review/UseCase/MarkReplay/UnflagReplayProjectHandlerTest.php` (`persistence` group: an unflagged project is live, another flagged project stays a replay, a project never flagged stays live). The project's mark is read by the MCP `list_projects` tool ([MCP server](mcp-server.md)) and by the status for each project; the dashboard's board, review page and status read each round's mark with `ReplayMarkOfRound`, and the project's only for a round the Review module never stored (issue #2084, part 2 of #2076; see Replay mark in [Dashboard](dashboard.md) and [Status read model](status.md)). Tests: `tests/Core/Review/UseCase/MarkReplay/ReplayMarksTest.php` (`persistence` group: a project never flagged, a flagged one, another project, a second flag, a round of a flagged and of a live project, a round opened before the flag, an unknown round, and the flag and the project's mark through the container's command and query buses).

## A round marked stale

`Review/Contract/MarkVerdictsStale(roundId, cause)`, handled on the command bus by `MarkVerdictsStaleHandler`, marks a round whose head was refused after the round started (a failed boot, or red or cancelled CI), or whose pull request text changed on the same head (`WithdrawalCause::TextRewritten`, [Forge contract](forge-contract.md#open-pull-request-listing)): it sets the round's `verdicts_stale` column (migration `Version20261113110000`), and `stale_cause` (`WithdrawalCause`, migration `Version20261215161000`) only when the round was not stale yet, under the round's row lock, because a reviewer's worker may store a verdict on the same row.

So a round marked before that migration keeps the failed check its null cause reads as.

It then dispatches `PublishVerdict` again after every mark, also one already made, so an approval already on the forge is replaced. An unknown round is `RoundNotFound`.

`ReviewRound::standingAt()` then answers `stale` on `head` whatever identity it is asked about, so `VerdictsOfRoundHandler` counts none of the round's verdicts.

`VerdictForTheLoop` checks the mark before any vote, after the replay mark, and publishes `Failure` on the round's head with no comment and the description `Intakt withdrew its review: this head failed a check after its round started (boot or CI).`, for `WithdrawalCause::CiCancelled` `Intakt withdrew its review: the CI run was cancelled and no newer run replaced it.`; a replay round keeps the replay `Error` ([A replay](#a-replay)).

For `WithdrawalCause::TextRewritten` the description is `Intakt withdrew its review: the pull request text changed after this head was reviewed, so the head is reviewed again.`

`PublishVerdictHandler` serializes the publications of one project and change through `ChangePublications`, a lock keyed by both (hashed from a JSON list, so no name can end where another begins) and held from the read of the round's state through the forge write; it is tried without waiting, and a busy change throws `PublicationBusy`, a `RecoverableMessageHandlingException` that Messenger always brings back, so a later publication reads the round only after the holder's write.

Under the lock the handler reads the round, publishes, then reads it again until its stale mark no longer changed during the write, because a mark is made without this lock: a mark that committed while the approval was on the way is withdrawn by the same publication, and the publication the mark queued follows it.

So the last status written for a commit is the one of its latest decided round with that round's stale state, whatever order the writes interleave in. It drops a publication when `ReviewRounds::judgedAfter()` finds a decided round of the same project and change with a higher round number that reviewed the same head commit, because a forge status belongs to a commit and that later round's status is the one the commit stands at.

An approval of a head that needs the owner also gives way to a later round marked stale before it was decided ([Handed to Intakt](handed-to-intakt.md#intakts-review-counts)).

A later decided round of another head does not drop it, so in the order A, B, A the returning A's withdrawal still replaces A's old `success`. The watcher's `SettleHead` sends `MarkVerdictsStale` for the round already started on a head that `BootGate` refuses (the head fails to boot while main boots), on every refusal; `BootGate` boots, and so refuses, only a head whose pull request author is trusted ([Boot step](boot-step.md#in-the-watcher)).

When the forge refuses the withdrawal of a round that ended without a judgment on every delivery, the watcher's pass queues it again ([A verdict step that failed for good](#a-verdict-step-that-failed-for-good), Retrying a lost withdrawal).

Tests: `tests/Core/Review/UseCase/MarkVerdictsStale/MarkVerdictsStaleTest.php` and `tests/Core/Review/UseCase/PublishVerdict/PublishVerdictTest.php` (`persistence` group; a stale round of a replay project keeps the replay `error`, the A, B, A order, a later round of the same head, and the forced order where a later round of the same head is decided, marked stale and withdrawn while the first approval is on the way).

The refusal itself happens in the watcher, before a round of the head opens, or when a head with a round is listed again: the installed `HeadGate` is `BootGate`, so a trusted author's green head that fails to boot while main boots goes back as `head_red` with `cause` `boot_failed` and no round is queued ([Boot step](boot-step.md#in-the-watcher)).

A withdrawal only takes the approval away, so it tells nobody to fix the head. Every head refused that way is therefore handed back to the Maintainer, with or without a round (issue #5418), unless it waits for its [retry](boot-step.md#the-boot-retries): `SettleHead::withdrawAndHandBack()` sends the owed withdrawal and, in a `finally`, calls `ReviewLaneQueue::handBackFailedBoot()` with the redacted reason, before the pending head is forgotten.

A withdrawal Review refuses stays owed and is sent again on the next try, and the hand-back still happens.

One transaction stores the reason on the lane entry, clears its finished mark and parks it for a year, so a failed write leaves the head pending and the next tick hands it back. The round start took the head's entry, so a head without one gets a new parked entry with the reason (issue #5419).

It runs only while the head is still the pending one, so a pull request closed or moved to a newer head during the boot gets no hand-back of the old head. `intakt:lanes:handed-over` lists the head, its full commit and the reason ([Lanes](lanes.md#the-review-lanes-queue)). A push replaces the head, and `intakt:review:retry` [boots the same head again](boot-step.md#a-boot-someone-asks-for).

Two failures of a green head are retried first: a boot without an answer within 30 seconds and with an empty server log once (issue #5401), and an install that ended on a [refused package download](boot-step.md#a-refused-download), one that was cut off included, up to three times (issue #5968). Such a head is withdrawn at once, but boots again after its wait, once a review slot is free.

Only a boot that passes lets a fresh round start. When no retry is left, or a retry ends in anything else, the head is handed back with the reason before the last retry and what that retry said ([The boot retries](boot-step.md#the-boot-retries)).

The old round's own completion publishes its stale `failure`, not its approval, and changes no lane entry. Red CI, cancelled CI and a rewritten text withdraw a round without a hand-back ([Boot step](boot-step.md#in-the-watcher)).

The review lane's admission takes the same lock through `Review/Contract/PublicationHolds::tryToHold()` from its review cycle count until its choice commits, and again from its second count at the round start until that start commits ([The review cycle limit](lanes.md#the-review-cycle-limit)), so a publication meanwhile is refused as `PublicationBusy` too. The red-CI send-back takes it the same way from its `publishedRequests()` read until its row commits ([Sending red CI back](lanes.md#sending-red-ci-back)). Test: `tests/Core/Review/UseCase/PublishVerdict/PublicationHoldTest.php`.

## Red CI before a round

The [size screening](lanes.md#size-screening-of-a-pushed-head) comes before the watcher reads a head's CI, so a head past [the review size limit](#the-review-size-limit) is handed over and not sent back, also when its CI is red.

A head the review lane finds red never reaches a reviewer. After its red mark, a head an open blocker holds ([Holding red heads for an open blocker](lanes.md#holding-red-heads-for-an-open-blocker)) stays queued and `Failed`, with neither a rerun nor a send-back.

For any other head, before `SendBackRedCi` removes it and appends `red_ci_sent_back`, `RetryTransientCi` matches the redacted excerpt of a failed (not cancelled) head against the short list in `Lanes/Domain/TransientCiFailure` (issue #5324): a host that does not resolve, a connection that times out or is reset (not one refused), or an HTTP 5xx status, each on a line naming a registry or the forge as a host, and a runner that shut down or lost the server.

A match on a head with exactly one failed job asks the forge once to rerun the failed jobs of that run, and the head waits like pending CI with its pending time started again. A second failure on the same head, a test or gate finding, anything the list does not name, or a head with no excerpt goes back as red CI at once.

A project whose `rerun_transient_ci` is `false` (another controller owns its reruns) gets no rerun from Intakt, and its red heads go back at once. Details, locking and tests: [Rerunning a transient failure once](lanes.md#rerunning-a-transient-failure-once).

The rework of a red head that passed its own check before the push and lacks current main merges main first, because CI checks the head merged with main. Its prompt says so. A red head that holds current main is reworked without a merge ([Red CI behind main](build-rework.md#red-ci-behind-main)).

A red-CI send-back counts toward the review cycle limit only when the head held main as its CI ran ([Sending red CI back](lanes.md#sending-red-ci-back)).

## Retrying a head

`Review/Contract/ReviewRetries::verdictAt(project, change, head)` answers a `HeadVerdict` for one exact head. `Infrastructure/StoredReviewRetries` asks `ReviewRounds::verdictAt()`, which reads from the database on every call. It selects each round's change address, recorded identity, stale mark and publication as columns, never its diff.

The first published round of exactly that head decides, in the order of `ofEverySpelling()`: every spelling of the address, newest first. So a later round of another head or an unpublished round of the same head hides nothing. The identities of older rounds are not decoded once it is found. A recorded identity without its five parts matches no head. With no such round the head is unpublished; otherwise the round's kept status is the status.

`HeadVerdict::allowsRetry()` is true only for an unpublished head or the status `error`. A publication without a kept status (before migration `Version20261212110000`, or written again by the release before) counts as published and is refused, because it may have been an approval.

`HeadVerdict::leavesAnAskedRetryOpen()` is also true when the deciding round's verdicts were withdrawn (`verdicts_stale`). It serves a retry asked before that withdrawal (issue #6132). The mark alone decides, whatever withdrew the round and whether or not the withdrawal's `failure` is published yet: the mark is never taken back, and the round publishes nothing but the withdrawal after it. A verdict a later round publishes is not withdrawn, so it ends the ask.

The watcher's `intakt:review:retry` asks `allowsRetry()` before it marks the head's round. `StartedRounds` asks `leavesAnAskedRetryOpen()` inside the start, which for an admitted head runs while the change's publications are held ([Retrying a review](forge-contract.md#retrying-a-review)). The command asks it too: before its tick for a request already on the row, and after the tick to say that a verdict stopped the round. Tests: `tests/Core/Review/Infrastructure/StoredReviewRetriesTest.php` (`persistence` group), including that the read selects no stored diff.

## A closed pull request

A pull request merged or closed under its review gets no verdict (#5088, part 1 of #4981). The state is read afresh at two points, because the watcher's listing can be stale by the time either runs.

**Before the diff.** `LocalGitForge`'s `StartReviewAtHeadHandler` asks `Forge/Contract/ClosedPullRequestStop::readOpen()` before `LocalChangeReview::startAt()` fetches the head and reads its diff. That one class reads `Forge/Contract/PullRequestStates::stateOf()` and decides for both entry paths: a state other than `Open` logs `The pull request {change} of {project} is {state}, so its review at {head} stops before its diff is read.` at info and throws `Forge/Contract/PullRequestClosed`. A local branch (state null) starts as before. `HolderReReviews` catches the stop and starts no re-review.

The watcher's `RoundStarts` calls the same `ClosedPullRequestStop::readOpen()` before `StartedRounds::startOnce()` opens its transaction, for a head the lane admitted and without a round yet, because on SQLite that transaction holds the write lock and a GitHub read inside it would keep every other writer waiting. A state other than `Open` logs the same line, dispatches no start and returns: no round is stored and no head failure is counted.

An `Open` read dispatches `StartReviewAtHead::afterAnOpenRead()` (`readOpen` true), and the handler then does not read again; a local branch leaves the read to the handler. A `PullRequestClosed` the handler still throws is caught like `StartRefused`.

**Before the publication.** Inside `VerdictLocks`, `GitHubForge::publishVerdict()` first reads which marked comments are not yet posted, then hands its posts to `VerdictsWhileOpen::postedWhileOpen()`, which reads the pull request through `GitHubCiStartNudges::pullAt()` (`GET /repos/{owner}/{name}/pulls/{number}` without redirects, checked as the CI start read is by `PullRequestAddress::stateIn()`; a hand-over also compares the head in that answer, #5294).

The state is the last read before the first post, so a merge during the read of the comments still stops the verdict; a merge after the state read and before the posts is not caught.

A state other than `Open` logs `The pull request {change} is {state}, so the verdict on {head} is not published.` at info and returns false, so `PublishVerdictHandler` records no publication and moves no label. The check covers every status the forge writes, also an `error` and a withdrawal. A failed read is a `ForgeWriteFailed`, so the worker tries the publication again.

Tests: `StartReviewAtHeadHandlerTest`, which also covers `ClosedPullRequestStop` (a merged and a closed pull request stop before the diff and log why; an open one starts without a log line; a failed read fails before the head is fetched; a start read open by its caller is not read again), `GitHubPullRequestStatesTest` (open, merged and closed read; a local branch reads nothing).

`GitHubForgeVerdictDeliveriesTest` (a merged or closed pull request gets no write and is logged, also one merged while its comments are read; an unknown state fails as a write; for an answer that needs the current head, a moved head gets no write and a missing or malformed head fails as a write) and `EscalateRecurringP1Test`.

`RoundStartsTest`: a merged pull request queues no start and logs why; the open read happens outside the transaction, and the start is not asked to read again; a head waits unread while the proxy image that every panel needs is missing, and starts once it is there; a round refused for its own panel stores nothing, and the image's build is queued after the rollback.

**An empty diff.** `LocalChangeReview::startAt()` reads the change at the pinned head. When `ChangeAddress::pullRequestNumber()` names a pull request and the trimmed patch is empty, it throws the reportable `Forge\Contract\ForgeReadFailed` before `panelFor()` and `keepSnapshotOf()`, so no snapshot or round is stored. The watcher records `head_failed` and backs the head off. A binary or mode-only change is not empty; a local branch keeps its path. Test: `WatchTickOverRecordedGitHubTest::testAnOpenPullRequestWithAnEmptyDiffRecordsAnInputErrorWithoutAReviewFinding`.

Over a temporary repository and scripted GitHub answers on SQLite: `WatchTickOverRecordedGitHubTest::testAPullRequestMergedBeforeTheTickReadsItQueuesNoStartReadsNoDiffAndWritesNoVerdict` (the listing still names it open; the tick's own read stops it) and `testAPullRequestOpenAtItsStartAndMergedBeforeItsPublicationGetsNoVerdictCommentOrStatus` (forced order: open at the start, merged before the publication; the start keeps the watcher's `readOpen`).

## Rework feedback

A send-back carries only what the builder can act on its branch: the judge's act list and the published pull request text ([The builder input](build-rework.md#the-builder-input)).

- **The act list.** `StoredHeadActList` reads the act list of the head's latest judged round, one entry per place and cause across reviewers (`OnePerPlace`). `Review/Domain/BuilderFeedback::actListOf()` keeps the entries with `fixable_by` `developer` and orders them P1, P2, P3, in panel order within a severity.
- **Owner evidence.** A Code reviewer reports a missing Evidence item the task leaves to the owner with a requirement that starts with `Needs the owner:` (`Finding::NEEDS_THE_OWNER`).
- **Owner routing.** `ReviewWithReviewerHandler` applies `Domain/OwnerRouting` on every lane, which keeps the routing of an earlier owner finding, open or closed, on its repeat (also without the marker) and then applies `Domain/OwnerEvidence`, so the stored finding is the owner's with its severity kept. The reviewer prompt asks for such a finding as a P2, because an owner P3 waits on nobody.
- **No send-back for the owner.** `StoredChangeRequests::areAskedOn()` answers no for a round whose act list holds no builder entry and an owner P1 or P2 (`BuilderFeedback::waitsOnlyOnTheOwner()`). `Finding::waitsOnTheOwner()` is the one rule for an owner P1 or P2, used by this check and by `LoopReviewComment::ownerFindings()`.
- **The Needs-you card.** The publication of such a round records open owner findings, so the pull request reads `waiting-on-you` and shows as a Needs-you card. A steered reviewer that marks a real defect this way only moves it to the owner, who still has to approve the head.

Tests: `BuilderFeedbackTest`, `OwnerEvidenceTest`, `OwnerRoutingTest`, `StoredHeadActListTest::testTheActListHoldsOnlyWhatTheBuilderCanActOnWithTheP1First`, `StoredChangeRequestsTest::testARoundAskingOnlyForEvidenceTheOwnerProvidesSendsNothingBack`, `TechnicalWriterLaneTest::testACodeReviewersFindingThatNeedsTheOwnerIsRecordedAsTheOwnersWithItsSeverity` and `PublishVerdictTest::testAFindingThatNeedsTheOwnerRecordsOpenOwnerFindingsSoTheHeadWaitsOnTheOwner`.

## A published verdict

A round records when the forge took its verdict (issue #3899, part 1 of #3879). `PublishVerdictHandler` calls `ReviewRounds::recordPublication()` only after `ForgeWrites::publishVerdict()` returned true for a verdict that is no `HeadStatus::Error`.

An `Error` status is still published but carries no verdict, so it is never recorded: the replay `Error` ([A replay](#a-replay)), the `Error` of a blocked decision or of a round that is not decided (`Intakt could not review this head.`), and the `Error` published in place of a review text that holds a secret (`ReviewTextHoldsSecret`).

That holds when the blocked `Error` comes with a comment, one that names each reviewer's reason (every vote `blocked`, issue #5192) or the [dropped findings](#when-every-finding-is-dropped): neither comment has a verdict block, so the round stays unpublished and its retry applies.

The `Error` of a head handed over at its [cycle limit](lanes.md#the-published-hand-over), for its [size](lanes.md#the-published-size-hand-over) or for a [failed boot](boot-step.md#the-published-boot-hand-over) belongs to no round, so it records nothing either.

The record sets the round's `published_status` column to the `HeadStatus` the forge took (`success`, `failure` or `pending`), its `published_status_at` column to the clock's moment (one microsecond later when the clock reads a whole second, see below), and its `published_at` column to the marker `1970-01-01 00:00:00`, under the round's row lock (`KeptPublication::taken()`; migrations `Version20261125100000` and `Version20261212110000`, all nullable, with no backfill). `ReviewRound::publishedAt()` gives the moment itself.

<a id="published-owner-findings"></a>The same record sets `published_owner_findings_at` to the same moment as `published_status_at`, and `published_owner_findings` (issue #5045, part 1 of #5038; migration `Version20261213100000`, both nullable, with no backfill) to the `Domain\OwnerFindings` case of the published act list. `VerdictForTheLoop::publicationOf()` returns it beside the `PublishedVerdict` as a `LoopPublication`, from `LoopReviewComment::ownerFindings()` over the same merged entries the comment lists.

It is `open` when an entry routed `owner` is a P1 or P2, whatever the verdict, so a split approval that leaves an owner-only P2 open records `success` with `open`. An owner P3 alone, a developer finding and a withdrawal record `none`. An owner ask's `pending` keeps the owner findings of the verdict it replaces.

A later write for the same round, such as a stale mark's withdrawal, sets all five again. Rounds decided before the first migration read as not published. A round published before the second migration has no stored status until its next publication records one; nothing rebuilds it.

<a id="recovered-owner-findings"></a>`bin/console intakt:review:recover-owner-findings` (issue #5046, part 2 of #5038; `UseCase/RecoverOwnerFindings/OwnerFindingsRecovery`) fills both owner-findings columns of each round published before `Version20261213100000`: a status that counts and both columns null (`ReviewRound::publishedBeforeOwnerFindingsWereKept()`). The value comes from `VerdictForTheLoop::recoveredOwnerFindingsOf()`: the round's `JudgeDone` event and the merged act list `StoredFindings::actListOf()` builds from it, by the same `LoopReviewComment::ownerFindings()` rule. A replay, a round that is not judged and a blocked decision recover `none`.

Not in the migration, because the rule needs the ledger and the act list services. The command writes `published_owner_findings_at` as the round's `published_status_at` (`KeptPublication::withOwnerFindings()`; a status time in whole seconds, which is all the release before writes, gets one microsecond added to both columns, see below), under the round's row lock, which the publication's record takes too.

Each round is recovered while the command holds the change's publication lock (`ChangePublications::whileHeld()`), which a publication of any round of the change holds through its record. The round's row lock alone would let another round of the head publish between the check for a later publication (`ReviewRounds::recordRecoveredPublication()`) and the recovered `owner_findings_published` line, which would then come last.

The lock is not waited for: a change whose publication is on the way stops the run with `PublicationBusy` (`Another verdict of <change> is being published.`). Rounds recovered before it stay committed, so running the command again finishes the rest. For a round of the same change spelled the old way, the later rounds checked include the canonical sequence's on the same head (`ReviewRounds::laterRoundsOnItsHead()`), as `laterOnItsHead()` counts them.

The same command then writes the missing `owner_findings_published` line (`OwnerFindingsRecovery::listUnlisted()`): a release before that line existed stored open owner findings in the columns only, and the watcher awaits no approval of a round without its line.

It takes each round whose kept owner findings are `open` (`ReviewRounds::idsPublishedWithOpenOwnerFindings()`) and has no line naming its id (`RoundLedger::listsOwnerFindingsOf()`), under the same publication lock and then the round's row lock (`ReviewRounds::listUnlistedOwnerFindings()`), and skips it when a later round of its head was published. It prints how many lines it wrote.

It writes only while the row still has both columns null, so a withdrawal recorded since keeps its `none`. It prints how many rounds it filled; a second run fills none. A round published before `Version20261212110000` has no status that counts, so it has nothing to fill.

<a id="owner-findings-published"></a>Both writes also append an `owner_findings_published` ledger line (issue #5040; `RoundLedger::ownerFindingsPublished()`, payload `OwnerFindingsPublished`: round, project, change as stored, head and `findings` `open` or `none`) in the same transaction, under the round's row lock, but only when the stored owner findings change.

So a publication taken again with the same value (a Messenger retry, an owner ask's `pending` over its approval) writes no line, and a round whose head cannot be read writes none.

A recovery writes no line once a later round of the same change on the same head has been published (`ReviewRounds::recoverOwnerFindings()`), because the watcher takes the head's newest line as the one in force and an older round's line would replace the newer round's findings; the later round's own line, or its own recovery, stands for the head.

Without the line a round's owner findings wait for nobody ([Owner approvals](#owner-approvals)). A round whose open owner findings the recovery stored before this line existed has none until its next publication changes them.

<a id="owner-approvals"></a>**Owner approvals and send-backs** (issues #5040 and #6023). The owner decides about a head, not about one review of it. `OwnerApprovedHeads::recordFor()` (`Watcher/UseCase/WatchPullRequests`) runs in the status pass of every watcher tick, for every open pull request, reviewed or not ([Forge contract](forge-contract.md#the-status-pass-of-each-watcher-tick)). It asks `OwnerApprovals::newestDecisionOn()` for the owner's newest decision on the listed head ([which words count](forge-contract.md#owner-decisions-are-read-per-head)).

It then tries `PublicationHolds::tryToHold()` without waiting, the lock every publication of the change holds through its record. Under it, it compares the decision with the head's recorded one (`WatchedHeads::ownerDecisionOn()`) and appends a line only when the new one overrides it. So overlapping passes write one line, an older forge read that ends late replaces nothing, and a busy lock leaves the decision to the next pass.

`WatcherLedger::ownerDecided()` writes `owner_approved_head` (project, change, head, `decided_at`, and `review`, GitHub's id, when a review gave it) or `owner_sent_back_head` (the same and `note`, the owner's text, redacted). `decided_at` is the forge's time. The note is untrusted text, so a reader that hands it to a model must fence it, as the [builder prompt](builder-prompt.md) does ([Prompt assembly](prompt-assembly.md)).

The head's newest such line that is not void stands. An approval given before CI or any review stands through every later round of the same head. Another head has it only for the same owner decision (below). A decision once recorded stays, with its note, when its comment is edited or deleted, except an approval on an earlier head (below); a later one replaces it.

A review of the owner dismissed on GitHub voids approvals ([which ones](forge-contract.md#owner-decisions-are-read-per-head)). The watcher records that first, under the same lock, as `owner_approvals_voided` (`voided_until`), once per later time and also when no approval is recorded. From then on no approval up to that time stands or is recorded, so an older forge read that still carries one changes nothing.

Heads that show the same owner decision share its answer, so a void on one of them, or on a head Intakt never read, also ends every approval of that decision up to that time on the others; an approval given later counts.

Across a [clean merge of main](handed-to-intakt.md#intakts-review-counts) an approval goes one way only, from the approved head to the merge. A send-back or a void goes both ways.

<a id="answers-on-earlier-heads"></a>**Answers on earlier heads** (issue #6294). After the question step, `OwnerApprovedHeads::recordEarlierFor()` reads the other heads that ever showed a decision of the listed head the owner was asked about (`WatchedHeads::otherHeadsSharingItsDecisions()`). It records each answer on the head it was given on, under the same lock and rules, so the listed head follows in that pass.

For a clean merge of main it also reads every head tied to it by such merges, whatever they show, because a send-back of one of them ends the reviews the others keep. For any head that shows a decision the owner was asked about, it reads the clean merges that show only a part of that decision too.

A dismissed review there voids approvals as above. An approval recorded before the read that GitHub no longer shows, because its comment was deleted or edited, is void too, up to its own time ([how it is told apart](forge-contract.md#owner-decisions-are-read-per-head)). The later head then waits again, with no second request. While the head stays the listed one, a watcher pass does not notice a deleted comment.

Landing does not wait for a pass. For a head whose dependency change the owner decides, `OwnerApprovedHeads::isDependencyChangeApprovedNow()` (`Watcher\Contract\OwnerAnswers`, issue #6295) reads the head itself and the same earlier heads at once, past the read marks, and records by the same rules. It holds the same lock from choosing those heads until it has decided, so a pass with something to record meanwhile leaves it to the next one.

It compares the head's own approval with the forge too, so one deleted there is void ([Merge](merge.md#a-dependency-change-the-owner-decides)).

The pull request counts as [read](forge-contract.md#what-the-watcher-last-read) only after both reads. It stays unread while the listed head's own decisions were never read although the owner was asked something, for example after a failed question step or a busy lock, because nobody then knows which earlier heads share them. `otherHeadsSharingItsDecisions()` answers null then, from the same ledger read as the list, so a reading another pass records meanwhile counts from the next pass.

An approval carries to a later head from the head the question named, and from a head first read after the question. When its own line stands does not matter there, so one recorded before the question carries too, because the owner approved the same decision. Landing counts a carried approval of a dependency change as well. From any other head it counts for that head alone, and a send-back before it still ends the older approvals.

A send-back recorded before an approval that was voided on the same head stands again. A void on another head leaves such a head open, not sent back, because a head listed again and a fresh head read the same. An approval line of an earlier release names no time, so any void takes it too; when the owner's comment still counts, the watcher records it anew.

`WatchedHeads::ownerFindingsOpenAt(project, change, head)` gives the round whose owner findings are open at that head, or null. The newest `owner_findings_published` line decides, so a later round or a withdrawal replaces the round before. A standing approval settles them all, also those published later; a send-back or a voided approval leaves them open.

Lines of earlier releases name a `round` and have no `decided_at`. They still settle that round's findings and ask, and decide nothing about the head. The shared status reads all these lines at the listed head, so the label and the board stop waiting on you once a decision is recorded or a replacement head is listed, and wait again when the approval is voided ([Dashboard](dashboard.md#owner-findings-in-the-shared-status)).

A send-back of a task's head makes it a sent-back rework, with the note fenced for the Developer ([Rework](build-rework.md#the-owners-send-back), issue #6024); one of the Maintainer's own pull request is recorded, and `intakt:maintainer:sent-back` prints it with the note fenced (issue #6025). Landing [refuses a sent-back head](merge.md#a-head-the-owner-sent-back) (issue #6098). A head that waited on the owner reads as in review while its send-back stands. A head without open owner findings or an owner ask keeps its status.

Tests: `OwnerApprovedHeadsOnSqliteTest`, on SQLite with a forge reader that forces each order: an early approval through later rounds, approval, send-back and approval in turn, an older read that ends after a newer decision, two overlapping passes, a held lock, a redacted note, a voided approval (also one an older read still carries), and an earlier release's line. `OwnerDecisionsRecordedOverGitHubTest` drives recorded GitHub answers to these lines.

They also cover a publication taken again, a withdrawal, another head and project, a recovered round, and an older round recovered after a newer round of its head was published (with no owner findings, and open after the owner's approval), which changes neither. `OwnerDecisionReadsTest` covers when a head is read again.

`EarlierOwnerAnswersInAPassTest` runs whole status passes over a rework: a question step that fails or ends early and then succeeds, a failed read of an earlier head beside the label, a busy lock, an approval another pass records while the forge answers, and an older read that ends after a withdrawal.

`WatchPullRequestsHandlerTest` runs it in a tick: an approval recorded beside the label, an approval read that fails for one pull request while the next is still approved and both labeled (logged, and rethrown at the end), and a label read that fails while the approval is still recorded and the label's failure is the one the tick reports.

The five columns are the round's `KeptPublication` embeddable. `KeptPublication::status()` gives the stored status only while `published_at` still holds the marker. A rollback keeps the database, and the release before `Version20261212110000` updates only `published_at`, to its clock's time, when it publishes a round again (a withdrawal, say). No worker's clock reads the epoch, so that write always replaces the marker and the status no longer counts, however far apart the workers' clocks are.

`KeptPublication::ownerFindings()` also needs `published_owner_findings_at` to equal `published_status_at` to the microsecond. The release before `Version20261213100000` writes the marker, the status and a new `published_status_at` when it publishes a round again, but not the two owner-findings columns, so after its write the owner findings read as unknown (tests `OwnerFindingsAfterRollbackTest` and `PublishVerdictTest::testOwnerFindingsAnOlderReleasePublishedOverStayUnknown`), and are not recovered, since that write may have withdrawn them.

<a id="status-time-fraction"></a>Its clock may read the very second this release published in (issue #5060). It writes whole seconds, though, and this release never stores a whole second in `published_status_at`: `KeptPublication::taken()` and `withOwnerFindings()` add one microsecond to a moment whose fraction is zero. So even a rewrite in the same second leaves the two columns unequal (tests `OwnerFindingsAfterRollbackTest::testAWithdrawalInTheSameSecondTheReleaseBeforePublishedLeavesTheOwnerFindingsUnknown` and `PublishVerdictTest::testRecoveredOwnerFindingsAnOlderReleasePublishedOverInTheSameSecondStayUnknown`).

`KeptPublication::at()` takes a fraction of exactly one microsecond off again, so `ReviewRound::publishedAt()` reads the clock's moment. A clock that really read one microsecond past a second is read one microsecond early too; no reader tells the two apart.

`published_at` keeps the marker `1970-01-01 00:00:00`, which every release since `Version20261212110000` reads. A row whose two columns hold the same whole second was written by the release before this fix and still reads its owner findings. A same-second rewrite of such a row by the release before `Version20261213100000` cannot be told apart from it, so it reads the owner findings as kept.

Both columns are mapped to the DBAL type `microsecond_datetime_immutable` (`Review/Infrastructure/MicrosecondDateTimeImmutableType`, registered in `config/packages/doctrine.yaml`). It writes a fraction only when there is one, so a whole second is stored as the plain type stores it. Its declaration stays the plain type's, because DBAL reads a stored column back without its fractional digits and `doctrine:schema:validate` compares by declaration.

A schema the ORM's schema tool builds from the mapping (the tests' schema) gets `TIMESTAMP(6) WITHOUT TIME ZONE` on PostgreSQL and `DATETIME(6)` on MySQL and MariaDB as the column definition, which DBAL leaves out of the comparison. The listener `Review/Infrastructure/WidenMicrosecondColumns` sets it on `postGenerateSchema`, by the platform of the entity manager that builds the schema, so a SQLite test manager keeps the plain declaration.

Migration `Version20261214100000` widens the two columns in place on those engines, and does nothing on SQLite, which keeps the text as written. The releases before still write whole seconds into the widened columns, and Doctrine's plain type reads a fraction with its fallback parser, so a rollback keeps working. The way back rounds the fractions away.

Before rounding, the way back sets `published_owner_findings` to null on every row whose `published_owner_findings_at` differs from `published_status_at`, on SQLite too. Rounding could make the two times equal, so stale owner findings would count again. The owner-findings time stays, so the recovery skips the row, which reads as unknown, as after a rollback rewrite (tests in `ReviewRoundPublicationPrecisionMigrationTest`).

That release reads `published_at` only as set or not, so the marker keeps its rounds published.

A round whose `verdicts_stale` is set keeps its stored status and owner findings until the withdrawal is published, because the forge still shows them until then; the withdrawal's publication stores `failure` and `none` in their place. So a published owner ask stays waiting on the owner, and an approval keeps its `success` status with its open owner findings (so it still waits on the owner at the listed head), while the withdrawal is queued or refused (tests `StoredLatestRoundStatusTest` and `PublishVerdictTest::testAPublishedRoundKeepsItsOpenOwnerFindingsUntilTheForgeTakesItsWithdrawal`).

The recovery ignores the stale mark too, so an upgraded round waits the same way (`PublishVerdictTest::testTheRecoveryKeepsTheOpenOwnerFindingsOfAStaleRoundUntilItsWithdrawalIsTaken`). A stale upgraded round whose withdrawal the release before already published also recovers its act list's owner findings: its row cannot tell that withdrawal from a request for changes, so the recovery keeps what may still be open rather than drop it.

The status, the label and the board read the owner findings and the protected-head ask too: while a round's open owner findings wait at the listed head, the shared status is waiting on you, as it is while a parked question waits at that head (see `StoredLatestRoundStatus` below).

It stays null when the forge took only an `Error` status for the round (a replay, a blocked decision, a secret in the review text), when the round's publication is skipped (a `live` project's pull request not handed to Intakt, or a later decided round of the same head), when the forge refuses it (`false`, `ForgeWriteFailed`), when the change is no pull request (`ChangeNotFound`), and while the publication is still queued.

`Review/Contract/LatestRoundStatus::of(project, change)` reads the status of a change from its latest round (issue #4932). `Infrastructure/StoredLatestRoundStatus` asks `ReviewRounds::latestPublicationOf()`, which reads only the id, change (`change_ref`), state, `published_status`, `published_status_at`, `published_at`, `published_owner_findings` and `published_owner_findings_at` columns of the change's rounds, newest first in the order of `ReviewRounds::ofEverySpelling()`, straight from the database, so it sees what other workers committed and never loads a diff. It also reads the project's parked questions ([Dashboard](dashboard.md#parked-questions-in-the-shared-status)). It writes nothing. A change with no round has none (`null`).

`LatestRoundStatus::ofRound(project, change, round)` gives the same status only when `round` is the id of that latest round, and `null` otherwise (also for a value that is no round id), so the dashboard never shows a newer round's status on a card read from an older ledger snapshot. For a decided round:

- `success` (a published approval, which waits for CI or the merge) is `ReviewStatus::Approved`;
- `failure` (a request for changes, or a withdrawn review) is `ReviewStatus::WithBuilder`;
- `pending` (an approved head that needs the owner, asked or not yet, [Handed to Intakt](handed-to-intakt.md)) says nothing alone: the ledger decides, as [below](#the-status-of-a-protected-head).

<a id="the-status-of-a-protected-head"></a>**The status of a protected head (#4921, part 3 of #4889):** for a `pending` round, `StoredLatestRoundStatus` reads `WatchedHeads::protectedAskStateAt()` for the head the newest listing holds. The ask is the first `owner_asked` line of that head (the publisher records one per head). It is found by the pull request address in both spellings, because the ask and the approval escape it differently.

Neither an ask nor a decision on the listed head (a head not ready for the owner yet, a replacement head, or an ask the ledger never took) is `InReview`; an ask the owner has not answered is `WaitingOnYou`.

Once the head's standing decision is an approval, given before or after the ask or without one, it is `Approved`, like any approval, unless a newer send-back is the newest answer on a decision the head shows; once it is a send-back, it is `WithBuilder`. `PublishVerdictHandler` records the ask before it announces the publication and reconciles the label, so both already read it.

A decision without an ask, and a question about a decision the head shows, count only once a review of that head is published as `pending`, so a replacement head never uses the review of the head before.

A later review that ended without a judgment (it failed for good or passed its wait ceiling, `UnjudgedRounds::endedUnjudged()`) no longer keeps an asked or answered head in review. The newest decided round of the listed head then gives the status, open owner findings and red CI included, when it was published as `pending` (`ReviewRounds::judgedPublicationAt()`).

The head stays `InReview` while any later round of the change can still be judged, when it was neither asked about nor answered, and when that round was published as `success` or `failure`, the published withdrawal of the review the owner was asked about included. `ofRound()` still takes the newest round's id.

It also stays `InReview` once a later round without a judgment has a publication of its own. Only a withdrawal gives it one (the head did not boot, for example), and the pull request then shows that `failure`, not the wait. Until the forge takes that withdrawal, the asked round goes on giving the status, also when a still later failed review already wrote its `error`.

For this and the other two reads at the listed head (parked questions and owner findings, below), a listing at the merge of main the change's landing turn recorded counts as the approved head, so the status holds while it lands ([Merge](merge.md#the-landing-step)). Once that turn ends without landing, the merge is a replacement head.

In the next watcher pass, `OwnerApprovedHeads` records the owner's newest decision on the listed head, and on the [earlier heads](#answers-on-earlier-heads), under the publication lock and only then writes the label, so the label and the card move on in that pass without a new head. Red CI and open owner findings still come first.

A parked question comes first of all, before the round's state (issue #5178): when a question `Build\Contract\ParkedQuestions` holds for the project names the pull request and the head the newest listing holds (its `PullRequestHead`, which only a rework run sets), the status is `ReviewStatus::WaitingOnYou`, also for a round not judged yet and over red CI. Clearing the row, or a replacement naming no head or another head, ends the wait ([Dashboard](dashboard.md#parked-questions-in-the-shared-status)).

Open owner findings come before red CI and these three (issue #5128): when one of the change's kept publications left `OwnerFindings::Open` and `WatchedHeads::ownerFindingsOpenAt()` gives a round for the head the newest listing holds (`Watcher/Contract/ListedHeads`), the status is `ReviewStatus::WaitingOnYou`, or `WithBuilder` when the owner sent that head back or `isListedHeadRedSince()` finds red CI of it since that round.

The latest round need not be that round, so a head listed again waits again; the owner's decision on the head or a replacement head ends the wait ([Dashboard](dashboard.md#owner-findings-in-the-shared-status)).

<a id="red-ci-on-the-head"></a>Red CI on the head comes next (issue #4933): without open owner findings at the listed head, a decided round is `ReviewStatus::WithBuilder`, whatever its publication, when `Watcher/Contract/WatchedHeads::isRedSince()` finds red CI.

It reads the pull request's `head_pending`, `head_red` and `round_queued` lines and the round's own `review_started` line in append order (every spelling, compared canonically). It skips a `head_red` with a `cause` (a failed boot, no CI result) and takes the newest of the rest: it must be `head_red` and appended after that `review_started` line.

The ledger keeps a line's time to the second, so only append order tells a red line just before the opening from one just after it. A round without its `review_started` line (the opening writes it in the round's transaction) gets no red CI.

So a newer pending line or queued round, even in the same second, replaces the red one, a failed boot replaces nothing, and a red line from before the round opened does not count, even in the same second.

Without a parked question at the listed head, every other round, whether queued, running, complete, or decided but not yet published, is `ReviewStatus::InReview`, except one that ended without a judgment on [an asked head](#the-status-of-a-protected-head). So is a decided round with `published_at` set but no status that counts: one published before migration `Version20261212110000`, or one the release before published again after a rollback (in a later second or in the same one).

Like an unpublished round, its card is then placed by the judge's call (Done), as before this change, until its next publication records the status. This is a one-time upgrade transition.

`Plugin/Forge/Contract/RoundStatusMirror` reads it for the `status:` label of a pull request (`RoundStatusLabel::of()` maps `InReview`, `WithBuilder` and `Approved` to `status:in-review` and only `WaitingOnYou` to `status:waiting-on-you`), and the dashboard reads the same status to place the pull request's card ([Dashboard](dashboard.md)). Every watcher tick reconciles the label, as do two more callers (issue #3945): `RunReviewRound/MirrorOpenedRoundStatusHandler`, which handles the `RoundOpened` message the opening queues on the Doctrine transport, and `PublishVerdictHandler` after `recordPublication()` once `publishVerdict()` returned true.

`PublishVerdictHandler` also reconciles the label when it leaves out the `error` of a failed later round on a head that still waits for the owner ([Handed to Intakt](handed-to-intakt.md#intakts-review-counts)).

After that record `PublishVerdictHandler` dispatches `Review/Contract/VerdictPublished` with the round's id, once the record's own transaction committed, so the dashboard pushes the board and the project cards with the new status also when the publication follows the judged update ([Dashboard](dashboard.md)). A publication that records nothing (refused, skipped, `Error`) dispatches nothing.

The queued message runs the step only once the outermost transaction committed, also when the watcher opens the round inside its own (`StartedRounds::startOnce()`), and a round that transaction rolls back takes its message with it, so it never leaves a label on a pull request without a round.

Both call the non-throwing `reconcile()`, so a label costs neither the round nor its publication anything, and a publication that commits while a queue writer holds the change's lock leaves its label to the next reconcile, which writes only the stored round's status (see [Forge contract](forge-contract.md#the-status-pass-of-each-watcher-tick)).

Tests: `tests/Core/Review/UseCase/RunReviewRound/RoundOpeningStatusLabelTest.php`: the handled `RoundOpened` adds `status:in-review`; a round opened inside an enclosing transaction writes no label before it commits, and none when it rolls back.

`tests/Core/Review/UseCase/PublishVerdict/PublishVerdictTest.php` (`persistence` group): a published verdict records the clock's time and the status the forge took.

In the same test, a split approval that leaves an owner-only P2 open and an owner P1 record `open` owner findings, an owner P3 the judge kept on the act list (`ActOnEveryFindingStep`) and a developer P1 record `none`, and a stale mark and a refused withdrawal leave `success` with `open` until the accepted withdrawal records `failure` with `none`.

Each of these runs twice from one data provider (`publishedRoundKinds`): once on the row as written, once after a DQL update empties both owner-findings columns of the round, as a round published before `Version20261213100000` holds them, and `OwnerFindingsRecovery::recover()` fills them again. Both read the stored value (`ReviewRound::publishedOwnerFindings()`).

A round the forge never took and one the release before published over are not filled (null), a filled round is not filled again, and a recovery that read a round before its withdrawal was recorded leaves the withdrawal's `none`.

`tests/Core/Review/UseCase/RunReviewRound/OwnerFindingsAfterRollbackTest.php` (`persistence` group): a withdrawal the release before writes over this release's publication leaves the owner findings unknown, also with a status time in the same second; the marker stays `1970-01-01 00:00:00`; owner findings stored in whole seconds by the release before this fix still read back.

In `PublishVerdictTest`, a published approval and a published request for changes keep `status:in-review`, and an owner ask on a protected head moves it to `status:waiting-on-you`.

In the same test, a refused write, a skipped publication, a local branch, a failed status write and the `Error` status of a replay, of a blocked decision and of a review text that holds a secret leave it null, and the replay and blocked rounds read `in-review`.

`tests/Core/Review/Infrastructure/StoredLatestRoundStatusTest.php` (`persistence` group): no round, a queued round, a decided round whose publication has not run, a published approval, request for changes and owner ask, a publication another worker commits after the reader read the round, a new round after a published one, another project, and a status read that selects no diff.

The same test covers parked questions (#5178): one on the listed head waits before the first judged round and over red CI, one of a first build, another head, pull request 70, another project or an unlisted pull request does not, and clearing it, a replacement head or a replacement naming no head or another head ends the wait while a same-head replacement keeps it.

The same test covers a protected ask at the listed head (waiting on you, with the builder once the owner sent the head back and approved once they approve it later, an earlier release's approval that settles only its own round and head, in review for a replacement head or a pending round with no ask, and still waiting while owner findings stay open).

It also covers a later round that stalled on the head: red CI and open owner findings of an asked head, and in review for a head not asked about, a replacement head, a head published as `success` or `failure`, and one whose later round's withdrawal was published. `FinalAskTest` covers the label and the status of an asked and an approved head behind a failed, a stalled and a still open later round.

The same test covers open owner findings at the listed head (issue #5128): waiting on you under an approval or a request for changes, moved on by the owner's approval at the same head, ended by a replacement head listed before any CI line, and back after a relisting even when the head between had a pending line, red CI or an approved round of its own.

It also covers an unlisted pull request, other spellings of the address but not `/pull/70` for `/pull/7` or another project, red CI on the listed head sending it to the builder, and no listing read for a change without open owner findings.

The same test reads a round published before its status was kept as in review, with one query and no write; reads an approval the release before published again as in review, and keeps the status of the next publication; and gives `ofRound()` a status for the latest round only (none for an older round or a value that is no round id).

It also keeps a published owner ask and a published approval after the stale mark, while this release's own withdrawal on a marked round waits for the builder, and reads an approval the release before published again in the same second, or with a clock a second behind, as in review.

For red CI, the same test sends a published approval and a published owner ask to the builder in both reads, and counts a red line from the round's opening second, one naming another spelling, one appended after a pending line, and one followed by a failed boot.

It leaves an approval approved for a red line before the opening (a second before, or in the opening's second), a pending line or queued round appended after the red one in the same second, a failed boot, another pull request or project, and `/pull/70`.

`PublishVerdictTest` also checks that a recorded owner ask announces `VerdictPublished` with its round while its stored status already reads waiting on you, and that a publication the forge is never asked for announces nothing.

It also checks that a change without rounds reads no other pull request's address, a round of `/pull/123` gives no status to `/pull/12`, another spelling of a pull request finds its round, a local branch matches only its exact spelling, and a spelling with a leading NUL byte finds its round; the read is scoped as `ReviewRounds::ofEverySpelling()` is.

`tests/Application/ReviewRoundPublicationMigrationTest.php`: null for a round stored before the migration, a round stored without the column, and the way back. `tests/Application/ReviewRoundPublishedStatusMigrationTest.php` checks the same three for `published_status` and `published_status_at`, and that the release before, publishing a kept round again, replaces the marker in `published_at` and leaves `published_status_at`. On the way back the migration first copies `published_status_at` into `published_at` on every row whose `published_at` holds the marker and whose `published_status_at` is set, so the release before reads the real publication time (`testTheWayBackGivesAKeptPublicationItsRealTimeAgain`).

`tests/Application/ReviewRoundPublicationPrecisionMigrationTest.php` checks the statements of `Version20261214100000` on each platform, both ways, and `tests/Core/Review/Infrastructure/MicrosecondDateTimeImmutableTypeTest.php` tests its type without a database. `tests/Core/Review/Infrastructure/WidenMicrosecondColumnsTest.php` checks the column definition per platform of the building manager, a plain time column left alone, and that a widened column equals the plain time column DBAL reads back from PostgreSQL.

`Review/Contract/ChangeRequests::completedCycles(project, change)` counts the completed review cycles of a change from stored history (issue #4589, part 1 of #4427), next to `areAskedOn()`, which still answers only for the newest published round of one exact head.

`StoredChangeRequests` reads every round of the change in the project through `ReviewRounds::ofEverySpelling()`, on any head and under any spelling of the change address. It counts each round that is decided, has a `published_at` and whose `VerdictForTheLoop` verdict is `Failure` with a comment: the test `areAskedOn()` starts from. A round that waits only on the owner ([Rework feedback](#rework-feedback)) still counts here, although `areAskedOn()` sends it nowhere. So does the round of a head the budget merges while [landing has it](#the-round-budget).

A round that [kept an earlier decision](#a-kept-decision) counts as the round that gave it, through every clean merge in a row. So one decision is one request for changes, whichever of its rounds was published, also when only the merged head's round was.

Since issue #4672 it also reads the change's `red_ci_sent_back` rows ([Sending red CI back](lanes.md#sending-red-ci-back)), read as `RedCiSentBack` through `LedgerPayloads` and matched by `RedCiSentBack::isOf()` (`ChangeAddress::sameChange()`); a row that does not read is skipped. So is a row whose `contained_main` is false: the head did not hold main when its CI ran, so the failure may be main's (#5862).

`Domain\CycleTally` places each send-back after the `requests_before` requests for changes it saw published, never by time, so a publication and send-backs recorded in the same instant keep their order. Each request for changes is one cycle, two counted red-CI send-backs in a row are free and the third is one cycle. Every counted cycle starts a new row, so the allowance of two comes back after it. `publishedRequests()` gives the requests alone.

An open or unpublished round, an approval, the withdrawal of a head that does not boot (no comment), a blocked, replayed or unreviewed round, and a round of another change or project count zero. The review lane's admission reads the count to hand a head over at the configured limit, and reads it again at the round start ([The review cycle limit](lanes.md#the-review-cycle-limit), issues #4590 and #4650); the rework run limit still counts its own runs.

## What the demo prints while it waits

`ReviewChange` reports a `RoundProgress` on its first read of the round and on every poll. `RoundProgress::$waitingOn` (`ReviewerNames`) holds the role names of the reviewers that have not finished, in panel order; `ReviewRound::progress()` fills it.

`intakt:demo` hands `PrintedProgress` to the review. It prints a line only when the text differs from the last one, so a long wait keeps one line per state:

- `Waiting for correctness, security: 0 of 2 Code reviewers finished.`
- `Every Code reviewer finished: the verdict step is next.`

The second line is left out when the round is judged by the poll that first sees every reviewer finished. It also shows when the last reviewer failed, so it can stand before the busy error below. A judged round prints no waiting line, because the report follows.

Tests: `tests/Plugin/LocalGitForge/PrintedProgressTest.php` (each line, no repeat, a role name that looks like a console tag), `DemoReviewCommandTest.php` (the lines before the verdict), `ReviewChangeTest.php` (only unfinished reviewers are named) and the journey `DemoWaitingJourneyTest` ([Journeys](journeys.md)).

## A rate-limited demo reviewer

`ReviewWithReviewerHandler` ends a reviewer of the demo project (`SampleChange::PROJECT`) at once instead of throwing `ReviewerRateLimited`, whose retry waits more than five minutes. `ReviewerLimits` asks whether every provider is limited, reading only `EveryAccountCoolingDown::$isRateLimited` and `ProviderOutage::$isRateLimited`. If so, the reviewer is recorded failed with `DemoProviderBusy::REASON`.

`DemoProviderBusy` lives in `Review/Contract/`, so `intakt:demo` (`DemoReviewCommand`) can read it: when any `ReviewerOutcome::$failure` of the review equals the reason, the command prints its fixed `PROVIDER_BUSY` error in place of the report and exits 1.

`ReviewChange` reads the reason on every poll and stops waiting at the first reviewer that failed with it, without waiting for the queued verdict step. It ends the review `blocked` through `ChangeReview::blockedFor()` with `RoundEnds::NoOutcomeInTime` and the reason `RoundEndReasons::providerBusy()` ("no outcome in time: the provider limited a demo reviewer's calls, so the judging was not waited for").

Tests: `tests/Plugin/LocalGitForge/DemoRateLimitedReviewTest.php` (a scripted 429 through the vendor stack and `ReviewChange` ends the command with exit 1 in under 10 seconds of the mock clock with one provider call, also while the verdict step stays queued).

Otherwise it is blocked with the outage, in the words of the first `EveryAccountCoolingDown`, `EveryProviderOut` or `ProviderFailedTransiently` of the cause chain, or `ReviewerLimits::UNMARKED_OUTAGE` when it holds none, never with `ProviderRateLimited`'s own sentence, which names a limit the cause did not show.

A 429 met during the call reaches the handler marked: when the call leaves `AccountFailoverPlatform` with no account left (`outOfAccounts()`, from `invoke()`, `typed()` and `rejectedWhenRead()`), it asks every account's limit mark as `TierPlatform` does, at the instant before its wait read, and `LimitedStarts::coolingDown()` throws `EveryAccountCoolingDown::rateLimited()` when all carry it. A limit no store saved (`inNoStore()`) is never marked.

Two 429s fail as busy, and so does a single provider's 429 (as sent or when the answer is read) and a limited primary whose substitute is disabled or has a rejected key. Two 503s, a single provider's 503, or a 429 and a 503, block.

A full local account semaphore (`VendorAccountBusy`) and every real project keep the queued retry. A cause without a limit mark errs toward the outage, a known limit: for example a raw `RateLimitExceededException` that `AccountFailoverPlatform` hands on when an account is still startable. Tests: `DemoRateLimitTest`, `DemoScriptedProviderTest` (scripted 429s and 503s through `TierPlatform`, `AccountFailoverPlatform` and the vendor, which `tests/Core/Review/UseCase/RunReviewRound/ScriptedDemoVendor` builds for it and for `DemoRateLimitedReviewTest`).

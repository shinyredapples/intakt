# Pull requests handed to Intakt

While Intakt runs beside the build loop that developed Intakt, Intakt opens its pull requests under its own GitHub App identity and the loop leaves every pull request that identity opened (owner decision 2 of 2026-10-31 in `docs/plan.md`). Plan task T71 (issue #3001, part 1 of #353) makes Intakt recognize those pull requests as handed over to it, so later parts treat them as counted. Part 2 (issue #3002) posts Intakt's review of those pull requests with the round's one-time token and asks the owner for protected heads ([below](#intakts-review-counts)); the merge through Intakt alone, and keeping the loop off them, are planned (part 3 of #353). The weekly report on the loop's own heads ([Weekly report](weekly-report.md)) reads nothing of it and is unchanged.

## What counts as handed over

A pull request counts as handed to Intakt when Intakt's own ledger holds a `change_opened` line for it with `opening` `created`: the line `PushBranch` appends after the GitHub App opened the pull request with `POST /pulls` ([Branch push](branch-push.md)), with the same `project` and the same `change` (the pull request's address, which is also the change id the listing returns).

`ChangeOpening::openOrUpdate()` answers an `OpenedChange` (the `ChangeId` and its `Opening`: `Created`, `Updated` or `UpdatedOwn`), and `PushRecords::open()` writes the `Opening`'s value as `opening`. The GitHub opener answers `Created` for a `POST /pulls` and `UpdatedOwn` (`updated_own`) for a `PATCH` of an open pull request of this App's own bot account, and never `Updated`.

`updated_own` does not say who opened the pull request, because every install of the App shares that bot account: it is a retry after a push that stopped before its record, a later push of the creating install, or a push to a pull request another install of the App opened.

A branch with an open pull request another account opened (the loop's included) is refused with `ForgeWriteFailed` before the push and again before the write ([Branch push](branch-push.md#the-pull-request)), so Intakt neither pushes to such a pull request's branch nor writes to it, and `updated` remains only in lines written before that refusal. The exception is the accepted check-to-push window: one another account opens between the check and `git push` moves with the push, and the second look-up then refuses the write.

A pull request also counts when its `change_opened` lines of the project say neither `created` nor `updated` (no `opening` at all, written before openings were recorded, or `updated_own`) and the forge answers that Intakt's App created it (`Plugin/Forge/Contract/ChangeAuthorship::isCreatedByIntakt(ChangeId)`, below).

And it counts when it has no `change_opened` line of the project at all (a push that stopped after `POST /pulls` and before its record, also when the branch moved since) and the forge answers the same.

The watcher never decides from what a listing reports: title, body, labels and branch are text others can shape. Only GitHub's own `user.login` is read as the author, compared with the App's bot account as GitHub names it (`GET /app`), which no person or other App can take.

`GitHubForge`'s `Infrastructure/GitHubChangeAuthorship` implements `ChangeAuthorship` (the container's only implementation, so its alias): it parses the `ChangeId` with `PullRequestAddress`, reads `GET /repos/{owner}/{repo}/pulls/{n}` through `TrustAnswers::ofInstallation()` with the token of `CheckedInstallationTokens::current()` and answers `true` only when `user.login` is a bot account and `SteeringIdentities::isOwn()` matches it (the slug from `GET /app` with the App's JWT; a person's login asks no `GET /app`). An address that is no GitHub pull request, a refused or unreachable read (a `404` too), an answer without the author's login or with an empty one, a failed token mint, a refused installation check and a failed `GET /app` are `ForgeReadFailed`; a read the installation's rate-limit pause refuses stays `ForgeRateLimited`.

That is `isCreatedByIntakt()`. [`isCreatedByMaintainer()`](forge-contract.md) compares the same author with the configured Maintainer App instead.

The addresses are compared without letter case, because the push builds the address from the configured `github` value (`owner/name`) and the listing takes GitHub's `html_url`, which spells the owner and repository as GitHub does, and GitHub does not tell them apart by case. A repository renamed after the pull request was opened is not followed: its listed address no longer matches.

Not handed over:

- a pull request with no `change_opened` line of the project, such as one the loop opened, when the forge answers that someone other than this App created it. The answer is recorded as a `change_not_handed_to_intakt` line, because the author GitHub sets never changes, so the forge is asked once per pull request and not again; a rate limit stops the author reads of that tick (below);
- a pull request whose `change_opened` lines all say `updated`: an earlier push found an open pull request of the branch that someone else, the loop included, opened, and only updated its text (a push now refuses such a branch instead);
- a pull request whose `change_opened` lines all lack `opening` (written before this rule existed) when the forge answers that someone other than this App created it, the loop included. That answer is recorded as a `change_not_handed_to_intakt` line too, and the forge is not asked again.

  A push of its branch cannot record it as `created`: while it is open, `refuseForeignChange()` refuses the push ([Branch push](branch-push.md#the-pull-request)). A created opening still decides before that line.

  A retry of a push whose only record lacks `opening` also asks the forge again, even for the same head and text (`PushRecords::openedChange()` takes no such record as done), so it records how the forge got there (`created` for a new pull request, `updated_own` for the App's open one), or is refused when the open pull request is another account's.

  A record that says `updated_own` is not taken as done either, so the next push of the same head and text asks the forge, and so checks the author, again;
- a `change_opened` line of another project with the same address, because projects are told apart;
- a pull request that someone else opened at a head Intakt's push only intended (a `change_intended` with no `change_opened`): the forge answers another author.

  When the process stopped after GitHub created the pull request, the next tick asks the forge and recognizes it without another push; a later push also finds it open with this App's bot account as its author, updates it when it targets the change's base (otherwise opens a new one, recorded as `created`) and records `updated_own`, which leaves the hand-over to the forge's author.

  A push whose look-up finds an open pull request of the branch without a `user.login` text, or with an empty one, throws `ForgeWriteFailed` before anything is pushed or written, so nothing is recorded for an author GitHub did not name and the push can be retried.

  A head that moved after the stopped push (someone pushed to the branch) does not matter: the forge is asked for every open pull request without a `change_opened` line, whatever its head.

## Intakt's review counts

`Core/Watcher/Contract/HandedOverChanges::isHandedToIntakt(project, change)` answers from the `change_handed_to_intakt` lines alone, read with `Ledger::readOfKindsMentioning()` and `Watcher/Contract/ChangeMentions` (below) instead of the whole kind (#5270), with the same project and the address compared by `ChangeAddress::sameChange()` without letter case, so a trailing slash, a query or a fragment hides nothing; a line that is not valid JSON is skipped. The Review module reads it through that contract only.

`Review/UseCase/PublishVerdict/PublishVerdictHandler` publishes a decided round when the project is `reviewer-for-loop` or when its change is handed to Intakt, whatever the mode (`Watcher/Contract/PublishedReviews`, the rule the watcher's cancelled status and the status's `overdue_green_heads` use too), so in a `live` project only the handed-over pull requests get a status and a comment; the loop's own heads stay with the weekly report.

The publication is the one [Capability tiers](capability-tiers.md) describes: `VerdictForTheLoop` decides the `PublishedVerdict`, its `ReviewToken` is the round's id, and `GitHubForge::publishVerdict()` ends the comment with `<!-- intakt-verdict: <round id> -->` and posts it once, found again by that marker on a retry. The comment's `json` block is the same as in `reviewer-for-loop` mode, its `reviewers` list with each reviewer's own lane, tier, vote and highest severity included (issue #4807).

**Asking on the first head that shows a decision** (plan task T64). `EarlyOwnerAsks` asks about a protected diff, and about a dependency change the [dependency policy](dependency-policy.md) sends to the owner, on the first pushed head that shows it, whatever CI, the reviews and main say. The watcher pass runs it for every open handed-over head, and the publication of an approved head runs it first.

- **One question per decision,** named by its content (`protected_paths:<digest>` or `dependency_change:<digest>`). A later head that keeps it asks nothing; a head that changes it is asked again. The protected digest covers what the head changes on each protected path against its merge base with main, except the paths on a hard floor; the dependency digest covers the whole Composer change (requirements, locked packages with their `source` and `dist`, and settings).
- **Files on a [hard floor](protected-paths.md#the-hard-floors)** are a decision of their own (`protected_paths:floors:<digest>`, issue #6337), named by the floors, the paths and each path's file entry in the head. An approval of it carries to a rework that keeps all three, whatever else the rework changes; other protected paths and dependencies keep their own questions.
- **What never carries:** a reviewer's class, which belongs to the head it was given on, and the push approval of a held CI change, which names one commit. The merge of a pushed CI change is asked about on its own.
- **One reading per head,** kept in the `owner_decisions_shown` line. A pass that could not post the question goes on from that line and runs neither git nor the dependency policy again.
- **The comment** is marked by the decision, so a retry after a failed record posts no second one, and carries no status. The record then names the head in the posted comment's heading (`PublishedAnswers::headAskedAbout()`), so an answer given on that head before the retry counts.
- **An approval** given on the asked head, or on a head first read after it as keeping the decision, covers the heads that keep it: `WatchedHeads::protectedAskStateAt()` reads it.
- **A send-back** of any head that keeps the decision, also one read before the question, counts over an older approval, so a branch moved back to an approved head waits again. A newer approval that covers the decision lifts it, except on the sent-back head: that one stays so until the owner approves that head.
- **Not asked early:** a dependency bot's head (its line says `author` `dependency_bot`, so the author is asked once), a head the owner already decided, and a head that already has the request at the end.
- **After a later push:** the owner may still answer on the asked head, or on a later one that kept the decision, and may take an approval back there. Each watcher pass reads those heads too (issue #6294, [Review flow](review-flow.md#answers-on-earlier-heads)), so the listed head follows without a second question.
- **After a clean merge of main** (issue #6338) the owner's approval, or a request still open, holds on the merged head too, also when main changed the same protected file. [`CleanMainMerges`](forge-contract.md) proves that the head is git's own merge and nothing else. The reading records the head before as `clean_merge_of`.
- **Only forward along a merge:** an approval counts for a head that shows the digest the owner approved, and for a clean merge made from such a head, also through several in a row (`CleanMerges::digestsOf()`).

  It never goes from a merge back to the head under it, nor to a head that only shares a digest with one of its merges, because the two can change different things. Such a head gets its own question. A send-back or a withdrawal still counts for every head that shares the decision's name (`CleanMerges::nameOf()`).
- **What such a merge adds is asked about:** main can rename a file the head changed into a protected path. The approval or request stays only while the merged head shows no path, floor or dependency finding the head before it did not show (`ShownContent` compares the two readings). Otherwise the owner gets a question about that decision.
- **The owner's newer answer ends a kept approval.** A void that covers it, or a newer send-back that stands, ends it (`DecisionAnswers::endKeptApprovalOn()`): on the merged head, on a merge between the two, on another head that shows one of its decisions, or on another merge of the same change that shows a part of it, also one into a rework.

  The merged head then gets its own question, unless an open request can still be answered. A still newer approval lifts that; one given on a merge lifts that merge's send-back only for heads that show no more than it did.
- **Such an approval does not come back by name:** a later head can show the whole change again after a merge that showed only a part of it was sent back or had its approval withdrawn. The approval of the whole change then does not carry to that head either (`DecisionLines::headsThatEndACarriedApproval()`). After a send-back the owner gets one new request once the head is ready; after a withdrawal the question asked before still stands.
- **The approved head loses it too:** when the branch moves back to that head, the newer answer on its merge still counts (`DecisionAnswers::endApprovalOfTheListed()`), until the owner approves again.
- **Still asked again** (until issue #6346): an approval that settled [owner findings](review-flow.md), and one of a dependency bot's head that shows no decision, do not hold after a clean merge.
- **A name the ledger cannot spell** (redacted, or not UTF-8) can read like another one. The reading marks such a decision `hidden`, and after a clean merge it counts as the same only under the same digest. So the owner is asked again when main changed one of its files, even if no path was added. An older line has no mark, so one that holds `[redacted]` or the character U+FFFD is read the same way.
- **The verdicts stay as well:** `KeptReviews` gives each reviewer of the merged head's round its earlier vote and findings, and the round's `judge_done` line names the round it keeps as `kept_from`. A code reviewer is still called where the head touches protected paths, and only its class counts. When that call ends without an answer, the vote stays and the class is missing.
- **A full review anyway:** after a changed task, check command or panel, when two reviewers of the round share a role name, and when the earlier head is [not settled](review-flow.md#a-kept-decision).
- **At landing:** an approval that covers the head's dependency change lets it land without another request, checked against the owner's newest answer on the forge ([Merge](merge.md#a-dependency-change-the-owner-decides), issue #6295). A protected head does not land yet.

**The request at the end.** For a head no question covers (a dependency bot's, or one Intakt could not read), the owner is asked once per head, and only when nothing but that approval is missing. `OwnerAsk::$step` says where an approved head stands:

- `deferred`: not ready yet. The review comment goes out with a `pending` status, `Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.` There is no request and no ledger line.
- `outvoted`: the quorum approves, but a reviewer asks for changes, in this round or in a later one that ended without a judgment, so the owner is not asked. A later round of the head without that objection, or a new head, goes on. The description is `Intakt approves this head, but a reviewer asks for changes, so the owner is not asked about it.`

  The counted votes decide this, so a judged round that approves on a [split vote](review-flow.md), possible from the second reviewed head on, is not `outvoted`: `CountedVotes::withSplitApproval()` counts the reviewer that asked for changes as approving, and the owner is asked.
- `queued`: ready, but [the owner's places are taken](#the-owners-places). There is no request and no label for the owner, and the description is `Intakt approves this head; the owner is asked about it once fewer heads wait for an answer.`
- `asking`: ready now and holding a place, so this publication carries the request. It is posted only while the pull request still stands at this head (`PublishedVerdict::onlyWhileCurrent()`). For a head replaced since the forge reads nothing is written, the review comment and the ledger line included, because the new head gets its own review.
- `asked`: the ledger holds the head's request, also when the owner's approval was withdrawn since. No second request is posted.
- `questioned`: every decision the head shows has its question, and the owner has not approved them all. No request is posted, unless the owner sent back an earlier head with the same decision after its question: that answer covers no later head, so the rework gets the one request at the end (`WatchedHeads::isSentBackSinceTheQuestion()`).
- `answered`: the owner decided on the head, or on the decisions it shows, before any request, so none is posted. An early approval withdrawn before any request makes the head `questioned` when its decisions were asked about, else `asking` once it is ready.
- `withdrawn`: a later round of the head is marked stale, so this approval publishes nothing.

`FinalAskReadiness::stepOf()` decides readiness. No later round of the head holds the request (read again after the forge answered, so a review that started meanwhile does), CI on exactly this head succeeded, and `HeadConflicts::mergesIntoMain()` says that the open pull request stands at this head, goes into the default branch and merges. An answer the forge does not give counts as not ready.

`LaterRounds::holdOn()` reads the later rounds. One holds the request only while it can still be judged. One whose judging is recorded as failed (`FailedVerdictSteps::isRecorded()`), or that is past its wait ceiling (`RoundStalls::pastItsWaitCeiling()`), has ended (`DecideRound/UnjudgedRounds::endedUnjudged()`). It holds nothing, unless one of its reviewers asked for changes: then the head is `outvoted`.

A later review that was withdrawn ends the wait, and Intakt asks only after a new review of the head approves it. `LaterRounds::endTheWaitOf()` counts a later round of the head from its stale mark on, in any state and before its withdrawal is published. This comes before every other step, a recorded request included, and is read again after the forge's answers, because the mark is set without the publication lock.

The earlier approval then writes no request, status or review comment, and is not looked at again (`ReviewRounds::lookNoMore()`). Its own withdrawal is still written once it is marked stale itself. A head that needs no owner is published as before.

So only the later round's withdrawal corrects the `pending` status. When the forge refused it and that round ended unjudged, the watcher's pass queues it again ([Review flow](review-flow.md#a-verdict-step-that-failed-for-good), Retrying a lost withdrawal).

A later round that ended unjudged can also fail after the request. Its `error`, `Intakt could not review this head.`, is then not written, because it would replace the waiting status for good (`OwnerAsks::outlastFailureOf()`, read under the change's publication lock). Only the label is reconciled. With a reviewer that asked for changes the `error` is written, and so is the withdrawal of a round marked stale.

This holds only while the wait stands (`LaterRounds::leavesTheWaitStanding()`). The newest published round of the head is `pending` and not marked stale (`HeadVerdict::stillWaitsForTheOwner()`), and no round of the head after it is marked stale, whether or not its withdrawal is published. So a withdrawal GitHub refuses does not hide the `error` of the next failed review; once sent again, its `failure` replaces that `error`. A mark from before a newer published approval does not count.

The `owner_asked` line outlives a withdrawal, so it does not decide alone. After a withdrawal the `error` is written, because the status would otherwise go on promising a review that already failed.

The label and the card also keep the wait after such a failure ([Review flow](review-flow.md#the-status-of-a-protected-head)). For them a withdrawal ends it only once it is published, so while GitHub refuses it they go on saying that the head waits for the owner.

The owner's answer is read from the ledger again after the forge answered, so one given during those reads makes the head `answered` and nothing is posted. No lock covers the time from these last looks to the post. A review or an answer that starts in it counts like one that comes after the request, and leaves at most one request that was not needed.

The quorum must be met and no reviewer may ask for changes (`LoopPublication::$isOutvoted`). A reviewer without a verdict is no objection and no approval: where the quorum is met without it, the owner is asked; where it is not, and no reviewer asks for changes, the head gets an `error` status and no request. No timer approves anything.

A `deferred`, `outvoted`, `queued`, `questioned` or `answered` head is looked at again every five minutes by [the publication's retry](review-flow.md). It writes the status only when GitHub shows another description, so an early answer, or its withdrawal, is shown at the next look. The look that finds the head `asking` or `asked` is the last one (`ReviewRounds::lookNoMore()`). The wait is these ledger lines and the round's row alone, so it holds no build slot.

<a id="the-owners-places"></a>**The owner's places** (issue #6090). At most `intakt.review.owner_wait_cap` heads (`config/services.yaml`, 3 by default, at least 1) wait for the owner's merge approval at once, over every project. `LimitOwnerWaits/OwnerPlaces::take()` runs last, right before the request, and answers whether this head may ask.

`HeadsBeforeTheOwner` counts from Intakt's own records, without a forge read: a listed head with an unanswered request, no red or running CI, an approving review and no review running. A request a verdict raised counts from the moment its head meets all of that.

A rerun can go straight from red to green without a pending line or another round. When the newest CI line after the request is red, the head counts again once the watcher reads that same commit green on the listed pull request. A pending line holds the head back while the watcher still owes the CI read.

A question about a decision never counts. Neither does a head the owner answered, one no longer listed, or one whose builder parked a question. A request on a head without any stored round counts, because nobody can classify it.

A ready head past the cap joins the queue. The order is the task's priority (`OwnerQueueTasks::priorityOf()`, `normal` without a task), then age. The age is the head's first line in the queue and survives a moment of unready CI; a new head starts anew. A queued head is asked at its own next look, so a freed place waits up to five minutes for the head whose turn it is.

Before taking the lock, each look reads one listing per project with tasks to check. It uses that listing for task closures and priorities of requests still waiting to ask. A task raised or lowered while its head is queued therefore counts at once, whichever head looks first. When a priority cannot be read, the one the head was queued with stands.

A head that will never come to ask (closed, replaced, withdrawn, or of a project Intakt no longer watches) holds nobody back.

The count and the reservation run under one lock of the install, tried without waiting. A publication that finds it held is brought back by Messenger. The place is reserved before the forge is written to.

Under the lock, `take()` first reads the queue anew. A request that got its place from another worker meanwhile keeps that one place. When another commit of the same pull request or issue joined meanwhile, or the request itself left the queue or gave its place back, `take()` writes nothing and throws `OwnerPlaceNotDecided`, so the caller tries again.

The request's own ledger line is written without that lock. The count therefore reads the reserved places before the requests. A request recorded in between counts its head twice until the next look, and never leaves it out.

A request the forge refused gives the place back. When the answer was lost, Intakt looks for the request on the pull request first, and keeps the place while the forge cannot say.

The ledger tells it all: `owner_wait_queued`, `owner_place_taken`, `owner_place_returned` and `owner_wait_ended` ([Ledger](ledger.md)). Held pushes use the same queue when they ask through `HeldPushPlaces`.

<a id="builds-at-the-cap"></a>**Builds at the cap** (issue #6323). `BuildsBeforeTheOwner` tells the build lane, through `Review/Contract/OwnerCapOnBuilds`, whether a task's fresh build must wait. It waits while no place is free, counting the queued requests that still come to ask but never the task's own held push, and only when the task's newest record needs the owner: a pull request of the task that showed a decision or was asked about, or a held push that waits or is queued.

A later head that shows no decision, or an answered push, clears it. The build lane passes the task over and sends one notice per commit that showed the need. A rework of an open pull request is never asked about. The check reserves no place. Tests: `BuildsBeforeTheOwnerOnSqliteTest`, `FillBuildSlotOwnerCapTest`.

A queued head goes first: the place that frees is that head's, and the build starts once another one is left. `FinalAskOnMigratedInstallTest` (issue #6335) shows this on a migrated install, with the watcher, the publisher and the build lane on one ledger: `testADeferredBuildStartsOnceAPlaceIsLeftAfterTheQueuedHeadTookTheFirstOne`, `testABuildKnownToNeedTheOwnerWaitsAtTheCapWithOneNoticeAndLetsOtherWorkStart` and `testATasksOwnReworkStartsAtTheCapWithoutANotice`.

**Held pushes in the count** (issue #6321). `PushesBeforeTheOwner` adds the held CI changes that wait for the owner's [push approval](workflow-risk-scan.md#the-wait-of-a-held-push). It counts them from `Review/Contract/HeldPushWaits`, one per project and issue, without a forge read.

A push of a project Intakt no longer watches does not count, and neither does one whose task is parked on a question. Every other outstanding one counts.

`OwnerPlaces::take()` first ends the wait of each push whose task ended (`PushesBeforeTheOwner::endThoseOfEndedTasks()`, a `push_approval_ended` line). It asks `OwnerQueueTasks::hasEnded()`: the task was closed or failed for good. This can read the forge, so it runs before the lock. While the listing comes back short, the push keeps its place. The check of a build that needs the owner ends these waits too.

`PushGate` still asks about a push without a place, so it can lift the number of waits above the cap; no merge request then goes out until enough places are free.

**Held pushes in the queue** (issue #6322, part 1). `OwnerPlaces::take()` also takes a `HeldPush`, in the same order and under the same lock as a head. `Review/Contract/HeldPushPlaces` is its door for the forge, which does not call it yet.

A push that gets the place is recorded as `push_approval_asked` under the lock, and that one line reserves the place and counts the wait. A queued push gets an `owner_wait_queued` line, and an `owner_wait_ended` line when it leaves without a request; both name its `issue` instead of a `change`. A revised commit gives the place of the earlier one back and joins the queue anew.

A queued push holds nobody back when its task is parked on a question or its project is no longer watched. Once its task ended, the next `take()`, or the next check of a build that needs the owner, takes it out of the queue.

A handed-over head without protected paths needs the owner when a dependency bot opened its pull request (`ChangeAuthorship::isCreatedByDependencyBot()`, on GitHub the account `dependabot[bot]`). Its request says so and its line's `cause` is `dependency_bot`. Handing such pull requests to Intakt is not built yet (T97). A head whose dependency change waits for the owner or was not read needs the owner too (`dependency_change`).

`OwnerAsks::askFor(round, verdict)` returns an `OwnerAsk` only for a verdict with status `success` (Intakt approves) of a handed-over change that needs the owner: it asks `Git/Contract/ProtectedHeads::of(project, head)` ([Protected paths](protected-paths.md)), and an unreadable answer counts as protected. A `changes` or `error` verdict, a change not handed over, and a head that needs no owner ask nothing.

The `OwnerAsk` holds the `ProtectedChanges`, the cause, the step and a new `PublishedVerdict` for the same head and token. Its status is `HeadStatus::Pending`, never `success`, and its review comment is unchanged. The ask is in `PublishedVerdict::$ownerAsks`, a `CommentBodies` of parts in posting order, empty unless the step is `asking`.

An `asking`, `asked` or `questioned` head's description is `Intakt approves this head; it touches protected paths and waits for the owner.`, `Intakt approves this head; a dependency bot opened it, so it waits for the owner.`, or `Intakt approves this head; its dependency change waits for the owner.` An `answered` head's is `Intakt approves this head; it needs the owner, who has already answered.`

`OwnerAskText` writes the parts. The first is `**Waiting for the owner** (head <full head>)` and the line `This head touches protected paths, so it merges only once the owner has approved this head.`, for a bot's head `A dependency bot opened this pull request, so it merges only once the owner has approved this head.`

A question lists its protected paths or the policy's findings. One about a hard floor says so and lists `Floor paths:`, each with its floors in words, such as `approval system floor: <code>gates/rule</code>`. A request names the floors of its paths the same way.

Each path keeps its own floors when its name is redacted, because the `floors` of the ledger's decision hold path and floors together, and a request looks them up by the unredacted name. Two names that read alike as `[redacted]` therefore never share a floor. Tests: `OwnerAskTextTest`, `EarlyOwnerAsksTest`.

The request at the end names both when the head shows both, and says when the dependency change was not read, because one approval of the head answers everything.

`DecisionReadings` leaves unread, and asks nothing about, a head whose newest main the mirror lacks, a head with a tag lookup that failed, and landing's own merge of main during its turn. The watcher reads the first two again after ten minutes (`UnreadHeads`), because one reading can take 30 seconds of lookups. The publication of an approved head does not wait.

A send-back of a head Intakt never read stops every older approval from carrying, because nobody knows what that head showed.

Then follow `Intakt could not read which paths this head changes, so it counts as protected.` for an unreadable answer (git's reason is not posted, as it may name folders of the host) and `Protected paths:` with `- <code>path</code>` for every path.

A part holds at most 60000 bytes (below GitHub's 65536 characters per comment, with room for the marker); the paths that do not fit go on in further parts headed `**Waiting for the owner** (head <full head>), continued`, and a part ends only after a path.

Each path has control characters and backslashes spelled out (`addcslashes`), invalid UTF-8 replaced (`mb_scrub`), then every character of ``&<>"'`\*_#[]~|!()`` written as a numeric entity, so a file name cannot add a line, open a hidden comment, end the code span or turn into markdown (GitHub renders markdown inside `<code>`).

Since #4609, the open P2 section of a split approval (`PublishedVerdict::$openFindings`) stays unchanged on a protected head too, like the review comment.

`GitHubForge::publishVerdict()` posts the review comment (marker `<!-- intakt-verdict: <round id> -->`), then each part of the ask as a comment of its own ending with `<!-- intakt-owner-ask: <head> part <n> -->`, each posted only when no comment of this App ends with its marker, and then the status. A question's parts end with `<!-- intakt-owner-decision: <decision> part <n> -->` instead, so one decision is posted once whatever the head.

For [a request a verdict raised](#a-request-a-verdict-raises) the marker names that verdict too, which no search for a posted part compares.

The marker names the head, not the round or the text. So a later round, or a retry that reads other protected paths, finds a request whose ledger line failed and does not ask again. The posted comments then stay, only missing further parts are added, and the ledger line records the paths of the try that wrote it. The owner approves the whole head, so neither list limits what the approval covers.

Earlier releases wrote the round into the marker instead (`<round> part <n>`, later `<round> <digest> part <n>`). A comment of this App with such a marker counts as that part when its first line is the request's heading for this head (`OwnerAskMarker::marks()`). So a request an earlier release posted but could not record is only recorded after an upgrade, not posted again. Tests: `OwnerAskMarkerTest`, `FinalAskTest`.

The secret scan covers the parts too, in two forms (`GitHubForge::scannedFormsOf()`): as written, and without the `<code>` tags and with entities decoded, because the escaped file name inside `<code>` would hide a key from gitleaks's rules. No other tag is taken out, so a key in angle brackets is scanned too.

A hit is `ReviewTextHoldsSecret`: that publication posts no comment, and the handler publishes only the `error` status (`VerdictForTheLoop::unpublishable()`). [A request a verdict raises](#a-request-a-verdict-raises) lists its paths redacted, and is posted again without the reviewer's reason instead.

A question about a decision is posted before the review comment. `DecisionReadings` passes its file names and findings through the `Redactor` before the ledger keeps them, so a credential Intakt holds or a known key shape reads `[redacted]` in both, and the review comment follows. A secret only the scan knows ends the publication there, with the `error` and neither comment. The rest of this section is about a head without such a question.

The parts exist only once the head is `asking`, so a head that was `deferred` or `outvoted` first already shows its review comment and its `pending` status. Both stay on the pull request, and the `error` follows. The name itself is never posted.

While the head stays ready, later looks end the same way and write the `error` only when GitHub does not show it. A head that stops being ready shows the `pending` text again until it is ready. Test: `FinalAskTest::testAProtectedFileNameThatHoldsASecretEndsADeferredHeadInOneErrorAndNoRequest`.

A retry whose review comment is already on the pull request still posts an ask the earlier try did not carry (its protected answer changed in between) and a part an earlier try did not reach. When the protected paths read differently between the tries, the posted parts stay and the `owner_asked` line records the paths of the try that wrote it. `ForgeWrites::publishVerdict()` returns whether the forge wrote: `false` when no GitHub App is configured.

It also returns `false`, with nothing written, when the pull request is merged or closed by the time of the publication ([A closed pull request](review-flow.md#a-closed-pull-request)), so no `owner_asked` line is appended either.

`PublishVerdictHandler` publishes the ask's verdict in place of the round's, and only after a forge write that returned `true` calls `OwnerAsks::record()` for the step `asking`, which appends one `owner_asked` line (`project`, `change`, `head`, `round`, `paths`, `unreadable`, `cause`). A head whose line `WatchedHeads::protectedAskAt()` already finds, by project, head and change in any spelling, is `asked` and gets no second one.

The read and the append run under the change's publication lock (`ChangePublications`, keyed by the project and the change's canonical address without letter case, `strtolower(ChangeAddress::canonical($change))`), which every publication of the change holds. So a retried publication or a second round of the same head, also one naming the pull request in another letter case or with an old fragment, query or trailing slash, records no second line.

The line is appended right after the forge took the verdict, before the publication is announced and its label reconciled, because the status of the head reads it: while the owner has not answered the label is `status:waiting-on-you` and the card is in Waiting on you, and the watcher pass that reads the owner's approval of the head records `owner_approved_head` and moves both on (see [Review flow](review-flow.md#the-status-of-a-protected-head)); the merge itself stays part 3 of #353.

A line the ledger refuses throws `OwnerAskNotRecorded` after the forge write, so Messenger's retry posts only the status again (the comments are found by their markers) and appends the line. Without a GitHub App the forge writes nothing, as for any publication, and no line is recorded. The ask approves nothing: the watcher reads the owner's approval as above, and only the merge is part 3.

The line's `cause` is `protected_paths`, `dependency_bot` or `dependency_change`, see [Outcome causes](outcome-causes.md).

**A round decided before the hand-over.** A round decided while its pull request was not yet recorded as handed over is acknowledged without a publication. So when `ChangesHandedToIntakt` appends a `change_handed_to_intakt` line, it also appends a `hand_over_publication_queued` line (project, change, head) and dispatches `Review/Contract/PublishHandedOverChange(project, change, head)` on the command bus, the head the forge listed.

It does the same, once, for a listed pull request that already has a `change_handed_to_intakt` line but no `hand_over_publication_queued` line of its project (both compared without letter case). So a pull request recognized before publications were queued, whose head was decided then and published nothing, gets that head published after an upgrade.

The message is routed to the `async` transport (`config/packages/messenger.yaml`), so it is stored in the tick's transaction and a worker handles it only after the hand-over line committed. `PublishHandedOverChangeHandler` then queues `PublishVerdict` for the latest decided round of that head (`ReviewRounds::latestJudgedAt()`), which then publishes it as above; a change without a decided round of that head queues nothing.

That lookup takes the change in its canonical form, `Contract\ChangeAddress::canonical()`, under which every round of a pull request is stored and numbered in one sequence whatever letter case the forge lists. Of its decided rounds at that head it takes the highest round number, never the newest id, so it is the round `ReviewRounds::judgedAfter()` does not drop as superseded even when the clock went back between two rounds.

Only when no round of that sequence decided the head is a round an older install left under another spelling, which migration `Version20261122100000` kept apart, looked up among the decided rounds stored under another address whose `ChangeAddress::canonical()` is the listed change's (so an alias with a suffix is found and a local branch differing only in letter case is not), the highest number deciding and never an id.

`judgedAfter()` treats such an old-spelling round as superseded by any decided round of the canonical sequence at the same head, so a verdict queued from the old round is not published over a canonical one (`HandedOverRoundLookupTest`).

A verdict step that commits after the worker's lookup checks the hand-over after the line committed, so it publishes itself, and a later head's verdict step does the same.

Rounds opened now store the pull request's address in its canonical lowercase form (`StoredFindings::openRound()`, see [One address per pull request](review-flow.md#one-address-per-pull-request)), so the rounds and the hand-over name one pull request alike and its rounds are one sequence whatever letter case named them. Migration `Version20261122100000` moved the rounds stored before under one spelling to that form.

Known limit: when two old spellings that the migration kept apart both decided a head and no round of the canonical sequence did, the highest round number decides between sequences whose numbers do not compare, so the lookup can pick the round of either spelling.

Tests: `PublishVerdictTest` (group `persistence`: a handed-over pull request in a `live` project published with the round's marker, another letter case, a hand-over line of another project that publishes nothing, a protected head with its ask comment, `pending` status and `owner_asked` line, an unreadable head asked without git's reason, an escaped path, a path that is not UTF-8, every one of 51 paths, 2000 paths in four parts, a part filled to its last byte and one byte past it).

`PublishVerdictTest` also covers a retried publication and a second round of the same head with one line, a round in another letter case with one line, a lock held in another letter case, a retry that finds the head protected after the review comment was posted, an ask the forge did not publish and no line, a protected head with changes, a protected head of the loop's own pull request, and a refused line.

It also covers a head decided before the hand-over published once recognized, an unchanged head handed over before publications were queued published on the next tick, the lookup left to a worker, no round, only the round of the listed head also when another spelling numbers its rounds higher, a listed head not yet decided, a protected file name holding a secret, and a retry whose protected paths changed.

`FinalAskTest` (group `persistence`) covers when the owner is asked: each missing readiness condition, the look every five minutes, one request over later rounds and a refused line, an approval withdrawn after and before the request, an early answer, a review that starts during the forge reads, an outvoted and a missing reviewer, a split approval, a dependency bot's head and an ordinary head. It also covers a review that fails after a withdrawal GitHub refused.

It also covers a later review that failed (before or after the request, or after the asked review was withdrawn), stalled, was withdrawn or ended with an objection, with the status each leaves, a head replaced right after the forge reads, a secret in a protected file name of a deferred head, and the build slot that the head's task held and the wait leaves free. `FinalAskReadsTest` covers the two GitHub reads behind it.

`FinalAskTest` also forces the lost withdrawal of a later review, failed or stalled: refused on all three deliveries, written once by the next due pass, and then never again. On an ordinary head it follows the lost approval before it, and it replaces the `error` of a review that failed after it.

`FinalAskOnMigratedInstallTest` (group `persistence`) proves the same path on the tables the migrations build. The container's watcher, publisher and GitHub adapters run over recorded answers, and the protected paths come from a mirror of a temporary bare remote. Run it with `vendor/bin/phpunit --testdox tests/Core/Review/UseCase/PublishVerdict/FinalAskOnMigratedInstallTest.php`.

It covers the question on the first head, reworks, the one request once CI is green and the head merges, the build slot free during the wait, a publication delivered again, and an approval withdrawn by a dismissed review. It also covers a dependency bot's head with and without a protected path, an ordinary head, and a missing reviewer with and without a quorum. `EarlyOwnerAsksTest` covers the passes that go wrong half-way.

It also fills the last place with a push that `intakt:forge:push-approval` holds. The ready head is queued in silence, and asked about once when the owner approves the push, sends it back, or the task is closed.

It also covers answers on a head the branch moved past: a late approval by review and by comment, one withdrawn there by a dismissed review or a deleted comment, a late send-back, and a rework that changes one part of the dependency, which a late approval does not cover.

An approval recorded before the push, which the rework already had, is withdrawn there in both ways too, for a dependency change and for a protected diff, while CI is red. The rework then waits again, without a second question.

It shows the floor carry too: `testAnApprovedFloorCarriesToAReworkThatLeavesEveryFloorFileAsItWas`, `testAReworkThatChangesAFloorEntryOrPathAsksTheOwnerAgain`, `testAnotherDecisionBesideAnApprovedFloorIsAskedAboutAlone` and `testAPushApprovalAndAFloorApprovalNeverCarryToARevisedHeldCommit`.

It then lands reworks through the landing job on the bare remote: on a carried approval, after a newer answer on the first head, with a changed dependency and with a protected path added.

An approved protected head still does not land: `LandingOnAMigratedInstallTest::testAProtectedHeadTheOwnerApprovedIsStillRefusedAndMainStays`.

Tests also: `GitHubForgeVerdictDeliveriesTest` (the parts with their markers, a retry posting only the missing part, a retry whose ask reads differently, an ask an earlier release left half posted, another account's copy of one, a secret in an ask, one written with entities, entities without a secret), `GitHubForgeWithoutAppTest`, `HandedOverChangesTest` and `ProtectedHeadsOfMirrorsTest`.

`ChangesHandedToIntaktTest`: one `PublishHandedOverChange` per recognized pull request, none for one not handed over, one for a pull request handed over before publications were queued, none when its queued line is in another letter case or the hand-over is of another project.

`LatestDecidedRoundTest`: the clock going back, the clock going forward, a newer round of another spelling continuing the one sequence, the highest number of the one sequence after the clock went back though a round left under an old spelling has a newer id, with `judgedAfter()` superseding the earlier round and not the latest, the same round looked up under another spelling, no round of the head. Two more cases read the rounds of many landed heads at once (`LatestJudgedRounds::idsAt()`).

The three `LatestDecidedRoundTest` cases with a round left under an old spelling are skipped on MySQL and MariaDB, whose collation stores that spelling on the canonical row. `RoundsAcrossSpellingsTest`: two spellings of one pull request numbered as one sequence, `judgedAfter()` across them.

## Where it happens

`Core/Watcher/UseCase/WatchPullRequests/ChangesHandedToIntakt::recognizeAmong()` runs in each watch tick ([Forge contract](forge-contract.md), the Scheduler tick), inside `ChangedHeads`' database transaction, after the listing and before the changed pull requests are queued.

The transaction runs under the project's listing lock (`FindChangedPullRequests::whileListing()`), which is released only after it committed or rolled back, so an overlapping tick of the same project stops with `ListingInProgress` instead of reading the ledger before this tick's `change_handed_to_intakt` lines are committed and appending them a second time.

It is given every open pull request of the project as the last completed listing saw it (`FindChangedPullRequests::openOf()`, the `watcher_seen_change` rows), not only the changed ones, so a pull request listed before its `change_opened` line was written is recognized on the next tick even when the listing is unchanged (HTTP 304).

It reads the `change_opened`, `change_handed_to_intakt`, `change_not_handed_to_intakt` and `hand_over_publication_queued` lines of the open pull requests in one `Ledger::readOfKindsMentioning()` before the first append, and keeps those of the tick's project (a line that is not valid JSON is skipped). It never reads a whole kind, because each holds a line for every pull request the install ever saw (#5270).

`Watcher/Contract/ChangeMentions::of()` gives the texts: a GitHub pull request's `/pull/<number>` followed by what may end the number in a stored address (the closing `"`, a `/`, `?`, `#`, a space or a JSON escape), with the slashes escaped and plain, so every letter case and escaping of its address is found and pull request 7 never reads the lines of 70 or 700. Any other address gives the tick's `"project":` text, with its slashes escaped and plain.

Each text finds a superset, and the address is compared without letter case afterwards, as before. `WatchedHeads` reads a change's CI lines with the same texts, so the rule has one home, and the owner lines of one head by that head (test `ChangeMentionsTest`).

It decides each open pull request in this order: a created `change_opened` line or a `change_handed_to_intakt` line means handed over; otherwise an updated `change_opened` line or a `change_not_handed_to_intakt` line means not handed over, and the forge is not asked; only when there is none of these is `ChangeAuthorship` asked.

It appends one `change_handed_to_intakt` line (`project`, `change`, `head`: the address and head the listing named) through `WatcherLedger` for each open pull request handed over that has no such line yet, and one `change_not_handed_to_intakt` line of the same shape for each one whose author the forge answered is not this App.

Each open pull request handed over without a `hand_over_publication_queued` line of the project, also one whose `change_handed_to_intakt` line an earlier tick wrote, gets that line and a `PublishHandedOverChange`, once ([A round decided before the hand-over](#intakts-review-counts)). So each pull request's author is read at most once over its lifetime, also on an unchanged (304) listing.

It decides first and appends afterwards: every open pull request is decided, the forge's author reads included, before the first line is appended, because a failure behind an append would roll the transaction back under a line the entity manager still holds.

Only a definite answer is recorded: an author the forge cannot read (`ForgeReadFailed`) records nothing and leaves that pull request unrecognized on this tick, logs a warning (`The author of {change} in {project} could not be read, so it is checked again on the next tick: {reason}`) and goes on with the others; a `ForgeRateLimited` author read does the same and asks no further author on this tick.

The listing's record, the other recognitions and the queueing of the changed heads stand, and the next tick asks again, because it is given every open pull request. A line the ledger refuses throws `WatcherEventNotRecorded`, which rolls the transaction back with the listing's record, so the next tick tries again.

An `updated_own` line is none of the lines that decide, and neither is any other `opening` value, so `ChangeAuthorship` is asked. A release that does not know `updated_own` yet reads it the same way: its watcher asks the forge's author, and its `PushRecords::openedChange()`, which takes only an `opening` it knows as done, asks the forge again.

The lines are facts, not states: a second `change_handed_to_intakt` or `change_not_handed_to_intakt` line for the same pull request (two workers both recognizing it) says the same thing, and readers treat the lines as a set.

Tests:

- `ChangesHandedToIntaktTest` (group `persistence`, on the Doctrine ledger), the openings: created, updated only, created then updated, no `opening` with the App's or another author, no `opening` then created by a later push, `updated_own` only with the App's or another author, the forge not asked for a line that says how.
- The same test, the author reads: an author the forge cannot read (logged, and recorded once the forge answers), an unreadable author beside a created pull request, a rate-limited author read that asks no further author.
- The same test, pull requests without an opening line: an App pull request with only a `change_intended` at its head, one whose branch moved since its `change_intended`, one with no record of Intakt at all, another author at an intended head, another project, intended only, another letter case, no second line.
- The same test, the bounded read (#5270): with lines of 20 other pull requests in all four kinds, a tick reads only its listed pull request's one line and no whole kind; a line written with plain slashes; an address that is no pull request in another letter case; an empty listing reads nothing. `HandedOverChangesTest` likewise: plain slashes, another letter case of such an address, and a lookup that reads only its change's line among 20 others.
- The same test, the negative line: 20 foreign pull requests over 60 ticks asked 20 times with 20 lines, a pull request with that line not asked again, a failed or rate-limited read that records nothing and is asked again, that line of another project, a created opening after that line, a refused line.
- `WatchPullRequestsHandlerTest::testATickRecordsTheListedPullRequestIntaktOpenedAsHandedToIntaktBeforeItsHeadDecision` and `::testAPullRequestListedBeforeItsOpeningRecordIsRecordedAsHandedToIntaktOnAnUnchangedListing` (forced order) and `::testOneUnreadableAuthorDoesNotKeepAnUnrelatedHeadFromBeingQueued` and `::testATickThatOverlapsAnotherWhileItReadsAnAuthorRecordsNoSecondHandOver` (a second tick started during the first one's author read).
- `PushBranchTest` (the `opening` of the record, a record without it or with `updated_own` that does not stand in for the same text, and a `created` one that does), `GitHubChangeAuthorshipTest` (this App's bot account, another App, a person, no author, not found, a failed token, no GitHub address).
- `GitHubChangeOpenerTest` (`Created` on `POST`; on `PATCH` `UpdatedOwn`, never `Created`, for this App's bot account in any letter case of its slug; another App's, a person's or one of a person named like the App refused, also when listed after this App's own to another base).
- The same test (only this App's own to the change's base patched, never one to another base, and the patch sends no base; an author that is no text, a retry that finds no author or an empty login, and a failed `GET /app` write nothing).
- `WatchTickOverRecordedGitHubTest::testATickRecordsThePullRequestIntaktCreatedAsHandedToIntaktAndNotTheOneItOnlyUpdated` (the GitHub opener over recorded answers creates #7 with the repository configured as `Acme/Widgets`, and #8 has only an older `updated` line seeded into the ledger, since the opener now refuses a foreign pull request, then one tick over recorded listing answers, read back with `intakt:ledger:events`).
- `WatchTickOverRecordedGitHubTest::testATickRecordsThePullRequestTheAppOpenedAsHandedToIntaktAndTheLoopsOwnAsNotHandedToIntakt` (#7 created by the App, #8 the loop's own with no record of Intakt, which gets a `change_not_handed_to_intakt` line).
- `WatchTickOverRecordedGitHubTest::testATickRecordsAPullRequestTheAppCreatedBeforeAnInterruptedPushAsHandedToIntakt` (the first push stops after the `POST`, the retry records `updated_own`, and the forge names the App as the author).

## A request a verdict raises

`QueueTheVerdictRequest` hears the reviewer workflow's `receive` transition. For a handed-over head, a code reviewer's `loosens` class or missing class queues `AskAboutVerdict` with the judged head. The Technical writer's class queues nothing. Neither do Intakt's own failed reviews, except the refused approval of a cut change, which keeps a `loosens` class ([Review verdicts](review-verdicts.md#the-class-of-the-protected-part)).

`OwnerAsks::askAboutVerdict()` posts under the change's publication lock, only for a head with protected paths that is still current and is not a dependency bot's. It asks the head's early questions first.

A head gets one such request, and then no request at the end. The owner's decision on that head, or a request already made about it, stops it. An approval carried from an earlier head does not, and a class never carries to a later head.

Each code reviewer classes the whole change again on every head, also in a re-review whose delta leaves the protected files alone ([Review flow](review-flow.md#a-scoped-re-review)). So a rework that keeps the protected diff and is classed neutral again asks nothing new, and the carried approval stands.

The request quotes the reviewer's reason, redacted, on one line in a Markdown code span whose fence is longer than any run of backticks in it, so a mention or an address in it links nowhere. Line breaks and control bytes become spaces.

A reason over 2000 bytes, or one that would need a fence of more than 80 backticks (GitHub reads no longer one), is not cut: the request says it is left out. When the forge's secret scan refuses the text (`ReviewTextHoldsSecret`), the request is posted without the reason.

The request lists its protected paths redacted, as the early question does, because the scan would otherwise refuse a key-shaped name on every pass. Every `owner_asked` line of a request holds them redacted too (`OwnerAskText::redacted()`).

A list too long for one comment goes on in further parts. The first part always ends as if 5000 bytes came before the list, so a retry that leaves the reason out splits it at the same path, and the parts together name every path.

Messenger gives the message up after a few failed tries. So every watcher pass also looks for a request that a stored verdict of the listed head calls for and no line records (`OwedVerdictRequests`, called by `RecoverVerdictPublication`), and posts it under the same lock. It does so for a head whose protected diff was read (`WatchedHeads::mayAVerdictAskAt()`), and leaves withdrawn and replayed rounds out. This also covers a verdict that arrived before the hand-over was recorded.

A worker can stop after GitHub stored the request and before its `owner_asked` line. The next verdict, pass or publication may then hold another verdict than the one the request quotes. So each part's marker also names the verdict that raised it, `<!-- intakt-owner-ask: <head> part <n> raised by <key> -->`, with a SHA-256 of its round, need and reviewer.

Before Intakt posts or records a request, `VerdictsBehindRequests` reads that key back (`PublishedAnswers::requestPostedAbout()`) and finds its verdict among the rounds of the head, withdrawn ones included. The line then names that verdict's need, reviewer and round.

A posted request that names no verdict, such as the one at the end, is recorded without `need` and `reviewer`, also when a later verdict finds it, because its comment never mentions that verdict.

A key no verdict of the head has, as after an edit of the comment, is recorded without them too. The request then keeps its key and its layout (`HeadRequest`): the paths redacted and the first part ended as if 5000 bytes came before the list. So a part that was refused still goes on where the posted one stopped.

**The status after a late request.** A request can follow an approval already published as `answered`, `questioned`, `deferred` or `outvoted`. Recording it makes that round's next look due at once (`ReviewRounds::lookAtOnce()`). The next watcher pass then writes that the head waits for the owner, and the looks end. A status GitHub refuses is tried again.

**After an upgrade.** A verdict stored by a release before the class existed has none, which counts as a missing class. So the first pass after the upgrade asks once about each open protected head that has such a verdict, unless the owner already decided on that head or has a request about it. That is on purpose: nobody said that those heads keep the rules.

The security review's disagreement uses the same message; no session sends it yet, and no stored verdict holds it, so a pass cannot post a lost one.

Tests: `FinalAskOnMigratedInstallTest`, `QueueTheVerdictRequestTest`, `ScopedReReviewTest`, `GitHubPublishedAnswersTest`, `WatchedHeadsTest`.

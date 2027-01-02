# Merge and the landing slot

## In short

Each project lands one head at a time (#344, decision 4), while reviews, CI and other projects go on. `Core/Merge` re-reads the forge, merges main into the branch and waits for CI on that merge.

Then it records the attempt and moves main to exactly that signed commit, never forced (#5316). A push to main in between fails the landing.

A second job closes the task, and deletes the branch once the forge reports the pull request merged.

A head the owner sent back, or one a newer review no longer merges, is refused. Two kinds of head do not land yet: one that touches a protected path (T64), and one of a pull request Intakt did not open (T65).

## The owner's rule

A marked blocker takes the next turn, otherwise the oldest ready head ([Blockers first](#blockers-first)). The holder gives way after landing, failed CI on the merged head, loss of readiness, the wait ceiling or a dead job. A budget back-off leaves approved heads eligible.

## The tables

Migration `Version20261219200000` maps two tables.

- `landing_slot` (`Domain\LandingSlot`) has one row per project, opened on first use. A free row has no `change_id`, `head`, `taken_at`, `job_started_at` or `merged`. Its `turn` increases on every take.
- `landing_head` (`Domain\ReadyHead`) keeps one row per project and change, including the holder. `LandingSlots` reads the waiters by `ready_at` in UTC, then by change ID within a second; `LandingOrder` then moves blockers to the front.

Migration `Version20261221110000` adds `landing_slot.merged`, the clean merge of main a turn prepared, and `merged_turn`, the turn that prepared it. Every take and release clears `merged`. `LandingSlot::mergeOfThisTurn()` reads `merged` only while `merged_turn` equals `turn`, so a merge an older release left behind after a rollback (it takes and frees without clearing `merged`) never counts for a later turn.

Migration `Version20261222180000` adds `landing_slot.content_before_push`, a digest of the pull request's content read before that merge is pushed, and `merge_shown_at`, its update time when it first showed the merge. Recording a merge clears both, so neither counts for a later turn.

Migration `Version20261225180000` adds `landing_slot.merged_main`, the main commit that merge holds. A merge recorded without it, by the release before, counts as one of a main that moved.

Migration `Version20261223120000` adds the table `landing_attempt` (`Domain\LandingAttempt`), one row per push to main. `Infrastructure\AttemptRecords::open()` stores the row, records `landing_attempted` and queues the job that [finishes the landing](#after-main-moved), all in the caller's transaction.

An attempt's key is the project, the change, the commit main moves to (`head`) and the commit it leaves (`main_commit`). The row also names both branches, the identity that pushes (`app`), the turn, the `outcome` (a `MainStanding`, null while the push may still arrive) and when it was recorded, settled and finished. `task_done_at` and `branch_decision` (`delete` or `keep`) hold the steps [after the landing](#after-main-moved) that must not be decided twice.

A later push of the same head onto the same main reuses the row. After a refusal, a push that never ran (`not_pushed`) or a main that moved elsewhere (`moved`), it starts again. While an earlier push may still arrive, it stays open. Either way it takes over both branch names, because either branch can be renamed between two turns.

A new turn on an open attempt also renews `recorded_at` and queues one more finishing job, because the first job may have given up already. It records no second `landing_attempted`. Another call from the same turn does neither.

Migration `Version20261227130000` adds `sent_by_round` to `landing_head` and `landing_attempt` (#6157): the id of the review round that sent the head. It is null when a person handed the head over, and in rows of the release before.

After a rollback, the release before replaces a queued head or starts an attempt again and leaves the old round in the row. So the round counts only beside the value it was stored with: `sent_by_round_ready_at` must equal the queued head's `ready_at`, and `sent_by_round_turn` the attempt's `turn`. Otherwise the row reads as one without a round.

`AttemptRecords::open()` copies it from the queued head, because the queue forgets the head before a late answer of the push. An attempt that starts again takes the round of its new turn, or none. One still open takes it too, but keeps its own when the new turn has none, because the earlier push may still arrive.

`Infrastructure\LandingSlots::take()` updates only a free row. Only the winner receives a turn. `free()` checks the change and any supplied head. `freeTurn()` matches a single turn, protecting later takes of the same head from stale jobs and checks.

## Handing a head to landing

`UseCase\HandReadyHead\HandReadyHead` implements `Contract\LandingQueue`.

- `handReadyHead(project, change, head)` is the hand-over by a person: the head is ready as of now. It preserves a repeated head's place. A replacement gets a new ready time. If the previous head held the slot it releases first.
- `handListedHead(project, listed, sentByRound)` is Intakt's own hand-over (#6113). It does the same, but the head is ready as of the update time of the `OpenChange` the watcher read, so its place in the queue counts from that time too. It stores the review round that sent the head; a head already queued keeps the round it has, or none.
- `release(project, change, reason)` removes a waiter or frees a holder and promotes the next waiter. It returns false for an absent change.
- `receivePush(PushedCommit, review)` decides a push under the slot lock. For the holder's prepared merge it does nothing. Otherwise it runs `review` (the review lane's queueing) and then releases a different commit as `no_longer_ready`. A repeated push of the same commit keeps its place.
- `releaseClosed(project, open)` releases, waiting heads first, every head the listing does not name open at that commit, and returns the listed heads that are the holder's prepared merge.

One predicate, `LandingSlot::isPreparedMerge(change, commit)`, recognizes the prepared merge: the change holds the slot and the commit is the exact `merged` of its current turn. Parents, branch or tree never count. The prepared merge counts as the same head everywhere: both hand-overs and `receivePush()` leave the holder, its turn and its ready time alone, and `releaseClosed()` keeps it. Any other commit, even one with the same parents, is a replacement.

`LandingSlots::inTurnOf` locks the project row before reading so a release sees any preceding arrival. Server databases use `SELECT ... FOR UPDATE`. An empty write takes SQLite's write lock.

The slot, its ledger events (`LandingSlotTaken`, `LandingSlotReleased` with reason) and the next `Land` job commit on one connection via Doctrine. A refused entry throws `LandingNotRecorded` and rolls back. Database, queue and ledger errors reach callers as `Contract\LandingNotChanged`.

## Blockers first

`Infrastructure\LandingOrder::blockersFirst()` (#5147) moves the marked [blockers](../design/05-architecture/08-merge.md#blockers) among the waiting heads to the front; each group keeps its order. `LandingTurns::giveToTheNext()` takes the first of them, and `StoredLandingBoards` lists them the same way, so `intakt:merge:queue` and the project page show the order heads land in.

The mark comes from `Lanes\Contract\MarkedBlockers`, the `blocker_marked` ledger lines the review lane wrote ([Lanes](lanes.md#the-review-lanes-queue)), never from the forge's label. It counts for the same project, the same pull request (`ChangeAddress::sameChange()`) and exactly the waiting commit, so a replacement of a marked head waits in the ordinary order.

Nothing is stored with the queue: the marks are read each time a slot frees or the queue is shown, and only when at least two heads wait. So a mark recorded after the hand-over still counts, and an `urgent` label orders nothing here.

A blocker waits for a head that already holds the slot. The landing step below never reads the mark, so each of its checks applies to a blocker in full. A refused one gives the slot back and the next head takes it.

## Who calls it

- `intakt:lanes:land <project> <change> <head>` hands over a manually verified head. It requires a configured project, nonempty change and full lowercase hash. Automatic hand-off of approved heads awaits the readiness check in part 2.
- A head merged at the review's round budget is handed over by `Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLandingHandler` ([The round budget](review-flow.md#the-round-budget)), through `handListedHead()`.
- A listing calls `releaseClosed()` through `ReviewLaneQueue` before it queues pushes, so a closed or replaced head never takes the slot. It leaves the returned prepared merges out of the watcher's pending heads, so they start no round and mark no verdicts stale. On a failure it queues nothing and the next listing tries again.
- A push reaches `QueuePushedHead::queue()`, which calls `receivePush()` with the review lane's queueing as `review`. Recognition, queueing and release share one transaction under the slot lock, so a merge the landing job records meanwhile waits for it and then finds the turn gone: the commit is reviewed or kept, never both. A prepared merge gets no review lane entry. It logs and rethrows a failure. The watcher continues with other heads and retries this one next tick.
- `intakt:merge:release <project> <change> <reason>` requires a configured project, nonempty change and exact `Contract\LandingRelease` value.

## The landing step

`UseCase\Land\LandHandler` receives the project, change, head and turn through `async`. It takes the Symfony lock keyed by the project hash via `Infrastructure\LandingJobLocks`. A busy lock raises `LandingJobBusy` for retry in five seconds.

`UseCase\Land\LandingReadiness::mergeOf()` reads, in this order, main, CI on the head (`HeadChecks`, which must be `Succeeded` by `CiState::decidingState()` on exactly the handed commit), the task (via Build's `IssueOfChange`, never the pull request text; skipped when no build opened the change), the pull request, the owner's recorded decision on the head, [the head's newest judgment](#a-head-a-newer-judgment-no-longer-merges), the owner's answers to [its dependency change](#a-dependency-change-the-owner-decides), and main again.

CI comes first so a task or pull request edit made while it is read is still seen.

The task and the pull request must not have an update time after the head's `ready_at`: a later one is `task_edited` or `pull_request_edited`. A comment, a label and a rewritten text all move the pull request's time.

After Intakt's own hand-over, `ready_at` is the pull request's update time as the watcher last read it. So a comment or an edit after that read stops the landing, also when it came before the hand-over (#6113). The forge stamped both times, so landing never compares its clock with Intakt's. A verdict the watcher read does not stop it.

A change later in the same second has the same time, so landing cannot see it. The hand-over therefore waits for a read of the owner's decision that began two minutes or more after that update ([what the watcher last read](forge-contract.md#what-the-watcher-last-read)).

It returns a `LandingRefusal` cause, or a `Git\Contract\BranchMerge` of the pull request's branch, the handed head, main's name and the main commit it read; a pull request whose `LandingPullRequest::$branch` is null (a head in another repository) is `branch_unavailable`.

A pull request that Intakt's own App did not open (`LandingPullRequest::$openedByIntakt`) is `not_opened_by_intakt`, before anything is pushed. It lands by the forge's [merge call](../design/05-architecture/08-merge.md#merging-others-pull-requests), which is not built yet (T65), so its branch gets no merge of main either. This covers people, the Maintainer's App and every other bot.

A draft (`LandingPullRequest::$isDraft`) is `pull_request_draft` at every read of the pull request, also when it already was one at the hand-over, because a draft is how the owner parks a pull request. A GitHub answer without a boolean `draft` fails the read.

`UseCase\Land\LastMergeOfMain` then checks again that its turn still holds the slot, because the reads are slow, and calls `Forge\Contract\LandingBranches::prepareMerge()` with that `BranchMerge` (see [Merging main into the branch](#merging-main-into-the-branch)).

`MainConflicts` is `main_conflicts`: no registry-file list is configured yet, so every conflict is refused. `ForgeWriteFailed` (a tip that moved since the reads, also forward to an ancestor of the head or during the fetch, or a check the merge refuses) is `merge_not_prepared`.

A head that touches a protected path, or whose changes cannot be read, is `protected_paths` (`Git\Contract\ProtectedHeads`), whoever approved it, until landing on the owner's approval is built (T64). That includes a floor approval that [carried to a rework](handed-to-intakt.md#intakts-review-counts).

The check compares with the main commit this landing read (`ofLanding()`), so what others changed on main never counts, also when the mirror trails main. The prepared merge is checked the same way: when main renamed a file into a protected path, git's clean merge carries the head's edit of the old file there.

Six parts of that approval are built. The watcher records the owner's newest decision on each open head, an approval or a send-back ([Review flow](review-flow.md#owner-approvals), issue #6023); the landing step [refuses a send-back](#a-head-the-owner-sent-back) and does not read an approval of a protected head yet. And the GitHub client [refuses to write the owner's decision](forge-contract.md#owner-decisions-are-never-written), so no `approve <sha>` or `changes <sha>` on a pull request comes from Intakt (issue #6022).

The third part acts on a send-back of a task's head: `intakt:build:rework` accepts that head and gives the Developer the owner's note, fenced ([The owner's send-back](build-rework.md#the-owners-send-back), issue #6024). The hand-over at the round budget leaves such a head out.

The fourth prints the Maintainer's input for its own sent-back pull requests ([The owner's send-back](maintainer.md#the-owners-send-back), issues #6025 and #6071), from the send-back the watcher recorded. No session starts from it yet.

The fifth asks the owner once about a protected head handed to Intakt, when it needs nothing but that approval ([Pull requests handed to Intakt](handed-to-intakt.md#intakts-review-counts), issues #6087 and #6093). The head holds no build slot while it waits, and an approval the owner withdraws makes it wait again without a second request.

The sixth keeps the verdicts and the approval when somebody pushes a [clean merge of main](handed-to-intakt.md#intakts-review-counts) and nothing else, also when main changed the same protected file (issue #6338). A protected path the merge shows for the first time is asked about, and the owner's newer send-back or withdrawal on a merge ends the kept approval. Intakt itself merges main into no waiting head, so while main moves, a waiting head gets no new review, request or push.

At most three heads wait for that approval at once; a further ready one is queued by priority, then age ([The owner's places](handed-to-intakt.md#the-owners-places), issue #6090). A held CI change that waits for its push approval takes one of the three places too (issue #6321). The landing step still refuses a protected head after the owner approved it (`LandingOnAMigratedInstallTest::testAProtectedHeadTheOwnerApprovedIsStillRefusedAndMainStays`).

While no place is free, the fresh build of a task known to need the owner waits too, without a slot ([Builds at the cap](handed-to-intakt.md#builds-at-the-cap), issues #6323 and #6335). The owner gets one notice for it, while a queued head waits in silence. Other tasks take the slot, and the rework of an open pull request is never held back.

A head that already holds main has its task, its pull request and main read once more (`LandingReadiness::landingOf()`), because the fetches and the protected-path check take a while. A `hands-off`, an edit, an owner's send-back or a newer judgment in between refuses it before an attempt is recorded. Then it goes on to [the push to main](#moving-main-to-a-head).

A `PreparedMerge` with `isNeeded()` keeps the turn. In one transaction, `LandingSlots::keepPreparedMerge()` writes `merged` with `merged_turn` only for this turn and only once, `keepMergedMain()` adds the main commit, and the step records `landing_merge_prepared` with the change, the head, the merged commit and the turn. Only then does the same job go on to `UseCase\Land\MergedHead`.

`MergedHead::outcomeOf()` reads the task, main's name and the pull request, which must show the approved head or the merged commit. Before the push, an update after `ready_at` is refused, the content digest is stored and `publishMerge()` pushes.

The turn is checked after these reads, under the [lock of the push](#while-the-merge-is-pushed) and after the read that follows the push. A turn that ended by then raises `LandingTurnEnded`: the job stops without pushing, reading CI of the merged commit or coming back.

On GitHub, a pull request is Intakt's when its author's login ends in `[bot]` and is this App's own. A bot that cannot be told from this App fails the read.

The pull request is read again right after the push. After a failed push, the merged commit there counts as pushed and anything else is refused (`merge_not_published`).

The push itself moves the pull request's update time, so the first time seen with the merged commit is kept in `merge_shown_at`. Any later time is an edit and refused (`pull_request_edited`), also when the branch was put back to the approved head. An answer that shows the approved head again without a later time is taken for an old one: the job waits, and never pushes a second time.

That first time can be an edit's own, when the read after the push fails or the worker dies before it. So every read after the digest was stored, before the push too, must find the same content, or it is `pull_request_edited`. `LandingPullRequest::$content` covers the title, text, draft state, lock, assignees, labels, milestone and the number of comments, which a push leaves alone.

A comment reworded, or a review sent without a comment on a line, before that first read changes no part of the digest and is not noticed. After it, the update time shows both.

The watcher's own label pass must not count as such an edit. So while the merge is listed during its turn, `StoredLatestRoundStatus` reads owner asks, owner findings and parked questions at the approved head (`Contract\LandingBoard::reviewedHeadOf()`), and the `status:` label and the board card stay as they were. A label write for any other reason, such as putting back one a person changed, still counts.

It then reads CI on exactly the merged commit. Failed releases as `merged_head_ci_failed`; cancelled is `ci_not_green`. Green reads the task, the pull request and main once more. A main that is no longer the commit the merge holds is `main_moved`, because CI tested another main.

A green merge then has its protected paths checked again (#6075), because the owner can protect a path and restart Intakt while CI runs. `ofLanding()` judges the merged commit against the main it holds, by the list the running Intakt was started with. A merge that is protected now, or can no longer be read, is `protected_paths`, and main stays.

That check takes a while, so the task, the pull request and main are read once more after it, as for a head that already holds main. Then the merge goes on to the push to main.

Queued, running or no CI, or a read that fails, clears `job_started_at` and raises `LandingHeld`, so the job comes back in a minute while the slot stays held, at most until the wait ceiling. A turn that ended during those reads is not retried. A main that moved, or a path that became protected, during the wait is noticed only at the green answer.

### A head the owner sent back

A head whose newest owner decision is a send-back is `owner_sent_back` (#6098), also with green CI and no protected path. `LandingReadiness` asks `UseCase\Land\SentBackWork` at every read of the pull request: in `mergeOf()`, in `landingOf()` right before main moves, and in `shownOfTheMerge()` for a recorded merge. It reads `Watcher\Contract\WatchedHeads::ownerDecisionOn()`, and nothing is kept between two looks.

Intakt's own merge of main holds the same work, so a send-back of the approved head counts for its merge too. `SentBackWork` finds the heads under a merge in the `landing_merge_prepared` lines. So the send-back still counts when the turn is over and the merge is [handed over as a head of its own](#a-published-merge-that-does-not-land), and for a merge of that merge. A merge anyone else made is a new head.

The check comes before the one for an edit, because the owner's comment also moves the pull request's update time. It reads the ledger and no forge, so a send-back counts from the watcher pass that records it. Until then, a comment that moved the update time past the head's `ready_at` is refused as `pull_request_edited`.

Only the owner's later approval lifts the refusal: of the head sent back, or of a merge Intakt made of it. The watcher records decisions on the listed commit only, so once the merge is listed, the owner decides on the merge. An approval of the approved head never lifts a send-back of its merge, and no approval lifts anything else: a protected head stays `protected_paths`.

The head has left the queue by then, so a person hands it over again with `intakt:lanes:land`: the hand-over at the round budget settles each round once and does not repeat. That hand-over asks about the listed commit only, so it can queue a merge of a sent-back head, which landing then refuses.

### A dependency change the owner decides

A handed-over head that shows a dependency change the owner decides is `dependency_change` until the owner approved that change (#6295). An approval of the head itself counts, and so does one [carried from an earlier head](review-flow.md#answers-on-earlier-heads) that shows the same change. A head whose dependency change was never read needs an approval of its own.

`LandingReadiness` asks `UseCase\Land\DependencyDecisionOpen` at every read of the pull request, always about the approved head and not about landing's merge of it. It calls `Watcher\Contract\OwnerAnswers::isDependencyChangeApprovedNow()`, which asks the forge again, on that head and on every other head sharing a decision with it, and records what is new. Then `WatchedHeads::isDependencyChangeApproved()` decides from the ledger.

All of this runs under the change's publication lock, from choosing the heads to the decision. The watcher and every publication write what a head shows, the questions and the owner's answers under that lock. So no line recorded meanwhile can make an approval count on a head the forge was not asked about; the next look sees it.

So a review dismissed, a comment deleted or a later send-back on the earlier head stops the landing without a watcher pass in between, also while git prepares the merge or CI runs on it. An answer given after the last read before the push is not seen.

- **The forge does not answer:** before the merge is recorded the head is refused as `unreadable`; after that the job comes back in a minute, as for its other reads. A rate limit keeps the head in its turn until the reset.
- **A publication or a watcher pass holds that lock:** the forge is not asked, also when the owner said nothing new, and `OwnerAnswersNotRecorded` brings the job back in a minute and the head keeps its turn.
- **What the owner said on the head itself comes first.** Without that, every dependency change the head shows needs its newest answer to be an approval.
- **A dependency bot's head** is never asked about early, so no approval carries to it.
- **A protected path** is judged apart: the head stays `protected_paths`, whatever was approved.

Nothing here approves on a timer. A changed dependency change is another decision with its own question, so the old approval does not cover it.

### A head a newer judgment no longer merges

A queued head can be reviewed again on the same commit. The newest judgment decides (#6156): when it took the head's `merge` back, landing refuses the head as `review_changed` and main stays.

`UseCase\Land\NewerJudgment` asks `Review\Contract\HeadJudgments::mergeWithdrawnAt()` for the time of that judgment ([The round budget](review-flow.md#the-round-budget)). It counts when it is not earlier than the head's `ready_at`. So a person who hands the head over again after the judgment decides over it. Only a judgment whose ledger row is lost or does not name its round refuses that hand-over too, until the commit is reviewed again.

`LandingReadiness` asks at every read of the pull request, before the check for an edit, because the later verdict edits the pull request too. So a head judged again while it waited gets no merge of main, and one judged again while CI runs on its merge does not land.

`MainPush` asks once more in the transaction that records the attempt, because a review can end during the last reads. A judgment stored after that record does not stop the push. A push whose answer was lost earlier can still arrive, and [the finishing job](#after-main-moved) then records it.

Tests: `NewerJudgmentTest`, with the judgment forced while the head waits, while CI runs on its merge and during the last read before the push.

### While the merge is pushed

A turn cannot end while its job pushes, to the branch or to main, so the next head never starts beside a push of the one before. The job holds a second Symfony lock, `LandingJobLocks::pushLockOf()`, from its last turn check until the push ended (`UseCase\Land\TurnPush`).

Every release asks for that lock under the slot's row lock and lets go of it at once. The job takes the lock first and then checks its turn under the same row lock. So it either sees a release that came before, or the release sees the push.

`LandingTurns::releaseTurn()` then leaves the turn to the next timed check, and `release()` throws `LandingJobBusy`, which callers get as `LandingNotChanged`: a listing or a push is tried again on the next tick, and `intakt:merge:release` fails and names the push. A worker that dies frees the lock.

### A published merge that does not land

A listing during the turn records the merge as seen, leaves it out of review and notes that in `watcher_seen_change.left_to_landing_head` (migration `Version20261223100000`), all in one transaction. So when a turn that recorded a merge ends for any reason but `merged`, `LandingTurns::handOnFreed()` queues `Contract\MergeLeftUnlanded` in the transaction of the release.

The watcher's `ReviewUnlandedMergeHandler` takes the listing's lock (a running listing brings the message back in five seconds) and, only if that commit is still the head last listed and still left to its turn, clears its queued mark and makes it a pending head. As for any pushed head, the next tick queues it in the review lane and [measures it](lanes.md#size-screening-of-a-pushed-head) before it reads its CI; one past the limit goes to the Maintainer.

`SeenChange::sendBackToReview()` clears `left_to_landing_head` in the same transaction. `SeenChange::see()` clears it when a later listing shows a new head or update time, and the merge's queued mark (`queued_head`) with it. Once the turn ended, that listing makes the merge a pending head and the same tick queues it in the review lane. While the turn holds the slot, the listing leaves it to landing again.

Once `left_to_landing_head` is empty, a message that comes late or twice changes nothing and leaves what the review lane took alone.

A refusal records `landing_refused` and releases as `no_longer_ready`; `ForgeRateLimited` keeps the head and retries the job at the reset. The reads, the merge and the push run outside the database transaction, and the release is checked against the turn, so a turn that ends meanwhile records nothing.

Each delivery asks `StartGuard::decideMerge()` first and again right before the push to main, so a drain or a halt that starts during the reads still holds the head. A budget back-off and a pause let approved heads land. A drain, a failure back-off and a watchdog halt hold the landing, and the job comes back every minute.

The worker marks the start only for the current turn. A landing frees that turn, records `head_landed`, releases as `merged` and passes the slot on (`UseCase\Land\TurnEnd`). Finally the worker releases the lock. `landing_handed_off` is no longer written; only older ledger rows carry it.

Redelivery after the release finds a different or free turn and records nothing. In a turn that already recorded its merge it goes on with that merge and never merges main again. A replacement seen while git merges ends the turn, so the late result finds no turn to keep. A crash inside the transaction rolls it back. A retry in the same second can match without changing MySQL's row count, so `markJobStarted` rechecks ownership.

## Merging main into the branch

Part 3 of #344 builds the merge in two steps, and the landing step calls both: `prepare()` before the merge is recorded, `publish()` after it. `Git\Contract\MainMerge::prepare()` checks that the remote branch and main are still at the commits the landing read, fetches both into the project's mirror without writing a ref, checks both tips again (a tip that moved forward during the fetch still brings the read commit along), and returns a `PreparedMerge`.

When the head already holds main, its merged commit is the head and nothing is pushed. Otherwise it writes a merge signed with the push key, with the approved head as first parent, or returns `MainConflicts` with the paths and pushes nothing.

`publish()` takes the branch's push lock without waiting and pushes the merged commit leased on the approved head, so a branch that moved since, even forward, is refused. A remote already at the merged commit counts as pushed. A push git accepted whose branch then cannot be read back, or reads back at another commit, fails with `RemoteWrite::Unknown`.

The GitHub plugin's `GitHubLandingBranches` implements `Forge\Contract\LandingBranches` with the App's token sent as an `x-access-token` login to the project's push address, and reports a refused merge or a project without a GitHub repository as `ForgeWriteFailed` naming the branch. `LandingPullRequest::$branch` names the pull request's branch, or is null for a head in another repository.

## Moving main to a head

`UseCase\Land\MainPush` lands the head, under the lock of the push:

1. It checks [the newest judgment](#a-head-a-newer-judgment-no-longer-merges), stores the attempt, records `landing_attempted` (the change, the head, the main commit it leaves, the identity), and queues the job that [finishes the landing](#after-main-moved), all in one transaction before the push. A `merge` that was taken back ends the turn here.
2. It calls `LandingBranches::moveMain()`, which pushes once and reads main back.
3. It settles the attempt, records `head_landed` with each [due catch-up review](#a-due-catch-up-review), and gives the slot back, all in one transaction.

A refusal settles the attempt too: `main_moved`, `head_moved`, `main_push_refused`, `not_fast_forward` or `unsigned_commits`.

While the answer is missing, the attempt stays open and the job comes back in a minute, at most until the wait ceiling. It then asks where main stands before it reads the pull request again, because a head that did reach main shows there as merged.

If main still did not move, it pushes again under the same attempt. Main has the last word after that push, because the earlier one can arrive meanwhile.

A push that never ran (`moveMain()` threw, for example because the remote cannot be reached) settles the attempt as `not_pushed`, so a person's own merge of that head is not recorded as Intakt's. The turn goes on: the job comes back and opens the attempt again, with a second `landing_attempted`. After an earlier push without an answer the attempt stays open instead, because that push may still arrive.

`Git\Contract\MainAdvance`, implemented by `AdvanceMain`, is the git half.

`advance()` takes a `BranchMerge`: its `head` is the commit to land and its `main` the commit main must still hold. It refuses a main that moved and a branch that is no longer at the head, and fetches both into the mirror without writing a ref. Then it looks at the branch again, because one that advanced during the fetch still brings the head along.

It checks that the head builds on the recorded main commit and that every new commit carries the push key's signature, not only the tip.

Then it pushes the head to main once, leased on that commit. So a push to main in between fails the landing, also one that moved main forward to an ancestor of the head. The lease never forces an update, because the ancestry was checked first.

A push to the branch after that second look is not seen: the recorded head still lands, and the newer commits stay on the branch.

Main is read back after the push, whatever git answered, and the result is a `MainStanding`:

| Standing | Meaning |
|---|---|
| `landed` | main is at the head, or holds it below later commits; after a lost answer this does not tell who moved main |
| `unsettled` | main still holds the recorded commit and the push was not rejected, so it may still arrive; or main cannot be read after the push, whatever git answered |
| `moved` | main was read and moved without this push, so the push can no longer succeed; also when git answered that somebody else had already moved main onto the head |
| `branch_moved` | the remote branch is gone or not at the head; nothing is pushed |
| `push_refused` | the push was rejected, by the remote or by git's own lease check before it sent anything, and main was read at the recorded commit |
| `not_fast_forward` | the head does not build on the recorded commit; nothing is pushed |
| `unsigned` | a commit new to main lacks the push key's signature; nothing is pushed |
| `not_pushed` | only recorded on an attempt, never answered: the push could not run |

Main is judged by one read. For a commit that is neither the recorded one nor the head, `AdvanceMain` fetches main and looks for the head below that commit, even if main has moved on since. When the mirror lacks the commit after the fetch, because main was rewritten, main counts as not readable.

`standingOf()` pushes nothing and only reads main back, for a push whose answer was lost. It cannot tell who moved main: a head that reached main by another account's merge also reads as `landed`. The same holds for `advance()` when the push's answer was lost. So while an attempt is open, such a head also counts as this landing. Reading who pushed is part of T63.

`LandingBranches::moveMain()` and `standingOnMain()` are the forge's side of both. `GitHubLandingBranches` sends them to the project's push address with the App's token and reports a call that could not run as `ForgeWriteFailed`.

`AdvanceMainTest` runs each standing against a temporary bare remote, moves main between the last check and the push, moves the branch before the landing, during the fetch and during the push, moves main again after the read-back's fetch, loses the push's answer, fails the read after a push that was accepted, rejected or up to date, rewrites the remote's address in the mirror's config, and has `git verify-commit` check main's signature.

## After main moved

`UseCase\FinishLanding\FinishLandingHandler` runs apart from the landing job, so the next head does not wait for it. Its message is queued with the attempt and comes 10 seconds later, so a worker killed during the push still leaves a job that reads main back.

1. **Settle:** an open attempt is asked about through `standingOnMain()`, every minute until main answers. `moved` closes it with nothing more to do. Whichever job settles first records `head_landed`, once, and queues `Contract\ChangeLanded` in the same transaction. That message names the head the reviewers saw, also when its merge of main landed, and the attempt's `sent_by_round`. Only the landing turn's merge line counts, so a merge an earlier turn left unlanded keeps its own hash; the [review's follow-up](review-flow.md#the-round-budget) starts from it.
2. **Close the task** (`LandedTask`): only the task Intakt's build record names, with one comment naming the landed commit. A task that is already closed is left as it is. `task_done_at` then records the step, so a retry of the next one never closes a task that a person reopened, also when the forge had closed it without a comment.
3. **Delete the branch** (`LandedBranch`): once the forge reports the pull request merged, the head is [archived](branch-cleanup.md#archive) and the branch deleted.

A branch that is gone, moved past the landed commit, is protected or carries another pull request that is not merged is left alone.

A push that arrives during these steps is kept too: the delete names the archived commit, and GitHub refuses it when the branch [no longer points there](branch-cleanup.md#delete-on-the-github-forge). The next try sees that the branch moved and leaves it.

A branch without Intakt's prefix (`intakt/`) stays too, without a comment, unless the project sets `clean_other_branches: true`. The [cleanup rules](branch-cleanup.md#cleanup-rules) answer that through `Core/BranchCleanup/Contract/CleanupBounds`.

Only a report the job sees within 5 minutes after Intakt recorded the landing (`settled_at`) deletes the branch. The first look after that keeps it, whatever the forge says by then, and the pull request gets one comment naming the head that landed. So a job held up that long after it recorded the landing keeps the branch too.

`branch_decision` is stored before it is carried out. A late report, or a crash after the comment, therefore never deletes a branch the comment called kept, and a delete that failed is retried after the 5 minutes as well.

`finished_at` ends the job, so another delivery repeats nothing. Each step can also run again after a crash: the comments are posted once per commit, and a close or a delete already done is skipped.

A forge rate limit brings the job back at the reset. A failed call to the forge or the archive, a database error and a refused ledger line are retried every minute for an hour, and then reach the failure transport. The hour counts from `settled_at`, and from `recorded_at` while the attempt is open. A main that can be read and has not moved is asked again without a limit.

When the attempt cannot be read again after a failure, the hour counts from the attempt as last read. A job that could not read its attempt at all does not know its age, so the transport's few retries decide.

### A due catch-up review

When a substitute reviewed the landed head, the landing makes the replaced reviewer's catch-up review due (#6072). `AttemptRecords::settle()` calls `Review\Contract\LandingCatchUps::recordDue()` right after it recorded `head_landed`, in the same transaction, whichever job settles. [Review rounds](review-rounds.md) says which `catch_up_due` lines that appends.

When the ledger refuses such a line, `CatchUpNotRecorded` rolls `head_landed` back with it. Main has moved, but the attempt stays open, and the finishing job settles it again as after any refused ledger line. A schedule later [starts the review](review-rounds.md) from that line, and its result never changes the landing.

## The timed check

`UseCase\CheckLandingSlots\LandingSchedule` sends `CheckLandingSlots` every minute. The image consumes `scheduler_landing` alongside `scheduler_watcher` and `scheduler_retention`.

`CheckLandingSlotsHandler` releases the observed turn at 20 minutes (`wait_ceiling`), or at the first check after a push that was still running then.

Before then it requires a started job and a free project lock (`job_died`). It holds that lock during release and reads the start mark again under the slot lock, so a job that meanwhile began to wait for its merged head keeps its turn. Queued and running jobs keep their turns. Failed jobs whose lock was freed count as dead. Retries cannot release a newer turn.

The handler logs a failed release with project, change and head, continues with other projects and retries next minute.

## Reading the slot

The [project page](dashboard.md) and `intakt:merge:queue <project>` show the holder and ordered waiters. `Contract\LandingBoards::of(project)` uses `Infrastructure\StoredLandingBoards` and one `LandingSlots::boardOf()` snapshot for a consistent `LandingBoard` of `LandingHead` entries, or `LandingBoard::empty()`. The holder's `LandingHead::$merge` is the merge its current turn recorded.

```
Landing: #7 at aaaaaaaaaaaa, ready 2026-12-19 10:00:00 UTC, since 2026-12-19 10:01:00 UTC
Waiting to land: #8 at bbbbbbbbbbbb, ready 2026-12-19 10:00:30 UTC
```

## Tests

Persistence tests in `tests/Core/Merge/` cover simultaneous takes, promotion for all release reasons, project independence, redelivery, stale turns, lock retries and recovery at the ceiling. `CheckLandingSlotsHandlerTest` records the prepared merge between the timed read and the lock. `LandingTurnsInterleavingTest` forces a competing connection to act before commit, also a push against a release that has not committed.

`LandingPreparationTest` lands heads against a temporary bare remote and mirror (`MergeScenario`): a branch that holds main moves main and gets no push of its own. A conflict, a refused branch name, a main moved after the reads or during the fetch, and a turn lost during the merge each leave the landing without a push.

It also runs the protected-path check with real git on a mirror behind main, on a branch that merged an earlier main, and on an edit that main's rename carries into a protected path.

`LandingPublicationTest` pushes for real. Two heads ready at once take their turns after green CI and after failed CI on the first merged head, with one merge of main each. The second runs the job its promotion queued. A job delivered again while CI is pending, after the landing or after failed CI changes no branch.

`MainPushTest` lands on the same real remote. It moves main between the checks and the push, also to an ancestor of the head, loses the push's answer, lets an earlier push arrive during the second one, and kills the job right after the push. It lets a push never run, with and without an unresolved one before it, and renames both branches between two turns. It verifies main's signature with `git verify-commit`.

It also lands a marked blocker before an urgent head that was ready first, and lands the urgent head alone when the blocker has failed CI, moved to another head or a task a person took over. `LandingOrderTest` covers which marks count, and `HandReadyHeadTest` a blocker that waits for the holder and one that was replaced.

`LandingOnAMigratedInstallTest` drives one landing through both jobs on the tables the migrations build. It also protects a path of a recorded merge between two deliveries of its job: the merge is refused, and main on the bare remote stays. A protected head the owner approved is refused the same way.

The same test hands over a green head the owner sent back: main stays, and the head lands after a later approval. It also records a send-back while git prepares the merge, and one of the approved head or of its merge while CI runs, each with the edit the owner's comment makes.

It hands over the merge of a sent-back head in a later turn, before and after the owner approves that merge. `SentBackWorkTest` covers which merges and approvals count.

`FinalAskOnMigratedInstallTest` lands a rework on the approval of its first head: the container's watcher and GitHub reader run over recorded answers, and the landing job over a bare remote. It dismisses the review, deletes the comment and sends the first head back, each before the landing, while git prepares the merge and while CI runs on it.

It also changes one part of the dependency and adds a protected path. `DependencyDecisionOpenTest` covers which answers count, an approval withdrawn or a part of the change sent back on a clean merge of main, a forge that does not answer and a busy lock.

`FinishLandingHandlerTest` lets the job itself find that main landed, also when the landing job settles the attempt during that read. It kills the job before each forge write, and after the close, the comment and the delete. It reports the merge before and after the bound, locks the database before and after the hour, and covers the branches and tasks that stay. `LandingAttemptsTest` opens an attempt again after each outcome and in a new turn while it is open.

For the round behind a landing (#6157), `HandReadyHeadTest` hands a head over again and replaces it, and `LandingAttemptsTest` follows the round through new turns and a landing that settles after the head left the queue. Both also write rows as the release before does after a rollback. `FileBudgetFollowUpTest` judges the landed head again before its follow-up task is filed, and lets the release before start a refused attempt again for a later round.

`MergedHeadTest` forces each CI answer, redelivery, lost turns and an edit before the push, during it, before the first read of the merge and after it. It also protects the merge, makes it unreadable, and changes the task and the pull request during the last protected-path check.

`MergedHeadTest` also ends the turn and calls each release during the push, and puts the branch back after it. `GitHubLandingReadsTest` changes each part of the content digest, pushes without changing it and tells Intakt's own pull requests from those of another bot, the Maintainer's App and a person.

`WatchPullRequestsHandlerTest` lists a merge during its turn, ends the turn on failed CI and finds the head queued. It also delivers the message only after the round of the merge started, in three orders. `ReviewUnlandedMergeHandlerTest` covers a replaced head, a running listing, an unchanged listing before the message and a second delivery. `StatusOfALandingMergeTest` lists the merge of a change with an owner ask during its turn, runs the label pass and lands it on green CI.

`LandingPreparationTest` also pushes and lists the prepared merge through `QueuePushedHead`, pushes another merge with the same parents, and forces a replacement push or listing between git's merge and the record. Command and board tests cover the displays. `QueuePushedHeadTest` and `WatchPullRequestsHandlerTest` exercise push handling, recovery and a listing of the prepared merge before and after the record.

`QueuePushedHeadTest` also forces the landing job's record onto a second connection while a push of that commit is decided, and `HandReadyHeadTest` and `LandingSlotMergedMigrationTest` leave a merge of an earlier turn in the row as an older release would.

## Requests a verdict raises

The owner can also be asked about a protected head as soon as a verdict shows the need ([details](handed-to-intakt.md#a-request-a-verdict-raises)). The landing step still refuses every protected head.

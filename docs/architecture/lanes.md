# The build lane: state machine, build slots, review cap and in-flight limit

## In short

Each task in the build lane is a `lane_task` row moved by the Workflow state machine `lane_task`. `intakt:lanes:fill` queues one `FillBuildSlot` message per build slot for each project with a weekly share above 0.

A queue worker asks those projects for their next task and gives a free slot to an urgent task first, otherwise to the project furthest behind its share in builds started this week, never two slots on one branch. A slot is given out only when a project has eligible work and, for a new task, room under its in-flight limit.

Once a claim commits, the worker queues one build of that task ([The build of a taken claim](#the-build-of-a-taken-claim)). When that build ends, its task moves on and its slot takes the next task ([The slot after the build](#the-slot-after-the-build)). `intakt:lanes:release` parks a task that cannot start and lets its slot take the next task.

Every slot write, its task's move and its charge to the `build_start` ledger share one transaction, so a killed consumer leaves nothing half done. A fill leaves its slot free while the heads waiting for a reviewer (CI finished and green, not held up by main's boot) fill the review cap (`intakt.lanes.review_cap`, 2 by default), and while a pause or a drain is in effect (a pause named first); a slot already holding a task keeps it.

A project's new tasks wait while its open pull requests reach its in-flight limit (`heads_in_flight`, its build slots when unset, 0 for off); reworks and merges of main still start. Measured expiring room lifts the limit for a fresh build; an unknown room, which is every install's until live readings are stored, keeps it.

The review lane keeps pushed heads in a queue, one per change; a head whose CI is pending stays there and holds nothing, and a head that conflicts with main leaves it before any CI read, back to the builder or with one notice. The watcher queues each pushed head.

An admission step chooses heads under one lane lock (a confirmed blocker first, then finished CI, then a head pending for 30 minutes by age) and leaves them queued, so a round start that never commits leaves them for the next turn; a head with no CI run for 10 minutes has its pull request read once, nudged once, then handed to the Maintainer.

Other modules reach the step per project through `Contract\ReviewLaneAdmission`; the watcher's tick asks it with the install's free review slots, and starts a round only on a head it admits, on finished CI or by age ([The review lane's queue](#the-review-lanes-queue)). A round holds its slot until it ends: a verdict, a failed judging, a newer push, a close, a hand-over or a stall at its wait ceiling ([Review slots](#review-slots)).

A head whose change used its review cycles (`intakt.lanes.review_cycle_limit`, 4 by default) is handed to the Maintainer instead of chosen, or instead of started when its round start counts again. A head past the review size limit is handed over before its CI is read. Where Intakt publishes its reviews, each gets an `error` `intakt/review` status and a one-line comment naming the hand-over.

The `Core/Lanes` module holds the state machine of a task in the build lane (plan T56, issue #4166, part 1 of #1568) and the two admission rules of the build lane: the review cap (issue #2573) and the limit on all heads in flight (issue #2574).

The build slots on Messenger are built (plan T56, issue #4167, part 2 of #1568), and so are the release of a slot whose task cannot start and the recovery of a killed consumer (issue #4168, part 3 of #1568), urgent work first in the fill (issue #4297), and the fill waiting while the review cap is full (issue #4497, part 1 of #1570).

The fill holds new tasks at the in-flight limit (issue #4460, part 2 of #4417, [In-flight limit](#in-flight-limit)), and lets expiring room lift it (issue #4544, part 3 of #4417).

The `urgent` exception to the review cap is built (issue #4547, part 1 of #4498), and so are pause and drain in the fill (issue #4499, part 3 of #1570, [Pause and drain in the fill](#pause-and-drain-in-the-fill)); the owner places a pause with `intakt:pause` (issue #4637, part of T69) and a drain with `intakt:drain` (issue #4638); a drain over two hours old is an owner notice ([below](#a-long-drain-is-an-owner-notice)). The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

## The task's state machine

`Domain\LaneTask` is the Doctrine entity of one task in the build lane (table `lane_task`, migration `Version20261128100000`): a UUID, the project, the issue number, its place and, once a release parked it, why it waits (below), with one row per project and issue (a unique index). The `Workflow` component's state machine `lane_task` (`Infrastructure\LaneTaskStateMachine`, declared with `#[AsWorkflow]` and one `#[Transition]` constant per transition, names taken from the `LaneTaskState` and `LaneTaskTransition` enums) moves it. `Infrastructure\LaneTaskMarkingStore` reads and writes the place through `LaneTask::place()` and `moveTo()`, so the place is the row's `state` column: a task loaded again, also by a restarted consumer, continues from its stored place, and each change is stored when the entity manager flushes.

| Transition | From | To |
|---|---|---|
| `start` | `waiting` | `building` |
| `park` | `building` | `parked` |
| `resume` | `parked` | `building` |
| `push` | `building` | `pushed` |
| `fail` | `building` | `failed` |
| `send_back` | `pushed` | `waiting` |

A new task is `waiting`. A pushed task that is sent back for a rework takes `send_back` and waits for a slot again, keeping its one row; `failed` is the only end place. Any other pair is refused: `can()` answers false and `apply()` throws `NotEnabledTransitionException`, leaving the place as it was. `bin/console workflow:dump lane_task` draws the machine.

The fill applies `start`; a [release](#release-and-recovery) applies `push`, `fail` or `park`, by how the build ended ([The slot after the build](#the-slot-after-the-build)). A parked task keeps why it waits in the nullable `waits_because` column (migration `Version20261129100000`, `LaneTask::recordWhyItWaits()` and `whyItWaits()`); nothing applies `resume` or `send_back` yet.

## Build slots

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and, while it holds a task, the id of that `lane_task`, the project and the branch, or none, `on_expiring_room` ([The lift](#in-flight-limit)), and a nullable mark `past_review_cap_start` with its count `past_review_cap_older_starts` (migration `Version20261207110000`, [below](#the-mark-past-the-cap)).

The rows appear on a slot's first use, so a changed count needs no migration: a slot that is filled with an empty order, an incomplete queue or no task the work source picks still gets its free row.

`intakt:lanes:fill <project>` (`UseCase\FillBuildSlot\FillBuildSlotsCommand`) only queues fills: for each configured slot it dispatches one `UseCase\FillBuildSlot\FillBuildSlot` (a project and the slot number) per project with a weekly share above 0 (`Domain\ProjectsWithAShare`).

It refuses a project that is not configured (`intakt.watcher.projects`) without dispatching anything; the project is only checked. The message is routed to the `async` transport, so queue workers give out the slots in parallel. It is started by hand, not on a schedule, because a claimed rework builds nothing yet and keeps its slot (#4688).

**One fill per project.** The handler does not read the message's project, but the release before this one does: it fills the slot from that project only. One fill per project keeps every queued fill usable if the install is rolled back inside the rollback window (`docs/design/02-principles.md`, Add, don't move).

A fill that finds its slot taken asks no project, so the extra fills ask nothing once the slot is taken; while the slot stays empty, each of them repeats every project's lookup, up to N squared work-source calls for N projects with a share.

`FillBuildSlotHandler` ignores a slot number below 1 or above the count and opens slot 1's row (the admission lock, below) and the slot's own. Each walk over the projects starts only while the slot is free, no pause or drain is in effect ([below](#pause-and-drain-in-the-fill)) and the review cap does not refuse every build ([below](#the-review-cap-in-the-fill)).

It orders the projects with a share above 0 by `ShareStanding` over `BuildStarts::thisWeek()` ([Weekly shares](#weekly-shares-and-the-build-start-ledger)) and asks each for its first pick, `WorkSource::nextWork(project, free, passedOver)` (`UseCase\FillBuildSlot\Walk`).

Past a full review cap it asks each for its first urgent pick ([below](#the-review-cap-in-the-fill)).

**Urgent work first.** Projects whose current pick is `TaskPriority::Urgent` (the `priority:urgent` label, carried on `Task::$priority`) are tried first, in standing order among themselves, then the others in standing order. The first project with an eligible task takes the slot, and the walk claims its first pick without asking again. A project that steps aside (below) gets a new pick, so its standing follows that pick. A slot is given out only when a project has eligible work.

Each pick goes through T47's order and its checks before a pick (write access, an item changed since its listing, a failure for good). `passedOver` starts with the project's tasks in a place other than `waiting`, so they cost no forge call.

A pick of `nothing`, or a source that offers a passed-over task again, means the project offers nothing: it leaves the order, its share goes to the others, and the next project is tried. With no project left, the slot stays free.

For the task picked, the handler records a `waiting` row if the lane lacks one, then in one transaction (`Infrastructure\BuildSlots::inOneTransaction()`) takes the admission lock, claims the slot, checks the review cap again, reads the task's row again under a row lock and, when it is still `waiting`, checks the expiring room again for a task past the in-flight limit, runs `confirmStillFurthestBehind()` and records a start on expiring room.

It then marks an urgent build that starts past a full review cap ([below](#the-mark-past-the-cap)), applies `start` and commits.

Otherwise the transaction, with the claim, is rolled back.

A task that is not `waiting`, or that another slot already holds, is added to `passedOver` and the next pick is asked for.

The slot is written before the task is read because SQLite has no row lock: the claim, as the transaction's first statement there, takes SQLite's write lock, so no other slot's commit can land between the read of the task and the claim.

**Admission by standing.** `BuildSlots::lockAdmission()` locks slot 1's row with `SELECT ... FOR UPDATE` on PostgreSQL, MySQL and MariaDB, so claims of any slot pass the standing check one at a time, each after the start before it committed. On SQLite it writes nothing, so the claim still takes the write lock first.

The lock is taken before the claim, so no claim holds a branch's unique index entry while it waits for the admission row. Otherwise a claim of slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1 (a deadlock).

`confirmStillFurthestBehind()` reads the clock once and uses that instant for both `thisWeek()` and `BuildStarts::record()`, so a claim checked at Sunday 23:59:59 UTC is charged to that week, not to Monday. For an urgent task the standing covers the projects whose first pick in this walk was urgent; for any other task, the projects not found empty in this fill. An urgent start is charged to the ledger like any other.

A project no longer first (another slot started its task after this fill read the order, or the week turned and the standing started again) is outranked: the claim and its start are rolled back and a new walk asks again, at most once per slot and once more for the week turning.

A project whose urgent task is lost (another slot took it, or another slot holds its branch) and whose next task is not urgent steps aside within the same walk while another project's first pick in the walk is urgent.

`Walk::picking()` makes that next task its pick, so the project waits behind the urgent projects and takes the slot with it only when none of them takes the slot. A new walk would ask for the lost urgent task again, so stepping aside never starts one.

A slot freed and started again meanwhile can outrank the fill each time, so a fill still outranked after those reads throws `SlotStillOutranked`, a `RecoverableMessageHandlingException`, and Messenger brings the message back instead of acknowledging it while eligible work waits.

Tests of the admission, on SQLite: `FillBuildSlotHandlerTest` covers the project furthest behind, nothing to build, share 0, each project asked once per walk, no project asked for a taken slot, a name of digits, the forced-order outranked claim and a fill outranked in every walk given back to Messenger.

It also covers urgent work before the share order, a high priority task in the share order, two urgent projects in standing order, two slots taking the urgent task and then the share order, and the forced orders where another slot takes a project's urgent task.

Its week tests are the midnight crossing in `testAStartIsChargedToTheWeekWhoseStandingAdmittedItWhenTheClockCrossesMidnight` and the week turning during the only slot's pick in `testTheOnlySlotTakesTheTaskOfTheNewWeeksLeaderWhenTheWeekTurnsDuringThePick`.

`FillBuildSlotOnTwoConnectionsTest` runs two slots and two projects on two connections to one SQLite file, in forced order: the urgent task takes the first slot and the share order the second, and an urgent claim outranked by the other connection's urgent start takes the other urgent project. Its hold cases are listed under [Tests](#tests).

`FillBuildSlotLockOrderTest` records the handler's statements: in the claim transaction the admission lock comes before the claim on PostgreSQL, MySQL and MariaDB (CI `persistence`), and on SQLite, where the lock writes nothing, the claim is the transaction's first statement.

`tests/Core/Lanes/Infrastructure/BuildSlotsAdmissionLockTest.php`, on SQLite and in CI: a second admission on another slot is refused while the first is open, and goes through after its commit or rollback; a claim on slot 1 of the branch an open admission holds is refused while it is open and loses the branch to the unique index after its commit. On SQLite the second claim meets the write lock; on the other engines (CI) the admission row, where PostgreSQL may refuse with `55P03`.

**One task per branch.** A rework is built on the head branch of its pull request, which the work source hands over with the task (`Task::$reworkBranch`, from the branch listing that made it a rework). Two tasks that rework one pull request, or two pull requests against different bases from one head, share that branch, so `Domain\Branch::of()` names it `head-sha256/<SHA-256 of the head branch, lowercase hex>` for a task with an open pull request and `issue/<n>` otherwise. The head is stored by its digest, never as written, because the unique index inherits the column's collation: under a case- or accent-insensitive one (the MySQL and MariaDB default) `fix/API` and `fix/api` would count as one branch. The digest also fits the 255-character column whatever the head's length. Each form has its own prefix, so no head name spells another form. Every write is a plain statement that works on SQLite, PostgreSQL, MySQL and MariaDB (no `ON CONFLICT`, no `UPDATE` that reads its own table): a new slot or task row is inserted and a duplicate ignored, and `Infrastructure\BuildSlots::claim()` sets the slot's task (its id read from `lane_task` by the statement itself), project and branch only where the slot is still free. The unique indexes on `build_slot.task`, on `build_slot (project, branch)` and on `lane_task (project, task)` decide between two workers that both read before either wrote, whatever the isolation level: the loser's claim fails with a unique violation, outside any open transaction, and counts as a lost claim, so that slot moves on to the next task of its order instead of being retried. A lock wait or a deadlock (Doctrine's `RetryableException`; on SQLite a database that stays busy past the connection's busy timeout) is not a lost claim, because nobody may hold the task: the transaction is rolled back and the refusal is what the handler gets, also when the engine already ended the transaction (InnoDB rolls back a deadlock victim) and the rollback fails. After a refused `COMMIT`, and only then, the driver's own transaction is rolled back too, because SQLite keeps it open while DBAL counts it as ended ([upstream report](../../upstream/dbal-failed-commit-leaves-transaction-open/REPORT.md)). The task is not added to `passedOver`, and the slot starts its fill again (`passedOver` read afresh, the slot checked for free, then the pick asked for again). The third such refusal while handling one message is thrown, so Messenger retries the message. The slot number is a `BIGINT` column, so the table sets no limit of its own on `intakt.build.slots`. A slot is freed only by a release (below).

The fill passes `Branch::of()` the branch a fresh build will push, `intakt/issue-<n>` (`BuildClaimedTask::freshBranchOf()`), so a fresh build's key is that branch's digest too, and a fresh build and a rework of its pull request cannot hold two slots. The fill never asks for the `issue/<n>` form above.

PostgreSQL waits for the admission lock without limit by default. With a `lock_timeout` set, its timeout (SQLSTATE `55P03`) is no `RetryableException` in DBAL, so the handler's immediate retry does not catch it, and Messenger retries the message.

**Order inside one project.** Within one effective priority the pick takes a rework of a sent-back head (change request or failed check) before a merge of main, and that before other work on an open pull request; all of it goes before a new task. Inside each kind the pull request more open tasks wait on goes first, then the lower number, with no milestone order.

`QueueOrder` holds it, with the kinds from `KindsOfReworks` ([Work intake](work-intake.md)); `QueueOrderTest` forces each order, and `ShowQueueOnTheContainerTest` shows and picks it on recorded forge answers. Not built yet: effective priority (aging), the class order and the critical path, so within one priority and kind the waiting tasks and the number decide.

## Pause and drain in the fill

Built in issue #4499 (part 3 of #1570). `UseCase\FillBuildSlot\BuildHolds` reads the install-wide holds through the Budget module's `Holds::sharedInEffect()` and keeps only `pause` and `drain`. A back-off is left to the call a build makes, not to the slot.

**Where the holds come from.** `intakt:pause <until>` and `intakt:drain <until>` write the owner's pause and drain to Budget's `budget_owner_hold` table, and `intakt:resume` and `intakt:undrain` delete one each, leaving the other (issues #4637 and #4638, [Measured use](measured-use.md#cooldowns-shared-holds-and-outage-notices)). `sharedInEffect()` reads that table beside the appended `budget_shared_hold` on every call, so each of the reads below sees a hold or a lift committed before it, with no change in Lanes.

**Pause wins over drain.** Both stop admission the same way; `BuildHolds` names `pause` when both are in effect, whichever was placed first, as the reference loop does. The start guard keeps its own order (drain first, because a drain also stops merges).

**Two checks, as for the cap.** Each walk reads the holds first, after the slot is found free: a hold (`BuildHolds::contendersUnlessHeld()`, with `BuildsHeld` thrown by `stopIfHeld()` before each lookup, the urgent search's listing read and picks past a full review cap included) leaves the slot free, asks no work source, urgent work included, and logs one `info` line, `A build slot stays free while a hold stops new builds.`, with the slot and the hold.

The walk reads the holds again before each project's lookup, and before a new pick after a lost claim, so a hold committed while a project was asked stops the next lookup: the walk ends with the same line and no claim.

The claim reads the holds again inside its transaction, right after the claim and beside the review cap, whose refusal it goes before (`BuildHolds::refusal()`). A hold found there is `Claim::OnHold`: the transaction rolls back (no slot, no task move, no mark, no `build_start` row) and the next walk reads the hold, logs it and ends the fill.

On SQLite the claim holds the write lock by then, so a hold committed after the walk's check is seen, and one placed later waits for the commit. A hold that lands after a claim committed counts as placed after that start: the slot keeps its task until its build ends.

On a row-locking database the hold writer does not wait for the admission lock. A claim that read the holds before a hold committed counts as a start made before it and keeps its slot; a claim whose read comes after the commit sees the hold and refuses, because each statement sees the rows committed before it starts.

The review lane reads no hold, so it goes on during a drain; only a deploy that found the install idle holds new rounds back, at every round start ([below](#a-deploy-closes-review-admission-at-its-final-idle-check)).

### The owner's full queue in the fill

Built in issues #6323 and #6335. `BuildHolds::waitsForTheOwner()` holds back one task and never the walk. Right before a claim, after the limit on heads in flight, it asks `OwnerCapOnBuilds::commitThatDefers()` about a fresh task ([Builds at the cap](handed-to-intakt.md#builds-at-the-cap)). A deferred task counts as `Claim::Lost`, so the project's next pick can take the slot, and it is asked about again at the next fill.

It logs `A build that needs the owner waits while the owner's places are taken.` each time and sends [one notice](notifier.md#callers) for each commit that showed the need. A rework is never asked about.

### A deploy owns its drain

Built in issues #4740 and #4741 (parts 1 and 2 of #4716, plan T69). `Budget\Infrastructure\DeployOwnership::whileOwned()` runs its work while it holds an exclusive, non-blocking `flock()` on `intakt-deploy.lock` in `%kernel.share_dir%/deploy` (`config/services.yaml`), a local directory every process of one install shares through `APP_SHARE_DIR`. It makes the directory only then, so a bad path reaches the caller, and never removes the file, since a new file would let two processes lock different files.

It opens the file with mode `ce` (close-on-exec) and calls `flock()` itself, not Symfony Lock's `FlockStore`, so a command the owner execs does not inherit the lock. The lock is released when the handle closes or the owner dies, `kill -9` included: recovery needs no cleanup.

Another holder throws `DeployInProgress`; a directory that cannot be made, a file that cannot be opened or a lock that fails otherwise throws `DeployLockUnreadable`.

`intakt:undrain` deletes the owner's drain and then removes a deploy's review admission mark ([below](#a-deploy-closes-review-admission-at-its-final-idle-check)) inside `whileOwned()`, so no owner takes the lock between the check and the delete. It prints either failure and exits 1 with the drain in place, as it does for a mark it cannot read, which it reads before the delete; a mark it cannot remove after the delete (`DeployMarkUnusable`) also exits 1, with the drain lifted and rounds still held back.

`intakt:drain <until>` reads its end first, then writes it with `DeployReviewAdmissionMark::placeAnOwnersDrain()` inside `whileOwned()`, so a drain never replaces the end of a running deploy's drain: while another process holds the lock, or the lock cannot be checked, it prints the same failure, exits 1 and writes nothing. A deploy that starts meanwhile places its own end only if it gets the lock by its final `claim()` attempt, which can run just after the two-second deadline.

A round start that probes the lock for a stale mark holds it shared for that probe only; an undrain or a drain in that instant is refused like one during a deploy.

A deploy takes the lock with `DeployOwnership::claim()` and places its drain inside the work. An undrain holds the lock only through its delete and mark removal, so `claim()` retries every 50 ms for up to two seconds on the `MonotonicClock`: a deploy that starts during the lift drains after it.

Each sleep is capped at the time left; after it the claim always tries once more, even when the sleep overshot the deadline, and is refused only if the lock is still held then. A lock still held throws `DeployInProgress` (`Another deploy is running`); one that cannot be checked fails at once. Its caller is `DrainedDeploy`, the deploy command (`intakt:drain --wait`).

`DeployDrainTest` runs separate processes (`Fixtures/deploy-owner.php`) on one SQLite file and one share directory: an owner on the container's `DeployOwnership`, a deploy that claims and drains, and a lift that holds the lock until the test's word. The test waits for each one's report, so the order is forced.

It covers undrain against a live owner or deploy and after a kill (also with a running child), a drain refused while a deploy holds the lock, the same drain taking its end once that deploy ended, a drain refused with a lock folder that cannot be made, a second deploy refused before it drains, a deploy that waits through a lift or an earlier deploy's end, and bad lock paths.

`DeployOwnershipTest` steps a test clock to the deadline's edge and probes `isTaken()` from a second handle.

### A deploy waits only for running builds

Built in issue #5130 (part 1 of #4969, plan T69). `Budget\UseCase\Drain\DeployIdle::isIdle()` reads every held claim through `Lanes\Contract\CurrentBuildClaims::held()` and asks `Build\Contract\RunningBuildClaims::isRunning()` about each. A held slot whose build is not running, such as a slot kept for a parked rework, counts as idle.

`closeReviewAdmissionOnceIdle(<seconds>, <token>, <stop>)` reads again every second on the `MonotonicClock` until no held claim's build runs, then closes review admission ([below](#a-deploy-closes-review-admission-at-its-final-idle-check)) and answers `IdleWaitEnd::Idle`. A failed read or check ends the wait with its failure. Its caller is `DrainedDeploy`, the deploy command (`intakt:drain --wait`) (#4970).

**The held claims.** `Infrastructure\SlotCurrentBuildClaims` reads slot, project, task and claim moment (`claimed_at` back to a UTC time to the microsecond) of every held slot in one transaction. On PostgreSQL, MySQL and MariaDB it takes the admission lock first (`BuildSlots::lockAdmission()`), so an admission still open commits or rolls back before the read.

On SQLite the read sees what was committed: an admission that held the write lock before a hold committed has committed too. A slot held without a claim moment (written before claim moments) is left out, because `holdsClaim()` never lets a build of it start.

**The running marker.** `Build\UseCase\BuildTask\ClaimRunLock` is a `LockFactory` lock per exact claim (`build-claim-running-<sha256 of the length-prefixed project, task, slot and claim moment>`) on the shared file lock store. `BuildClaimedTaskHandler` takes it under the per-task lock, before its claim check under that lock, and gives it back on every exit from the run, a throw included.

`isRunning()` tries the marker without waiting and gives it back at once when it got it, so the handler takes its marker waiting: only such a probe can hold it then. The marker belongs to the claim, not the task, because the per-task lock can outlive its claim.

**A build still in the queue** (issue #5185). A claim whose message still waits has no marker, so it counts as idle too. Once the handler holds the marker, and before it builds, it asks `DeployReviewAdmission::startWhileOpen()` ([below](#a-deploy-closes-review-admission-at-its-final-idle-check)) with a closure that does nothing. The build runs after that call, never inside it, so the round-start lock is not held for a build.

Either the deploy's final idle read sees the marker, or the handler finds the round-start lock busy or the mark closed. A refusal becomes `ClaimedBuildHeldBack`, a forced recoverable Messenger failure: the message comes back every ten seconds, the slot stays held, and no step, end or finished mark is written. An owner's drain alone refuses nothing here.

A hold-back uses up none of the build's retries. Messenger counts forced retries too, so the listener `KeepRetriesOfHeldBackBuild` stamps the message with one retry less just before `SendFailedMessageForRetryListener` adds one. A build held back many times that then meets a short failure, such as a database a deploy's migration locks, still gets all of the transport's `max_retries`. Failures between hold-backs add up as usual.

`QueuedBuildDuringADeployTest` forces each order: a queued build delivered after the mark closed starts only once the drain is lifted, one that took its marker before the idle read keeps the deploy waiting, and the round-start lock is free while a build runs. It also delivers a build held back three times that then meets one failure, and `KeepRetriesOfHeldBackBuildTest` checks the count and the delays.

`DeployDrainTest` covers it across processes: the fixture role `--hold-a-build=parked` holds slot 2 with no build and the deploy reports `idle` at once; `--hold-a-build=running` holds the marker until the test's word, and the deploy reports its first sleep (`waiting`) before the test lets the build stop, then `idle` with the slot still held. A deploy whose read fails gives the deploy lock back and leaves its drain for `intakt:undrain`.

### A deploy closes review admission at its final idle check

Built in issue #5131 (part 2 of #4969, plan T69). Each pass of the wait first checks the stop (a `Closure(): bool`, which wins) and the deadline (`<seconds>` after the start). Either one ends the wait as `Stopped` or `DeadlinePassed`, with nothing written.

Otherwise the pass tries the review round-start lock (`Budget\Contract\DeployReviewAdmission::ROUND_START_LOCK`, the lock `ReviewSlots` takes) without waiting; a busy lock is one more pass. Holding it, the pass reads idle, then checks the stop and the deadline again, since either one reached during the read wins over idle and nothing is written. Only then does it close the mark, and it checks both once more: one reached during the write takes the mark back (`reopen()`) and answers `Stopped` or `DeadlinePassed`.

The pass gives the lock back after that check. Sleeps happen outside the lock, capped at the time left.

**The mark.** `Budget\Infrastructure\DeployReviewAdmissionMark` keeps `review-admission-closed` in the deploy lock's folder (`%kernel.share_dir%/deploy`), a JSON object `{"drain": <token or null>, "closed": <bool>}` written with Filesystem's atomic `dumpFile()`. Every change of it and of the owner drain happens under the round-start lock:

- `placeTheDeploysDrain(<end>)` writes a fresh random token with `closed: false`, then places the drain, and refuses over an earlier deploy whose command may still run (below). The deploy passes that token to `closeReviewAdmissionOnceIdle(<seconds>, <token>, <stop>)`.
- `placeAnOwnersDrain(<end>)`, used by `intakt:drain` under the deploy lock, rewrites an existing mark with `drain: null`, keeping `closed`, then places the drain. A drain the owner places, also within the same second and with the same end, so no longer counts as the deploy's.
- Both read the mark first. An existing mark is written again unchanged before the drain moves, and its new state only after the drain. A mark that cannot be read or written fails with no drain placed.
- A process that stops between the drain and the mark leaves the earlier mark, which holds rounds back while a drain is in effect (fail closed). With no earlier mark, the new one (never closed) is written first and removed again when the placement fails.
- `close(<token>)` writes `closed: true`, keeping the token only while the mark still carries it; after an owner's drain during the wait it writes `drain: null`.
- `liftTheDrain()`, used by `intakt:undrain` under the deploy lock, reads the mark, deletes the drain and removes the mark after, so a delete that fails leaves admission closed and a round start never runs between the two.

**A deploy after one that did not lift its drain** (issue #5185). `placeTheDeploysDrain()` runs under the deploy lock, so the deploy an earlier mark names has ended. When that mark is closed, names a deploy's drain and a drain is in effect, that deploy's command may have started and may still run.

The placement then throws `DeployInProgress` in the same hold of the round-start lock, before anything is written: exit 1, with the earlier drain and mark as they were until `intakt:undrain`. An open mark (a deploy killed while it waited, so no command ran), an owner's drain and a drain no longer in effect are replaced (`DeployReviewAdmissionMarkTest`).

`closedByADeploy()` is false with no mark or an open one. A closed mark holds rounds back while the deploy lock is taken (`DeployOwnership::isTaken()`, a shared `flock()` given back at once), whatever happened to the drain, and after the deploy ended while it names the deploy's token and a drain is in effect (`OwnerHolds::inEffect()`). Otherwise the stale mark is removed and rounds go on, so a lapsed drain or an owner's drain lets the review lane go on.

Every read throws `DeployMarkUnusable` for a symbolic link (writing through it would replace its target), a folder or FIFO, content Intakt did not write, a mark that cannot be read, and a folder this user may not search, the mark's own or the nearest existing one above it (either answers every file as absent).

The mark is written or removed only after such a read, so a drain, an undrain or a deploy's placement then fails with the message, places or lifts no drain, and the path stays as it is. A round start's drain lookup that fails with a DBAL exception reaches it as `ReviewAdmissionUnknown` too.

**The round start.** `ReviewSlots::startInAFreeSlot()` reads `closedByADeploy()` under the round-start lock, before its slot count, and throws `NoFreeReviewSlot::whileADeployRuns()`. A mark or deploy lock that cannot be read reaches it as `Budget\Contract\ReviewAdmissionUnknown`; it logs a warning and throws `NoFreeReviewSlot::whileDeployAdmissionIsUnknown()` with the reason. `RoundStarts` catches both like a full count, so the admitted head stays queued and due for a later tick and counts no head failure.

**The other round starts.** The re-review after a rejected escalation, the dashboard's `ReviewStarts` and `ReviewChange::start()` (a local review from `intakt:review`, the MCP tool or the bench) count no slots, so they run their start inside `DeployReviewAdmission::startWhileOpen()`.

It tries the same lock without waiting, as the watcher does, reads `closedByADeploy()`, and throws `Budget\Contract\ReviewAdmissionClosed`, with the watcher's texts, while a deploy holds rounds back, the lock is busy or the mark cannot be read. `RunReviewRoundHandler` takes no lock, as the watcher already holds it.

Starts nest: the watcher's, the dashboard's and the re-review's dispatch reaches `ReviewChange::start()` through the forge's start handler. The shared `DeployReviewAdmissionMark` service counts this process's hold, so a nested `startWhileOpen()` runs under the outer hold without trying the lock again or reading the mark again. `ReviewSlots` passes its own hold on through `startUnderAHeldRoundStartLock()` (`DeployReviewAdmissionMarkTest`, `ReviewSlotsTest`, `StartReviewMessagesTest`).

Each caller wraps its whole start, so the lock is given back only after the round has committed. `EscalateRecurringP1Handler` takes it around the round's and the change's locks and their transaction, not inside them; a deploy's final idle read that comes after it sees the re-review (`EscalateRecurringP1Test::testTheReReviewCommitsBeforeTheRoundStartLockIsReleased`).

`EscalateRecurringP1Handler` turns the refusal into `ReReviewHeldBack`, a forced recoverable Messenger failure, so the escalation comes back and starts its re-review once the drain is lifted. The dashboard shows the message as an error line, and `intakt:review` and the MCP tool print it as a refusal (`StartReviewControllerTest`; `EscalateRecurringP1Test::testARejectionWhileADeployHoldsRoundsBackStartsNoReReviewAndComesBackLater`; `ReviewChangeTest::testALocalReviewWhileADeployHoldsRoundsBackOpensNoRoundAndSaysWhy`).

**Where the lock lives.** The round-start lock is a Symfony Lock `FlockStore` lock, a file under `var/locks` of the install (`config/services.yaml`), not under `%kernel.share_dir%`. A deploy's final idle check therefore guards round starts and queued builds only when it runs where the watcher's and the workers' `var/locks` is, as for the other file locks ([Queue recovery](queue-recovery.md)). The deploy command below runs it.

**The deploy command** (issue #5185, part 2 of #4970). `intakt:drain --wait -- <command>` runs `DrainedDeploy::run()`: inside `claim()` it places a drain that ends at `OwnerHoldEnd::last()` (9999-12-31 23:59:59 UTC), waits up to 4 hours for idle, runs `DeployProcesses`, then calls `liftTheDeploysDrain(<token>)`, which lifts nothing once the mark names another drain.

A failed command, the deadline and a stop (`DeployStop`: SIGINT, SIGTERM or a closed terminal's SIGHUP during the wait) lift the drain and exit 1. PHP cannot see that `nohup` had SIGHUP ignored, so under it a closed terminal ends the wait too. `not_cleaned_up` exits 1 and a thrown failure with a code other than 0, both with the drain left for `intakt:undrain` (`DrainedDeployTest`).

**The lift after the command** (issue #6260). Once the cleanup is confirmed, `DrainedDeploy` closes its DBAL connection, so the lift's first statement opens a new one. The command has no time limit, and one that restarts the database server leaves the earlier connection dead: without the close, a successful deploy ended as failed and stayed drained.

A lift that still fails is thrown on: the drain and the closed mark stay, and the deploy says to lift them with `intakt:undrain`. `DrainedDeployTest` restarts or stops the server while the command runs through `Fixtures/RestartableDatabaseServer`, a DBAL middleware whose earlier connections then fail every statement.

The drain has no end of its own, because the command has no time limit and builds must not start under it, nor under a process an unconfirmed cleanup or a killed deploy left. A forgotten one is a [long drain notice](measured-use.md) after two hours. `OwnerDrainCommandsTest` runs the command through the console.

`DeployIdleTest` (on `MockClock`) covers the deadline and the stop reached during the idle read, a read that reaches the deadline and outlives the drain, a stop during the mark's write, a deadline while a build runs, a round start holding the lock through the wait, and a failed read that gives the lock back; none leaves a closed mark.

`DeployReviewAdmissionMarkTest` covers `startWhileOpen()` (open, closed, busy, unreadable, nested, and a deploy's lock attempt during a start's open transaction that gets the lock only after the commit), lift, lapse, and a deploy's lift whose token a later deploy or the owner replaced, which changes nothing.

It also covers an owner's drain with the same end in the same second, an owner's drain before the mark is written and while the deploy runs, a round asked during the lift, a lift that fails, a mark or a placement that fails, a failed drain lookup, and each bad mark path (an unrelated file and a link whose target survives, a parent folder this user cannot search).

It also kills a forked process that places an owner's drain after the drain lands and before the mark changes, and shows that the deploy's closed mark still holds rounds back (`testAnOwnersDrainWhoseProcessDiesBetweenTheDrainAndTheMarkKeepsAdmissionClosed`).

`DeployDrainTest` shows across processes that `intakt:drain` asked before or after the final idle check is refused and leaves the deploy's drain holding rounds back, and that a drain placed once the deploy ended lets them start.

It also runs `intakt:drain --wait` itself, through `Fixtures/deploy-console.php`, a console whose cleanup sees only the test install's processes, with a command that ends on the test's word. While that command runs, `intakt:drain`, `intakt:undrain` and a second deploy exit 1 and change nothing; the first deploy then lifts its own drain. When it is killed there instead, its drain holds rounds back until `intakt:undrain` (issue #6260).

`DeployDrainTest::testARoundAskedToStartAfterTheFinalIdleReadIsHeldBackUntilTheDeployEndsAndItsDrainIsLifted` forces the order across processes: a round asked during the read (`--pause-in-the-idle-read`) is held back by the lock, one asked after `idle` and one after the deploy ended are held back by the mark, and one after `intakt:undrain` starts. `testAManualDrainAfterADeployClosedReviewAdmissionKeepsAdmittingRounds` keeps the manual drain's review lane.

### A deploy runs its command in a process group of its own

Built in issue #5231 (part 1 of #5184, plan T69). `Budget\UseCase\Drain\DeployProcesses::run(<command>, <output>)` starts the deploy's command and answers a `DeployRun`: its `DeployEnd` (`succeeded` for exit code 0, `failed` for any other, also when the command cannot be started, and `not_cleaned_up` when the group, or a process that left it, could not be shown to be gone), the process group's id and the marker. Its caller is `DrainedDeploy`.

**Launch.** Symfony Process starts `sh -c 'read -r _ && exec setsid -- "$@"' sh <command...>`, with the command as separate arguments and no time limit, because a deploy runs as long as it needs. `--` keeps a command whose name starts with a dash from being read as an option of `setsid`. The command inherits Intakt's environment plus `INTAKT_DEPLOY_MARKER`, a fresh random token per run; its output goes to `<output>`.

**Group tracking.** The launcher waits for one line on its input before it becomes `setsid`, so `run()` reads its process id while it surely still runs, then sends the line. `setsid` makes that id the id of the new session and process group, so a leader that exits at once still leaves its group, with every child it started, tracked.

**The known limit.** A descendant that starts a session of its own and also clears its environment leaves the group and the session and drops the marker, so the drain cannot find it. Nothing in Intakt can close this: a deploy command must not detach a process that way.

Overwriting the environment counts as clearing it: some programs write their process title over it, and Linux then shows the title in its place.

A descendant that leaves the group with `setpgid()`, or the session with `setsid()` while it keeps the marker, is stopped by the cleanup below. A leader ended by a signal is a failed deploy, and its group and marker are still kept.

**Group cleanup** (issue #5335, part B of #5232; the session in issue #5385 and marked processes in issue #5386, parts 2 and 3 of #5336).

Before `run()` returns, `DeployGroupCleanup::clean()` signals the group (`SIGTERM` once, then `SIGKILL` on every trusted round from 1 second on, or at once when a scan finds no live member) and scans the process table (`/proc/<pid>/stat`) every 50 ms, for at most 10 seconds on a monotonic clock. The deploy command itself still has no time limit; only the cleanup is bounded.

`DeployProcessScan` reads each entry's group, session (field 6) and start time (field 22) through `DeployProcessTable`; the group's id is also the session's id.

**Processes that left the session.** `DeployMarkerCheck` reads `/proc/<pid>/environ` of a process in another session and looks for the exact entry `INTAKT_DEPLOY_MARKER=<this run's marker>`. A live process with it (a detached process) is stopped like an outsider, described below. One whose environment lacks it is a stranger: it gets no signal and does not hold up the result.

Two kinds of process are strangers without that read:

- One that ran before the launch: `run()` lists the process table right before it starts the launcher (`DeployGroupCleanup::processesBeforeTheLaunch()`), and a process with the same pid, start time and session is not the deploy's.
- One Linux shows in session 0: a kernel thread, or a process whose session began outside this process namespace. No process can join a session, so no descendant of the deploy is there.

**An unreadable environment in an older session** (issue #5387). The environment of a non-dumpable process, a setuid one included, cannot be read. Such a process, or one whose environment reads as empty, is a stranger when its session has a member from before the launch.

That member must have the same pid, start time and session as in the listing before the launch. It is read again, after the process it vouches for. A process enters a session only by being forked into it, and Linux gives no new session the id of one that still has a member. So the deploy started nothing in that session.

A readable environment still decides first: a process of an older session with the marker is stopped. A running server can start such a process for the deploy and hand it the marker. That process is no descendant of the deploy, so if its environment cannot be read, it counts as a stranger.

A detached process gets its signals in every round, also when the round trusts neither the group's nor the session's id (see below), because its marker names the run by itself.

**Processes outside the group.** A live process of the session outside the group (an outsider) gets `SIGTERM` when a trusted scan first finds it and `SIGKILL` on every trusted round once 1 second has passed since that `SIGTERM`. A pid found with another start time is a new process with a grace of its own.

The grace starts only with a `SIGTERM` that `kill(2)` delivered, and the clock is read right after it, so a slow scan, status read or signal before it does not shorten the grace. If the signal is refused, or the status read right before it fails, the next scan that finds the process tries `SIGTERM` again, so `SIGKILL` is never its first signal.

`DeploySessionStop` sends these signals and remembers, for that cleanup only, each process it read in the session, the `SIGTERM` of each outsider and detached process, and whether a group `SIGKILL` found no process (`ESRCH`): such a group gets no further signal, because a process can join only a group that still has a member.

Right before each `SIGTERM` and `SIGKILL` to an outsider or a detached process, `DeployProcessScan::signalTheSame()` reads its status again and signals it only if it is live, with the session and the start time the scan recorded, so a pid another process took since the scan gets no signal.

`DeployProcessStatus::isTheSameProcessAs()` compares the session too, because a start time counts clock ticks (a later process can share it) and a process that calls `setsid()` keeps it. An accepted limit remains: the window between that read and `kill(2)`, because PHP has no pidfd to signal a process by identity.

**An id that is reused.** Once the session is empty, Linux can give its id to a new process, which can start a session or lead a group with that id. While any process is in the session, a zombie included, it cannot. Each round therefore first checks its scan (`DeploySessionStop::isStillTheDeploys()`) and goes on only in one of two cases:

- A process that an earlier trusted scan of this cleanup read in the session is still there, with the same start time.
- Nothing is seen with the id: no process of the session, no process of another session that has the id as its pid or its group, none whose status is unknown, and no pid that may have forked before its read.

In the second case a pid may have forked if it was gone at its read or its line showed session -1, also when the scan before read it in another session: a process of a new session can have taken that pid between the two rounds. So may a leader of another session that the scan before did not read as the same process.

Otherwise the round signals neither the group nor an outsider, only detached processes, and the next one scans again. The first scan has nothing to compare with, so it is trusted.

An accepted limit: this check runs once per round, on its first scan. A session or group that takes the free id after that scan can still be signaled in that round.

If the round's confirming scan reads processes of such a session, it remembers them as the deploy's, so later rounds signal them too, except the group once it was found empty. An id freed in an earlier round needs only the pid counter to reach it in that time, not to wrap around.

The check is conservative: if every process the cleanup knew ended between two rounds and left a new child behind, that child gets no signal, and the end is `not_cleaned_up` unless the child ends by itself in time. The same holds for the group's `SIGKILL` while the process table cannot be listed.

**A group id reused after the group was found empty** (issue #5389). Linux can then give the id to a new process, which starts a session or leads a group with it. The new group gets no group signal, and what happens to its live processes depends on their session:

- In a new session with the deploy's id, the end is `not_cleaned_up` while one of them stays, also when an unrelated program started it. The new session can be the deploy's: a child of a detached process can get the freed id as its pid and start a session with it. The cleanup reads no marker in a session with the deploy's id, so it cannot tell that child from a stranger, and reporting `succeeded` could leave it running.
- In another session, a process with this run's marker is a detached one. It is stopped by its pid, as above, and the end can then be `succeeded`.
- In another session, a process whose readable environment lacks the marker is a stranger, but the end is still `not_cleaned_up` while it stays. This false end is accepted: the check of the id (above) takes any process of another session with the id as its pid or group for a reuse, without asking about the marker. A second rule for an empty group is not worth it: Linux must hand out that one id again within the 10 seconds.

The result is conservative:

- A session with no member of the group and no outsider, or with only zombies that the deploy's user may signal, counts as gone once no detached process is left either. The leader's own end is kept, so a successful deploy stays `succeeded` and a failed one stays `failed`.
- A zombie is a process in state `Z` or `X` with `num_threads` (field 20 of `/proc/<pid>/stat`) of 1: only then does it hold no memory, run no thread, and wait only for its parent to reap it. A main thread that exited with `pthread_exit` also shows `Z` while its other threads still run, so a `Z` or `X` process with more threads is live: in the group it keeps the scan going, and outside it is signaled like any outsider.
- An outsider or a detached process whose start time cannot be read cannot be told apart from a later process with its pid, so it gets no signal and keeps the scan going.
- A live process of another session that is no stranger and whose environment cannot be read, or reads as empty, may be a detached one, so it gets no signal and keeps the scan going. Linux also shows an empty environment in the middle of an `exec` and once the main thread has exited.
- An unrelated process of another user, or a non-dumpable one of the deploy's user, can therefore still end a deploy `not_cleaned_up`: one that starts during the deploy, stays, and is in a session with no member left from before the launch, such as a new login. Nothing in the process table tells it from a deploy's process that called `setsid()`.
- A zombie of another session runs nothing, so it does not keep the scan going, whoever may signal it.
- A member that is alive keeps the scan going. So does a member whose status line cannot be read or parsed while its `/proc` entry still exists, because its liveness is unknown. A listed entry with no folder left is gone only if a signal-zero `kill()` to its pid finds no such process (`ESRCH`), since a folder whose metadata cannot be read looks the same.
- A process table that cannot be listed shows nothing to be gone, so the scan keeps going too.
- If the scan has not shown the group, every outsider and every detached process to be gone at the deadline, the end is `not_cleaned_up`, whatever the leader's end was.
- A null group, or one of 1 or less, is never signaled.

The listing and the status reads are not atomic: a member can fork after the listing and exit before its read, so its child is in no scan. Gone is therefore trusted only from a second, confirming scan that starts after a `SIGKILL` to the whole group, sent at once when an earlier scan finds no live member. Linux delivers a group signal also to a child forked while it is sent, and a killed member forks no more.

That `SIGKILL` does not reach an outsider or a detached process, so the same can happen again during the confirming scan. `DeploySessionScan::confirms()` therefore compares it with the scan before the `SIGKILL`, and the next round scans again when a pid it listed may have forked before its read:

- It is a zombie, of the deploy's session or of another one and no stranger, that the earlier scan did not read as the same zombie.
- It was gone at its read, or its line showed session -1 (Linux shows that while the parent reaps it), and the earlier scan did not read it as a stranger.
- It is a stranger that the earlier scan did not read as the same stranger, because it may have been the deploy's until it left the session with `setsid()` or dropped the marker with an `exec`, after it forked.

**A pid gone before its status read** (issue #5388) has no session, group, start time or environment to read. Nothing shows that it started nothing, so it may have forked. The rule stays: clearing such a pid could report `succeeded` while a child that no scan listed still runs.

It costs the round in the confirming scan, unless the scan before read that pid as a stranger. Once no known process of the session is left, it also does so in the round's first scan. No count of listings bounds this, only the 10 seconds. When every round meets such a pid, as on a busy host, the end is a false `not_cleaned_up`.

A limit remains for that stranger: only the number is compared. Linux can give it to another process within the same round, which needs the pid counter to wrap around in that time.

The `SIGKILL` must also have been delivered: `kill()` succeeded, or failed with `ESRCH` because the group has no process at all. Any other failure, such as `EPERM` for a member the deploy's user may not signal, leaves the scan after it untrusted.

`kill()` succeeds when it reaches any member, so a member of another user can survive it, fork after the listing and exit before its read. A zombie therefore counts as gone only if a signal-zero `kill()` to it succeeds or finds no such process; one the user may not signal keeps the scan going.

No round starts at or after the deadline, and a round that ends after it is not trusted. Each pause is 50 ms, or the time left if that is shorter.

The scan covers the tracked group, the processes of its session and the marked processes of every other session. The one descendant it cannot track is the known limit above: a session of its own and a cleared environment.

The scan sees only the entries the process table lists. A `/proc` mounted with `hidepid` leaves out other users' processes, and a listing without them looks like a group that is gone, so a member of another user is not seen. This differs from a listed entry whose status cannot be read, which keeps the scan going.

`DeployProcessesOnTheInstallTest` runs `DeployProcesses` in a separate process of a migrated SQLite install (`Fixtures/deploy-owner.php --run-deploy`) after the deploy's claim and idle check, with the stand-in `Fixtures/deploy-command.php`.

Its tests with real processes give the cleanup the real process table without the processes no one started from the test's install (`Fixtures/InstallProcessTable`, tested by `InstallProcessTableTest`), because other processes that come and go would end them `not_cleaned_up`. Two tests run the cleanup on the whole `/proc`, as `run()` does by default: a child outside the group, and a marked one in a session of its own, are killed, and the end is not asserted.

It covers the new session and group with the marker and the inherited environment, and a leader that exits right after its child reports (the cleanup stops the child, also after a failed or signaled leader). A group whose only member is a zombie, held unreaped by a parent without the marker in a session of its own, ends `succeeded`. A child that records `SIGTERM` and keeps running is killed before the result.

It also covers a child that left the group with `setpgid()`, or the session with `setsid()`, and reported both ids before the leader exited: it gets `SIGTERM` and is killed before the result.

The detached leader race is forced with real processes (`Fixtures/RacingLeaderProcessTable`): once a listing with the marked leader is captured, the leader forks and exits before that listing is returned. The scan shows neither, for the scan the cleanup begins with and for the first round's; the child is gone when `succeeded` is returned.

It also covers a live, an unreadable and a zombie-plus-live member in a fake process table, and a table that cannot be listed (`not_cleaned_up` once a mock clock passes the deadline), a program named `--version`, a command that cannot be started and one that exits with 3.

A live child missing from an empty fake table stands for a member the listing missed: the result is `succeeded`, and the test then sees the child gone within 5 seconds. A listed entry without a folder whose signal-zero `kill()` is refused ends `not_cleaned_up`.

An empty table with every `SIGKILL` refused ends `not_cleaned_up`, and listings that alternate between empty and a live member end `not_cleaned_up` at the deadline with no two `SIGKILL`s at one clock time.

The order of those listings is fixed (`Fixtures/AlternatingProcessTable`, tested by `AlternatingProcessTableTest`): the listing before the launch is complete, and from the cleanup's first scan on, every other one leaves out the processes that came after it.

A marked process that comes and goes that way is killed and the deploy ends `succeeded`, also beside a process with an unreadable environment that ran before the launch. The table holds only synthetic processes, so none of the machine's can change the result.

The tests build their well-formed synthetic status lines in one place, `Fixtures/ProcessStatLine`. `Fixtures/deploy-command.php` runs without the autoloader and loads it by its path.

A lone zombie the user may not signal, next to a group `SIGKILL` that succeeds, ends `not_cleaned_up`, and so does a live member that vanishes only once the mock clock reaches the deadline.

A fake member in state `Z` or `X` with two threads that the user may signal ends `not_cleaned_up` at the deadline, while the same member with one thread ends `succeeded`. `DeployProcessStatusTest` covers the parsing of the stat line, also a line without a readable start time.

Synthetic outsiders (`--cleanup-synthetic`) are never signaled for real; each signal is recorded, and `SIGKILL` removes the entry. A live outsider, and one in state `Z` or `X` with two threads, gets `SIGTERM` at once and `SIGKILL` after 1 second (`succeeded`); the group's first `SIGKILL` finds no process and is its last. A one-thread zombie outsider gets no signal (`succeeded`), unless the user may not signal it (`not_cleaned_up`); one without a start time gets none and ends `not_cleaned_up`.

An outsider that a slow group `SIGKILL` brings, or whose own `SIGTERM` is slow, gets `SIGKILL` a full second after its `SIGTERM`. One whose first `SIGTERM` is refused gets it again before any `SIGKILL`.

The forced orders: a change the stand-in prepares enters the table when a given signal goes out. The `SIGTERM`, or the `SIGKILL`, to outsider 4194311 hands pid 4194312 to a process of another session, with another start time or the same one, after the scan found it. The new process gets no signal: in the first case 4194312 is never signaled, in the second only the outsider that had the pid before got its `SIGTERM`.

An outsider that appears with the group `SIGKILL` before the confirming scan gets `SIGTERM` and, after 1 second, `SIGKILL`. One that takes every signal and is gone only at the deadline ends `not_cleaned_up`.

A process that forks after the listing in both scans of the first round, and is gone, a zombie, being reaped or in a session of its own at its read, costs one more round, which finds and kills its last child, because a zombie the first scan read is still in the session. A process of another session that ends during the confirming scan costs none.

A new session that has the deploy's id in the round after the last outsider's `SIGKILL` gets no signal and ends `not_cleaned_up`: with its leader, with only a child left, or with that child first hidden by a process gone at its read. A job of another session whose group took the group's id gets no `SIGKILL`. A new session leader elsewhere costs an empty session one round.

A group that takes the id once the group's `SIGKILL` found no process gets no signal and ends `not_cleaned_up` at the deadline: before the confirming scan and in a later round, in a new session and in another one, also when a marked process's child leads a new session with it. Such a child in another session gets `SIGTERM` and `SIGKILL` by its pid and ends `succeeded`.

Synthetic processes of another session cover the marker. A marked one gets `SIGTERM` and, 1 second later, `SIGKILL`, also when the confirming scan finds it first or another group has the deploy's id; a pid taken before either signal gets none. Another run's marker, a longer value or name, session 0 and a zombie cost neither a signal nor time.

An unreadable or empty environment, and a marked process without a readable status line or start time, end `not_cleaned_up` at the deadline without a signal. An unreadable process that the listing before the launch has with the same start time ends `succeeded`; with another start time it ends `not_cleaned_up`.

In a session whose member from before the launch still lives, or is a zombie, an unreadable or empty environment costs no signal and no time. It ends `not_cleaned_up` when that member's pid went to another process or the member left the session, and in a new session of its own. A marked process in the older session is killed.

A parent the confirming scan lists first, and reads as gone, a zombie or without the marker, costs one more round, which finds and kills the marked child it forked after that listing.

A pid gone at that read that started nothing costs one round too. When its child has no readable environment, the end is `not_cleaned_up`. So is the end when every listing names a new such pid (`Fixtures/ChurningProcessTable`), with the session empty or holding a zombie.

### A long drain is an owner notice

Built in issue #4632 (part 4 of #351, plan T69). Lanes reads nothing new for it: the Budget module's `OwnerNotices` reads the same two hold tables `sharedInEffect()` reads and adds a `DrainNotice` once the drains in effect, joined with the earlier drains that overlapped them without a gap, began more than two hours before its clock.

The Dashboard lists it on Waiting on you and counts it on Needs you and the You badge; it leaves on the first read after the drain ends ([Measured use](measured-use.md#cooldowns-shared-holds-and-outage-notices)).

## The review cap in the fill

Built in issue #4497 (part 1 of #1570); the urgent exception in issue #4547. `UseCase\FillBuildSlot\ReviewCapAdmission` reads `ReviewLaneHeads::waits()` and asks `Domain\ReviewCap` whether it admits a build. The cap is the container parameter `intakt.lanes.review_cap` (`LanesServices::REVIEW_CAP`, set in `config/services.yaml`); a value below 1 stops the fill with `ReviewCapMustBePositive`.

The count is install-wide, because the reviewers review every project's heads. A queued head whose CI a look found finished and green (`ci_finished_at` set, emptied when a later look finds it red or the watcher sends that commit back, [below](#the-review-lanes-queue)) is `ForReviewer` and holds the cap; any other queued head is `ForCi` and does not.

One finished head is the exception (issue #6133): a head whose boot retry waits because [main waits to be booted again](boot-step.md#the-boot-retries), after a refused download or its first timeout with an empty log, is `ForMain` and does not hold the cap. No reviewer can move it, and main's download may be refused without limit, so it could otherwise stop every normal build.

Heads in review are not counted yet: the lane's admission step (`AdmitToReviewLane`, below) leaves a chosen head queued until `takeAdmitted()` removes it in its round start's transaction, so a head whose round started has left the queue and the count.

The default of 2 is a builder's choice, since the design sets no number: one head in review beside one queued keeps a reviewer busy without letting built work go stale. Today, with heads in review not counted, two queued heads with finished, green CI fill it, while any number of queued heads still waiting for CI do not.

**Three answers.** `ReviewCapAdmission::admissionBeside()` answers `WithinTheCap`, `UrgentOnly` or `Full` (`UseCase\FillBuildSlot\CapAdmission`). With the cap full and no slot holding a live mark ([below](#the-mark-past-the-cap)) the answer is `UrgentOnly`: the walk asks every project for its first urgent pick and keeps only the projects that offer one (`Walk::isUrgentOnly()`).

**Urgent work behind normal work.** The work source orders work on open pull requests before an urgent new task, so an urgent-only walk passes over normal picks (`UseCase\FillBuildSlot\UrgentWork::pastNormalWorkIn()`). A pick that is already urgent, or none, reads nothing more. After a normal pick it reads `WorkSource::queue()` once: a complete listing adds every normal ready task to `passedOver`, so one more `nextWork()` reaches the urgent work.

An incomplete listing (a held task's pull request that could not be read, say) must not hide urgent work either, so the walk falls back to asking `nextWork()` again with each normal pick added to `passedOver`, one pick per normal task. The GitHub work source still offers an urgent task in that case ([Work intake](work-intake.md#pick-queue-and-failure-infrastructuregithubworksource)).

The search stops at no task, an urgent task or a task already passed over; a task offered again after it was passed over makes the project offer nothing (`Walk::refuses()` refuses any normal task left). Passed-over normal tasks are kept in memory only: no claim and no `waiting` row, so the next walk finds them where they were.

After a lost urgent claim (another slot took the task or holds its branch) the next pick passes over normal work the same way, so a normal rework behind the lost task does not hide the next urgent task.

With no urgent pick the cap is read once more: if a head left the review lane during the walk, the same fill starts a normal walk; otherwise the fill ends and logs the refusal below. With a live mark the answer is `Full`: no work source is asked, as before.

**Two checks.** The fill checks the cap before its walk. It checks again inside the claim's transaction, right after the claim, because a head's CI can finish between the walk and the claim. On SQLite the claim has taken the write lock by then, so the read sees every committed look.

In the claim the answer is read again (`CapAdmission::refusalOf()`). `UrgentOnly` admits an urgent task. It refuses a normal task of an urgent-only walk with `Claim::CapFull`, and a normal task of a normal walk (a head's CI finished during the walk) with `Claim::CapClosed`: the claim rolls back and the same fill starts an urgent-only walk, so another project's urgent work still starts.

`Full` refuses any task with `Claim::CapFull`: the transaction rolls back, so the slot stays free, the task stays `waiting` and no start is charged. `WithinTheCap` after an urgent-only walk (a head left the review lane before the same fill read the cap again) is `Claim::CapOpened`: the claim rolls back and the new walk starts normal work, with no mark.

`Claim::CapFull` ends the fill and acknowledges the message; it logs one `info` line, `A build slot stays free while the review cap is full.`, with the slot, the cap and the number of heads in flight. A cap that keeps changing between walks counts against the walks a fill may make, like an outranked claim.

### The mark past the cap

An urgent build started on `UrgentOnly` is marked: its claim records its `build_start` row, whose new nullable `slot` column only this release writes, and `BuildSlots::holdABuildPastTheReviewCap()` writes that row's id into the slot's new nullable `past_review_cap_start` column, in the claim's transaction, with the number of the slot's project's `build_start` rows that have no `slot` in `past_review_cap_older_starts`. The mark names the claim, not the task. `claim()` and `release()` clear both.

`BuildSlots::holdsABuildPastTheReviewCap()` reads a mark as live while its slot holds a task of the project of the marked `build_start` row and the number of that project's `build_start` rows with no `slot` is still the one counted. The count, not the order of the start ids, decides, because no start row is ever deleted while the version 7 ids follow a clock that may be set back.

The release before this change writes no `slot` and no mark. Any claim it makes for the marked project, on the marked slot (even of the same task) or in any other slot, writes such a row and ends the mark, so it cannot reproduce one.

Its claims for other projects leave the mark in place, except one that gives the marked slot to another project: that ends the mark, because the slot's project no longer matches the marked start's, whatever the counts.

Both counts and the match compare project names byte for byte (`COLLATE BINARY` on SQLite, `COLLATE "C"` on PostgreSQL, a binary cast on MySQL and MariaDB), so under a collation that ignores case a claim for `alpha` does not end the mark of `Alpha`.

The price, chosen on purpose, is at most one extra urgent build past the cap during a rollback; failing closed would let a stale mark block urgent work for good. The migration `Version20261207110000` only adds the three nullable columns (add, don't move).

A refused slot is filled again only by a later `intakt:lanes:fill` (or a release's fills) once a head left the review lane; nothing queues a fill when a head leaves. The fill attempts' log lines and the `build_start` rows are the ledger of what was refused and what started.

Tests, on SQLite: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotReviewCapTest.php` covers a normal pick refused while two finished heads of other projects fill the cap, heads waiting for CI that do not hold it, an urgent task starting past a full cap with its slot marked, a second urgent task waiting, urgent work starting in place of a normal task, and the next urgent task starting once the marked slot is released.

Also there: the same task claimed again by the older release, a claim of the older release in another slot ending the mark, also with a lower start id than the mark's, one for another project leaving it unless it takes the marked slot, a start of this release in another slot leaving it, and a refused slot filled once a head leaves.

`tests/Core/Lanes/Infrastructure/BuildSlotsCaseInsensitiveMarkTest.php` rebuilds the project columns with `NOCASE` on SQLite and covers an older claim for a project that differs only in case, before and after the mark, and one for the marked project itself.

The same file forces the orders where a head's CI finishes inside the pick (the claim rolls back with no start, or, with urgent work offered next, the same fill starts it past the cap).

It also forces those where a head leaves inside the pick (the claim rolls back and the next walk starts without a mark, or an urgent-only walk that found only normal work starts it), and where another fill commits its mark inside the pick (the second urgent claim is refused).

With a work source whose `queue()` is incomplete, the same file covers an urgent task behind a normal rework starting past a full cap with no row for the rework, only normal work leaving the slot free with no `waiting` rows, a normal task offered again ending the search, and an urgent rework lost to a branch held in slot 2, then a normal rework, then an urgent new task that starts.

With a complete `queue()`, an urgent task behind two normal tasks starts after two picks in all.

`UrgentWorkTest` covers a walk within the cap or with an urgent pick that reads nothing more, a complete listing passing over every normal task with one more pick, and the incomplete-listing search stopping at an urgent pick, a task offered again and no task. A pause or a drain placed during the first pick, while the listing is read or during a further pick stops the search with `BuildsHeld` before the next read.

## The build of a taken claim

Issue #4501 (part 1 of #4491). When `FillBuildSlotHandler::claimed()` gets a claim back from `BuildSlots::inOneTransaction()` for which `Claim::isTaken()` holds (`Taken`, or `TakenOnExpiringRoom`), so after the claim committed, it dispatches (through `ClaimedBuildQueue`) one `Build\Contract\BuildClaimedTask` (the project, the issue number, the slot, and `claimedAt`, the moment the claim wrote to the slot's `claimed_at`) on the command bus. A claim of a task with an open pull request (`Task::$reworkOf`) queues no build yet (#4688), so its slot stays held.

The message is routed to the `async` transport, so a queue worker runs the build and the fill ends at once.

A lost claim (the task or its branch already held, the task not `waiting`), an outranked claim, a claim rolled back on a unique index and a fill that finds its slot taken by another worker queue no build. A worker that stops between the commit and the send leaves the slot held without a build, until [the check for stranded claims](#stranded-claims) releases it.

A send that throws after the commit dispatches `ReleaseBuildSlot` with the reason `FillBuildSlotHandler::NOT_QUEUED` ("the build could not be queued") and rethrows, so the release parks the task and queues the slot's fills. A parked task only resumes, so the next fill claims the next waiting task. When the transport refuses the release too, the slot stays held, as after a stopped worker, until that check releases it.

`Build\UseCase\BuildTask\BuildClaimedTaskHandler` runs the task through `BuildTask::run()`, the use case of `intakt:build:task`, so its steps reach the ledger the same way ([Build task](build-task.md#started-by-the-build-lane)). When the build ends, the slot is released ([below](#the-slot-after-the-build)).

Before it builds, the handler asks `Lanes\Contract\HeldClaims::standingOf()` about its claim. A slot that no longer holds the claim taken at `claimedAt` (released, for example by `intakt:lanes:release`, or the task claimed again since) builds nothing and logs why.

The check also asks `WorkSource::stillLists()`, the pick's own rule: listed ready or held, steered (`SteeringCheck`), no open pull request, not failed for good. A task no longer eligible builds nothing and its slot stays held until #4689 gives it back.

A short listing or a read that could not answer throws the recoverable `ClaimedTaskListingShort`. `SlotHeldClaims` reads the slot again after that forge read, so a release during it builds nothing. A release during the build itself (`intakt:lanes:release`) does not stop the build: the task stays parked, and the release at the build's end finds the slot no longer holding the task and changes nothing.

**Redelivery.** The transport hands a message out again once its latest delivery time is older than its `redeliver_timeout`, which a long build passes.

Before any handler runs, `TrackedAsyncReceiver` skips such a copy while the original consumer still holds the row's delivery lock (`holdOrSkip()`), and skips a row that consumer settled during the fetch (`stillQueued()`), see [Queue recovery](queue-recovery.md). A skipped fetch also moves the row's delivery time forward.

As a fallback for a copy that does reach the handler, the handler holds a per-task lock for the whole run. A copy that finds it held throws `ClaimedBuildStillRunning`, a recoverable failure with a ten-minute retry delay, so the copy is queued again instead of being acknowledged as done.

The claim check runs again under the lock, right before the build, so a release or a removed label during the setup builds nothing.

A check that finds the claim held answers with the update time of the issue revision it vouched for, and the build's `BuildTaskRequest::$revision` carries it to `TaskAdmission`, which throws the recoverable `IssueRevisionChanged` for an issue read with another update time: no step, no mark, and the retry's check reads the new revision. The forge gives update times to the second, so an edit within the same second as the vouched one is not caught.

The handler reads the ledger before its check under the lock, so a release after that check, while admission reads, counts as one during the build.

A run that ends, passed or stopped, is marked, before its clone is removed, in the `build_finished_claim` table (`FinishedClaims`, keyed by a digest of project, issue, slot and claim time) before its lock is freed, so a copy handed out after it builds nothing, also after a deploy or a cleared cache. A worker that died marks nothing and frees its lock, so the copy that comes back builds the task once.

A failure before the build recorded its first step (`NewestBuildStep` unchanged), a refused first append included, leaves no mark and goes back to the queue, which retries it. A failure after a step, or with an unreadable ledger, is marked and fails for good.

A mark that cannot be written fails for good (`ClaimedTaskNotBuilt`), so the queue does not hand the message out again; only a copy handed out while that build ran, and handled before the slot's release, can still build the task once more, which takes a failed database write as well.

Tests: `FillBuildSlotHandlerTest` (the queuing, the failed send, and the claim check on SQLite) and `BuildClaimedTaskHandlerTest` (the redelivery orders, the claim and eligibility checks, the retries, and the claim's running marker during the run) force each case above; `QueuedBuildDuringADeployTest` forces those of [a deploy](#a-deploy-waits-only-for-running-builds).

### The slot after the build

Issue #5497 (part 1 of #4502). The Build module names the claim and how its build ended to `Lanes\Contract\EndedBuilds::release(SlotClaim, BuildEnd)`. `UseCase\ReleaseBuildSlot\QueuedSlotRelease` queues the `ReleaseBuildSlot` message `intakt:lanes:release` uses too, so a slot has one way to be freed ([Release and recovery](#release-and-recovery)).

| How the build ended | `BuildEnd` | The task moves to |
|---|---|---|
| it opened its pull request | `Pushed` | `pushed` |
| it stopped at a failed step, or crashed after a step (or with an unreadable ledger) | `Failed` | `failed` |
| it handed the task over with a stored question | `Asked` | `parked` |
| it recorded no step: no repository or job image, a refused push remote, or its retries ran out | `NotStarted` | `parked` |

**A run that ended.** For a run that returned, crashed after a step or met a refused push remote, `BuildClaimedTaskHandler` queues the release before it writes the finished mark, so a worker killed between the two leaves the release queued. A release that cannot be queued still gets the mark and fails the message for good, with the end kept in `ClaimedTaskNotBuilt::$unreleased`.

**A message that failed for good.** `Build\UseCase\BuildTask\ReleaseSlotOfFailedBuild` listens to the worker's `WorkerMessageFailedEvent`, after the retry decision and before the message is parked in the `failed` transport. It releases the slot with the end the failure kept, or as `NotStarted` for any other failure, because the handler wraps whatever a started build threw.

It takes the per-task lock every delivery builds under, checks that the claim has no finished mark, and writes the mark and the queued release in one transaction (`FinishedClaims::markFinishedWith()`). A delivery that comes in before a worker handled the release therefore finds the mark and builds nothing. For a claim marked already it only queues an end whose release the queue refused; a missing setting (`ClaimedProjectNotConfigured`) kept none, so it releases nothing there.

It does nothing while the message will be retried, when the release was queued already, or while the lock is held: a delivery that holds it releases the slot by its own end or failure. When the release or its mark cannot be written, neither is kept, and the failure is logged as an error. A slot left held this way is released by [the check for stranded claims](#stranded-claims).

**One claim only.** The release of a build carries the claim's `claimedAt`, and `BuildSlots::releaseClaim()` frees the slot only while it holds that claim. So a late or repeated release leaves the same task in place when the slot claimed it again since.

**No retry.** `failed` is an end place and nothing resumes a parked task yet, so the lane picks neither again. A project without a repository or an image therefore parks its waiting tasks one after the other, each with the reason `the build could not start`.

**Slots that stay held.** A claimed rework (#4688) and a task no longer eligible (#4689) keep their slot until `intakt:lanes:release` frees it. A worker killed after its build opened the pull request, but before the release was queued, leaves such a task: the copy of its message that comes back finds the open pull request and builds nothing.

**Rolling back.** The release before this one cannot decode a `ReleaseBuildSlot` written by this one, because its class has no `end` and no `claimedAt`: the message fails there and the slot stays held, as that release leaves every built slot. Read the other way, a message without them parks its task, whichever claim holds it.

Tests: `BuildClaimedTaskHandlerTest` (each end of a run, a worker that dies after the mark, a release that is not queued, a delivery after a failed copy released the slot, a missing setting's failure handled after another delivery built the task, a late copy), `ReleaseSlotOfFailedBuildTest` (each failure for good, a retried message, a copy failing while or after the build runs, the lock, the one transaction, the listener's place) and `ReleaseBuildSlotHandlerTest` (below).

`EndedBuildFreesItsSlotOnSqliteTest` joins the two modules (issue #5506): from the claim a real fill queued, through the build handler to each `BuildEnd`, through a message that failed for good, or through the copy that comes back after a worker died (issue #5852), to the next task in the slot.

`LabelledShareOnSqliteTest` is the scripted run of a labelled share (issue #4492): `intakt:queue:show`, `intakt:lanes:fill` and a queue worker on the container and SQLite, with recorded issues, a scripted build job and a local repository in place of GitHub. `LocalRemoteKernel` decorates the two git steps, because the lane builds from the project's GitHub address.

It checks the eight step rows, the pushed branch, the opened change and the free slot, that an issue without the label is left alone, and that another fill starts no second build.

## Weekly shares and the build-start ledger

The weekly shares, the ledger of build starts and the share standing are built (issue #4326, part 1 of #4296), and the fill orders projects by them (issue #4327, part 2 of #4296, see [Build slots](#build-slots)). Reviews do not read them yet. A rework of an open pull request is a task the fill picks like any other, so its start counts toward its project's share.

**Shares.** A project's `weekly_share` in the project file (a whole number from 0 to 100, 100 when unset) is split off in `config/packages/ai.php`, validated per project by `Infrastructure\WeeklyShareConfiguration::sharesOf()` under a fixed key (so a lone project named `0` is not read as a list) and set as the parameter `intakt.lanes.weekly_shares` (`Contract\LanesServices::WEEKLY_SHARES`), one entry per configured project.

Project names 0 to n-1 (a lone project named `0`, for example) make the projects map a PHP list, which the projects tree and each per-project tree (review, review job, mode, watch, protected paths, branch cleanup, build routing) would read as entries that must carry a `name` attribute. `config/packages/ai.php` sets that attribute from the key on each such entry that has none (`$keyedByName`) before every one of those trees, so the project keeps its name.

Every per-project section (and the share) is filed under the key the projects tree gives the entry (`ReviewSizeLimitConfiguration::keyOf()`: its `name` attribute when set, else its key), so a project written as a list entry (`- name: alpha`) keeps its protected paths, mode and other sections under `alpha`, never under its position. `ProjectTiersTest::testTheOnlyProjectCanBeNamedZero` and `testAProjectListedWithANameAttributeKeepsItsOwnSections` cover it.

PHP turns keys such as `0` or `7` into integers but keeps names with a leading zero, such as `01`, as strings. A name made of digits stays an integer key there; every reader looks a share up by the name as text. Any other value (below 0, above 100, a fraction, text, a boolean, null) stops the boot. Shares are weights: only their ratio matters, so 60 and 40 split the builds 3 to 2.

**Ledger.** `Domain\BuildStart` is one row of `build_start` (migration `Version20261202100000`): a UUID, the project, `started_at` in UTC (indexed) and a nullable `slot` (migration `Version20261207110000`). `Infrastructure\BuildStarts::record(project, at, slot)` inserts a row on the connection, so it joins the caller's transaction, and returns the row's id; the fill passes the slot, and a row without one is a start of the release before.

`thisWeek(at)` counts the starts from Monday 00:00 UTC of `at`'s week up to the next Monday, per exact project name: the rows are counted in PHP, never with `GROUP BY`, because a case-insensitive collation would count `Alpha` and `alpha` as one. Neither method reads the clock: both take the instant of the claim, so one reading serves a claim and its charge, also when the clock crosses into the next week between two readings.

**Standing.** `Domain\ShareStanding::of(shares, WeeklyStarts, withWork)` orders the projects that have work and a share above 0 by starts divided by share (compared by cross multiplication), the one furthest behind first; at equal standing the larger share goes first, then the name. A project with nothing to build is left out, so its share goes to the others, and a share of 0 keeps a project out. `positionOf()` counts from 0, and a name missing from the order counts as 0.

Tests: `tests/Core/Lanes/Domain/ShareStandingTest.php` (the order, a forced order of two projects, share 0, nothing to build, a missing name), `tests/Core/Lanes/Infrastructure/BuildStartsTest.php` (exact names, the week's UTC bounds, the clock crossing midnight between two readings, the standing read from the ledger; on SQLite), `tests/Core/Lanes/Infrastructure/WeeklyShareConfigurationTest.php`, and the container tests in `tests/Application/ProjectTiersTest.php` (the parameter, names of digits, a share above 100).

## Release and recovery

**A task that cannot start never idles its slot** (`docs/design/05-architecture/06-budget-and-model-planner.md`). `intakt:lanes:release <project> <task> <reason>` (`UseCase\ReleaseBuildSlot\ReleaseBuildSlotCommand`) refuses a project that is not configured, a reason that is empty after trimming, and a task no slot holds (`BuildSlots::holding()`), dispatching nothing. Otherwise it dispatches `ReleaseBuildSlot` (project, the slot that holds the task, task, trimmed reason, no end and no claim time) to the `async` transport.

Three other places queue the same message: a fill whose build could not be queued ([The build of a taken claim](#the-build-of-a-taken-claim)), every build that ends, with its `BuildEnd` ([The slot after the build](#the-slot-after-the-build)), and [the check for stranded claims](#stranded-claims). All name the claim they release by its `claimedAt`.

`ReleaseBuildSlotHandler` runs in one `BuildSlots::inOneTransaction()`: first `BuildSlots::release()` (`releaseClaim()` for a message with a claim time) empties the slot's task, project, branch and mark past the cap and clears its `on_expiring_room` mark, only where the slot still holds that task (its id read by the statement itself, so the write is the transaction's first statement, as the claim is).

Then the task's row is read again under the row lock, and the transition of the message's end (`push`, `fail` or `park`; `park` without an end) is applied when it is enabled, a park with its reason recorded, and the entity manager flushed. The handler then reads the stored place back (`LaneTasks::storedPlaceOf()`), because a flush that matched no row raises nothing.

Last, still inside the transaction, it dispatches one `FillBuildSlot` for that slot per project with a weekly share above 0 ([one fill per project](#build-slots)): the `async` Doctrine transport (`doctrine://default`) writes the messages on the same connection, so the free slot and its fills commit together.

Anything else (the slot holds another task, the task is not `building`, the move is not stored) rolls the transaction back, changes no row and queues no fill. The moved task is not `waiting`, so `notWaiting()` passes it over and the slot takes the next task of the order.

**A killed consumer resumes from the database.** Each handler keeps no state of its own: every write of a slot and its task happens in one transaction, and Messenger acknowledges a message only after its handler returns, so a consumer killed at any point leaves either nothing written or a complete step.

Once `redeliver_timeout` (5400 seconds) has passed since it was handed out, the message can be handed out again, and a running consumer then takes it. `intakt:messenger:recover-async-deliveries` gives it back sooner when the killed consumer's dated delivery lock proves it gone ([Queue recovery](queue-recovery.md#giving-back-an-abandoned-delivery)); `docker/entrypoint.sh` runs it at every container start, before any consumer starts ([At container start](queue-recovery.md#at-container-start)).

### Stranded claims

Issue #5498. A claim can hold its slot with no build left to end it: the worker stopped between the claim and the send, or the transport refused a release. `UseCase\ReleaseStrandedClaims\StrandedClaimsSchedule` (`#[AsSchedule('stranded_claims')]`) sends `ReleaseStrandedClaims` every five minutes, consumed by the image's scheduler process (`scheduler_stranded_claims`).

The handler looks at each claim of `CurrentBuildClaims::held()` taken at least five minutes ago (`ReleaseStrandedClaimsHandler::GRACE`), longer than a live fill needs between its commit and its send. It decides under the per-task build lock (`Build\Contract\ClaimedBuilds::unlessBuilding()`), so no build starts or ends and no second check decides meanwhile. A lock already held leaves the claim for the next check.

Under the lock it leaves the claim alone when the `async` queue holds its `BuildClaimedTask` or a release of it (waiting, delayed or taken by a worker, `ClaimMessagesInQueue`), or when the slot no longer holds it. A killed worker's message is still in the queue and comes back, so its slot stays held for it.

Otherwise it queues `ReleaseBuildSlot` with `BuildEnd::NotStarted`, which parks the task:

| Claim | Reason | Finished mark |
|---|---|---|
| its build ended (marked), its release is lost | `its build ended, but its slot was not given back` | already there |
| the task is still eligible as new work | `its build never started, or its worker is gone` | written with the release, in one transaction (`ClaimedBuilds::endWith()`), so a late build message builds nothing |

Without an ended build, a claimed rework (#4688) or a task no longer eligible (#4689) keeps its slot, and a short listing is asked again at the next check. A claim whose check throws is logged and the other claims are still checked.

Tests: `ReleaseStrandedClaimsHandlerTest` (each case, a second check and a late build forced between the queue read and the release) and `StrandedClaimFreesItsSlotOnSqliteTest` (from a real fill whose build and release the transport refused to the next queued build).

A fill killed inside its claim leaves the slot free and the task `waiting`, and the fill handed out again takes it. A fill killed after its commit finds its slot busy and asks the work source for no pick.

A release killed inside its transaction, also after it sent the fill and before the commit, leaves the task `building` in its slot and no fill queued, and the release handed out again moves it on and queues the fill. A release killed after its commit has already queued its fill, and handed out again it finds the slot no longer holding the task and changes nothing.

The message names both the slot and the task, so a release handed out again after the slot took its next task leaves that task in place. A consumer touches only its own slot's row, so another slot's task and branch stay as they were.

**Which heads count.** `Contract\HeadWait` is the closed set of phases a pushed head waits in:

| Case | Value | Counts against the review cap | Counts against the in-flight limit (its pull request open, not a draft) |
|---|---|---|---|
| `ForReviewer` | `for_reviewer` | yes: queued for a reviewer | yes |
| `InReview` | `in_review` | yes: a reviewer is reading it | yes |
| `ForCi` | `for_ci` | no | yes |
| `ForRunner` | `for_runner` | no | yes |
| `ForLanding` | `for_landing` | no | yes |
| `ForMain` | `for_main` | no: its boot retry waits until main can be booted | yes |

`HeadWait::holdsTheReviewCap()` is the one home of the review cap's rule. A head waiting for CI, for a CI runner, for the landing step or for main does not count against the cap, because no reviewer can move it and a cap filled with such heads would stop the builders while the review worker has nothing to review.

Those heads still count against the in-flight limit, which counts every open pull request of the project that is not a draft, whatever phase its head waits in. A pushed branch without an open pull request, or with a draft one, does not count.

**Review cap.** `Domain\ReviewCap` takes the cap (the number of heads waiting for a reviewer at which builders stop) and refuses a value below 1 with `ReviewCapMustBePositive`. `admitsABuildBeside(list<HeadWait>)` counts the heads in flight that hold the cap and admits a build while that count is below the cap: with a cap of 2, one head in review beside any number of heads waiting for CI, a runner or landing admits a build; two heads waiting for a reviewer stop it.

## In-flight limit

**The rule.** `Domain\HeadsInFlightLimit` takes the limit (the number of open pull requests at which new tasks wait) and refuses a negative value with `HeadsInFlightLimitMustNotBeNegative`; 0 is `OFF` and admits a build beside any count. `admitsABuildBeside(int)` admits a build while the count is below the limit; a negative count is refused with `HeadsInFlightCountMustNotBeNegative`. It bounds merge conflicts and CI load: heads waiting for CI or landing leave the reviewer free, but each needs a CI run.

**The setting.** A project's `heads_in_flight` (a whole number, 0 or more) is split off in `config/packages/ai.php` and validated per project by `Infrastructure\HeadsInFlightConfiguration::limitsOf()` under a fixed key, as the weekly share is. Any other value stops the boot. The parameter `intakt.lanes.heads_in_flight` (`Contract\LanesServices::HEADS_IN_FLIGHT`) holds null for a project without it.

`Infrastructure\LedgerOpenPullRequestCounts::limitOf()` reads null as the build slots (`intakt.build.slots`), because every slot may build for one project. Setting the limit to twice the review cap restores the default the design had before (issue #4460, decision 5).

**The count.** `WorkSource::openPullRequestCount(project)` counts every open pull request of the project, whoever opened it and whatever its branch is named. Drafts are not counted (`BranchPullRequest::$draft`, GitHub's `draft`, required in the branch listing), because a draft is how the owner parks a pull request. No label of an issue is read for the count.

GitHub's work source reads it from the branch listing checked against the tick's complete listing, so a listing that came back short, a failed read or a pull request the pages skipped answers null.

**The hold.** `UseCase\FillBuildSlot\HeadsInFlightCheck` holds fresh builds only (`Task::$reworkOf` null): a rework or a merge of main replaces a head already counted, so it starts at the limit.

`FillBuildSlotHandler` asks it once per configured project in each walk of a free slot, after every contender's first pick and whatever the project offers (`Walk::holdOf()`), so a pull request opened while a later contender was asked still counts, and a project with no task ready or a weekly share of 0 still records its count; the answer is applied only to a new task.

With every share at 0 there are no contenders, so no walk runs and nothing is counted.

A project counted before another in the walk is counted again (`HeadsInFlightCheck::recountedBefore()`, kept in the walk by `Walk::recounted()`) only when its first count admitted new tasks and its limit is above 0, just before each attempt to claim a new task of it.

A recount that reaches the limit (unless expiring room lifts it, below), or cannot be read, holds the task and no claim is tried, so a pull request opened while a later project was counted still holds it. The last project counted (`Walk::countedLast()`), a project its first count already held and a project with the limit off are not counted twice.

The forge count cannot be locked, so a pull request opened during a walk can let one fresh build start past the limit, and the next fill holds the project unless expiring room lifts the limit for its fresh build (**The lift**, below).

With the limit off it still counts and records, so the project page has a current total, but it never holds, also when the count is null.

At the limit (unless lifted), or with a count of null, a project whose limit is above 0 offers no new task and the next project is tried. The work source orders work on open pull requests before new tasks, so behind a held new task only new tasks wait.

The count is read before the admission lock, not under it: a start does not open a pull request, so no claim changes the count, and a forge read would hold every other slot's admission.

**The reason.** Each count read is appended to the ledger as `heads_in_flight_counted` (project, open, limit, `held`), and a hold at the limit is logged at `info` ("No new task of project {project} starts: ...") once a task is held, not when the count is read, because expiring room may still let it start; a count of null is not recorded.

The hold line names the count and the limit its walk decided on (`Walk::countOf()`), not the ledger's newest count, which another slot's fill may have recorded since.

GitHub's work source logs a failed forge read as a warning at any limit, 0 included; the hold on a null count is logged as a warning only when the limit is above 0.

A refused append is logged. With the limit above 0 it holds new tasks, logged as a warning, when no older count is on record or the count is at the limit, so it keeps the lift off (below); below the limit an older count lets them start.

**The lift.** At the limit a fresh build may still start on the pool's expiring room (issue #4544, decision 3 of the [budget design](../design/05-architecture/06-budget-and-model-planner.md)). `Contract\ExpiringRoom::typicalBuilds()` answers the room in typical builds, or null when unknown.

The wired answer is Budget's `Infrastructure\MeasuredExpiringRoom` (issue #4600): the room each build account is forecast to have left at its weekly reset, counted in that account's median build and summed ([The pool's expiring room](measured-use.md#the-pools-expiring-room)). It is null until one account has a trusted reading, a measured rate and a recorded build. Nothing stores a live vendor reading yet, so on an install it stays null today and the limit holds.

`Domain\ExpiringRoomLift` admits a fresh build while the room is above one typical build for each fresh build started past the limit and still running, plus one; null never admits. Builds started below the limit, reworks, merges of main and open pull requests above the limit spend no room.

**The notice.** The project page says in the same line when expiring room let a new task start past the limit. It shows while the newest count holds new tasks and a slot of the project still holds a marked task (`BuildSlots::startedOnExpiringRoomFor()` lists them as slot and task, carried as `OpenPullRequests::$buildsOnExpiringRoom`, read by `expiringRoomLiftedTheLimit()`).

`LedgerOpenPullRequestCounts::of()` reads the marks before and after its one read of the newest count and counts only a build marked in both, so a build marked after that read, or ended before it, never lifts it. A render where marked builds only hand over between the two reads misses the notice; the next shows it while the count still holds new tasks and a marked build still runs. That is the intended trade against a false notice.

The notice reads the marks, not the latest walk, so a walk that starts nothing past the limit leaves it; it goes when that build ends or a newer count is below the limit. While the room is unknown no new build is marked, so the notice first shows once live readings are stored.

Those builds are counted over every slot, whatever project it builds for, because the room is the pool's: the claim marks its slot (`build_slot.on_expiring_room`, migration `Version20261207100000`) in its transaction, and a release clears the mark.

`HeadsInFlightCheck::holdOf()` answers a `CountedHold`, a `HeadsInFlightHold` with the count that decided it: `AtTheLimit` only for a count read and recorded. An unreadable count, a count at the limit whose record the ledger refused, and a refused one with no older count on record are `Unknown` and are never lifted.

The walk asks the room once for a held fresh task; under the admission lock the claim reads the room and the marks again before it confirms its standing, so a slot that started on the same room meanwhile holds it (`Claim::Held`, the project's turn ends). The lift lifts only this limit: the review cap, and a task the owner holds, still hold.

After the standing is confirmed, the last check that can roll the claim back, the fill appends `started_on_expiring_room` (project, task, slot) in the claim's transaction (`HeadsInFlightCheck::recordsAnyLift()`), so the record and the start commit together or not at all.

A refused append holds the task (`Claim::Held`, logged as a warning), and a later fill starts it once the ledger takes the record. After the commit the fill logs at `info` "Task {task} of project {project} starts in build slot {slot} on expiring room, ..."; a claim rolled back logs nothing.

A claim whose write fails after the append (the task transition's flush, the slot mark, a duplicate key or the commit) is rolled back, and the fill forgets what the claim flushed before it passes the failure on or, for a duplicate key, loses the claim.

`RolledBackClaim` clears an open entity manager and resets a closed one through the manager registry, as `DoctrineLedger` does after a failed flush. Otherwise Doctrine's identity map would still hold the rolled-back task transition as stored. The lift's ledger record is already gone from it, because `DoctrineLedger` releases every record it stores or reads ([Ledger](ledger.md)).

`LedgerOpenPullRequestCounts::of()` (behind `Contract\OpenPullRequestCounts`) returns `Contract\OpenPullRequests`: the limit configured now with the newest recorded count, so the project page shows "N of M open pull requests" (": new tasks wait" when held, then ", expiring room let a new task start past the limit" while the notice above holds) without a forge read, "not counted yet" before a fill counted, and "no limit" at 0.

## Tests

`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (two slots in the given order; forced orders where slot 2 picks, records and claims a task between slot 1's pick and its claim, where slot 2 records the task just before slot 1 inserts it, and where a stale pick meets the unique index; two tasks on one pull request's branch; a task the work source does not pick; every slot busy; a slot beyond the count; on SQLite).

`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php` covers one fill per slot for each project with a share. `tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotHandlerTest.php` covers the park with its reason, the next task taken, one fill per project with a share queued inside the release's transaction, a release handed out again, another slot untouched, a task not building and a move not stored, on SQLite.

It also covers each `BuildEnd` with the place its task moves to, a second release after the slot took its next task, a release of an earlier claim of the same task, and a message queued before it named an end. `QueuedSlotReleaseTest` covers the message each end queues.

`tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotCommandTest.php`, and `tests/Core/Lanes/UseCase/KilledLaneConsumerTest.php` (a forked consumer killed with SIGKILL inside a claim, after a commit, inside a release and while the release queues its fill, also on a Doctrine transport on the consumer's own connection, then the message handled again; on a SQLite file).

The in-flight limit, in forced order on SQLite (`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotAtTheHeadsInFlightLimitTest.php`): at the limit a free slot with only new tasks starts nothing and records the limit as the reason; a rework and a merge of main still start; 0 starts new tasks at any count, an unreadable one included, and records each count read; unset equals the build slots; an unreadable count holds new tasks; a held project leaves the slot to another.

The expiring room tests are listed under T56 in `docs/plan.md`.

Pause and drain, on SQLite: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotOnHoldTest.php` (a pause or a drain leaves a free slot free without asking for work; a drain leaves slot 2 free while slot 1 keeps the task it took before; a pause wins over a drain placed before or after it; an ended hold admits again; a hold placed during the first project's lookup, or during the lookup before a lost claim, leaves one lookup and no start).

The same file covers the owner's pause (`intakt:pause`): it leaves a free slot free until it is lifted, and lapses at its end. It covers the owner's drain (`intakt:drain`) too: free slots stay free while the running build keeps its slot until `BuildSlots::release()`, after which the freed slot stays free as well; a lifted drain admits again; and lifting either owner hold leaves the other holding the slot.

In forced order on two connections, `FillBuildSlotOnTwoConnectionsTest.php`: a hold, or the owner's pause or drain, committed after an urgent pick leaves no claim and no start, and a pause placed while a claim holds the write lock leaves that slot occupied. `WatchPullRequestsHandlerTest::testAGreenHeadQueuesItsRoundWhileADrainStopsNewBuilds` shows the review lane going on.

`FillBuildSlotAtTheHeadsInFlightLimitTest.php` also shows that a pull request opened while a later project is counted holds the earlier project's new task.

The lift, in the same file: room 1.5 at the limit starts a new task and records it, room 1.0 or none known does not; with three open pull requests, a limit of 2 and no build past it, 1.5 admits one fresh build and a second needs room above 2; builds below the limit, reworks and released slots spend no room.

Also there: two projects at their limits with room 1.5 start one, the second held under the lock in forced order; a refused count record holds whatever the room; a full review cap holds; and an outranked claim on the container's ledger leaves no lift and the next append succeeds. `tests/Core/Lanes/Domain/ExpiringRoomLiftTest.php` covers the rule and `tests/Core/Budget/Infrastructure/MeasuredExpiringRoomTest.php` the wired room.

A negative or non-whole limit stops the boot (`tests/Core/Lanes/Infrastructure/HeadsInFlightConfigurationTest.php`, `tests/Application/ProjectTiersTest.php`).

The count on recorded forge answers in `tests/Plugin/GitHubWorkSource/GitHubWorkSourceTest.php` (drafts left out, also on the branch of an unlabelled issue; a person's counted, also on a task-shaped branch of an unlabelled issue; one for an issue labelled `idea` counted; a short or failed read gives null); the project page line, with and without a limit, in `tests/Core/Dashboard/UseCase/ShowProjectControllerTest.php`.

The rules and the machine: `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place survives a reload, on SQLite).

## The review lane's queue

Built in issue #4478 (part 1 of #4454); the watcher queues pushed heads since issue #4565 (part 1 of #4475) and asks the admission step on each tick since issue #4856 (part 3 of #4752), so a head with finished CI starts its round only when the lane admits it ([Admission in the watcher's tick](#admission-in-the-watchers-tick)). The fill reads the queue for the [review cap](#the-review-cap-in-the-fill).

**The queue.** `Domain\ReviewLaneHead` is one row of `review_lane_head` (migration `Version20261206110000`): a UUID, the project, the change (`change_id`), the head's commit, `look_again_at`, the nullable `pending_since` and `ci_finished_at` (the times in UTC), and the integers `looks` (default 0) and nullable `ci_mark_look` (`ci_finished_at`, `looks` and `ci_mark_look` from migration `Version20261206120000`), with one row per project and change (a unique index). The nullable times `no_runs_since`, `ci_read_at`, `ci_nudged_at` and `handed_over_at` of a [missed CI start](#a-missed-ci-start), and the integer `run_seen_look` (default 0), come from migration `Version20261207120000`.

The boolean `blocker` (default false), set once a look confirmed and marked the head a [blocker](#the-review-lanes-queue), comes from migration `Version20261215110000`.

The boolean `waits_for_main` (default false), set while the head's boot retry waits for main, comes from migration `Version20261227120000`. A push that replaces the head resets it to false.

`Infrastructure\ReviewLaneHeads` writes it with plain conditional statements on the connection, so two turns that read the same row never overwrite each other's facts.

- `queue(PushedHead, at)` (`Domain\PushedHead`: the project, the change and the head's commit) inserts the head, due at `at` and not pending. A different head for a queued change replaces the queued one under a new id and resets `look_again_at` to `at`, `looks` to 0 and `pending_since`, `ci_finished_at`, `ci_mark_look` and the four missed-start times to empty, `run_seen_look` to 0 and `blocker` to false; the same head queued again keeps its id and times. It runs outside a caller's transaction.
- When a concurrent insert wins (a unique violation), `queue()` starts over: it replaces that head, or inserts again when a review took it meanwhile. After three lost attempts it rethrows the violation (`QueuePushedHead` logs it and the watcher tries the push again next tick, below).
- `takeForReview(entry)` removes the row only while it still has that entry's id and is not handed over. A head pushed for a change in review finds no row and is queued as the change's next turn, not dropped (unless `queue()` rethrows, as above). `queue()` does not remember heads already taken, so the same head queued again after its review is a new turn: the watcher queues each push once.
- `recordPending(entry, at, look)` sets `pending_since` only while it is empty and raises `run_seen_look` to the look's number (below), and `lookAgainAt(entry, at)` sets `look_again_at`; both match the entry's id, which every replacement renews, so a turn that read a replaced entry leaves the newer one alone, also after pushes A, B, A.
- `startLook(entry)` gives a look its number before the forge read: in one transaction it adds 1 to `looks` of the row with the entry's id and reads the sum back, so the row lock the increment takes keeps two looks from getting the same number. A replaced or taken entry matches no row and gives null.
- `recordFinished(entry, at, look)` sets `ci_finished_at` (only while empty) and returns true only when this write set it, the first green of the entry (false for a repeated green look or one a newer look outran); `lookedAt()` turns true into the moment.
- `recordFinished()` runs `FirstGreenWrite` in one transaction: it first advances the mark, so its row lock holds off every other look's write, and only when that matched does it set `ci_finished_at` while empty. A look a newer look or a clear outran writes nothing. `recordFailed(entry, look)` empties it. Both match the entry's id too, so a look at a replaced head leaves the newer head's mark alone.
- Both also write the look's number to `ci_mark_look`, and only `WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)`. A look that started later saw CI at least as new, so its write wins whichever write lands last, and a write with the mark's own number changes nothing. The order does not depend on what the forge reports: a re-run on GitHub keeps its run's creation time, and an unchanged later check can hide which read is newer.
- `recordPending()`, `recordFinished()` and `recordFailed()` also set `run_seen_look` to the look's number while it is lower (look numbers start at 1), so every look that found a run changes it, even when `pending_since` was set already. The [missed CI start](#a-missed-ci-start) guards compare it.
- A look whose forge read overlaps a later look can have its newer observation refused: look 1 takes its number, its read stalls, look 2 reads red and writes it, then look 1 sees green and is refused. The head then stays `ForCi`, outside the cap, until the next look takes a higher number and writes the mark.
- The store accepts that limit: no order kept only inside the store can tell which forge answer is newer, a number taken after the read fails the same way in the mirror case, and the forge's own run times cannot order the reads. The cost is one head too few in the cap until the next look.
- `due(now)` gives the queued heads of every project whose `look_again_at` is at or before `now`, earliest first, leaving out heads handed over (`handed_over_at` set).
- For a head that failed to boot, with or without a review round (`ReviewLaneQueue::handBackFailedBoot()`), `handBackFailedBoot(head, lookAgainAt, reason)` empties `ci_finished_at` of the entry with exactly that project, change and commit, not handed over, in one statement; an entry with another commit keeps its mark.
- Marked or not, it moves `look_again_at` a year ahead, so no lane turn marks the head finished until a push replaces the entry or a green read by the watcher re-queues it. It sets `ci_mark_look` to the look count, so an earlier look cannot write its result back.
- The same statement sets `boot_failure` (text, migration `Version20261221100000`) to the redacted reason. A push replaces the entry with `boot_failure` empty, so a newer head never carries an old reason.
- Before that statement, `handBackFailedBoot()` inserts the parked entry with its reason when the change has no entry at all (a round start took it, issue #5419), with the same conditional insert as `queueUnlessQueued()`. An entry of a newer head, or one handed over, keeps the insert out, so a change never gets a second entry.
- For a red head (`ReviewLaneQueue::clearFinishedMarkOfRedHead()`), `clearFinishedMarkDueBy()` clears the mark the same way but keeps a due `look_again_at` and moves a later one (a failed boot's year) back to now, in the same statement.
- The same statement empties `boot_failure`, because the red head's own send-back replaces a failed boot's hand-back of that commit.
- `handedBackAfterFailedBoot()` gives the entries with `boot_failure` set and `handed_over_at` empty, earliest due first.
- `waits()` gives the `HeadWait` of every queued head not handed over, of all projects, as `ReviewLaneHead::waitsFor()` answers it: `ForCi` without `ci_finished_at`, `ForMain` with `waits_for_main` also set, else `ForReviewer` ([The review cap in the fill](#the-review-cap-in-the-fill)).
- `startWaitForMain(entry, look)` and `endWaitForMain(entry, look)` set and clear `waits_for_main` and change nothing else, so the head keeps its first green time and its place. Both write only `WHERE id = ? AND looks = ?`, so a replaced entry or a look that a later one overtook changes nothing ([Boot step](boot-step.md#the-boot-retries)).

**Queuing pushed heads.** Each watcher tick's `ChangedHeads` (in `Core/Watcher`) records its listing in `watcher_seen_change` in one transaction. `SeenChange::see()` empties the row's `queued_head` (migration `Version20261207130000`) when the listing brings a different head, and a pull request not seen before starts with it empty. A title, label or update time that alone moved leaves it as it was, so a head already taken for review is not queued again.

Only a merge left to its landing turn loses `queued_head` on a later update time too, or when that turn ends without landing it ([Merge](merge.md#a-published-merge-that-does-not-land)).

After that transaction commits, still under the listing's lock, `ChangedHeads` hands every seen head that differs from its `queued_head` to the module's contract `Contract\ReviewLaneQueue::queue(project, change, head)`. The lock keeps an overlapping tick that listed a newer head from queuing it before the older one.

Before commit, `ChangedHeads` calls `ReviewLaneQueue::releaseClosed()` for closed and replaced heads. It returns the listed heads that are a landing turn's prepared merge of main, which `ChangedHeads` leaves out of the pending heads. A failure rolls back the listing and skips push queuing until the next successful tick.

`UseCase\QueuePushedHead\QueuePushedHead` calls `LandingQueue::receivePush(PushedCommit, review)`, which decides under the landing slot lock: the holder's prepared merge queues nothing (#5376); any other commit runs `review`, which queues the push for now (`ClockInterface`), and then releases the change's other landing commit. `ReviewLaneHeads` inserts inside a savepoint, so a duplicate does not abort that transaction on PostgreSQL. A repeated commit keeps its place. A replaced one loses it (`no_longer_ready`). The next ready head takes a freed slot (#5313, see [Merge](merge.md)).

On `Merge\Contract\LandingNotChanged`, which also wraps a `Doctrine\DBAL\Exception` of the review lane's queueing (including a rethrown unique violation) and rolls back the release with it, the queue logs the project, change and head as an error and rethrows. `ChangedHeads` retries that push next tick and continues with later heads.

**Handing a head to landing.** `UseCase\HandToLanding\HandToLandingCommand` (`intakt:lanes:land <project> <change> <head>`) calls `LandingQueue::handReadyHead()` after manual checks. It exits 1 for an unknown project, empty change or a head other than a full lowercase hash. Automatic checks follow in #344. Lane waits still exclude `ForLanding`. See `tests/Core/Lanes/UseCase/HandToLanding/HandToLandingCommandTest.php` (#5313).

Built in issue #4854 (part 1 of #4752). `ReviewLaneQueue::requeueUnlessSuperseded(project, change, head)` is the re-queue for a head the watcher read green, a stale round's head included.

`QueuePushedHead` passes it to `ReviewLaneHeads::queueUnlessQueued()`, one `INSERT ... SELECT ... WHERE NOT EXISTS` for the project and change, due at the clock's now: an empty queue gets the head, and an entry of a newer head stays untouched. Before it, one conditional `UPDATE` makes an entry of the same commit due at the clock's now when it is not due yet (a send-back parks it) and not handed over; a due one stays as it is.

A re-queue that loses the race to a concurrent insert between the check and the write fails with the unique violation or, depending on the engine, a lock error: either failure is thrown. The next attempt changes nothing while the winner is still queued, and queues the requested head if the queue for the change has emptied since.

Failures are logged and rethrown like `queue()`. The watcher calls it for each green head before it asks for the admission ([Admission in the watcher's tick](#admission-in-the-watchers-tick)).

After each successful queue `SeenListings::markQueued()` writes the head to `queued_head` with one plain statement, only while the row still holds that head. Because a listing empties `queued_head` on a different head, a push back to a head queued before still replaces a newer head the lane took without the watcher recording it.

`markQueued()` detaches the worker's loaded row instead of changing it, so a later flush of that worker cannot write the acknowledgement over a newer listing's empty one, and a later read in the tick reloads it.

A refused acknowledgement is logged as an error and the tick goes on with the next head: a flush would close the entity manager and fail every head after it. The head is queued again by a later tick.

After every listing `ChangedHeads` queues each seen head that differs from it, so a head whose write failed, or whose worker stopped first, is queued by a later tick; the open listing and the status pass stay as they were.

**Clearing the mark of a head sent back** (issue #4810, part 1 of #4751). A look marks a green head's `ci_finished_at` even when the lane lock is busy and nothing is admitted, and only a later look clears it. A head the watcher then sends back (red CI on its next read, or a green head that fails its boot) is never offered by the lane again, so its mark would hold the install-wide review cap until the next push.

The watcher (in `Core/Watcher`) therefore clears that mark for every decision that goes back, before the pending row is forgotten or its failures cleared, so a failed write throws, leaves the head pending and the next tick settles it again.

`Contract\ReviewLaneQueue` has two such clears; neither changes an admission rule, and the queue row and its look count stay. A red or cancelled head calls `clearFinishedMarkOfRedHead()` from `HeadsWithoutRound::settled()`, which leaves the entry due (one a failed boot parked becomes due now), so the lane's own look still sends it back, also after a send-back whose failed-job count could not be read or an admission that failed.

A failed boot that is not [retried](boot-step.md#the-boot-retries) calls `handBackFailedBoot()`, with or without a review round on the head (issue #5418), through `HeadsWithoutRound::handBackFailedBoot()` right after the round's withdrawal is sent (in a `finally`, so a refused withdrawal does not skip it) and before the pending row changes, with the same failure handling: it clears the mark, moves the due time a year ahead (until a push) and keeps the boot's reason for the Maintainer ([Boot step](boot-step.md#in-the-watcher)).

It runs inside `PendingHeads::whileStillPending()`, because it creates a missing entry: a listing that closed the pull request or moved it to a newer head during the boot must not find the old head queued.

`WatchPullRequestsHandlerTest::testAGreenHeadThatFailsToBootLeavesNoFinishedMarkHoldingTheReviewCap`, `testAHeadMarkedFinishedWhileTheLaneLockWasHeldLosesTheMarkWhenItsNextReadIsRed`, `testAHeadThatFailsToBootBeforeAnyLaneLookIsNotMarkedFinishedByALaterLaneTurn`, `testAHandBackAfterALookStartedKeepsThatLookFromMarkingTheHeadFinished` and `testAHandBackOfAnotherCommitLeavesTheFinishedMarkOfTheQueuedHeadAlone` cover it.

**Closed pull requests.** In the listing's transaction, right after `PendingHeads::forgetClosed()`, `ChangedHeads` hands the changes of every open pull request the last complete listing names (`FindChangedPullRequests::openOf()`, also after an unchanged listing) to `Contract\ClosedChangeCleanup::forgetClosed(project, open changes, known closed changes)`, the known closed ones being the changes of the pending heads it just forgot.

`UseCase\ForgetClosedHeads\ForgetClosedHeads` implements it with `Infrastructure\ClosedChangeHeads::forget()`: it reads the project's queued change IDs without a lock, adds the known closed changes (so an entry the watcher's offer committed while the listing waited for its pending row goes too, though MySQL's repeatable read hides it from the read) and deletes the closed ones, handed over or not, by key in batches of 500, so a long listing never reaches a driver's parameter limit.

So the listing never locks an open change's entry, which a round start deletes before its pending row (`ClosedChangeHeadsLockTest`). An entry marked finished stops holding the review cap once its pull request closes or merges.

A failed delete is logged as an error and rethrown, so the listing's record rolls back and the next tick removes the entries again.

**A look at a queued head.** `UseCase\LookAtQueuedHead\LookAtQueuedHead` first asks whether the head conflicts with main ([A head that conflicts with main](#a-head-that-conflicts-with-main)). A conflicting head is `Conflicting` and reads no CI. Any other head has its CI read through the Forge contract `HeadChecks::ciStateOf()`, folded with `Domain\HeadLook::of()`.

The fold is `CiState::decidingState()`, the rule the watcher's `AdmissionDecision` uses too: it first drops a cancelled or queued run that a newer run of the same origin on the same head replaced. Then no runs is `NoRuns`; a failed run, or a cancelled run nothing replaced, is `Failed`, also while other runs still go; a queued or unfinished run is `Pending`; else `Finished`.

A `ForgeReadFailed`, a read the forge's pause refused (`ForgeRateLimited`), or an answer about another head, is `Unread`.

A cancelled head is `Failed` only when `ChangeHeads::isHeadOf()`, read after the CI, still names it as its pull request's head ([Merge](../design/05-architecture/08-merge.md#waiting-for-ci)).

A head that moved on, a closed pull request or a failed read is `Unread`, so nothing is sent back and the next listing queues the new head.

It takes its number with `startLook()` before the read and reads the clock (`ClockInterface`) once after it; a look that got no number writes no mark. `Pending` records `pending_since` (only while empty) and `run_seen_look`. No outcome moves `look_again_at`: when to look again is left to the admission step (below), and the backoff of the design's pending-aware re-checks is not built.

So a failed read never clears or overwrites a `pending_since` another turn wrote, and a head with no CI run never gets one. A `NoRuns` look that got a number goes on to the [missed CI start](#a-missed-ci-start) step.

`Finished` records `ci_finished_at` (only while empty), reports the first-green moment on `LookedHead::$firstGreenAt` from `lookedAt()`, which the admission step calls, so each `LookedHead` it chooses among carries it (`__invoke()` returns only the `HeadLook`), and leaves the times as they are, so the head now holds the review cap. The step takes no review slot and no lane lock: the head stays in its queue.

**Marking a blocker from main's own CI or from other heads.** Built in issue #5108 (part 2 of #5094). After a look's write reports a first green, and outside that write's transaction, `lookedAt()` hands the head to `UseCase\LookAtQueuedHead\MarkConfirmedBlocker`. A second green look of the same head reports no first green, so it asks nothing again. The step marks the pull request and its issue as a [blocker](../design/05-architecture/08-merge.md#blockers) only when all of these hold, read in this order:

1. The Build contract `IssueOfChange::issueOf(project, ChangeId)` names the issue: the newest passed `pull_request` build step in the ledger that opened this pull request (`TaskOfChange` implements it). A pull request no build of this install opened stops here, before any forge read.
2. The project's forge lists its default branch (`ProjectForgeBranches`, pinned to the head it lists).
3. `CiGateEvidence::failedGatesOnBranch()` names the `audit` gate failing at exactly that head, from a run that is not a pull request's. When it names none, `FindUntouchedGateFailures` looks for the failure on other heads (below).
4. `CiGateEvidence::gatePassStartedAt()` says the queued head's own `ci.yml` gate step passed in a step that started in a later second than the latest of those audit failures' `failedAt`, so a pass from before a new advisory appeared, or from that same second, marks nothing.

Then `BlockerMarks::markBlocker(project, issue, ChangeId)` writes the label, and the step logs it at info with the route that found the failure. Only the `audit` gate counts: its verdict follows the lock files and the advisory database, while a test can fail on main by chance and pass on every head. A failed read or write is logged as a warning and leaves the look's result unchanged.

**From other heads.** Built in issue #4893 (part 3 of #4882). `FindUntouchedGateFailures::latestFailureBeside(head, main)` holds the audit's inputs as a list of paths (`composer.json`, `composer.lock`, `bin/check`, and every path under `config/gates/` and `.github/`) and answers in this order:

1. `ChangedFilesBetween::changedFilesBetween(project, main...head)` must list an input among the queued head's changes; otherwise, or when the list is incomplete, nothing else is read.
2. `OpenChanges::listOpen(project, null)` names the other open pull requests (the queued one is left out by its address).
3. For each, the comparison `main...other` and `other...main` must both list no input, so the other head holds the inputs as main's pinned head does. An incomplete list or a rename of an input leaves that head out.
4. `CiGateEvidence::failedGatesOfChange(project, other, head)` names the `audit` failing at that exact head for that pull request, in a run of the project's `ci.yml`.
5. Each failure's `base` (the base the run merged the head into) must be main's branch, and its commit main's pinned head or a commit for which both comparisons with that head list no input, so the tested merge held the inputs as main does. A failure without a `base` (also a run that lists pull requests on different bases), or against another branch, is left out.
6. At least two distinct head commits must show the failure (two pull requests on one commit count once); the answer is the latest `failedAt` among them.

The same class implements `Contract\UntouchedAuditFailures::latestOn(project, main)` (#5487), which starts the [audit of current main](maintainer.md#two-open-heads). It skips step 1 and leaves no pull request out in step 2, because no fix has to exist yet; steps 3 to 6 are the same code. Its listing is `OpenChangesAboveReserve::listOpenAboveReserve(project)`, refused below the forge's reserve. It marks, holds and resumes nothing.

Tests: `tests/Core/Lanes/UseCase/LookAtQueuedHead/BlockerMarkingOnSqliteTest.php`, on the SQLite test install's container, the fix's CI recorded green (with #4872 and #4873 listed beside it for the second route) and GitHub scripted in `MockHttpClient` (#4870 the issue, #4871 the fix, #4872 and #4873 other pull requests).

In that test, an advisory fix whose audit fails on main's nightly run, or on two other heads that hold the audit's inputs as main does, is marked with its issue. An audit failing only on a pull request's run on main's commit, another gate failing on main, a fix whose own gate step did not pass, a fix whose pass started before or in the second of the latest failure, and a pull request no build opened mark nothing.

Two pull requests failing on one shared commit, and runs also listed for a pull request into another branch, mark nothing either.

**Recording the mark for review priority.** Built in issue #4883 (part 2 of #4880). `MarkConfirmedBlocker` returns true only when both labels were written; `lookedAt()` then records the mark on the entry (`ReviewLaneHeads::recordBlocker()`, by id, so an entry a push replaced is untouched) and reports it on `LookedHead::$blocker`. A later look reports the recorded `review_lane_head.blocker` the same way.

The entry leaves when the review starts, so `MarkConfirmedBlocker` also appends a `blocker_marked` ledger line with the green time, which the [blocker stall check](maintainer.md#the-blocker-stall-check) (#5473) and the [landing order](merge.md#blockers-first) (#5147) read.

A database error while recording is logged as an error, and the head goes in ordinary order: the first green is already written, so the look still returns and admission goes on.

A push that replaces the head starts the new entry unmarked (`StartingEntry`). Admission reads only this record, never the label on the forge, so a `blocker` label added by hand orders nothing ([Blockers first](#the-review-lanes-queue)).

Nothing is marked either from an audit failure on a head that changes, renames or adds an input (a workflow of its own), on a head behind a cut-off comparison or standing on a main whose lock file changed since, or with another gate failing on the second head. A fix that leaves the inputs alone reads no other head.

Nor is anything marked from runs of another workflow, runs listing no base, a base on another branch or on an older main whose lock file changed since, or a comparison listing its files as an object; a run on an older main that held the inputs counts.

A second green look marks nothing again. An unreadable answer and a label write GitHub refuses leave the look `Finished` and are logged as warnings.

`Failed` empties `ci_finished_at` and leaves the times as they are: red CI goes back to the builder, not to a reviewer, so the head is `ForCi` and does not hold the cap. Then, unless an open blocker [holds it](#holding-red-heads-for-an-open-blocker), the look [sends the head back](#sending-red-ci-back), or reruns a transient failure once and turns `Pending` ([Rerunning a transient failure once](#rerunning-a-transient-failure-once)).

That also frees the cap when a head an earlier look found green turns red on the same commit (a rerun, or a workflow that starts late). `Pending`, `NoRuns` and `Unread` keep the mark, because a running rerun or a failed read is no proof of red.

Both outcomes pass the look's number, so a red look that started earlier and writes after a green look that started later leaves the head in the cap, and the other way round.

**Which heads to take.** `Domain\ReviewAdmission::take(heads, now, freeSlots)` gets each queued head with its latest look (`Domain\LookedHead`) and returns at most `freeSlots` heads, writing nothing. It takes the `Finished` heads first, oldest `ci_finished_at` first (one without the mark counts as finished at `now`).

Free slots left over go to `Pending` heads whose `pending_since` is at least 30 minutes before `now`, oldest first, so a slow pipeline is not starved. `Failed`, `NoRuns`, `Unread` and `Conflicting` heads are never taken, whatever their times: a red head keeps an earlier `pending_since`, and a head with no CI run never ages in: it takes the [missed CI start](#a-missed-ci-start) path instead.

**Blockers first.** Built in issue #4883 (part 2 of #4880). Among the heads it would take, `take()` moves those whose `LookedHead::$blocker` is set to the front with a stable sort, so each group keeps the order above. The mark only orders: a blocker is taken only when finished or aged, within the free slots, and the cycle limit and the guarded choice below apply to it as to any head. The backups are ordered the same way.

**Admitting heads to review.** Built in issue #4523 (part 2 of #4479). `UseCase\AdmitToReviewLane\AdmitToReviewLane` runs one turn of the lane with the caller's number of free review slots and returns the heads it chose as `Domain\AdmittedHead` values (the head, the look it was chosen on with its number, and the due time the choice wrote); since issue #4594 (part 1 of #4586) it leaves them queued.

It reads the heads whose `look_again_at` has come (`ReviewLaneHeads::due(now)`, earliest first), looks at each with `LookAtQueuedHead`, and asks `ReviewAdmission::take()` which to take. No lock is held up to here.

Only when heads were chosen does it ask for the lane lock (Symfony Lock, `AdmitToReviewLane::LANE_LOCK`) without waiting. Held, it hands over the heads out of review cycles ([below](#the-review-cycle-limit)), then calls `chooseAllForReview()` with the turn's `Domain\ReviewLaneChoice`: the chosen heads, in order every other eligible head as a backup, and every pending head that was not chosen.

It reads each candidate again and keeps it only while it is still queued under the same id, not handed over and still holds the CI it was chosen on: a finished head must still have `ci_finished_at` (a newer red look empties it), a pending one must have the `ci_mark_look` it was read with. 

A head a push replaced, a hand-over or a newer look changed is left out of the result, and the next backups that still hold fill the slots it leaves, up to the first choice's count.

The choice removes no head: it stays queued with its `look_again_at`, so it is due again on the next turn and a round start that is deferred or fails before it commits loses nothing.

**Taking an admitted head.** Built in issue #4595 (part 2 of #4586). `ReviewLaneHeads::takeAdmitted(AdmittedHead)` deletes the head's row; the caller hands it to `StartedRounds::takingAfterStart()`. That runs it inside the round start's transaction, only when the start queued a new round, and after both DBAL and the driver still confirm the transaction. A start the stored round suppresses (a stale round that still owes its queued line) takes nothing, so the head stays queued and waiting.

So the head leaves the queue only when its round commits, and a start that committed past DBAL leaves the head due. A deferred start, or one that fails before its commit, rolls the delete back and the same entry, with its id and times, is due for the next turn.

The take refuses with `Domain\AdmittedHeadTakenOutsideRoundTransaction`, deleting nothing, unless DBAL counts a transaction and the driver's own connection confirms one: `PDO::inTransaction()` for a PDO driver, `pg_transaction_status()` reporting `PGSQL_TRANSACTION_INTRANS` for the native `pgsql` driver, and nothing for any other driver, which is always refused. A delete in autocommit would remove the head although its round start fails.

The delete uses the guard of the choice and the review-cycle hand-over (one home, `eligibility()`): the same id, not handed over, the CI the head was chosen on, and the due time the choice wrote. An admission whose entry a push replaced, a hand-over holds, a newer look found red, or a later turn chose again deletes nothing and returns false, and the caller must not start the round.

Then, in one transaction, the pending heads that were not chosen are postponed, all or none, so a pending backup that fills a slot is never postponed.

The choosing write is guarded: it re-checks the head's CI, so a head a newer look found red is never chosen, and it requires the `look_again_at` the turn read, so a stale choice is refused: a second choice from an old read, or one from a read a postponement already moved, matches no row and the backups fill its slot.

A successful choice moves `look_again_at` one second back (still due, only its order among due heads changes), so a turn that read the head before the choice cannot postpone it. The CI mark is not touched, so a look in flight still records its result (`ReviewLaneHeadsChosenPendingOverlapTest`). Then it releases the lock.

Busy, it chooses nothing and writes nothing for the chosen heads, so they stay due for the next turn.

Every head the look found `Pending` that the lane did not choose gets `look_again_at` set 60 seconds after `now`: under the lock after the choice, or without the lock when nothing was chosen or the lock was busy. The write (`lookAgainAtWhileUnmarked()`) applies only while no look has marked the head's CI since it was read and its due time is unchanged, so an older pending look never hides a head a newer look found finished or red.

A busy lock leaves a chosen head's due time unchanged; a free one moves it one second back, and no other outcome moves the time. The free slots come from the caller, the watcher's [review slots](#review-slots) (#4567); the step keeps no slot count of its own.

**Admitting a project's heads through the contract.** Built in issue #4855 (part 2 of #4752). Other modules reach the step only through `Contract\ReviewLaneAdmission`, which `AdmitToReviewLane` implements.

`admit(project, changes, freeSlots)` reads only the due heads of the given changes of that project (`ReviewLaneHeads::dueIn(project, changes, now)`, narrowed in the query before any look, in batches of 500 changes merged back into the due order), so no other project's CI is read, and runs the turn above with the caller's free review slots ([Review slots](#review-slots)); with none free it admits no head.

It returns `Contract\AdmittedReviewHead` values: the project, the change, the commit and why the head was admitted (`admittedBy()`: `Contract\AdmittedBy::FinishedCi`, or `Age` for a pending head), nothing else of the queue row. `Domain\AdmittedHead` implements that interface and keeps the entry, its look with its number and its due time inside the module.

`takeAdmitted(AdmittedReviewHead)` hands the head to `ReviewLaneHeads::takeAdmitted()` on the install's connection, so the transaction check and the guard above decide: a take outside an open transaction throws, and one whose entry a push replaced returns false. An object this chooser did not return from `admit()`, a copy included, is refused with `Domain\AdmittedHeadMustComeFromTheLane`, by `takeAdmitted()` and by `startWithCyclesLeft(AdmittedReviewHead, start)`, which runs the round start only while the change still has review cycles left ([below](#the-review-cycle-limit)). The watcher's tick is the caller (below).

`startWaitForMain(AdmittedReviewHead)` and `endWaitForMain(AdmittedReviewHead)` refuse such an object too. The watcher calls one of them once an admitted head's boot was judged ([Boot step](boot-step.md#the-boot-retries)). For every head a turn looked at and did not admit, `AdmitToReviewLane` ends the wait itself.

### Admission in the watcher's tick

Built in issue #4856 (part 3 of #4752). `LookAtHeads` (in `Core/Watcher`) holds the locks of the project's due heads, decides each head on its own CI read, offers each green head to the lane, then calls `admit(project, changes, freeSlots)` once with the changes it holds and the install's free review slots. A tick that holds no head asks nothing.

A green head the admission did not name is not booted in that tick when it has no stored round for its exact commit or carries a requested [review retry](forge-contract.md#retrying-a-review) (both only with no withdrawal owed), or when it is owed a boot retry: its boot runs once, at its admission, before its round starts ([Boot step](boot-step.md#in-the-watcher)).

Only held changes are admitted, because every admission chooses its heads again, which would make stale the admission another tick's start is still taking for a head that tick holds.

The offer (`SettleHeads::offerEach()`, through `RoundStarts::offer()` and `StartedRounds::offerUnlessStarted()`) calls `requeueUnlessSuperseded()` for each head read green whose round has not started (`StartedRounds::hasStartedAt()`, the start's own rule). A stale round's head, whose entry its first round took, and a red head the lane sent back get a new entry; a head the watcher sent back has its parked entry made due.

It runs inside `PendingHeads::whileStillPending()`: one transaction that first locks the head's pending row (`FOR UPDATE`, or SQLite's write lock) and offers nothing once the row is gone or holds a newer head.

A listing that closes the pull request deletes that row in the transaction that forgets the change's lane entries, so it either went first and nothing is offered, or it waits and then forgets the offered entry.

So a CI rerun that turns a red head green, or a stale round's head, is admitted in that same tick. A failed write is logged by the lane, and the head stays due.

A failed admission is logged as an error and counts as none: red, pending and failed heads are still settled, and every green head stays due for the next tick.

`SettleHeads` matches each decision to an admission of the same project, change and commit that fits the watcher's own read, because the lane reads CI after it: `AdmittedBy::FinishedCi` fits only a head read green, `AdmittedBy::Age` a head read green or pending, and none fits a head read red or cancelled.

It settles the heads in the order the lane admitted them (a blocker first, then finished CI, then age), and heads without an admission after them, so among blockers, and among the other heads, a finished-CI head of the project starts before one admitted by age even when the watcher read both heads green.

A matched head the boot gate let through starts its round only with that admission: `RoundStarts` hands it to `StartedRounds::takingAfterStart()`, whose take calls `takeAdmitted()` inside the round start's transaction, and runs that start through `startWithCyclesLeft()`, which counts the change's review cycles again first.

Without a matching admission the start throws `StaleReviewAdmission` before it queues a round, so the head stays due; a head whose round is already stored is still found by the start, which starts nothing, as before. A head with pending CI starts no round unless the lane admits it by age.

A take that returns false (a push replaced the entry, a hand-over holds it, a newer look changed its CI, or a later admission chose it again) throws `StaleReviewAdmission` inside the transaction: the round rolls back, its kept snapshot is discarded and no `round_queued` line is written. Nothing queues the head again after it, so a newer head a push queued stays, and a pull request a listing closed meanwhile keeps no entry.

An admission by age gives the decision a pending head's read-again time, 60 seconds on (`HeadDecisions::startingByAge()`), also when the watcher read the head green, since a rerun may have landed between the two reads. The start keeps the head's pending row with that time in its transaction (`StartedRounds::readingAgainAt()`) instead of removing it, so the watcher reads the head's CI again; green CI later ends the wait. A failed boot clears the time.

Red or cancelled CI on a round's own head owes the withdrawal of that round's approvals (`StaleVerdicts::noteRefusedHead()`), as a failed boot does: the round is marked stale, `verdicts_stale` is recorded and Review withdraws the approvals.

A head whose entry of exactly that commit the lane handed over (review cycles used up, or a missed CI start) gets no admission.

So `LookAtHeads` asks `ReviewLaneAdmission::handedOver()` first and leaves it pending without a CI read or a decision until a push replaces the entry, a close forgets the head or the Maintainer returns it (`returnHandedOver()`), after which the next tick reads it again. Each tick still sends the withdrawal such a head owes and runs the stale check of its change's earlier rounds (`SettleHead::retryOwed()`), each head on its own through `HeadBackOff`.

A lookup that fails is logged as a warning and leaves that head alone pending and unread; the tick goes on with the other heads.

### Review slots

Built in issue #4567 (part 3 of #4475, plan T57). At most `intakt.lanes.review_slots` (`LanesServices::REVIEW_SLOTS`) review rounds run at once, across all projects. Left out, it is the build slots (`intakt.build.slots`), because review capacity follows build capacity ([Reviews](../design/05-architecture/07-reviews.md)). `Watcher\Infrastructure\ReviewSlots` refuses a value below 1 with `Domain\ReviewSlotsMustBePositive`.

The free slots are that number minus the rounds the watcher started that have not ended: rows of `watcher_started_round` that are neither `stale` nor `round_ended` (migration `Version20261214110000`, which marks ended only the rounds stored before whose review round is `judged`, so a round still running at the upgrade keeps its slot; one the release before ended otherwise is freed when it stalls at its wait ceiling). Never below 0.

`LookAtHeads` passes `ReviewSlots::free()` to `admit()`. With no slot free, no head is admitted and the due heads stay queued.

The start counts again (`ReviewSlots::startInAFreeSlot()`, outermost around the start) under the install-wide lock `watcher-review-slots`, tried without waiting and held until the start commits or rolls back, because another project's tick may have filled the last slot. Full, busy or closed by a deploy's mark ([A deploy closes review admission](#a-deploy-closes-review-admission-at-its-final-idle-check)), it throws `Domain\NoFreeReviewSlot`, a wait for `RoundStarts`: the admitted head stays queued and due.

**Freeing a slot.** A round frees its slot in the transaction that records its end, so a rollback keeps it held. `Watcher\Contract\ReviewRoundEnds::ended(roundId)` sets `round_ended` by round id, so a late end of an earlier round never frees a newer one:

- a verdict: `DecidedRounds`, in the judge transition's transaction;
- a judging failed for good: `RecordFailedVerdictStepHandler`;
- a newer push or a refused head: the round is marked `stale`;
- a closed or merged pull request: `ChangedHeads`, in the listing's transaction (`ReviewSlots::endClosed()`);
- a hand-over: `FailedHeads`, with the hand-over record (`endHandedOver()`);
- a stall: before each count, a round past its wait ceiling is marked ended in its own transaction.

The wait ceiling is `Review\Contract\RoundStalls` (`StoredRoundStalls`): the round's start, read from its version 7 id, plus `UpperWait`, each reviewer's review ceiling and the judge's, the same point where every door reports no outcome in time.

Tests: `tests/Core/Watcher/Infrastructure/ReviewSlotsTest.php` (the default, values below 1, the count, each end, a refused stall end, a start refused by a deploy's mark), `tests/Core/Review/Infrastructure/StoredRoundStallsTest.php` (one second before and at the ceiling, on a real round), `tests/Core/Review/UseCase/DecideRound/RoundEndFreesReviewSlotTest.php` (the real judging and failed judging).

`WatchPullRequestsHandlerTest`, over recorded CI and a `MockClock`, covers: a full lane admits no finished head; after a verdict, a close, a push or a stall the next tick admits the queued head; a rolled-back verdict keeps the slot; overlapping starts take one slot.

### The review cycle limit

Built in issue #4590 (part 2 of #4427). A round runs at most the configured review cycles, then its head goes to the Maintainer. The limit is the container parameter `intakt.lanes.review_cycle_limit` (`LanesServices::REVIEW_CYCLE_LIMIT`, 4 by default: the rework run limit's three runs push four heads, and the fourth still gets its review), held by `Domain\ReviewCycleLimit`, which refuses a limit below 1 when the container builds the service (`ReviewCycleLimitMustBePositive`).

Under the lane lock, `UseCase\AdmitToReviewLane\ReviewCycles::chooseWithCyclesLeft()` asks `Review/Contract/ChangeRequests::completedCycles(project, change)` for every chosen head and backup, then calls `chooseAllForReview()`. The count is the change's, over every head it pushed ([Review flow](review-flow.md#a-published-verdict)): its requests for changes and every third [red-CI send-back](#sending-red-ci-back) in a row. A change at or past the limit has run out: its head is handed over instead of starting another cycle.

From before the count until `chooseAllForReview()` commits, the step holds each candidate's verdict publication lock (`Review/Contract/PublicationHolds::tryToHold()`, the lock `PublishVerdictHandler` holds). So no verdict is published between the count and the choice; Messenger retries a publication refused meanwhile. The lock is tried without waiting: a candidate whose publication is on the way leaves this turn's choice without a hand-over and stays due, so the next turn counts that verdict.

The hand-over (`ReviewLaneHeads::handOverInsteadOfChoosing()`) sets `handed_over_at` under the guards of a choice (the shared `eligibility()`): the same id and `look_again_at` the turn read, not handed over, and the CI it was chosen on. In the same transaction (`atomically()`) it appends `review_cycles_handed_over` (project, change, head, `cause` `review_cycles`, the completed `cycles` and, since issue #5292, the `limit` in force; [Ledger](ledger.md)) and, once the append succeeded, queues the [published hand-over](#the-published-hand-over).

A head out of cycles leaves the choice whether or not its hand-over happened, so no turn starts a cycle past the limit: `ReviewLaneChoice::without()` keeps the number of slots, so the next backup fills the slot, and the head is not postponed as a pending one. A replaced head fails the guard and records nothing; a record the ledger refuses is logged and rolls the hand-over back, so the next turn tries again.

With no free slot nothing is chosen, so no head is handed over. Pending CI, red CI and a missed CI start keep their paths: a head reaches the limit check only once admission would take it. A red head is sent back at its look, so its counted send-back hands over the change's next head that admission would take.

**Counted again at the round start.** Built in issue #4650. The round starts later, when the watcher takes the admitted head, and a request for changes published after the choice committed could have used the last cycle. So `RoundStarts` runs the whole start transaction through `ReviewLaneAdmission::startWithCyclesLeft()`, and `ReviewCycles::startWithCyclesLeft()` tries the change's publication lock without waiting and counts `completedCycles()` again.

Below the limit, the start runs (its transaction calls `takeAdmitted()`) and the lock is released only after it commits or rolls back, so no verdict lands between this count and the round. At or past the limit, no round starts: `ReviewLaneHeads::handOverInsteadOfTaking()` sets `handed_over_at` under the take's guard (the due time the choice wrote), and the same `atomically()` transaction appends `review_cycles_handed_over` with `cause` `review_cycles` and queues the published hand-over, as admission does.

A busy lock starts nothing and hands nothing over: the head stays queued and due, and a later tick admits and counts it again. A replaced, changed or rechosen entry fails the guard and records nothing; a refused record rolls the hand-over back and leaves the head queued.

#### The published hand-over

Built in issue #5261 (part 1 of #5230). So that a caller waiting on the head can act at once, both hand-overs above dispatch `Review/Contract/PublishReviewCyclesHandOver` (project, change, head, the configured limit) on the command bus right after the ledger append succeeded. Since issue #5292 the handler no longer publishes the message's limit; the message keeps it, because messages already queued are stored with it.

It is routed to the `async` transport (`config/packages/messenger.yaml`), so it is stored in the hand-over's transaction: a hand-over the guard or the ledger refused, which rolls back, queues nothing, and the forge write runs in a worker, outside the lane lock and the publication lock the count holds.

`Review/UseCase/PublishVerdict/PublishReviewCyclesHandOverHandler` publishes only where a verdict would be published (`PublishedReviews::arePublishedFor()`: a `reviewer-for-loop` project or a pull request handed to Intakt). It holds the change's publication lock (`ChangePublications::whileHeld()`, refused for Messenger to retry while busy).

**The newest claim decides.** Built in issue #5292 (part 2 of #5262). Under that lock, `ReviewCycleHandOvers::claimToPublish()` reads the `review_cycles_handed_over`, `ci_start_handed_over` and, since issue #5933, `head_split_requested` rows mentioning the full head (`Ledger::readOfKindsMentioning()`). It keeps the last one, in append order, of the same project, head and change (`ChangeAddress::sameChange()`).

Since issue #5969 a `head_red` row that hands the head back for a failed boot (`Watcher/Contract/HandedBackBoot::isRecordedBy()`) counts as a claim too; any other `head_red` row does not.

A missed CI start, a [hand-over for the head's size](#the-published-size-hand-over) or one for its [failed boot](boot-step.md#the-published-boot-hand-over) as the newest claim, or no claim, publishes nothing (logged as info). A claim on another head, project or change does not count, and neither does a configuration change.

A cycle claim publishes the `limit` it recorded, not the message's, the setting now or the completed `cycles`.

A row from before #5292 has no `limit`: it publishes the limit an operator confirmed for its ledger event id in the container parameter `intakt.review.verified_cycle_limits` (`ReviewServices::VERIFIED_CYCLE_LIMITS`, empty by default). Without one, or with a confirmed value that is not an integer of at least 1 (a quoted `'4'` included), it writes nothing and logs a warning naming the event id and hand-over time to confirm.

A recorded limit below 1 writes nothing too, with its own warning, since a recorded limit is never replaced by a confirmed one. The skipped message is handled, not retried, and the warning says so: a limit confirmed afterwards is published by the next pass over the open change ([below](#catching-up-a-missing-publication)).

It publishes through `ForgeWrites::publishVerdict()`: the `intakt/review` status `error` with the description `Review cycles used up (4 of 4); handed over to the Maintainer` (the claim's limit in both places), and one comment, `**Review by Intakt** (head <first 12 hex of the head>) ` followed by the same text, after which the forge appends only its marker.

The token is `review-cycles-` and the SHA-256 of the JSON list of project, change and full head, as before issue #5292, so every claim of the head shares it, and the comment one the previous release posted carries it too.

**A second claim on the same head.** Built in issue #5293 (part 3 of #5262). A head put back and handed over again at another limit (4, put back under 7, handed over under 5) gets one new comment stating that limit before its new status.

The forge counts a hand-over comment as posted only when one of its own under the token's marker states the same text ([Forge contract](forge-contract.md#forge-writes)), because the marker alone would keep the comment at 4 beside a status and a record of 5.

So a retry at 5 finds that comment and writes nothing, or only the missing status. A claim back at a limit an earlier comment states, one the previous release posted included, finds that comment; whatever limits came before (an unknown one included), a claim at a limit no comment states gets one.

Since #5291 the verdict does not repeat its status (`withoutRepeatingItsStatus()`): the forge reads the head's statuses first and posts the status only when no `intakt/review` status with the same state and description stands there ([Forge contract](forge-contract.md#forge-writes)). A redelivery that finds both writes nothing; one cut off after the comment writes only the status; one that overlaps a running delivery is refused by the publication lock for Messenger to retry. An unreadable status list fails the delivery (`ForgeReadFailed`) with no write.

A change that names no pull request (`ChangeNotFound`) is logged and dropped. No round is stored or recorded as published. A head handed over after a missed CI start publishes nothing, as before.

#### Catching up a missing publication

Built in issue #5294 (part 4 of #5262). Every watcher pass over a project calls `Review/Contract/ReviewCycleRecovery::recoverFor()` for each open change, also on an unchanged listing and also for a change with no round (`StatusMirrors`, a failure of its own that stops no other change and is rethrown at the end of the pass). `RecoverReviewCyclesHandOver` acts only in `reviewer-for-loop` mode.

The same pass calls `VerdictPublicationRecovery::recoverFor()` for each open change, which retries a judged round whose verdict is not published, or whose request to the owner was put off (see [Review flow](review-flow.md)).

It also calls `ReviewRoundRecovery::recoverFor()`, which takes up a round stranded before judgment (see [Review flow](review-flow.md)), and `SizeHandOverRecovery::recoverFor()`, which catches up [a hand-over for the head's size](#the-published-size-hand-over). `BootHandOverRecovery::recoverFor()` does so for [a failed boot](boot-step.md#the-published-boot-hand-over). The rest of this section is about the cycle hand-over.

`RecoverReviewCyclesHandOver` asks `ReviewCycleHandOvers::claimToCatchUp()`, the same decision the delivery takes through `claimToPublish()`, only without the info logs, since it asks for every open change.

That decision reads the newest claim of the change's current head, as above. It returns nothing when that claim is not one at the cycle limit, when there is none, when its limit is unknown (the same warning, naming the event to confirm), or when a round of the head, under any spelling of the change, was published after the hand-over (`ReviewRounds::publishedSince()`).

Otherwise it builds the answer (`ReviewCycleAnswer`, the same wording and token the delivery uses). The token hashes the project, the head and the change as the hand-over row spells it, so a listing that spells the pull request otherwise still finds the comment.

It asks the forge whether the answer is shown (`Plugin/Forge/Contract/PublishedAnswers::arePublished()`: the comment through the marker and its text, the status through the head's statuses; no write, and true for a forge that publishes nothing). Only when either is missing it dispatches `PublishReviewCyclesHandOver` with the claim's limit.

A head that shows both costs reads and queues nothing, so a later pass writes no second comment and no second status; a publication cut off after the comment gets only the missing status on the next pass; a head handed over before the limit was recorded is caught up once its confirmed limit is configured.

The pass reads without the publication lock, so the delivery decides again under it: it reads the newest claim, skips a head with a later verdict, and the forge reads the pull request once more just before the first write (`PublishedVerdict::onlyWhileCurrent()`), posting nothing for a closed or merged change or a head the change no longer stands at ([Forge contract](forge-contract.md#forge-writes)).

### Sending red CI back

Built in issue #4672 (part 2 of #4428). After a `Failed` look records its mark, and unless an open blocker [holds the head](#holding-red-heads-for-an-open-blocker), `LookAtQueuedHead` hands the head, the look's number and its `CiState` to `UseCase\LookAtQueuedHead\SendBackRedCi`, which takes a `Review/Contract/RedCiCause` from it (`CiCancelled` when `CiState::decidingState()` is `Cancelled`, else `CiFailed`), before admission picks any head, so no reviewer starts on red CI.

It always sends the failed-job count, and the redacted CI excerpt beside it only when the forge's workflow scan cleared the head (issue #4788).

It reads both with one call of the Forge contract `FailedJobs::resultOf()` for the exact project, change and the look's `CiState`: a `FailedJobsResult` with the count, a `RedactedCiExcerpt` or null, and the failed runs as `FailedCiRun` (run id and the attempt its jobs were listed for).

The forge gives null whenever the scan refuses a workflow, cannot read one or fails, so those heads go back with the count alone. `ChangeNotFound`, `ForgeReadFailed` or `ForgeRateLimited` is logged as a warning and the head stays queued and due, so the next turn tries again.

For a `CiFailed` cause it first asks `RetryTransientCi` whether the head gets its one rerun instead ([Rerunning a transient failure once](#rerunning-a-transient-failure-once)). Only `RerunDecision::GoesBack` goes on below; `Waits` makes the look `Pending`, and `Undecided` leaves the head queued and due.

Then `MainAtCiRun` asks whether the head held main when its CI ran, because CI checks the head merged with main (#5862). It reads main with `ForgeBranch::mainOf()` and asks the query `Lanes/Contract/HeldBaseWhen` about the start of the first run in the deciding state (`CiState::decidingSince()`). The question may fetch, so it comes before the lock and the transaction. Without a main, the head counts as holding it.

`HeldBaseWhenHandler` brings the base current as `HoldsBaseAt` does. Of that base and of the commit the forge named, it takes the newest first-parent commit not later than that start, by committer date (`rev-list --first-parent --max-count=1 --min-age=`). The head must hold both. A commit fast-forwarded onto main after its date reads as there earlier, so such a head reads as behind.

A shallow clone, a named commit the clone lacks, a project without a watched clone or an unreadable main fails the question. The step logs a warning, records nothing and leaves the head queued and due.

Then it tries the change's verdict publication lock (`Review/Contract/PublicationHolds::tryToHold()`, the lock every publication of the change holds) without waiting. While a publication holds it, the step logs that and the head stays queued and due, so the next turn counts that request for changes.

Held from the count read through the commit, the lock keeps a request for changes from being published between the read and the send-back's row, so the row's place among the requests is the place it took.

In one transaction (`atomically()`) under that lock, `ReviewLaneHeads::sendBack(entry, look)` deletes the row only while it has the entry's id, `looks` still equals the look's number and it is not handed over, and the step appends `red_ci_sent_back` ([Ledger](ledger.md)). The row is `Review/Contract/RedCiSentBack` serialized: project, change, head, `failed_jobs`, `requests_before`, the change's published requests for changes (`ChangeRequests::publishedRequests()`) read in that transaction, and `cause`, `ci_cancelled` or `ci_failed` (a row written before #4792 has none and reads as `ci_failed`).

A cleared head's row also holds `excerpt`, the failed step's name and its lines as the forge redacted them; a count-only row leaves the key out, as rows written before #4788 do.

`contained_main` holds `MainAtCiRun`'s answer, recorded then because main moves on. A row written before #5862 has none and reads as true.

A later look that started during the count read (a rerun found green or running), a replacement or a hand-over refuses the delete and nothing is recorded; a refused append is logged and rolls the delete back, so the next turn sends the head back once.

The builder gets the count through the existing rework path: `Build/UseCase/ReworkPullRequest/AssembleReworkInput` reads the newest `red_ci_sent_back` row of the pull request's exact head into `Rework::$failedJobs`, `Rework::$redCiCause` and, when the row holds an excerpt, `Rework::$ciExcerpt`. `DeveloperPrompt` adds one part, "The review lane sent this head back for red CI before any review; the number of CI jobs that failed:", with the number fenced, and the excerpt under its own `ci log` fence ([Build rework](build-rework.md)).

The cycle count reads the same rows ([Review flow](review-flow.md#a-published-verdict)), without those whose `contained_main` is false: two red-CI send-backs in a row are free, the third counts as one cycle against the [review cycle limit](#the-review-cycle-limit), and every counted cycle starts a new row. A skipped send-back neither counts nor breaks a row. The step runs inside the admission step's looks, which the watcher's tick calls.

### Rerunning a transient failure once

Built in issue #5324 (part 2 of #4421), after [Merge](../design/05-architecture/08-merge.md): a failure that shows no result from the project's code gets one automatic rerun per head.

`Domain\TransientCiFailure::of()` classifies a `FailedJobsResult` in plain code; no model reads the log. It answers a signature only when exactly one job of exactly one run failed and the forge gave its excerpt, since the excerpt shows the first failed job alone.

An excerpt with a test or gate finding (PHPUnit's `FAILURES!`, `ERRORS!` or numbered failures, `Failed asserting`, `AssertionError`, `Assertion failed`, `[ERROR] Found`, `not ok`, `FAIL`) is never transient, whatever network text it prints. A marker counts at a line's start or after a space or `]`, so a timestamp or `##[error]` before it hides nothing. Otherwise one line must match a signature:

- `NameResolution`: a host that does not resolve; `ConnectionLost`: a connection that times out or is reset (a refused connection is neither); `RegistryServerError`: an HTTP 5xx, only with an HTTP status before the number (`HTTP/2 503`, `status 502`, `returned error: 503`, `503 Service Unavailable`), never a size such as `returned 512 bytes`.
- Each of those counts only on a line that names a registry or the forge as a host (GitHub and its content hosts, `ghcr.io`, Packagist, `getcomposer.org`, npm, Yarn, PyPI, Docker Hub, RubyGems, crates.io), never in a path after a slash, so a service of the project's own out of reach goes back.
- `RunnerLost`: a runner that received a shutdown signal or lost communication with the server.

Anything else, a cancelled head, and a head without an excerpt go back as red CI at once.

`LookAtQueuedHead` asks [the blocker hold](#holding-red-heads-for-an-open-blocker) first, right after `recordFailed()`: a held head returns `Failed` at once, with no rerun and no send-back.

**One retry owner per project.** A project's `rerun_transient_ci` (true or false, true when unset) is split off in `config/packages/ai.php` and validated per project by `Infrastructure\TransientCiRerunConfiguration::ownersOf()` under a fixed key, as `heads_in_flight` is; any other value stops the boot.

The parameter `intakt.lanes.rerun_transient_ci` (`Contract\LanesServices::RERUN_TRANSIENT_CI`) maps each project to it. Where another controller already reruns the project's CI it is `false`, and `RetryTransientCi` answers `GoesBack` before it classifies, locks, claims or asks anything, because two one-rerun policies on one pull request ask the forge twice in either order.

The head then goes back as red CI; a rerun the other controller started reads as `Pending` and waits like any pending head. Tests: `TransientCiRerunConfigurationTest`, `ProjectTiersTest`, and the `testWithIntaktsRerunsOff*` cases of `RedCiSendBackTest` (both orders, a non-transient failure, a second failure, no excerpt, a held head).

Before it classifies, `UseCase\LookAtQueuedHead\RetryTransientCi` takes a Symfony lock keyed by a hash of the head's project, change and commit, without waiting: a look that finds it held is `Undecided`, also when its own excerpt could not be read. Under the lock it reads the head's row of `review_lane_ci_rerun` (`Infrastructure\CiReruns`, entity `Domain\CiRerun`, keyed by project, change and commit so it outlives the queue entry):

- No row: a failure `TransientCiFailure::of()` does not name `GoesBack`. For a match, unless `ReviewLaneHeads::isLatestLook()` still holds (a later look may have found the head green or running), it is `Undecided`. Otherwise it inserts the claim (a second insert is refused by the key), then calls the Forge contract `FailedJobReruns::rerunFailedJobsOf()` for the failed run.
- A refused or unanswered request is logged and `GoesBack`. A confirmed one sets `requested_at` and restarts `pending_since` (`ReviewLaneHeads::restartPending()`) in one transaction (`CiReruns::recordRequested()`), so admission by age counts from the rerun, and `Waits`. A worker that stops between the two writes leaves neither, so the claim stays unconfirmed and the next look sends the head back.
- A row: `CiRerun::awaits()` is true only when the rerun was confirmed and every failed run is one it asked for, at the same attempt, with or without an excerpt. Then the read is late and the head `Waits`; any other failure is the second one and `GoesBack`.

`LookAtQueuedHead` reads a waiting head back (`ReviewLaneHeads::current()`) and returns it as `Pending`; when that row is gone (a push replaced the entry during the request) the look stays `Failed`. A late read of the attempt already rerun keeps the row's `pending_since` from the rerun, so admission sets its look-again time like any pending head. The watcher's own read meanwhile records red CI on the head as before and keeps it queued, so its next read finds the rerun.

Tests: `tests/Core/Lanes/Domain/TransientCiFailureTest.php` (each recorded log under `tests/Core/Lanes/Domain/recorded-ci/`, and single lines: a refused connection, a registry name in a path, a byte count, an assertion diagnostic, a summary behind `##[error]`). In `RedCiSendBackTest`, among the rerun cases: a look with no excerpt while another look asks for the rerun, a late read without an excerpt, and a restarted wait that could not be written.

`tests/Core/Lanes/UseCase/AdmitToReviewLane/RedCiSendBackTest.php` (SQLite, `persistence` group) covers the rerun: one rerun per recorded signature and the head waits, a second failure or a re-queued head goes back with no second rerun, a late read waits, findings and cancelled heads go back at once, a refused rerun goes back, a new commit gets its own rerun, and an aged head waits afresh.

It also covers the races and exclusions: a newer look prevents the rerun, a look during the request neither asks again nor sends the head back, a replaced entry is not reported `Pending`, mixed causes go back at once, and a held head gets neither a rerun nor a send-back until the blocker closes.

### Holding red heads for an open blocker

Built in issues #5167 and #5168 (parts 1 and 2 of #4884; design: [Blockers](../design/05-architecture/08-merge.md#blockers)). After a `Failed` look records its mark, and before `SendBackRedCi`, `LookAtQueuedHead` asks `UseCase\LookAtQueuedHead\HoldForOpenBlocker` with the head, the look's number and its `CiState`. When it answers true the look sends nothing back: the entry stays queued, `Failed` and due, so it holds no review slot, is never admitted and is looked at again on the next turn.

It holds the head only when all of these hold, read in this order:

- `CiState::decidingState()` is `Failed`; a `Cancelled` head is never held and nothing is read.
- `BlockerMarks::openBlockerBesides(project, change)` names another open pull request of the project that carries the `blocker` label as Intakt's own App applied it last ([Forge contract](forge-contract.md#open-blockers)); a label a person or another App applied, or one taken off since, holds nothing. The lane's own `blocker` column is not used, because the fix's entry leaves the queue when its round starts.
- `CiGateEvidence::soleFailedGateOf(project, change, head)` is `MarkConfirmedBlocker::ADVISORY_GATE` (`audit`): every failure of the head's runs, older ones too, is a failed gate step naming only that gate ([Forge contract](forge-contract.md#failed-gates-of-an-exact-head)).

`ReviewLaneHeads::recordHold()` writes the blocker's pull request to the nullable `held_by` (migration `Version20261220120000`) unless a newer look started. Each look reads the entry again first (`current()`).

`ForgeReadFailed`, `ForgeRateLimited`, `ChangeNotFound` or `ChangeIdEmpty` from either read is logged as a warning and answers false, so the head takes the ordinary path: a read that keeps failing never holds a head. The first hold of a head is logged at info and later looks at the same head at debug, remembered per process (a restart logs each held head once more), so a long-open blocker does not log every held head on every turn.

The memory holds 1,000 heads; past that it forgets only the head looked at longest ago, so heads still held stay known.

**A recorded hand-over** (`MergeMainAfterBlocker::isHandedOn()`, asked before the marks) excuses the audit alone. The head stays queued while only that fails or its gate evidence cannot be read (a warning). Any other failure sends it back.

**With no open blocker**, a head with `held_by` that still fails only the audit goes to `UseCase\LookAtQueuedHead\MergeMainAfterBlocker`. A failed read warns and returns false. In order:

- `BlockerMarks::mergeCommitOf(project, held_by)` must return a merge commit; an unmerged close or a lost mark returns false.
- A new head (`ChangeHeads::isHeadOf()`) returns true without a hand-over.
- `BlockerMergeRoute::MergeMain` needs this install's pull request (`IssueOfChange` and a `created` opening, as [the rework does](build-rework.md#the-checks)) and a `branch_pushed` row for this head on that pull request's branch (its newest `change_opened` row).
- Otherwise the latest look's `Notice` asks its author to merge main (`blocker-merged-<head>`), under a lock of the head it does not wait for. A failed comment keeps the hold.
- In one transaction `ReviewLaneHeads::claimBlockerMerge()` clears `held_by` if `looks` and the blocker still match and the head was not handed over, and `BlockerMerges::record()` appends `blocker_merge_handed_over`. A lost claim or failed write rolls both back; the answer is true either way.

**The merge of main.** `KindsOfReworks` maps a current head's unspent `MergeMain` to `OpenPullRequestWork::MergeOfMain` (`OwedRework::MergeOfMain` from `SentBackHeads::reworkOwedOn()`). As in `DecideRework`, a failure beyond the audit goes before it and a change request [after it](build-rework.md#after-a-blocker). `PushBranch` refuses a head missing the fix.

Operators run `intakt:build:rework` until the build lane runs reworks. If nothing is pushed, the task goes to the Maintainer once.

A run holds a lock from before its `rework_accepted` row until it ends. When the lock is free, no newer head was pushed and nothing was handed over, the run was killed: the next look that keeps the head queued hands the task over (`InterruptedMergeOfMain`).

Each held head costs, every turn (a handed-on one without the listing and histories), its CI read, one listing of the open `blocker` items, the event history of each listed pull request (one call per 100 events, at most 30) and, while one of them holds, its gate evidence reads: the runs at the head, the jobs and logs of the failed ones and, when one gate remains, the head's check suites.

### A head that conflicts with main

Built in issue #5323 (part 1 of #4421). A forge runs no pull request workflow on a pull request that conflicts with main, so waiting for that CI would hold the head for nothing. `LookAtQueuedHead` therefore hands each head, after `startLook()` and before any CI read, to `UseCase\LookAtQueuedHead\TakeConflictPath`.

The step asks the Forge contract `HeadConflicts::conflictsAtHead()` about the exact queued head ([Forge contract](forge-contract.md)). A failed read (`ForgeReadFailed`, `ForgeRateLimited`, `ChangeNotFound`, `ChangeIdEmpty`), GitHub's `mergeable` still `null` included, is logged as a warning and counts as no conflict, so the CI read decides as before.

A pull request into another branch than the project's default branch never counts as conflicting, because GitHub's `mergeable` speaks of the pull request's own base and says nothing about main; its CI decides.

A conflicting head is `Conflicting`, reads no CI and is never admitted, so the turn goes on with the other due heads and admits them as usual. A look without a number writes nothing. Otherwise the Build contract `IssueOfChange::issueOf()` picks the route:

- A pull request a build of this install opened goes back to the builder for a merge of main (route `merge_main`). The work source already ranks its task as a merge of main ([Work intake](work-intake.md)).
- Any other pull request gets one notice. `ConflictingFiles` reads main's head from `ProjectForgeBranches` and lists, through `ChangedFilesBetween`, the files both sides changed since they parted: the forge names no conflicting file, and a conflict lies only in a file both changed.

The notice goes out through `GitHubForge/Contract/TaskComments::postOnce()` under the key `main-conflict-<head>`, so a retry never posts it twice. It names each file in a code span, with backticks and line breaks replaced.

The notice stays within 60,000 characters, below GitHub's comment limit of 65,536: files beyond that are counted in a last line (`and <n> more, which this comment has no room for`), and the ledger row keeps every file. A file list the forge cannot give whole, or a post that fails, leaves the head queued and due, and the next turn tries again.

Right before the post the step checks again: `ReviewLaneHeads::isLatestLook(entry, look)` must still match the row `sendBack()` would remove, `conflictsAtHead()` must still report a conflict at the same head, and `ConflictingFiles::isMainStillAt()` must find main at the commit the files were compared against (`ComparedFiles::$main`). A push to the pull request or to main during the comparison fails one of them, so the look posts nothing and leaves the queue alone: the entry stays due and a later look compares again.

Then, in one transaction (`atomically()`), `ReviewLaneHeads::sendBack(entry, look)` removes the row (same id, same look count, not handed over) and the step appends `head_conflicts_with_main` (project, change, head, `route`, and `files` for a notice; [Ledger](ledger.md)). A head whose row the ledger already holds for that project, change and head appends nothing again, so a head the watcher queues again records its conflict once. A refused append rolls the removal back.

Nothing reads `head_conflicts_with_main` yet. The registry-file merge, the Maintainer route and the dependency-bot wait of the [design](../design/05-architecture/08-merge.md#waiting-for-ci) are not built.

Tests: `tests/Core/Lanes/UseCase/AdmitToReviewLane/ConflictPathTest.php`, on SQLite, with recorded GitHub runs, scripted forge answers and a controlled clock. A conflicting head due before a head that merges reads no CI and leaves the queue with its `merge_main` row, while the second head is admitted in the same turn.

A notice over the limit lists what fits and counts the rest, and a push during the comparison, in the queue or on the forge, stops the post. `GitHubPullRequestBranchesTest` covers a pull request into another branch.

Also there: a pull request no build opened gets one notice naming only the files both sides changed (a name holding backticks included); the same head queued again posts and records nothing more; a failed conflict read falls through to the CI read; a refused post or a cut-off file list leaves the head queued and due; a refused record leaves it queued, and the next turn records it once.

`tests/Plugin/GitHubForge/GitHubPullRequestBranchesTest.php` covers the GitHub read: `mergeable` false is a conflict of that exact head, true is none, another head or a `null` answer fails the read, and a pull request of another repository is `ChangeNotFound` with nothing sent.

### A missed CI start

Built in issue #4455 (part 2 of #4426). A forge can miss a push and start no run, so `LookAtQueuedHead` hands each `NoRuns` look, with its number and time (`UseCase\HandleMissedCiStart\NoRunsLook`), to `UseCase\HandleMissedCiStart\HandleMissedCiStart`. A `NoRuns` head is never postponed, so it stays due and is looked at every turn.

The step first records `no_runs_since` (`recordNoRuns()`, only while empty). Then `Domain\MissedCiStart::of(head, now)` decides from the stored times alone, with `MissedCiStart::AFTER_SECONDS` (600, the design's 10 minutes):

- `Wait` before 10 minutes since `no_runs_since` (a first look counts from now), or before 10 minutes since `ci_nudged_at`.
- `ReadOnce` once 10 minutes passed with no `ci_nudged_at`.
- `HandOver` once 10 minutes passed since `ci_nudged_at`.

**Read once.** `claimRead(entry, look, at)` sets `ci_read_at` before the read, only while `handed_over_at` and `ci_nudged_at` are empty, `looks` still equals the look's number and no claim younger than `MissedCiStart::READ_CLAIM_LAPSES_AFTER_SECONDS` (600) holds. So of two turns only one reads, an older look never reads after a newer one started, and a turn that died while reading holds the read up for 10 minutes only. The pull request is read through the Forge contract `CiStartNudges::stateOf()` ([Nudging a missed CI start](forge-contract.md#nudging-a-missed-ci-start)).

A failed read (`ForgeReadFailed`, `ForgeRateLimited`, `ChangeNotFound`) is logged as a warning and `releaseRead()` empties the claim again, only while it is this turn's, so it neither nudges nor hands over. Only during the first 30 minutes since `no_runs_since` (`MissedCiStart::READS_GIVE_UP_AFTER_SECONDS`, 1800) does the next look read again: a failed read from then on hands the head over with cause `unread`. A merged or closed pull request is handed over at once, without a nudge, by `handOverAfterRead(entry, claimedAt, at)`.

A hand-over after a read that does not happen (refused by the ledger, cut off by an exception, or a run seen meanwhile) also gives the claim back, so the next look reads again and hands over with the cause it reads. The claim is given back in a `finally`, so an exception never leaves it set.

**Nudge once.** After reading an open pull request, `claimNudge(entry, claimedAt, at)` sets `ci_nudged_at`, only while it is empty, `ci_read_at` still holds this turn's claim and no look found a run since the entry was read: `run_seen_look` unchanged. `handOverAfterRead()` requires the same. A newer look that also found no runs does not stop it. If a look found a run, the claim is given back and nothing is nudged, because that look decides.

A turn that dies while reading never sets `ci_nudged_at`, so the hand-over never counts a nudge that did not come; only a turn that dies between `claimNudge()` and the forge call does. A look that starts during the nudge call itself is not seen.

The open pull request then gets `CiStartNudges::nudge()` (on GitHub a close and a reopen). A failed nudge is logged and still counts as the one nudge. It is no CI retry: no run failed. A look that later finds a run is `Pending`, `Finished` or `Failed` (red CI) and never reaches this step.

**Hand over once.** `handOver(entry, look, at)` sets `handed_over_at` only while it is empty and `looks` still equals the look's number, so a later look that may have seen the run start decides instead. In the same transaction (`atomically()`, which commits only when the hand-over and its record both succeed) it appends `ci_start_handed_over` (project, change, head, `cause`: `nothing_started`, `merged`, `closed-unmerged` or `unread`; [Ledger](ledger.md)).

A record the ledger refuses is logged and rolls the write back, and so does an exception, so the head is never out of the queue without its record and the next look hands it over. A handed-over head leaves `due()` and `waits()`, `takeForReview()` and `takeAdmitted()` no longer remove it and `chooseAllForReview()` no longer chooses it, also for a turn that read it before. A new head for the change replaces it with empty times.

**Concurrent turns.** The step holds no lock; each write is one conditional statement, and its guard is what keeps two turns apart.

A read needs `claimRead()` (the look still the newest, not handed over, not nudged, no live claim). A nudge or a hand-over after a read needs this turn's claim and `run_seen_look` unchanged since the entry was read. A hand-over without a read needs `handOver()` (the look still the newest). A turn whose guard fails writes nothing and leaves the decision to the turn that changed the row.

The step runs inside the admission step's looks, which the watcher's tick calls ([Admission in the watcher's tick](#admission-in-the-watchers-tick)).

**Picking up a handed-over head.** `intakt:lanes:handed-over` (`UseCase\ReturnHandedOverHead\HandedOverHeadsCommand`) lists the rows `handedOver()` gives: every head with `handed_over_at` set, oldest hand-over first, with project, change, head and hand-over time, whichever step handed it over (a missed CI start, the [review cycle limit](#the-review-cycle-limit) or the [review size limit](#size-screening-of-a-pushed-head)); the cause is in the ledger row.

Below those rows, under a line telling the Maintainer to push a fix, or to run `intakt:review:retry` when the change was not the cause, it lists `handedBackAfterFailedBoot()` with project, change, head and the boot's reason ([Boot step](boot-step.md#in-the-watcher)).

The reason goes through `OutputFormatter::escape()`, so a tag such as `<info>` in it prints as written. It says "No head is handed over." only when both lists are empty. Putting back a head handed back after a failed boot is refused with an error that names the same two ways, and the head stays parked until a push or [an asked boot](boot-step.md#a-boot-someone-asks-for).

With `<project> <change>` it calls `returnHandedOver(project, change, now)`, which empties `handed_over_at`, `no_runs_since`, `ci_read_at` and `ci_nudged_at`, sets `look_again_at` to now and gives the row a new id, only while the head is handed over. The head is then due at once and gets a fresh ten minutes, one read and one nudge.

A turn that read the entry before the hand-over gets no look number at the new id, so it never hands the head over again. A head not handed over, or a project without a change, fails with an error and changes nothing.

The command first checks that the change has a handed-over head, so a queued or unknown change is told that no head of it is handed over, whatever its count. A change at or past the review cycle limit (`ChangeRequests::completedCycles()` against `Domain\ReviewCycleLimit`) is refused with an error naming its count and the limit. Its head stays handed over: the next turn would hand it over again; the hand-back that gives a person's head one full review is not built yet.

Nothing notifies the Maintainer: the notice and Needs-you item come with the other hand-overs (T67).

Tests, on SQLite, with recorded GitHub CI answers, a recording `CiStartNudges` double and a controlled clock: `tests/Core/Lanes/UseCase/HandleMissedCiStart/HandleMissedCiStartTest.php`. No run for 599 seconds reads nothing; at 600 seconds the pull request is read once and nudged once; a later look does not nudge again.

Also there: still no run 10 minutes after the nudge hands over once (also for a second look that read the head before); a run after the nudge is neither handed over nor nudged; a merged or closed pull request is handed over without a nudge, and as merged on the next look when the ledger refused its record.

A failed read is read again next look, at 29:59 too, and handed over as `unread` at 30 minutes; a failed nudge still counts.

Also there: a refused record is handed over next look; an exception before the record leaves the head due; the install's Doctrine ledger commits with the hand-over; a handed-over head is not chosen for review from an earlier read.

Also there, by forced order: two turns that read the head before either wrote read and nudge once; an older look whose read a newer `Pending` look overtook neither hands over nor reads and nudges.

Also by forced order: a newer `Pending` look during the pull request's read stops the older look's nudge, also when an earlier look had set `pending_since` already; an entry read before a closed pull request's hand-over neither reads nor nudges it again once its claim lapsed and it reopened; a merged hand-over cut off by an exception is handed over as merged next look; a new head after a hand-over is queued with empty times.

Also there: a turn that died after claiming the read leaves nothing nudged, and the read is taken again once its claim lapsed; a newer look that also found no runs during the read does not stop the nudge; an entry read before a hand-over does not hand the returned head over again.

The command's tests, on SQLite: `tests/Core/Lanes/UseCase/ReturnHandedOverHead/HandedOverHeadsCommandTest.php`. Handed-over heads are listed without the queued ones, heads handed back after a failed boot with full head and reason (alone, beside them, or holding a console tag), an empty list says so, a failed boot's head is refused a put-back and stays parked, a head put back is due at once with empty missed-start times, and a queued head, another project's change, an unknown change or a missing change is refused.

A change at or past the review cycle limit is refused and stays handed over; one a cycle below it is put back. A queued or unknown change out of cycles is told that no head of it is handed over.

A head handed back after a failed boot is listed with its full commit, reason and fix beside the handed-over ones, and also alone; it is not put back.

Tests, on SQLite:

- `tests/Core/Lanes/Infrastructure/ReviewLaneHeadsTest.php` (a second head replaces the first and resets its times, the same head keeps them, a head for a change in review is queued next, a replaced head is not taken, `pending_since` written only while empty, a replaced entry's turn leaves the newer one alone, also after pushes A, B, A).
- Also in `ReviewLaneHeadsTest.php`: two looks on one entry take numbers 1 and 2, a look at a replaced or taken entry takes none; every pending, red or finished look raises `run_seen_look`, also with `pending_since` set, and an older one never lowers it.
- Also there: finished CI written only while empty, cleared by a new head and left alone by a look at the replaced one; finished CI emptied by a failed look, but not by a failed look at a replaced head, one that started earlier or one with the mark's own number, and not set by a green look that started earlier; the waits of a finished and an unfinished head, and none once a review took the head).
- Also there: a head that waits for main is `ForMain` with its first green time kept until the wait ends; a look at a replaced entry changes nothing, also after pushes A, B, A, and neither does a look without a number; a push ends the mark, and an unfinished head stays `ForCi`.
- `tests/Core/Lanes/Infrastructure/ReviewLaneHeadsFirstGreenInterleavingTest.php` (an older red write forced between the statements of a newer green write leaves the reported first green and the stored `ci_finished_at` in agreement; a green look after a red look reports a new first green).
- `tests/Core/Lanes/Infrastructure/ReviewLaneHeadsRaceTest.php` (a competing insert forced between the update and the insert, taken by a review before the retry or left queued, and a queue that loses every attempt).
- `tests/Core/Lanes/UseCase/LookAtQueuedHead/LookAtQueuedHeadTest.php` (a pending head, replayed from a recorded GitHub answer, stays queued with its look-again time and holds nothing, an unreplaced cancelled run fails the head, a queued run a newer green run replaced holds nothing, a head without runs keeps its look-again time and still has no `pending_since` 30 minutes later, the forced order where one turn records pending and the other turn's read then fails, an answer about another head).
- Also in `LookAtQueuedHeadTest.php`: `lookedAt()` reports the first-green moment of an accepted green look, nothing for a second green look, and nothing for a green look a newer red look outran (forced order); finished CI, which records `ci_finished_at` so the head waits for a reviewer, while pending CI leaves it waiting for CI, and failed CI, also beside a green or a running run, which leaves the review cap admitting a build.
- Also there: a green head that a later look finds red leaves the cap, one found pending, without runs or unread keeps holding it, and one found green again holds it again; the forced orders where an older red or green read writes after a newer read of the other color and changes nothing.
- `tests/Core/Lanes/Domain/ReviewAdmissionTest.php` (looks folded from recorded GitHub answers, a controlled clock, no database): a finished head goes before a pending one, a head pending for 30 minutes is admitted and one pending for 29 minutes or without `pending_since` is not, a finished head taken first leaves no second free slot idle, no more heads than free slots, finished and aged heads oldest first, a blocker whose CI finished last taken first while the others keep their order.
- Also in `ReviewAdmissionTest.php`: a failed head pending long ago, a head without runs 30 minutes later, a head without runs whose `pending_since` lies 30 minutes back and an unread head are not taken.
- `tests/Core/Lanes/UseCase/LookAtQueuedHead/ReviewMarkOrderTest.php`: with a clock that never moves, an older red read written after the newer green one keeps the head in the cap, for a re-run that keeps its creation time and run number, a later run start, a re-run with the same start, and two reads that both include a later check.
- Those look tests, and the admission and missed-start tests below, read no failed-job count (`UncountedFailedJobs`), so a red head stays queued there as a failed count read leaves it.
- `tests/Core/Lanes/UseCase/AdmitToReviewLane/RedCiSendBackTest.php` (recorded GitHub runs, a controlled clock, the install's ledger and `ChangeRequests`): a red head with a free slot leaves the queue with its count recorded and nothing admitted; with a cycle limit of 1, two red send-backs in a row still let a green head be chosen and the third hands the next green head over; the row records the requests for changes published before it.
- Also there: an unreplaced cancelled run is sent back with the cause `ci_cancelled`, its pull request read after its CI; a head a push moved on, or whose pull request cannot be read, is not.
- Also there: a newer look that marks the head green during the count read keeps it queued with no record; a refused record leaves it queued and the next turn records one send-back; a rate-limited count leaves it due; a count of 0 is still a send-back; a result with an excerpt records it beside the count, and one without leaves the row's `excerpt` key out.
- Also in `RedCiSendBackTest.php`, with the real publication lock: a head whose verdict publication holds the lock stays queued with no record, and the next turn sends it back; a publication tried while the step reads the published requests is refused.
- The main question: `HeldBaseWhenHandlerTest.php`, `MainAtCiRunTest.php`, and `RedCiSendBackTest.php` (heads behind main use no cycle, and an unreadable main leaves the head queued).
- `tests/Core/Review/Infrastructure/StoredChangeRequestsTest.php` (`persistence`) covers the tally: two send-backs count none, the third one, five count one, a published request for changes gives two free ones again, and another change or project counts none. With every row in one frozen instant, two send-backs before a published request for changes and one after it count one cycle, three before it count two, and a red-CI row that does not read counts none.
- `tests/Core/Lanes/UseCase/AdmitToReviewLane/AdmitToReviewLaneTest.php` (recorded GitHub answers, a controlled clock): a finished head is chosen before an older pending one and stays queued, and is chosen again on the next turn; a head pending for 30 minutes is chosen, stays due and is chosen again, while one pending for 29 minutes stays with a later look-again time; two free slots take a finished and an aged pending head, both stay queued; one left over is postponed; no free slot chooses nothing.
- Also in `AdmitToReviewLaneTest.php`: with the lane lock held by the test, the chosen head stays queued and due, and the next turn chooses it; a pending backup that fills a stale choice's slot is never postponed and stays due; a postponement forced to fail (a SQLite trigger) puts back the one before it and leaves the chosen head due.
- Also in `AdmitToReviewLaneTest.php`, for a head that waits for main: an older admission whose boot ends late neither ends nor starts again the wait a later one decided, nor marks the same commit pushed again; a turn that leaves the head out ends its wait, and one that admits it again keeps it; a copy of an admission is refused.
- Also in `AdmitToReviewLaneTest.php`, with a configured limit of 2: a head at or past the limit is handed over with cause `review_cycles` in the install's ledger and not chosen, one cycle below it is chosen; a backup fills the slot; an aged pending head at the limit is not postponed.
- Also in `AdmitToReviewLaneTest.php`, with blocker detection scripted in the advisory case's shape (`ScriptedBlockerDetection`: main's audit fails, #4870's fix passes after it): an advisory blocker takes the only free slot ahead of an urgent head whose CI finished first, in the turn that marks it and on the next; a blocker at its cycle limit is handed over and the urgent head takes its slot; no free slot admits no blocker; a push that replaces a marked blocker starts unmarked.
- `BlockerMarkingOnSqliteTest.php` also runs admission with three free slots over three red heads (#4872, #4873, #4874, in `recorded/others-red-on-the-audit.json`) while #4871 is open and labeled: heads failing only the audit stay queued with no `red_ci_sent_back` row.
- There, one failing the tests beside it, or with a second job failing outside the gates, is sent back; once #4871 merges each head gets one merge or notice, and a handed-on head that fails the tests too goes back; closed unmerged, all three go back; a head's own label holds only the others; an unreadable listing sends them back with a warning.
- `HoldForOpenBlockerTest.php` adds that a cancelled head reads nothing, another sole gate holds nothing, a rate-limited read of the marks or of the gate evidence sends the head back with a warning, and a head's first hold logs at info and the next at debug.
- `MergeMainAfterBlockerTest.php` checks each answer.
- `BlockerMarkingOnSqliteTest.php` adds that a marked head is recorded and reported, again on a second green look, a half-written mark records nothing, and a write of the mark that SQLite refuses is logged and leaves the head unmarked. Its replay of the whole advisory case, up to the owner action, is described in [The Maintainer](maintainer.md#the-blocker-stall-check).
- `WatchPullRequestsHandlerTest.php` adds that a marked blocker starts its round before a head whose CI finished first.
- Also there: a replacement pushed before the hand-over (forced order) stays queued with no record; a refused record leaves the head queued, unchosen, and handed over next turn; no free slot hands nothing over. `tests/Core/Lanes/Domain/ReviewCycleLimitTest.php` covers the boundary and a limit of 0; `ReviewLaneChoiceTest.php` covers `without()`: the slot count kept, a backup left out, a pending head left out.
- Also there, with the real publication lock: a publication tried while the turn counts is refused until the choice commits, and the next turn hands that head over; a head whose publication holds the lock stays due, not handed over, while a backup takes its slot.
- Also there, through `startWithCyclesLeft()` (issue #4650): a request for changes published after the admission that uses the last cycle hands the head over at the start with cause `review_cycles` and runs no start; one cycle below the limit the start runs and takes the head while the publication lock is held; a busy lock runs nothing and hands nothing over.
- Also there: a refused record or a replacement pushed after the admission leaves the queued head as it is at the start; a copy of the admission is refused.
- Also there (issue #5261), with `QueuedCycleHandOvers` as the command bus: a new green head of a change out of cycles, on a pull request address, is handed over and its queued publication, delivered to the handler over `ScriptedGitHub`, writes exactly one comment and one `error` status.
- Also there (issue #5291), counting the comment and the status GitHub stored apart after each pass: two deliveries of the same queued hand-over leave one of each after both passes; a first delivery whose status is refused leaves one comment and no status (one status attempt), and the second adds only the status.
- Also there (issue #5261): a hand-over at or past the limit, at admission or at the start, queues one `PublishReviewCyclesHandOver` with the configured limit; a head with cycles left, a refused record (at admission or at the start) and a replacement pushed before the hand-over queue none.
- Also there (issue #5292), on the install's SQLite ledger: six cycles completed under a limit of 4, then the setting changed to 7, record `cycles` 6 and `limit` 4 and publish `4 of 4`, one comment and one status after each of two passes.
- `tests/Core/Review/UseCase/PublishVerdict/PublishReviewCyclesHandOverTest.php`: the comment's one line and the status text, the recorded limit in both places, a live project's pull request not handed to Intakt gets no write while a handed one does, a local branch is logged and writes nothing, and a busy publication lock refuses the publication for Messenger to retry.
- Also in `PublishReviewCyclesHandOverTest.php`, for a second claim on the same head (#5293): one new comment at the new limit before its status, a redelivery writing nothing, a delivery cut off after the comment getting only the status, an overlapping delivery refused and its retry leaving one new comment and one new status, a claim at the first limit keeping the first comment. `AdmitToReviewLaneTest.php` runs 4, put back under 7, then 5 through admission and publication.
- Also there (issue #5293): after the upgrade, the previous release's comment at 7 (claims at 4 and 7 before its delivery) is not posted again, and a claim back at 4 gets a comment at 4; claims at 5 and 7 after one without a known limit each get their own comment.
- Also there (issue #5291): a redelivery posts no second comment and no second status; one after a refused status posts only the status; a head already showing the status gets only the comment; an overlapping delivery, forced during the first one's pull request read, is refused (`PublicationBusy`) and its retry leaves one comment and one status; a `null` status row fails the delivery with no write.
- Also there (issue #5292), with every claim recorded before the first delivery: a command queued at 4 publishes 7 once a newer cycle claim of the head recorded 7, and the second command adds nothing; a newer missed-CI claim of the head (also in another spelling of the pull request) suppresses the answer, one of another head, project or change does not; a cycle claim after a missed-CI one publishes its own limit.
- Also there (issue #5292): a row without `limit` publishes its verified limit (4 of 4 though 6 cycles were completed), and without one, or with a recorded limit of 0, writes nothing and logs a warning naming the event; no claim writes nothing; the claim is read while the publication lock is held.
- Also there (issue #5294): a head that moved, a change closed after the hand-over was found, and a verdict published after the hand-over each get neither comment nor status.
- `tests/Core/Review/UseCase/PublishVerdict/RecoverReviewCyclesHandOverTest.php` (issue #5294), counting comments and status writes apart: a hand-over with nothing published gets one comment and one status on the first pass and nothing on the second; six cycles under 4 with the setting at 7 publish `4 of 4`; a publication cut off after its comment gets only the status.
- Also there: a row without `limit` uses its verified limit, and one without schedules and writes nothing and logs the event to confirm; a missed CI start, another head, a live project and a later verdict schedule nothing; a head moved, a change closed or a verdict published between the pass and the delivery gets nothing; a second claim at 7 gets its own comment and status, then nothing more.
- Also there: a listing or a redelivery that spells the pull request otherwise than the hand-over schedules or posts no second comment.
- In both files (issue #5933): a newer size hand-over of the head keeps the cycle answer from being published or scheduled.
- `GitHubPublishedAnswersTest.php` covers the read, `WatchPullRequestsHandlerTest::testEveryOpenPullRequestIsAskedForItsReviewCycleHandOverWhetherOrNotItHasARound` and `testWhenTheHandOverReadOfTheFirstOfTwoPullRequestsFailsTheSecondIsStillAskedAndTheTickReportsTheFailure` the watcher's call, and `AdmitToReviewLaneTest.php` the catch-up after 4, 7 and 5 (comment, status and record at 5, nothing scheduled).
- Also in `AdmitToReviewLaneTest.php`, on the install's SQLite ledger: a hand-over whose publication never ran gets one comment and one status from the next pass and nothing from the pass after it.
- In the watcher's tick, `WatchPullRequestsHandlerTest::testAVerdictPublishedAfterTheAdmissionHandsTheHeadOverWhenItUsesTheLastCycle` forces that order: no round is queued or stored; `testAnAdmittedHeadStillBelowTheCycleLimitStartsItsRound` and `testAnAdmittedHeadWhoseVerdictIsBeingPublishedWaitsAndStartsOnALaterTick` cover the other two sides.
- Also in `AdmitToReviewLaneTest.php`, through the watcher's `StartedRounds::startOnce()`: a start the gate defers (`testADeferredRoundStartLeavesTheSameHeadDueAndARetryTakesItWithOneStoredRound`) or a round record forced to fail after the take (`testARoundStartThatFailsAfterTheTakeBeforeItCommitsPutsTheSameHeadBackForARetry`, a SQLite trigger) leaves the same entry due and no round; the retry takes it and stores one round. An admission whose CI a newer look found red, whose entry a push replaced, or that a later turn overtook takes nothing.
- Also in `AdmitToReviewLaneTest.php`, through `Contract\ReviewLaneAdmission` (recorded GitHub runs, a `MockClock`): a project's admission reads only its own heads' CI and leaves another project's due head unlooked; an admission of some changes leaves another change's due head unread and unchosen; a project without a due head reads no CI; a finished head comes before an aged pending one in the same call.
- Also there, with the caller's free review slots: with none, no finished head is admitted and it stays due; with one, one of two finished heads is admitted.
- Also there, through the contract: an admitted head stays queued until a take in a transaction removes it; a push that replaces the entry makes the take return false and the replacement stays queued; a take outside a transaction, or of an object `admit()` did not return (a copy too), is refused and leaves the head queued.
- `tests/Core/Lanes/Infrastructure/ReviewLaneLostTransactionTest.php` (group `persistence`): the take is refused when PDO ended the transaction DBAL still counts (no round stored, the head still queued); a start that committed past DBAL leaves the head due; a start suppressed by a stale round that still owes its queued line takes nothing (`testTheHeadStaysQueuedWhileItsStaleRoundStillOwesItsQueuedLine`).

  The take is also refused when the driver cannot confirm a transaction (`testTheTakeIsRefusedWhenTheDriverCannotConfirmATransaction`, a native connection that is neither PDO nor `pgsql`), and outside any transaction. The two PDO cases skip on a driver that is not PDO.
- Also there, on every driver without a skip: `testARollbackBehindDbalLeavesTheHeadQueuedUntilTheRoundRetryCommits` rolls the transaction back behind DBAL through the driver's own connection (`PDO::rollBack()` on PDO, `pg_query($native, 'ROLLBACK')` on native `pgsql`; any other native connection fails the test with the driver's name), so the take is refused and the head stays queued with no round, then a retry through `StartedRounds::takingAfterStart()` takes it and stores one round.
- That case runs on SQLite in `bin/check` and on every engine in CI's `persistence-engine` jobs. CI's PostgreSQL jobs use `pdo_pgsql`, so the `pg_transaction_status()` arm is proven only by a local run with a `DATABASE_URL` ending in `?driver=pgsql`.
- `ReviewLaneHeadsTest.php`: `due()` gives only the heads whose time has come, earliest first; `dueIn()` reads 501 held changes in two batches and keeps the earliest first across them, and no held change gives no head.
- `tests/Core/Lanes/UseCase/QueuePushedHead/QueuePushedHeadTest.php`: a pushed head is queued due at the clock's now, a later push replaces it due at its own time, a failed boot's parked red head is due now while a due red head keeps its time, and a head the store cannot write is logged as an error and fails the caller, and `WatchPullRequestsHandlerTest::testTheNextTickQueuesTheLatestHeadAgainAfterTheReviewLaneCouldNotTakeIt` shows the next tick queuing it again.
- `QueuePushedHeadTest.php` also covers the failed boot's hand-back: parked a year with its reason and no finished mark, also without a lane entry and then listed once when handed back twice, a handed-over entry left as it is, a hand-back of an older commit leaving the newer head due without a reason, a push or a red read dropping the reason, and a hand-back the store cannot write failing the caller.
- `QueuePushedHeadTest.php` also checks release of a replaced commit as `no_longer_ready` (#5313), that a landing turn's prepared merge is not queued, that a landing record forced during the push's decision waits and then finds the turn gone, and that the listing passes on the prepared merges landing kept (#5376), and failure logging with the head before rethrowing.
- Also there, the conditional re-queue: it fills an empty queue, keeps a due entry of the same commit as it is, makes a parked one due and keeps a hand-over, leaves a newer head, and inserts for the same change number in another project without touching the first project's entry. A re-queue that meets a newer head's open insert on a second connection fails and is logged, and its retry leaves the newer head.
- `tests/Core/Lanes/UseCase/ForgetClosedHeads/ForgetClosedHeadsTest.php`: a closed pull request's entry leaves the queue while an open one stays, and a store that cannot delete is logged as an error and fails the caller; `WatchPullRequestsHandlerTest::testAFailedRemovalOfClosedEntriesBringsTheListingBackAndTheNextTickRemovesThemAgain` shows the rollback and the retry.
- `tests/Core/Lanes/Infrastructure/ClosedChangeHeadsTest.php`: forgetting closed pull requests keeps the open ones and other projects' rows, a listing longer than one batch is forgotten whole, and a listing with no open pull request removes only its own project's rows, and forgetting again changes nothing.
- `WatchPullRequestsHandlerTest::testAClosedPullRequestsHeadLeavesTheReviewLane` (recorded CI, a `MockClock`, the lane lock held so a look marks the green head finished without a choice): the entry holds a review cap of 1, then a listing without its pull request removes it and the cap admits a build again, while the still-open pull request and another project keep their entries.
- `tests/Core/Watcher/UseCase/WatchPullRequests/WatchPullRequestsHandlerTest.php` (recorded CI, a `MockClock`, through the watcher's tick): a pushed head with pending CI, after one admission turn with one free slot, stays queued with a look-again time 60 seconds on, starts no round and leaves the lane lock free; a later head of the change replaces the queued one; a listing that moved without a new head, or did not change, queues nothing.
- The same file, through the tick's own admission: `testAFinishedHeadWaitsWhileTheLaneLockIsHeldAndStartsOnceALaterTickAdmitsIt`, `testAFinishedHeadWithoutACurrentAdmissionStartsNoRoundAndStaysDue`, `testAnAdmissionAPushReplacedBeforeTheTakeCommitsNoRoundAndKeepsTheNewerHead`, `testAPullRequestClosedBetweenTheAdmissionAndTheTakeIsNotQueuedAgain`, `testAPullRequestClosedBetweenTheGreenReadAndTheOfferIsNotQueuedAgain`, `testTwoOverlappingTicksHoldingDifferentHeadsEachStartTheirOwnRound`, `testARedHeadWhoseFailedJobsTheLaneCannotCountStaysDueForTheLanesNextLook`, `testAGreenHeadTheLaneHandedOverGetsNoCiReadUntilItsEntryIsReturned`, `testAHeadWhoseHandOverCannotBeReadStaysPendingWhileAnotherHeadStarts`, `testAFailedAdmissionStartsNoRoundAndStillSettlesTheRedAndPendingHeads` and `testAStaleRoundsHeadQueuedAgainLeavesANewerHeadAListingQueuedMeanwhile`.
- The same file, starts by age: `testAHeadWithFinishedCiStartsItsRoundBeforeAPendingHeadTheLaneAdmitsByAgeInTheSameProject`, `testAPushedHeadPendingForThirtyMinutesStartsItsRoundAndItsCiIsStillReadAfterwards` (none at 29 minutes), and in forced order `testAHeadWithFinishedCiStartsBeforeAHeadTheLaneAdmitsByAgeAfterTheWatcherReadBothGreen` and `testAHeadTheLaneAdmitsByAgeAfterTheWatcherReadItGreenKeepsItsCiReadAndLosesItsApprovalsWhenItTurnsRed`; no round for `testAHeadTheLaneAdmitsByAgeAfterTheWatcherReadItRedStartsNoRound`, `testAHeadTheLaneAdmitsOnFinishedCiAfterTheWatcherReadItPendingStartsNoRound` or `testAPendingHeadTheLaneAdmitsByAgeThatFailsToBootGoesBackAndIsNotReadAgain`.
- The same file's queue tests: `testTheNextTickQueuesTheLatestHeadAfterAnInterruptionBetweenTheListingAndTheQueueWrite` (interruption before the write),
  `testAPushBackToTheLastAcknowledgedHeadIsQueuedAfterAnInterruptionLeftTheNewerHeadInTheReviewLane` (interruption after the write, then a push back),
  `testTheNextTickQueuesTheLatestHeadAgainAfterTheReviewLaneCouldNotTakeIt` (failed write), `testAFailedQueueWriteLeavesTheOpenPullRequestToTheStatusPass`,
  and `testARefusedAcknowledgementOfOneHeadIsLoggedAndTheHeadsAfterItAreStillQueued` (the next head is queued and its `queued_head` stored).
- `tests/Core/Watcher/UseCase/FindChangedPullRequests/FindChangedPullRequestsTest.php::testAnAcknowledgementIsSeenAtOnceAndALaterFlushOfItsWorkerNeverAcknowledgesANewerListing`: after pushes A, B, A listed and queued by two workers, a later flush of the worker that acknowledged A leaves B in the lane and the newest listing's A unqueued.

## Size screening of a pushed head

Before any CI read, send-back or admission, `LookAtHeads` asks `PushedHeadSizing::screen()` about each due head. `SizePushedHead` asks the query bus for the whole change of exactly that commit (`WholeChangeAt`, merge base to head), which `LocalGitForge/UseCase/SizePushedHead/WholeChangeAtHandler` reads from the watched project's clone as the review reads it, with every changed page under `docs/` whole in the patch (`LocalGitForge::changeWithWholeDocsAt()`).

`SizePushedHead` measures that change with `PushedHeadSize` (code by changed lines, Markdown and text files by a word diff, matched moved lines under `docs/` left out one to one, all in characters and summed once) and compares it with `ReviewSizeLimits::for()`.

What encloses a moved line stays in the measure, on the old page and on the new one. `EnclosingLines` finds the headings above it and the opening line of each list item, block quote, table and fence around it.

Each such line counts whole and once per page, also when it moved too or did not change. A page without moved text counts only its edits.

A line in raw HTML is no heading: `MarkdownVerbatim` reads a block such as `<div>` or `<details>` up to its blank line, and a comment or `<pre>` up to its end mark.

Markdown readers differ on a numbered item that does not start at 1 right under an open paragraph of a block quote (`2026. More text`). `EnclosingLines` reads such a page both ways, and what either reading finds counts:

- the line goes on with the paragraph, so the quote still encloses it;
- the line ends the quote and opens an item, which encloses what follows.

A line that either reading takes for code holds no link. In both readings, `1. More text` there opens a list, and `2. b` right under `1. a` starts the next item of its list.

A line carried from main never counts as moved. A line is carried when main added it under `docs/` after the branch left main: `CarriedLines` reads the added lines in the hunks of main's own diff from the oldest commit where the branch left main to the current merge base. A branch that never merged main has none. A page that is not UTF-8 is shown with escapes, so such a line is known in that form too.

A removed or added line with the text of a carried one, also with only its link target rewritten, is never matched, so both sides count. A real move can therefore count too large, for example when main added the line before the branch moved it. That is accepted, because the head then goes to the Maintainer instead of past the limit unseen.

Those lines are read with the change (`WholeChange`). If they cannot be read, the whole read fails like any other. One longer than 10,000 bytes and than every changed line equals none of them, so it is skipped.

The read itself is bounded, so no pull request can use up the watcher's memory. `LocalGitForge` counts every byte git prints for one change (`ReadAllowance`): the patch, both blobs of each changed file, the list of changed files, the head's own commits and what main changed under `docs/`. Past 32 MB it stops git and throws `ForgeReadFailed` with the cause `ChangeTooLargeToRead`.

`SizePushedHead` takes that cause as oversize, whatever `review_size_limit` says, and hands the head over in the same tick; its `head_split_requested` row has `characters: null`, because nothing measured it. `changeAt()`, which the review and the check of an earlier head's round use, has the same bound and fails like any other read. Measured at the bound, the highest peak was 354 MB of the worker's 512 MB, in a process that held 10 MB before the read.

A watcher that already holds much more than that can still be stopped once by such a change. It starts again with little in use, and its next tick hands the head over.

A patch that was read but has more than 4 MB or 250,000 lines is not measured line by line: its size is its own length. No changed text is missing from that length, so at any usual limit such a head is handed over too. Only an unchanged line that encloses moved text counts on both pages and stands in the patch once.

The Markdown scan for enclosing lines and links has an allowance (`MatchingWork`), one step for each level a line is read at and one for each line named, in each of the two readings of a page that has them. Once it is used up, no line of the change counts as moved, which only counts more.

A line that moved to another page with only a link target rewritten counts as moved too. In a fence, indented code, raw HTML or a code span over several lines, brackets are no link, so there only an identical line does.

The same holds for a line of more than 10,000 bytes: `MovedLineMatch` looks for no link on it, because a line full of backtick runs could take over a minute.

A head at the limit proceeds; one character above it is handed over (`handOverCommit()`, only that commit's entry) together with a `head_split_requested` row. A change without an entry gets one that is handed over at once, so `intakt:lanes:handed-over` lists it. The conditional write decides, so two screenings at once record one request and queue one [published answer](#the-published-size-hand-over).

A head that waits for its split is not read at all until the Maintainer returns it. For any other measured head the clone is asked only for its merge base (`MergeBaseAt`, after a fetch of the base).

While that is the `base` of the head's newest `head_sized` or `head_split_requested` row, the row gives the size and no second diff is read. Another merge base, or a row without one or without a size, measures the head again. The size is compared with today's limit and the current entry:

- a lower limit hands the head over;
- a raised one lets it proceed once the Maintainer returned it;
- a head returned unchanged and still past the limit is handed over again.

A project that is not watched starts nothing and hands nothing over, also when its head was measured while it was. A read that returns another commit leaves the head unstarted for a later tick (`Unread`), and so does a push, during the read or since the measurement: a queued entry of another commit is left as it is and records nothing for the old one.

A head that cannot be measured leaves `screen()` as the read's own exception, without the bus's wrapper, and backs off like any other head that fails (`HeadBackOff::tryAlone()`), alone, so the heads after it go on in the same tick:

- a failed read, a database error or a split request the ledger refuses counts as a failure (`head_failed`), and the fourth in a row hands the head over (`head_handed_over`);
- a head the clone has not fetched yet waits as `waiting_for_head` and counts no failure, and neither does a disk hold or a rate limit;
- an approval withdrawal it still owes is sent in the same step, and a refused withdrawal is the failure that counts.

The entry is checked and `head_sized` recorded in one transaction that first takes the entry's row lock (`ReviewLaneHeads::heldForWriting()`), so no push replaces the head in between. After the commit the entry is read once more, because a change without an entry has no row to lock.

`DecideRework` asks the same question under its decision lock. It leaves a head that cannot be measured undecided and refuses one past the limit as `past_split_tier` without spending a run, and `intakt:build:rework` hands the task over ([Hand-overs](hand-overs.md#the-caller)).

### The published size hand-over

Built in issue #5933. In the transaction that hands the head over and appends `head_split_requested`, `SizePushedHead` dispatches `Review/Contract/PublishSizeHandOver` (project, change, head) to the `async` transport. When the ledger or the queue refuses its write, all of it rolls back.

`PublishSizeHandOverHandler` publishes where [the cycle hand-over](#the-published-hand-over) does and through the same path, under the change's publication lock: one comment, then the `intakt/review` status `error`. The comment is `**Review by Intakt** (head <first 12 hex of the head>) ` and the status's description, and the forge appends its marker. The description is one of:

- `Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer`, with the recorded size and limit;
- `Change over the review size limit (too large to read); handed over to the Maintainer`, for a row with `characters: null`.

`SizeHandOvers::claimToPublish()` reads the head's newest `head_split_requested`, `head_sized`, `review_cycles_handed_over` or `ci_start_handed_over` row, or a newer `head_red` row that hands the head back for a [failed boot](boot-step.md#the-published-boot-hand-over). It publishes only a `head_split_requested` row, and only when no round of the head was published after it. So a head put back and approved keeps its verdict's status. A row whose size or limit is missing or malformed, or whose size does not exceed its limit, is logged as a warning and not published.

A redelivery writes only what the head does not show yet, and a head the pull request moved from gets nothing (`withoutRepeatingItsStatus()`, `onlyWhileCurrent()`). The token is `size-hand-over-` and the SHA-256 of the JSON list of project, change and full head. A later hand-over of the head with other numbers gets a comment of its own.

**Catching up.** Built in issue #5939. A head handed over for its size before issue #5933, or whose publication used up Messenger's retries, gets its answer from [the watcher's pass](#catching-up-a-missing-publication), without a new push. For each open change that pass calls `Review/Contract/SizeHandOverRecovery::recoverFor()`, implemented by `RecoverSizeHandOver`, which acts only in `reviewer-for-loop` mode.

It asks `SizeHandOvers::claimToCatchUp()`, the delivery's own decision without its log lines, also without the warning for an unusable row. For a claim it builds the same `SizeHandOverAnswer` and asks `PublishedAnswers::arePublished()`. Only when the comment or the status is missing it dispatches `PublishSizeHandOver`.

So a head that shows both costs reads and queues nothing. The delivery decides again under the publication lock, so a verdict, a push or a close after the pass keeps it from posting. Each pass that runs before a queued answer is delivered queues it again, and the extra deliveries then write nothing.

Tests:

- `tests/Core/Review/UseCase/PublishVerdict/PublishSizeHandOverTest.php`: both texts, a redelivery, a refused status, another limit, a project outside the mode, a verdict before and after the hand-over, a newer decision, unusable rows, a moved head, a local branch and the lock. `PublishVerdictTest.php` beside it: a head handed over and then approved ends with `success`.
- `tests/Core/Review/UseCase/PublishVerdict/RecoverSizeHandOverTest.php` (issue #5939):
  - one comment and one status for a hand-over with nothing published, also for a change too large to read, and nothing from a later pass; only the status after a publication cut off behind its comment;
  - nothing queued for a newer decision, a later verdict, another head, another mode, an unusable row or a listing that spells the change otherwise;
  - nothing posted for a verdict, a push or a close between the pass and the delivery.
- `SizePushedHeadTest.php` (below) catches up a hand-over in the install's database whose publication never ran. `WatchPullRequestsHandlerTest.php` covers the watcher's call: every open change on every pass, and a failed read that stops neither the other retries nor the next change.
- `tests/Core/Lanes/UseCase/QueuePushedHead/SizePushedHeadTest.php`:
  - one queued publication per hand-over, delivered as one comment and one `error` status, and none for a head within the limit, a replaced head or a refused write;
  - the limit boundary, a changed limit, a moved merge base, a head without an entry, a returned head, one hand-over and one read for a head seen twice;
  - a push during the read, while the record is put together, while it is written (on two connections) and after the measurement, and two screenings at once;
  - a change too large to read, handed over at the highest limit and again after an unchanged return;
  - an answer of another commit, a failed read and the next one, a split request the ledger refuses, a project that is not or no longer watched;
  - an edit of main carried by a commit, inside the merge, by an older merge, with main as the first parent and with a rewritten link, and a move with no merge of main or one that touched none of its lines.
- `tests/Plugin/LocalGitForge/UseCase/SizePushedHead/WholeChangeAtHandlerTest.php`: the clone's change at the asked commit, not at the branch's newer head, with only the changed pages under `docs/` whole; what main added there, and a failed read of it.
- `tests/Plugin/LocalGitForge/LargeChangeReadTest.php`: both reads at the bound and one byte past it, main's lines counted in it, a small edit in a file with large blobs, the paths of a head move, and git's own words after a failed read, and a patch of a million lines counted without a list of them.
- `tests/Plugin/LocalGitForge/UseCase/SizePushedHead/MergeBaseAtHandlerTest.php`: the merge base before and after the base moved.
- `tests/Core/Lanes/Domain/PushedHeadSizeTest.php`: the measure, carried lines, the longest line searched for links, the ceilings on bytes and lines and a used-up scan allowance; `EnclosingLinesTest.php` beside it: what encloses a moved line, both readings of a number right under a quote, and that a long heading is named once.
- `tests/Core/Watcher/UseCase/WatchPullRequests/ReworkedHeadPastTheSplitTierTest.php`, whole ticks of the container's watcher over a real repository: a red first head within the limit goes back, then the reworked head is measured again. One character past the limit, green or red, it is handed over with no round, send-back, rework or hold; at the limit it gets its round.
- `ReworkPushesOnTheContainerTest.php`: a head that `intakt:build:rework` pushed itself, past the limit when the rework is asked again ([Rework](build-rework.md#the-test-environment)).
- `tests/Core/Watcher/UseCase/WatchPullRequests/WatchPullRequestsHandlerTest.php`: a green and a red head past the limit or unmeasured gets no CI read, send-back or round; four failed reads hand it over, one too large to read is handed over in the first tick and the next tick goes on past its earlier round, a head not fetched waits, one failed screening leaves the next head its round, and an owed withdrawal is still sent.
- `tests/Core/Watcher/UseCase/WatchPullRequests/PushedHeadSizeOnSqliteTest.php`: whole ticks with the real measurement, over a reviewed pull request, with green and red CI. A rework and an unlanded merge past the limit reach the hand-over with no CI read, send-back or second round. A head replaced while it is measured gets none either, and no hand-over.

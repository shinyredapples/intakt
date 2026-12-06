# The build lane: state machine, build slots, review cap and in-flight limit

## In short

Each task in the build lane is a `lane_task` row moved by the Workflow state machine `lane_task`. `intakt:lanes:fill` queues one `FillBuildSlot` message per build slot for each project with a weekly share above 0.

A queue worker gives a free slot to urgent work first, else to the project furthest behind its weekly share, never two slots on one branch. A pause or a drain gives out no slot, and a full review cap admits one urgent build only. `intakt:lanes:release` parks a task that cannot start and frees its slot.

Every slot write, its task's move and its ledger charge share one transaction, so a killed consumer leaves nothing half done. Nothing calls the in-flight limit yet.

The `Core/Lanes` module holds the state machine of a task in the build lane (plan T56, issue #4166, part 1 of #1568) and the two admission rules of the build lane: the review cap (issue #2573) and the limit on all heads in flight (issue #2574).

The build slots on Messenger are built (plan T56, issue #4167, part 2 of #1568), and so are the release of a slot whose task cannot start and the recovery of a killed consumer (issue #4168, part 3 of #1568), urgent work first in the fill (issue #4297), and the review cap, pause and drain in the fill (issue #1570, part 3 of #338, [below](#review-cap-pause-and-drain)).

The in-flight limit is not built into the fill yet, and no configuration key sets it. The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

## The task's state machine

`Domain\LaneTask` is the Doctrine entity of one task in the build lane (table `lane_task`, migration `Version20261128100000`): a UUID, the project, the issue number, its place, once a release parked it, why it waits (below), and, while its head is pushed and not merged, what that head waits for (`head_wait`, [Review cap, pause and drain](#review-cap-pause-and-drain)), with one row per project and issue (a unique index).

The `Workflow` component's state machine `lane_task` (`Infrastructure\LaneTaskStateMachine`, declared with `#[AsWorkflow]` and one `#[Transition]` constant per transition, names taken from the `LaneTaskState` and `LaneTaskTransition` enums) moves it. `Infrastructure\LaneTaskMarkingStore` reads and writes the place through `LaneTask::place()` and `moveTo()`, so the place is the row's `state` column: a task loaded again, also by a restarted consumer, continues from its stored place, and each change is stored when the entity manager flushes.

| Transition | From | To |
|---|---|---|
| `start` | `waiting` | `building` |
| `park` | `building` | `parked` |
| `resume` | `parked` | `building` |
| `push` | `building` | `pushed` |
| `fail` | `building` | `failed` |
| `send_back` | `pushed` | `waiting` |

A new task is `waiting`. A pushed task that is sent back for a rework takes `send_back` and waits for a slot again, keeping its one row; `failed` is the only end place. Any other pair is refused: `can()` answers false and `apply()` throws `NotEnabledTransitionException`, leaving the place as it was. `bin/console workflow:dump lane_task` draws the machine. A task parked by a [release](#release-and-recovery) keeps why it waits in the nullable `waits_because` column (migration `Version20261129100000`, `LaneTask::recordWhyItWaits()` and `whyItWaits()`); nothing applies `resume` yet.

## Build slots

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and, while it holds a task, the id of that `lane_task`, the project and the branch, or none, and the mark of a build admitted past the review cap (`past_review_cap_claim`, a token of that one claim; see [Review cap, pause and drain](#review-cap-pause-and-drain)).

The rows appear on a slot's first use, so a changed count needs no migration: a slot that is filled with an empty order, an incomplete queue or no task the work source picks still gets its free row.

`intakt:lanes:fill <project>` (`UseCase\FillBuildSlot\FillBuildSlotsCommand`) only queues fills: for each configured slot it dispatches one `UseCase\FillBuildSlot\FillBuildSlot` (a project and the slot number) per project with a weekly share above 0 (`Domain\ProjectsWithAShare`).

It refuses a project that is not configured (`intakt.watcher.projects`) without dispatching anything; the project is only checked. The message is routed to the `async` transport, so queue workers give out the slots in parallel. It is started by hand, not on a schedule, because a slot is not freed yet once its task is built (no part of #1568 builds that).

**One fill per project.** The handler does not read the message's project, but the release before this one does: it fills the slot from that project only. One fill per project keeps every queued fill usable if the install is rolled back inside the rollback window (`docs/design/02-principles.md`, Add, don't move).

A fill that finds its slot taken asks no project, so the extra fills ask nothing once the slot is taken; while the slot stays empty, each of them repeats every project's lookup, up to N squared work-source calls for N projects with a share.

`FillBuildSlotHandler` ignores a slot number below 1 or above the count and opens slot 1's row (the admission lock, below) and the slot's own. Each walk over the projects starts only while the slot is free and `BuildAdmission` does not refuse every build ([Review cap, pause and drain](#review-cap-pause-and-drain)). It orders the projects with a share above 0 by `ShareStanding` over `BuildStarts::thisWeek()` ([Weekly shares](#weekly-shares-and-the-build-start-ledger)) and asks each once for its first pick, `WorkSource::nextWork(project, free, passedOver)` (`UseCase\FillBuildSlot\Walk`).

**Urgent work first.** Projects whose current pick is `TaskPriority::Urgent` (the `priority:urgent` label, carried on `Task::$priority`) are tried first, in standing order among themselves, then the others in standing order. The first project with an eligible task takes the slot, and the walk claims its first pick without asking again. A project that steps aside (below) gets a new pick, so its standing follows that pick. A slot is given out only when a project has eligible work.

Each pick goes through T47's order and its checks before a pick (write access, an item changed since its listing, a failure for good). `passedOver` starts with the project's tasks in a place other than `waiting`, so they cost no forge call.

A pick of `nothing`, or a source that offers a passed-over task again, means the project offers nothing: it leaves the order, its share goes to the others, and the next project is tried. With no project left, the slot stays free.

For the task picked (at a full review cap only an urgent one, see below), the handler records a `waiting` row if the lane lacks one, then in one transaction (`Infrastructure\BuildSlots::inOneTransaction()`) takes the admission lock, claims the slot, asks `BuildAdmission::refusal()` again, reads the task's row again under a row lock and, when it is still `waiting`, runs `confirmStillFurthestBehind()`, applies `start` and commits. Otherwise the transaction, with the claim, is rolled back.

A task that is not `waiting`, that another slot already holds or that a full review cap refuses, is added to `passedOver` and the next pick is asked for.

The slot is written before the task is read because SQLite has no row lock: the claim, as the transaction's first statement there, takes SQLite's write lock, so no other slot's commit can land between the read of the task and the claim.

**Admission by standing.** `BuildSlots::lockAdmission()` locks slot 1's row with `SELECT ... FOR UPDATE` on PostgreSQL, MySQL and MariaDB, so claims of any slot pass the standing check one at a time, each after the start before it committed. On SQLite it writes nothing, so the claim still takes the write lock first.

The lock is taken before the claim, so no claim holds a branch's unique index entry while it waits for the admission row. Otherwise a claim of slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1 (a deadlock).

`confirmStillFurthestBehind()` reads the clock once and uses that instant for both `thisWeek()` and `BuildStarts::record()`, so a claim checked at Sunday 23:59:59 UTC is charged to that week, not to Monday. For an urgent task the standing covers the projects whose first pick in this walk was urgent; for any other task, the projects not found empty in this fill. An urgent start is charged to the ledger like any other.

A project no longer first (another slot started its task after this fill read the order, or the week turned and the standing started again) is outranked: the claim and its start are rolled back and a new walk asks again, at most once per slot and once more for the week turning.

A project whose urgent task is lost (another slot took it, or another slot holds its branch) and whose next task is not urgent steps aside within the same walk while another project's first pick in the walk is urgent.

`Walk::steppingAside()` makes that next task its pick, so the project waits behind the urgent projects and takes the slot with it only when none of them takes the slot. A new walk would ask for the lost urgent task again, so stepping aside never starts one.

A slot freed and started again meanwhile can outrank the fill each time, so a fill still outranked after those reads throws `SlotStillOutranked`, a `RecoverableMessageHandlingException`, and Messenger brings the message back instead of acknowledging it while eligible work waits.

Tests of the admission, on SQLite: `FillBuildSlotHandlerTest` covers the project furthest behind, nothing to build, share 0, each project asked once per walk, no project asked for a taken slot, a name of digits, the forced-order outranked claim and a fill outranked in every walk given back to Messenger.

It also covers urgent work before the share order, a high priority task in the share order, two urgent projects in standing order, two slots taking the urgent task and then the share order, and the forced orders where another slot takes a project's urgent task.

Its week tests are the midnight crossing in `testAStartIsChargedToTheWeekWhoseStandingAdmittedItWhenTheClockCrossesMidnight` and the week turning during the only slot's pick in `testTheOnlySlotTakesTheTaskOfTheNewWeeksLeaderWhenTheWeekTurnsDuringThePick`.

`FillBuildSlotOnTwoConnectionsTest` runs two slots and two projects on two connections to one SQLite file, in forced order: the urgent task takes the first slot and the share order the second, and an urgent claim outranked by the other connection's urgent start takes the other urgent project.

`FillBuildSlotLockOrderTest` records the handler's statements: in the claim transaction the admission lock comes before the claim on PostgreSQL, MySQL and MariaDB (CI `persistence`), and on SQLite, where the lock writes nothing, the claim is the transaction's first statement.

`tests/Core/Lanes/Infrastructure/BuildSlotsAdmissionLockTest.php`, on SQLite and in CI: a second admission on another slot is refused while the first is open, and goes through after its commit or rollback; a claim on slot 1 of the branch an open admission holds is refused while it is open and loses the branch to the unique index after its commit. On SQLite the second claim meets the write lock; on the other engines (CI) the admission row, where PostgreSQL may refuse with `55P03`.

**One task per branch.** A rework is built on the head branch of its pull request, which the work source hands over with the task (`Task::$reworkBranch`, from the branch listing that made it a rework). Two tasks that rework one pull request, or two pull requests against different bases from one head, share that branch, so `Domain\Branch::of()` names it `head-sha256/<SHA-256 of the head branch, lowercase hex>` for a task with an open pull request and `issue/<n>` otherwise. The head is stored by its digest, never as written, because the unique index inherits the column's collation: under a case- or accent-insensitive one (the MySQL and MariaDB default) `fix/API` and `fix/api` would count as one branch. The digest also fits the 255-character column whatever the head's length. Each form has its own prefix, so no head name spells another form. Every write is a plain statement that works on SQLite, PostgreSQL, MySQL and MariaDB (no `ON CONFLICT`, no `UPDATE` that reads its own table): a new slot or task row is inserted and a duplicate ignored, and `Infrastructure\BuildSlots::claim()` sets the slot's task (its id read from `lane_task` by the statement itself), project and branch only where the slot is still free. The unique indexes on `build_slot.task`, on `build_slot (project, branch)` and on `lane_task (project, task)` decide between two workers that both read before either wrote, whatever the isolation level: the loser's claim fails with a unique violation, outside any open transaction, and counts as a lost claim, so that slot moves on to the next task of its order instead of being retried. A lock wait or a deadlock (Doctrine's `RetryableException`; on SQLite a database that stays busy past the connection's busy timeout) is not a lost claim, because nobody may hold the task: the transaction is rolled back and the refusal is what the handler gets, also when the engine already ended the transaction (InnoDB rolls back a deadlock victim) and the rollback fails. After a refused `COMMIT`, and only then, the driver's own transaction is rolled back too, because SQLite keeps it open while DBAL counts it as ended ([upstream report](../../upstream/dbal-failed-commit-leaves-transaction-open/REPORT.md)). The task is not added to `passedOver`, and the slot starts its fill again (`passedOver` read afresh, the slot checked for free, then the pick asked for again). The third such refusal while handling one message is thrown, so Messenger retries the message. The slot number is a `BIGINT` column, so the table sets no limit of its own on `intakt.build.slots`. A slot is freed only by a release (below).

PostgreSQL waits for the admission lock without limit by default. With a `lock_timeout` set, its timeout (SQLSTATE `55P03`) is no `RetryableException` in DBAL, so the handler's immediate retry does not catch it, and Messenger retries the message.

**Order inside one project.** Within one effective priority the pick takes a rework of a sent-back head (change request or failed check) before a merge of main, and that before other work on an open pull request; all of it goes before a new task. Inside each kind the pull request more open tasks wait on goes first, then the lower number, with no milestone order.

`QueueOrder` holds it, with the kinds from `KindsOfReworks` (a merge of main is a head GitHub answers `"mergeable": false` for, [Work intake](work-intake.md)); `QueueOrderTest` forces each order, and `ShowQueueOnTheContainerTest` shows and picks it on recorded forge answers. Not built yet: effective priority (aging), the class order and the critical path, so within one priority and kind the waiting tasks and the number decide.

## Review cap, pause and drain

`UseCase\FillBuildSlot\BuildAdmission` decides whether the lane may start a build at all, apart from which task (plan T56, issue #1570, part 3 of #338).

**Pause and drain.** It reads the install-wide holds through `Budget\Contract\Holds::sharedInEffect()`. While `pause` or `drain` is in effect, no slot is given out: the fill asks no project for work and the slot stays free. A slot already holding a task keeps it until its build ends and the slot is released. The failure and budget back-offs do not stop admission. Nothing places a pause or a drain yet (the owner controls, plan T69).

Both stop admission alike. The guard's order (drain before pause, [Measured use](measured-use.md)) only decides which reason the guard gives, and only drain also holds merges there. The fill holds nothing but its own admission: the review lane and merges are not its to stop.

**The cap in the fill.** The cap is the parameter `intakt.lanes.review_cap` (`LanesServices::REVIEW_CAP`, 2 in `config/services.yaml`), not a project-file key; a value below 1 fails the fill with `ReviewCapMustBePositive`. The heads in flight are the `lane_task` rows whose nullable `head_wait` column (migration `Version20261206100000`) holds a `HeadWait` value, read by `LaneTasks::headsInFlight()`. A value outside `HeadWait` fails the fill with a `ValueError` instead of counting as no head.

Nothing writes `head_wait` yet (`LaneTask::recordTheHeadWait()` has no caller outside tests): the review lane (plan T57) records the phase of each pushed head, so until then the cap never fills on an install.

**One urgent build past the cap.** While `ReviewCap::admitsABuildBeside()` refuses, only a `TaskPriority::Urgent` task starts, and only while no slot holds a build already admitted past the cap. Its claim writes a new time-ordered UUID (v7), unique to that claim, into the slot's nullable `past_review_cap_claim` column (same migration), and `BuildSlots::release()` clears it with the slot, so the next urgent task may start past the cap once that build has left its slot.

Every claim clears the mark first, and every start this release records names its slot (`build_start.slot`, same migration). The release before these columns existed frees and claims a slot without touching the mark, also for the same task again, and records a start with no slot.

So a mark counts (`BuildSlots::holdABuildPastTheReviewCap()`) only while its slot holds a task and no start without a slot was recorded for the slot's project after the token. After a rollback of the image and a new upgrade, neither an empty slot nor a slot that release claimed again uses up the urgent exception.

Such a start on another slot of the same project ends the mark too, because it does not say which slot it took: after a rollback, at worst one more urgent build starts past the cap, and none is held back by a stale mark.

**Checked twice.** Before a walk, `admitsNoBuild()` (a hold, or a full cap with an urgent build already past it) keeps the fill from asking any project. Inside the claim's transaction, after the admission lock and the claim, `refusal()` reads the holds, the heads and the marks again. A hold, or a full cap with an urgent build already past it, gives `Claim::Held`: the claim is rolled back, the walk ends and the slot stays free.

**Only urgent work at a full cap.** Before it records a task, the claim asks `BuildAdmission::refusesAtTheCap()`. At a full cap a normal task gives `Claim::Capped` unrecorded, and the project's turn goes to its urgent work (`UrgentWork`): the tasks not waiting are read again, the project's `WorkSource::queue()` is read once, every normal task listed there is passed over, and `nextWork()` is asked once more, so the pick is the project's urgent work, still through the source's checks.

A project then costs one listing and one more pick per urgent task it offers, not a pick and a `waiting` row per task. A normal task picked again (one listed after the listing was read) ends the project's turn. A cap filled after this check gives `Claim::Capped` in `refusal()` and the same search. An urgent task behind a normal rework, in the same project or another, still starts past the cap.

A listing that comes back `incomplete` (a held task's pull request could not be read, for example) says nothing about the ready tasks. `UrgentWork` then falls back to `nextWork()`: each normal task it picks is passed over in memory only, with no `waiting` row and no claim, until it picks no task, an urgent task or a task already passed over. That failure path costs one pick per normal task before the urgent pick.

The mark is written in that transaction, so an outranked claim rolls it back too. Claims pass the admission lock one at a time (on SQLite, the write lock), so two slots never both pass on one reading of the mark.

Tests, on SQLite: `FillBuildSlotHandlerTest` covers a pause, a drain and both keeping both slots free without asking a project, a pause that ends at that moment, a full cap holding a normal task unrecorded, a full cap costing a project of 30 normal tasks one listing and two picks, a cap one head short of full, heads waiting for CI, a runner or landing not counting, and an unknown `head_wait`.

For an `incomplete` listing it covers the search ending on a task offered again or on no task, and an urgent task behind a normal rework starting with no row stored for the rework.

For the urgent exception it covers one urgent task past the cap, one behind a normal rework of its project or behind another project's first pick, a lost urgent claim leaving the slot to the next urgent task, a second one waiting, and the next one after a release.

For the mark it covers a mark left on a freed slot or on a slot the older release claimed again (for other work or for the same task), a start naming another slot keeping the mark, and no mark while the cap admits.

Its forced orders are a pause placed between the pick and the claim (`testAPauseRecordedBetweenThePickAndTheClaimRollsTheClaimBack`), a drain placed in the same gap, after which slot 2 asks for nothing either (`testADrainRecordedBetweenThePickAndTheClaimRollsTheClaimBackAndKeepsBothSlotsFree`), and another slot's urgent start past the cap in the same gap (`testTwoUrgentClaimsPastAFullReviewCapStartOnlyTheFirstToCommit`). `FillBuildSlotOnTwoConnectionsTest::testTwoUrgentClaimsPastAFullReviewCapOnTwoConnectionsStartExactlyOne` runs two urgent claims on two connections to one SQLite file.

## Weekly shares and the build-start ledger

The weekly shares, the ledger of build starts and the share standing are built (issue #4326, part 1 of #4296), and the fill orders projects by them (issue #4327, part 2 of #4296, see [Build slots](#build-slots)). Reviews do not read them yet. A rework of an open pull request is a task the fill picks like any other, so its start counts toward its project's share.

**Shares.** A project's `weekly_share` in the project file (a whole number from 0 to 100, 100 when unset) is split off in `config/packages/ai.php`, validated per project by `Infrastructure\WeeklyShareConfiguration::sharesOf()` under a fixed key (so a lone project named `0` is not read as a list) and set as the parameter `intakt.lanes.weekly_shares` (`Contract\LanesServices::WEEKLY_SHARES`), one entry per configured project.

Project names 0 to n-1 (a lone project named `0`, for example) make the projects map a PHP list, which the projects tree and each per-project tree (review, review job, mode, watch, protected paths, branch cleanup, build routing) would read as entries that must carry a `name` attribute. `config/packages/ai.php` sets that attribute from the key on each such entry that has none (`$keyedByName`) before every one of those trees, so the project keeps its name.

Every per-project section (and the share) is filed under the key the projects tree gives the entry (`ReviewSizeLimitConfiguration::keyOf()`: its `name` attribute when set, else its key), so a project written as a list entry (`- name: alpha`) keeps its protected paths, mode and other sections under `alpha`, never under its position. `ProjectTiersTest::testTheOnlyProjectCanBeNamedZero` and `testAProjectListedWithANameAttributeKeepsItsOwnSections` cover it.

PHP turns keys such as `0` or `7` into integers but keeps names with a leading zero, such as `01`, as strings. A name made of digits stays an integer key there; every reader looks a share up by the name as text. Any other value (below 0, above 100, a fraction, text, a boolean, null) stops the boot. Shares are weights: only their ratio matters, so 60 and 40 split the builds 3 to 2.

**Ledger.** `Domain\BuildStart` is one row of `build_start` (migration `Version20261202100000`): a UUID, the project and `started_at` in UTC, indexed by `started_at`, and the nullable `slot` the build started on (migration `Version20261206100000`; null on starts the release before it recorded). `Infrastructure\BuildStarts::record(project, at, slot)` inserts a row on the connection, so it joins the caller's transaction; the fill always passes its slot.

`thisWeek(at)` counts the starts from Monday 00:00 UTC of `at`'s week up to the next Monday, per exact project name: the rows are counted in PHP, never with `GROUP BY`, because a case-insensitive collation would count `Alpha` and `alpha` as one. Neither method reads the clock: both take the instant of the claim, so one reading serves a claim and its charge, also when the clock crosses into the next week between two readings.

**Standing.** `Domain\ShareStanding::of(shares, WeeklyStarts, withWork)` orders the projects that have work and a share above 0 by starts divided by share (compared by cross multiplication), the one furthest behind first; at equal standing the larger share goes first, then the name. A project with nothing to build is left out, so its share goes to the others, and a share of 0 keeps a project out. `positionOf()` counts from 0, and a name missing from the order counts as 0.

Tests: `tests/Core/Lanes/Domain/ShareStandingTest.php` (the order, a forced order of two projects, share 0, nothing to build, a missing name), `tests/Core/Lanes/Infrastructure/BuildStartsTest.php` (exact names, the week's UTC bounds, the clock crossing midnight between two readings, the standing read from the ledger; on SQLite), `tests/Core/Lanes/Infrastructure/WeeklyShareConfigurationTest.php`, and the container tests in `tests/Application/ProjectTiersTest.php` (the parameter, names of digits, a share above 100).

## Release and recovery

**A task that cannot start never idles its slot** (`docs/design/05-architecture/06-budget-and-model-planner.md`). `intakt:lanes:release <project> <task> <reason>` (`UseCase\ReleaseBuildSlot\ReleaseBuildSlotCommand`) refuses a project that is not configured, a reason that is empty after trimming, and a task no slot holds (`BuildSlots::holding()`), dispatching nothing. Otherwise it dispatches `ReleaseBuildSlot` (project, the slot that holds the task, task, trimmed reason) to the `async` transport. Nothing else calls it yet, because no job starter exists in the lane.

`ReleaseBuildSlotHandler` runs in one `BuildSlots::inOneTransaction()`: first `BuildSlots::release()` empties the slot's task, project and branch and clears its past-the-cap mark, only where the slot still holds that task (its id read by the statement itself, so the write is the transaction's first statement, as the claim is).

Then the task's row is read again under the row lock, and when `park` is enabled it is applied, the reason recorded and the entity manager flushed. The handler then reads the stored place back (`LaneTasks::storedPlaceOf()`), because a flush that matched no row raises nothing.

Last, still inside the transaction, it dispatches one `FillBuildSlot` for that slot per project with a weekly share above 0 ([one fill per project](#build-slots)): the `async` Doctrine transport (`doctrine://default`) writes the messages on the same connection, so the free slot and its fills commit together.

Anything else (the slot holds another task, the task is not `building`, the park is not stored) rolls the transaction back, changes no row and queues no fill. The parked task is not `waiting`, so `notWaiting()` passes it over and the slot takes the next task of the order.

**A killed consumer resumes from the database.** Each handler keeps no state of its own: every write of a slot and its task happens in one transaction, and Messenger acknowledges a message only after its handler returns, so a consumer killed at any point leaves either nothing written or a complete step, and once `redeliver_timeout` (5400 seconds) has passed since it was handed out, the message can be handed out again, and a running consumer then takes it. A fill killed inside its claim leaves the slot free and the task `waiting`, and the fill handed out again takes it; a fill killed after its commit finds its slot busy and asks the work source for no pick; a release killed inside its transaction, also after it sent the fill and before the commit, leaves the task `building` in its slot and no fill queued, and the release handed out again parks it and queues the fill; a release killed after its commit has already queued its fill, and handed out again it finds the slot no longer holding the task and changes nothing. The message names both the slot and the task, so a release handed out again after the slot took its next task leaves that task in place. A consumer touches only its own slot's row, so another slot's task and branch stay as they were.

**Which heads count.** `Contract\HeadWait` is the closed set of phases a pushed head waits in:

| Case | Value | Counts against the review cap | Counts against the in-flight limit |
|---|---|---|---|
| `ForReviewer` | `for_reviewer` | yes: queued for a reviewer | yes |
| `InReview` | `in_review` | yes: a reviewer is reading it | yes |
| `ForCi` | `for_ci` | no | yes |
| `ForRunner` | `for_runner` | no | yes |
| `ForLanding` | `for_landing` | no | yes |

`HeadWait::holdsTheReviewCap()` is the one home of the review cap's rule. A head waiting for CI, for a CI runner or for the landing step does not count against the cap, because no reviewer can move it and a cap filled with such heads would stop the builders while the review worker has nothing to review. Those heads still count against the in-flight limit, which counts every pushed, unmerged head.

**Review cap.** `Domain\ReviewCap` takes the cap (the number of heads waiting for a reviewer at which builders stop) and refuses a value below 1 with `ReviewCapMustBePositive`. `admitsABuildBeside(list<HeadWait>)` counts the heads in flight that hold the cap and admits a build while that count is below the cap: with a cap of 2, one head in review beside any number of heads waiting for CI, a runner or landing admits a build; two heads waiting for a reviewer stop it.

**In-flight limit.** `Domain\HeadsInFlightLimit` takes the limit (the number of pushed, unmerged heads at which builders stop) and refuses a value below 1 with `HeadsInFlightLimitMustBePositive`. `HeadsInFlightLimit::twiceThe(ReviewCap)` is the one home of the default, twice the review cap. `admitsABuildBeside(int)` takes the number of pushed, unmerged heads (so heads awaiting owner approval, on hold or queued for rework count too, though they have no `HeadWait` case) and admits a build while that number is below the limit; a negative number is refused with `HeadsInFlightCountMustNotBeNegative`, and a review cap too large to double is refused with `ReviewCapTooLargeToDouble`. For example with a cap of 2 and the default limit of 4, two heads waiting for CI, one waiting for landing and one in review stop a build although the review cap still admits it. Nothing combines the two rules yet; by the design, the build lane will start a fresh build only while both admit it, with two exceptions: one `priority:urgent` build may start past the review cap (the in-flight limit still holds it), and a rework of an open pull request replaces a head already counted, so the in-flight limit does not hold it. The limit is higher than the cap because it bounds a different cost: heads waiting for CI or landing leave the reviewer free, but each needs a CI run and may conflict with the others when they land.

Tests: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (two slots in the given order; forced orders where slot 2 picks, records and claims a task between slot 1's pick and its claim, where slot 2 records the task just before slot 1 inserts it, and where a stale pick meets the unique index; two tasks on one pull request's branch; a task the work source does not pick; every slot busy; a slot beyond the count; on SQLite).

`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php` covers one fill per slot for each project with a share. `tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotHandlerTest.php` covers the park with its reason, the next task taken, one fill per project with a share queued inside the release's transaction, a release handed out again, another slot untouched, a task not building and a park not stored, on SQLite.

`tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotCommandTest.php`, and `tests/Core/Lanes/UseCase/KilledLaneConsumerTest.php` (a forked consumer killed with SIGKILL inside a claim, after a commit, inside a release and while the release queues its fill, also on a Doctrine transport on the consumer's own connection, then the message handled again; on a SQLite file).

The rules and the machine: `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place and the head wait survive a reload, on SQLite).

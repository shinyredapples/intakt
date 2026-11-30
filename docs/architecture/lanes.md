# The build lane: state machine, build slots, review cap and in-flight limit

## In short

Each task in the build lane is a `lane_task` row moved by the Workflow state machine `lane_task`. `intakt:lanes:fill` queues one `FillBuildSlot` message per build slot. A queue worker gives a free slot to the watched project furthest behind its weekly share that has a task, and claims the task the work source picks there, never two slots on one branch.

`intakt:lanes:release` parks a task that cannot start, keeps why, and lets its slot take the next task. Every slot write and its task's move share one transaction, so a killed consumer leaves nothing half done and the message handed out again resumes from the database. The review cap and the in-flight limit exist as rules that nothing calls yet.

The `Core/Lanes` module holds the state machine of a task in the build lane (plan T56, issue #4166, part 1 of #1568) and the two admission rules of the build lane: the review cap (issue #2573) and the limit on all heads in flight (issue #2574).

Also built: the build slots on Messenger (issue #4167, part 2 of #1568), the release of a slot and the recovery of a killed consumer (issue #4168, part 3 of #1568), and the admission across projects by weekly share (issue #4296, part 1 of #1569).

The `urgent` exception, pause and drain are not built yet, so nothing calls either admission rule today, and no configuration key sets the rules. The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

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

A new task is `waiting`. A pushed task that is sent back for a rework takes `send_back` and waits for a slot again, keeping its one row; `failed` is the only end place. Any other pair is refused: `can()` answers false and `apply()` throws `NotEnabledTransitionException`, leaving the place as it was. `bin/console workflow:dump lane_task` draws the machine. A task parked by a [release](#release-and-recovery) keeps why it waits in the nullable `waits_because` column (migration `Version20261129100000`, `LaneTask::recordWhyItWaits()` and `whyItWaits()`); nothing applies `resume` yet.

## Build slots

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and, while it holds a task, the id of that `lane_task`, the project and the branch, or none. The rows appear on a slot's first use, so a changed count needs no migration: a slot that is filled with an empty order, an incomplete queue or no task the work source picks still gets its free row.

`intakt:lanes:fill <project>` (`UseCase\FillBuildSlot\FillBuildSlotsCommand`) dispatches one `UseCase\FillBuildSlot\FillBuildSlot` (the project and a slot number) per configured slot, and refuses a project that is not configured (`intakt.watcher.projects`) without dispatching anything. The handler does not read the message's project: every fill admits across all watched projects ([below](#admission-by-weekly-share)).

The message is routed to the `async` transport, so the slots fill in parallel queue workers. It is started by hand, not on a schedule, because a slot is not freed yet once its task is built (no part of #1568 builds that).

`FillBuildSlotHandler` ignores a slot number below 1 or above the count and opens the slot's row. While the slot is free, it ranks the projects by weekly share ([below](#admission-by-weekly-share)) and asks `WorkSource::nextWork(project, free, passedOver)` of each in that order until one picks a task. Each pick goes through T47's order and checks (write access, an item changed since its listing, a failure for good); the handler adds no priority logic.

Each project's `passedOver` starts with its tasks in a place other than `waiting`, so they cost no forge call. For the task picked, the handler records a `waiting` row when the lane has not seen it.

Then, in one transaction (`Infrastructure\BuildSlots::inOneTransaction()`), it takes the admission lock, claims the slot, checks the share standing again, and reads the task's row again under a row lock. When the task is still `waiting`, it applies `start`, records the start and commits; otherwise the transaction, and the claim with it, is rolled back.

The slot is written before the task is read because SQLite has no row lock: the claim, as the transaction's first statement, takes SQLite's write lock, so no other slot's commit can land between the read of the task and the claim.

A task that is not `waiting`, or that another slot already holds, is added to its project's `passedOver` and the next pick is asked for. A pick of `nothing`, or a source that offers a passed-over task again, passes the slot to the next project; when no project picks a task, the slot stays free.

**One task per branch.** A rework is built on the head branch of its pull request, which the work source hands over with the task (`Task::$reworkBranch`, from the branch listing that made it a rework). Two tasks that rework one pull request, or two pull requests against different bases from one head, share that branch, so `Domain\Branch::of()` names it `head-sha256/<SHA-256 of the head branch, lowercase hex>` for a task with an open pull request and `issue/<n>` otherwise. The head is stored by its digest, never as written, because the unique index inherits the column's collation: under a case- or accent-insensitive one (the MySQL and MariaDB default) `fix/API` and `fix/api` would count as one branch. The digest also fits the 255-character column whatever the head's length. Each form has its own prefix, so no head name spells another form. Every write is a plain statement that works on SQLite, PostgreSQL, MySQL and MariaDB (no `ON CONFLICT`, no `UPDATE` that reads its own table): a new slot or task row is inserted and a duplicate ignored, and `Infrastructure\BuildSlots::claim()` sets the slot's task (its id read from `lane_task` by the statement itself), project and branch only where the slot is still free. The unique indexes on `build_slot.task`, on `build_slot (project, branch)` and on `lane_task (project, task)` decide between two workers that both read before either wrote, whatever the isolation level: the loser's claim fails with a unique violation, outside any open transaction, and counts as a lost claim, so that slot moves on to the next task of its order instead of being retried. A lock wait or a deadlock (Doctrine's `RetryableException`; on SQLite a database that stays busy past the connection's busy timeout) is not a lost claim, because nobody may hold the task: the transaction is rolled back and the refusal is what the handler gets, also when the engine already ended the transaction (InnoDB rolls back a deadlock victim) and the rollback fails. After a refused `COMMIT`, and only then, the driver's own transaction is rolled back too, because SQLite keeps it open while DBAL counts it as ended ([upstream report](../../upstream/dbal-failed-commit-leaves-transaction-open/REPORT.md)). The task is not added to `passedOver`, and the slot starts its fill again (`passedOver` read afresh, the slot checked for free, then the pick asked for again). The third such refusal while handling one message is thrown, so Messenger retries the message. The slot number is a `BIGINT` column, so the table sets no limit of its own on `intakt.build.slots`. A slot is freed only by a release (below).

## Admission by weekly share

**The shares.** Each project may set `share` in the project file, a whole number from 0 to 100 (`Infrastructure\WeeklyShareConfiguration`, read in `config/packages/ai.php`); a value outside that range, or not a whole number, stops the boot. Shares are weights against each other, so they need not add up to 100. The design charges a share against the week's AI budget; until measured use per project exists (T40), the measure is the number of builds started.

The parameter `intakt.lanes.weekly_shares` (`Contract\LanesServices::WEEKLY_SHARES`) holds the share of every watched project, 100 for one that sets none. A share on a project without a `watch` section is checked and then left out, because no slot can take its tasks.

**The standing.** `Domain\BuildStart` is one row of `build_start` (migration `Version20261130110000`): a UUID, the project and when the slot started the build, in UTC. `Infrastructure\BuildStarts::record()` writes it inside the claim's transaction, so a claim rolled back counts no start. `thisWeek()` reads the starts of the UTC week (Monday 00:00 to the next Monday) of the instant it is given and counts them per project in PHP by the exact name, because a database compares under the column's collation, which on MySQL and MariaDB counts `Alpha` as `alpha`.

`BuildStarts` reads no clock. The handler reads its `ClockInterface` once per admission, before the pick, and keeps that instant in `UseCase\FillBuildSlot\Admission::$at`: the standing before the pick, the check under the lock and the recorded start all use it, so a claim that passes midnight from Sunday to Monday is charged to the week whose standing admitted it.

`Domain\ShareStanding` orders the projects by starts per percent of share, fewest first (compared cross-multiplied, in whole numbers), ties by name compared as bytes; a project at share 0 is never in the order. The slot asks the projects in that order, so a project with nothing to build leaves its turn, and its share, to the next one.

**The admission lock.** The standing is read before the pick, outside any lock, so two slots may both choose the same project. Inside the claim's transaction the handler reads the starts again and checks that the chosen project still comes first among itself and the projects ranked after it (those before it had nothing to build). If not, `ProjectMustStillBeFurthestBehindItsShare` rolls the claim back; the task stays `waiting`, is not passed over, and the slot ranks again.

On PostgreSQL, MySQL and MariaDB, `BuildSlots::lockAdmission()` first reads every `build_slot` row `FOR UPDATE`, in the order of their numbers. Each claimer opened its own slot before its transaction began, so any two lock at least one row in common: the second waits, and its read of the starts sees the first one's commit. A wait past the server's lock timeout is a `RetryableException` on MySQL and MariaDB, which the handler retries at once. PostgreSQL's lock timeout (SQLSTATE `55P03`) is not one, so the handler does not catch it and Messenger retries the message.

On SQLite the lock sends no statement, because the claim must stay the transaction's first statement: it takes SQLite's one write lock, so the starts read after it are current.

The `urgent` work that takes a free slot before the share order and the build order's groups across projects are not built yet; nothing else reads the shares.

## Release and recovery

**A task that cannot start never idles its slot** (`docs/design/05-architecture/06-budget-and-model-planner.md`). `intakt:lanes:release <project> <task> <reason>` (`UseCase\ReleaseBuildSlot\ReleaseBuildSlotCommand`) refuses a project that is not configured, a reason that is empty after trimming, and a task no slot holds (`BuildSlots::holding()`), dispatching nothing. Otherwise it dispatches `ReleaseBuildSlot` (project, the slot that holds the task, task, trimmed reason) to the `async` transport. Nothing else calls it yet, because no job starter exists in the lane.

`ReleaseBuildSlotHandler` runs in one `BuildSlots::inOneTransaction()`: first `BuildSlots::release()` empties the slot's task, project and branch, only where the slot still holds that task (its id read by the statement itself, so the write is the transaction's first statement, as the claim is); then the task's row is read again under the row lock, and when `park` is enabled it is applied, the reason recorded and the entity manager flushed. The handler then reads the stored place back (`LaneTasks::storedPlaceOf()`), because a flush that matched no row raises nothing. Last, still inside the transaction, it dispatches `FillBuildSlot` for that slot: the `async` Doctrine transport (`doctrine://default`) writes the message on the same connection, so the free slot and its fill commit together. Anything else (the slot holds another task, the task is not `building`, the park is not stored) rolls the transaction back, changes no row and queues no fill. The parked task is not `waiting`, so `notWaiting()` passes it over and the slot takes the next task of the order.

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

Tests:

- `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php`, on SQLite: the project furthest behind its share, a project with nothing to build, a project at share 0, two slots in turn across two projects, the forced order where slot 2 starts a build in the chosen project between slot 1's pick and its claim (slot 1 then takes the other project's task), a rolled-back claim that counts no start, and the forced order where the clock passes midnight from Sunday to Monday between the pick and the claim (the start counts in Sunday's week).
- The same file, for the slots: two slots in the given order; forced orders where slot 2 picks, records and claims a task between slot 1's pick and its claim, where slot 2 records the task just before slot 1 inserts it, and where a stale pick meets the unique index; two tasks on one pull request's branch; a task the work source does not pick; every slot busy; a slot beyond the count.
- `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php`, `tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotCommandTest.php`, and `tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotHandlerTest.php` (the park with its reason, the next task taken, a release handed out again, another slot untouched, a task not building, a park not stored; on SQLite).
- `tests/Core/Lanes/UseCase/KilledLaneConsumerTest.php`: a forked consumer killed with SIGKILL inside a claim, after a commit, inside a release and while the release queues its fill, also on a Doctrine transport on the consumer's own connection, then the message handled again; on a SQLite file.
- `tests/Core/Lanes/Domain/ShareStandingTest.php`, `tests/Core/Lanes/Infrastructure/BuildStartsTest.php` (exact names, the week's start in UTC, a rolled-back start), `tests/Core/Lanes/Infrastructure/BuildSlotsAdmissionLockTest.php` (the write-locked read on a server platform, no statement on SQLite, and on every engine a second claim that waits: on a server for the admission lock, on SQLite for the first claim's write), `tests/Application/ProjectTiersTest.php` (the shares parameter and refused shares).
- `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place survives a reload, on SQLite).

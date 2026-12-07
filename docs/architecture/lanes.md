# The build lane: state machine, build slots, review cap and in-flight limit

## In short

Each task in the build lane is a `lane_task` row moved by the Workflow state machine `lane_task`. `intakt:lanes:fill` queues one `FillBuildSlot` message per build slot for each project with a weekly share above 0.

A queue worker asks those projects for their next task and gives a free slot to an urgent task first, otherwise to the project furthest behind its share in builds started this week, never two slots on one branch. A slot is given out only when a project has eligible work and, for a new task, room under its in-flight limit. `intakt:lanes:release` parks a task that cannot start and lets its slot take the next task.

Every slot write, its task's move and its charge to the `build_start` ledger share one transaction, so a killed consumer leaves nothing half done. While the heads with finished, green CI in the review lane fill the review cap (`intakt.lanes.review_cap`, 2 by default), a fill takes only urgent work, and only while no other build runs past the cap.

A project's new tasks wait while its open pull requests reach its in-flight limit (`heads_in_flight`, its build slots when unset, 0 for off), an urgent one past the review cap too; reworks and merges of main still start.

The review lane keeps pushed heads in a queue, one per change; a head whose CI is pending stays there and holds nothing. The choice of heads to take (finished CI first, a head pending for 30 minutes by age) exists as a rule; nothing queues heads or admits them to review yet ([The review lane's queue](#the-review-lanes-queue)).

The `Core/Lanes` module holds the state machine of a task in the build lane (plan T56, issue #4166, part 1 of #1568) and the two admission rules of the build lane: the review cap (issue #2573) and the limit on all heads in flight (issue #2574).

The build slots on Messenger are built (plan T56, issue #4167, part 2 of #1568), and so are the release of a slot whose task cannot start and the recovery of a killed consumer (issue #4168, part 3 of #1568), urgent work first in the fill (issue #4297), the fill waiting while the review cap is full (issue #4497, part 1 of #1570), and one urgent build past a full cap (issue #4498, part 2 of #1570).

The fill holds new tasks at the in-flight limit (issue #4460, part 2 of #4417, [In-flight limit](#in-flight-limit)). Pause and drain are not built yet. The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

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

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and, while it holds a task, the id of that `lane_task`, the project and the branch, or none, and the mark of an urgent build past the review cap ([below](#one-urgent-build-past-the-cap)).

The rows appear on a slot's first use, so a changed count needs no migration: a slot that is filled with an empty order, an incomplete queue or no task the work source picks still gets its free row.

`intakt:lanes:fill <project>` (`UseCase\FillBuildSlot\FillBuildSlotsCommand`) only queues fills: for each configured slot it dispatches one `UseCase\FillBuildSlot\FillBuildSlot` (a project and the slot number) per project with a weekly share above 0 (`Domain\ProjectsWithAShare`).

It refuses a project that is not configured (`intakt.watcher.projects`) without dispatching anything; the project is only checked. The message is routed to the `async` transport, so queue workers give out the slots in parallel. It is started by hand, not on a schedule, because a slot is not freed yet once its task is built (no part of #1568 builds that).

**One fill per project.** The handler does not read the message's project, but the release before this one does: it fills the slot from that project only. One fill per project keeps every queued fill usable if the install is rolled back inside the rollback window (`docs/design/02-principles.md`, Add, don't move).

A fill that finds its slot taken asks no project, so the extra fills ask nothing once the slot is taken; while the slot stays empty, each of them repeats every project's lookup, up to N squared work-source calls for N projects with a share.

`FillBuildSlotHandler` ignores a slot number below 1 or above the count and opens slot 1's row (the admission lock, below) and the slot's own. Each walk over the projects starts only while the slot is free and the review cap admits a build, or at a full cap admits one urgent build past it ([below](#the-review-cap-in-the-fill)).

It orders the projects with a share above 0 by `ShareStanding` over `BuildStarts::thisWeek()` ([Weekly shares](#weekly-shares-and-the-build-start-ledger)) and asks each once for its first pick, `WorkSource::nextWork(project, free, passedOver)` (`UseCase\FillBuildSlot\Walk`).

**Urgent work first.** Projects whose current pick is `TaskPriority::Urgent` (the `priority:urgent` label, carried on `Task::$priority`) are tried first, in standing order among themselves, then the others in standing order. The first project with an eligible task takes the slot, and the walk claims its first pick without asking again. A project that steps aside (below) gets a new pick, so its standing follows that pick. A slot is given out only when a project has eligible work.

Each pick goes through T47's order and its checks before a pick (write access, an item changed since its listing, a failure for good). `passedOver` starts with the project's tasks in a place other than `waiting`, so they cost no forge call.

A pick of `nothing`, or a source that offers a passed-over task again, means the project offers nothing: it leaves the order, its share goes to the others, and the next project is tried. With no project left, the slot stays free.

For the task picked, the handler records a `waiting` row if the lane lacks one, then in one transaction (`Infrastructure\BuildSlots::inOneTransaction()`) takes the admission lock, claims the slot, checks the review cap again, reads the task's row again under a row lock and, when it is still `waiting`, runs `confirmStillFurthestBehind()`, marks a claim admitted past the cap, applies `start` and commits. Otherwise the transaction, with the claim, is rolled back.

A task that is not `waiting`, or that another slot already holds, is added to `passedOver` and the next pick is asked for.

The slot is written before the task is read because SQLite has no row lock: the claim, as the transaction's first statement there, takes SQLite's write lock, so no other slot's commit can land between the read of the task and the claim.

**Admission by standing.** `BuildSlots::lockAdmission()` locks slot 1's row with `SELECT ... FOR UPDATE` on PostgreSQL, MySQL and MariaDB, so claims of any slot pass the standing check one at a time, each after the start before it committed. On SQLite it writes nothing, so the claim still takes the write lock first.

The lock is taken before the claim, so no claim holds a branch's unique index entry while it waits for the admission row. Otherwise a claim of slot 1, whose own row is the admission row, could wait on that entry while its holder waits on slot 1 (a deadlock).

`confirmStillFurthestBehind()` reads the clock once and uses that instant for both `thisWeek()` and `BuildStarts::record()`, and returns the id of the start it recorded (null when outranked), so a claim checked at Sunday 23:59:59 UTC is charged to that week, not to Monday.

For an urgent task the standing covers the projects whose first pick in this walk was urgent; for any other task, the projects not found empty in this fill. An urgent start is charged to the ledger like any other.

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

## The review cap in the fill

Built in issue #4497 (part 1 of #1570). `UseCase\FillBuildSlot\ReviewCapAdmission` reads `ReviewLaneHeads::waits()` and asks `Domain\ReviewCap` whether it admits a build; at a full cap it asks `BuildSlots::holdABuildPastTheReviewCap()` too ([below](#one-urgent-build-past-the-cap)). The cap is the container parameter `intakt.lanes.review_cap` (`LanesServices::REVIEW_CAP`, set in `config/services.yaml`); a value below 1 stops the fill with `ReviewCapMustBePositive`.

The count is install-wide, because the reviewers review every project's heads. A queued head whose CI a look found finished and green (`ci_finished_at` set, emptied when a later look finds it red) is `ForReviewer` and holds the cap; any other queued head is `ForCi` and does not. Heads in review are not counted yet: `takeForReview()` removes their row, and no step admits heads to review (part 2 of #4454).

The default of 2 is a builder's choice, since the design sets no number: one head in review beside one queued keeps a reviewer busy without letting built work go stale. Today, with heads in review not counted, two queued heads with finished, green CI fill it, while any number of queued heads still waiting for CI do not.

**Two checks.** The fill checks the cap before its walk (`ReviewCapAdmission::admissionInto()`, a `CapAdmission`): within the cap the walk runs as above; at a full cap with a build already past it (`Full`) the fill asks no work source; at a full cap without one (`PastTheCap`) the walk looks only for urgent work ([below](#one-urgent-build-past-the-cap)).

It checks again inside the claim's transaction, right after the claim (`admissionOf()`), because a head's CI can finish between the walk and the claim. On SQLite the claim has taken the write lock by then, so the read sees every committed look and mark.

A refusal there is `Claim::CapFull`: the transaction rolls back, so the slot stays free, the task stays `waiting` and no start is charged. The fill then starts a new walk, as after an outranked claim: it checks the cap again, so it looks for urgent work only (`PastTheCap`), ends (`Full`), or, when a review head left the lane before this check (`WithinTheCap`), walks for any work, normal tasks included.

A refusal before the walk ends the fill and acknowledges the message. Each refusal logs one `info` line, `A build slot stays free while the review cap is full.`, with the slot, the cap and the number of heads in flight. A walk for urgent work only logs `A build slot takes only urgent work while the review cap is full.` with the same fields.

A slot left free by a fill that ended at the cap (a refusal before the walk, or an urgent-only walk that found nothing to start) is filled again only by a later `intakt:lanes:fill` (or a release's fills); nothing queues a fill when a head leaves. A claim refusal does not end the fill, so its new walk may start urgent work in the same fill.

That later fill admits a normal task once a head left the review lane, and an urgent task also once the marked slot was released while the cap stays full ([below](#one-urgent-build-past-the-cap)). The fill attempts' log lines and the `build_start` rows are the ledger of what was refused and what started.

### One urgent build past the cap

Built in issue #4498 (part 2 of #1570). While the cap is full, one `urgent` build at a time still starts ([Choosing work](../design/05-architecture/03-choosing-work.md), step 5). The [in-flight limit](#in-flight-limit) still applies: an urgent new task past the cap waits while its project is at the limit, like any new task.

**Urgent-only search.** In a `PastTheCap` walk, `UseCase\FillBuildSlot\UrgentWork::firstUrgentPickOf()` reads the project's `queue()` once and passes over every normal ready task in memory, so its one pick is the project's urgent task through `nextWork()` and its checks, or nothing. It returns a `FirstPick`: the pick and the tasks passed over. A normal pick is never claimed and never gets a `lane_task` row.

**Incomplete listing.** When `queue()` answers `WorkQueue::incomplete()` (a held task's pull request could not be read), the normal tasks are passed over one pick at a time: `nextWork()` is asked until it returns no task, an urgent task or a task already passed over. An urgent task that ends the search is the walk's pick, so no second read can lose it. After a lost urgent claim, `nextOf()` asks for the next pick the same way, on either listing, so a normal task no listing passed over does not hide the next urgent task.

This path records no row and claims nothing for a normal task. When the read that failed is the pull-request lookup `nextWork()` shares ([Work intake](work-intake.md#pick-queue-and-failure-infrastructuregithubworksource)), `nextWork()` answers `ListingIncomplete` too, and the project offers nothing, as it would below the cap.

**The mark.** A claim admitted past the cap records its start, then `BuildSlots::markPastTheReviewCap()` writes that start's id into the slot's nullable `past_review_cap_start` and, in the same statement, the number of the project's starts with an empty `slot` into `past_review_cap_slotless_starts` (migration `Version20261206130000`), in the claim's transaction. A claim and a release by this release clear both.

`BuildSlots::holdABuildPastTheReviewCap()` counts a mark only while its slot holds a task of the start's project and that project still has as many starts with an empty `slot` as when the mark was written. A count, not the order of times or ids: starts are stored to the second, and version 7 ids two processes make in one millisecond sort by their random bits, not by when they were made.

The release before this one writes none of these columns, so freeing the marked slot and starting the same task on it again adds a slot-less start and leaves a mark that no longer counts. A start of that release elsewhere in the project, or one committed after the mark although it began before, ends the mark too: after a rollback one more urgent build may pass the cap, never none.

Tests, on SQLite: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotReviewCapTest.php` covers a fill that asks no work source while the cap is full and an urgent build runs past it, heads waiting for CI that do not hold it, an urgent task starting past the cap with its mark, and a normal task neither started nor given a row.

It also covers an urgent task behind normal work, the incomplete listing with a normal rework first, an urgent rework whose claim is lost before a normal rework and an urgent new task, a second urgent task waiting, a refused slot filled once a head leaves, and the head whose CI finishes inside the pick for a normal and an urgent task.

Its forced orders: slot 1's urgent build commits during slot 2's pick, so slot 2's claim is refused; the release before this one frees the marked slot and claims its task again, and the next urgent task still starts; a marked slot released, after which the next urgent task starts; a head whose CI fills the cap during a normal pick, after which the same fill starts the urgent task behind it.

Two forced orders check the mark's count: a slot-less start committed before the mark whose id sorts after the marked one, which leaves the mark standing, and one committed after the mark whose id sorts before it, which ends the mark. `UrgentWorkTest` covers both listing paths, each stop, the urgent pick kept when a later read fails, and `nextOf()` passing over a normal pick after a lost urgent claim.

## Weekly shares and the build-start ledger

The weekly shares, the ledger of build starts and the share standing are built (issue #4326, part 1 of #4296), and the fill orders projects by them (issue #4327, part 2 of #4296, see [Build slots](#build-slots)). Reviews do not read them yet. A rework of an open pull request is a task the fill picks like any other, so its start counts toward its project's share.

**Shares.** A project's `weekly_share` in the project file (a whole number from 0 to 100, 100 when unset) is split off in `config/packages/ai.php`, validated per project by `Infrastructure\WeeklyShareConfiguration::sharesOf()` under a fixed key (so a lone project named `0` is not read as a list) and set as the parameter `intakt.lanes.weekly_shares` (`Contract\LanesServices::WEEKLY_SHARES`), one entry per configured project.

Project names 0 to n-1 (a lone project named `0`, for example) make the projects map a PHP list, which the projects tree and each per-project tree (review, review job, mode, watch, protected paths, branch cleanup, build routing) would read as entries that must carry a `name` attribute. `config/packages/ai.php` sets that attribute from the key on each such entry that has none (`$keyedByName`) before every one of those trees, so the project keeps its name.

Every per-project section (and the share) is filed under the key the projects tree gives the entry (`ReviewSizeLimitConfiguration::keyOf()`: its `name` attribute when set, else its key), so a project written as a list entry (`- name: alpha`) keeps its protected paths, mode and other sections under `alpha`, never under its position. `ProjectTiersTest::testTheOnlyProjectCanBeNamedZero` and `testAProjectListedWithANameAttributeKeepsItsOwnSections` cover it.

PHP turns keys such as `0` or `7` into integers but keeps names with a leading zero, such as `01`, as strings. A name made of digits stays an integer key there; every reader looks a share up by the name as text. Any other value (below 0, above 100, a fraction, text, a boolean, null) stops the boot. Shares are weights: only their ratio matters, so 60 and 40 split the builds 3 to 2.

**Ledger.** `Domain\BuildStart` is one row of `build_start` (migration `Version20261202100000`): a UUID, the project, `started_at` in UTC, indexed by `started_at`, and the slot the build went to (nullable `slot`, migration `Version20261206130000`; empty on rows the release before it wrote). `Infrastructure\BuildStarts::record(project, slot, at)` inserts a row on the connection, so it joins the caller's transaction, and returns the row's id.

`thisWeek(at)` counts the starts from Monday 00:00 UTC of `at`'s week up to the next Monday, per exact project name: the rows are counted in PHP, never with `GROUP BY`, because a case-insensitive collation would count `Alpha` and `alpha` as one. Neither method reads the clock: both take the instant of the claim, so one reading serves a claim and its charge, also when the clock crosses into the next week between two readings.

**Standing.** `Domain\ShareStanding::of(shares, WeeklyStarts, withWork)` orders the projects that have work and a share above 0 by starts divided by share (compared by cross multiplication), the one furthest behind first; at equal standing the larger share goes first, then the name. A project with nothing to build is left out, so its share goes to the others, and a share of 0 keeps a project out. `positionOf()` counts from 0, and a name missing from the order counts as 0.

Tests: `tests/Core/Lanes/Domain/ShareStandingTest.php` (the order, a forced order of two projects, share 0, nothing to build, a missing name), `tests/Core/Lanes/Infrastructure/BuildStartsTest.php` (exact names, the week's UTC bounds, the clock crossing midnight between two readings, the standing read from the ledger; on SQLite), `tests/Core/Lanes/Infrastructure/WeeklyShareConfigurationTest.php`, and the container tests in `tests/Application/ProjectTiersTest.php` (the parameter, names of digits, a share above 100).

## Release and recovery

**A task that cannot start never idles its slot** (`docs/design/05-architecture/06-budget-and-model-planner.md`). `intakt:lanes:release <project> <task> <reason>` (`UseCase\ReleaseBuildSlot\ReleaseBuildSlotCommand`) refuses a project that is not configured, a reason that is empty after trimming, and a task no slot holds (`BuildSlots::holding()`), dispatching nothing. Otherwise it dispatches `ReleaseBuildSlot` (project, the slot that holds the task, task, trimmed reason) to the `async` transport. Nothing else calls it yet, because no job starter exists in the lane.

`ReleaseBuildSlotHandler` runs in one `BuildSlots::inOneTransaction()`: first `BuildSlots::release()` empties the slot's task, project, branch and mark past the review cap, only where the slot still holds that task (its id read by the statement itself, so the write is the transaction's first statement, as the claim is).

Then the task's row is read again under the row lock, and when `park` is enabled it is applied, the reason recorded and the entity manager flushed. The handler then reads the stored place back (`LaneTasks::storedPlaceOf()`), because a flush that matched no row raises nothing.

Last, still inside the transaction, it dispatches one `FillBuildSlot` for that slot per project with a weekly share above 0 ([one fill per project](#build-slots)): the `async` Doctrine transport (`doctrine://default`) writes the messages on the same connection, so the free slot and its fills commit together.

Anything else (the slot holds another task, the task is not `building`, the park is not stored) rolls the transaction back, changes no row and queues no fill. The parked task is not `waiting`, so `notWaiting()` passes it over and the slot takes the next task of the order.

**A killed consumer resumes from the database.** Each handler keeps no state of its own: every write of a slot and its task happens in one transaction, and Messenger acknowledges a message only after its handler returns, so a consumer killed at any point leaves either nothing written or a complete step, and once `redeliver_timeout` (5400 seconds) has passed since it was handed out, the message can be handed out again, and a running consumer then takes it. A fill killed inside its claim leaves the slot free and the task `waiting`, and the fill handed out again takes it; a fill killed after its commit finds its slot busy and asks the work source for no pick; a release killed inside its transaction, also after it sent the fill and before the commit, leaves the task `building` in its slot and no fill queued, and the release handed out again parks it and queues the fill; a release killed after its commit has already queued its fill, and handed out again it finds the slot no longer holding the task and changes nothing. The message names both the slot and the task, so a release handed out again after the slot took its next task leaves that task in place. A consumer touches only its own slot's row, so another slot's task and branch stay as they were.

**Which heads count.** `Contract\HeadWait` is the closed set of phases a pushed head waits in:

| Case | Value | Counts against the review cap | Counts against the in-flight limit (its pull request open, not a draft) |
|---|---|---|---|
| `ForReviewer` | `for_reviewer` | yes: queued for a reviewer | yes |
| `InReview` | `in_review` | yes: a reviewer is reading it | yes |
| `ForCi` | `for_ci` | no | yes |
| `ForRunner` | `for_runner` | no | yes |
| `ForLanding` | `for_landing` | no | yes |

`HeadWait::holdsTheReviewCap()` is the one home of the review cap's rule. A head waiting for CI, for a CI runner or for the landing step does not count against the cap, because no reviewer can move it and a cap filled with such heads would stop the builders while the review worker has nothing to review.

Those heads still count against the in-flight limit, which counts every open pull request of the project that is not a draft, whatever phase its head waits in. A pushed branch without an open pull request, or with a draft one, does not count.

**Review cap.** `Domain\ReviewCap` takes the cap (the number of heads waiting for a reviewer at which builders stop) and refuses a value below 1 with `ReviewCapMustBePositive`. `admitsABuildBeside(list<HeadWait>)` counts the heads in flight that hold the cap and admits a build while that count is below the cap: with a cap of 2, one head in review beside any number of heads waiting for CI, a runner or landing admits a build; two heads waiting for a reviewer stop it.

## In-flight limit

**The rule.** `Domain\HeadsInFlightLimit` takes the limit (the number of open pull requests at which new tasks wait) and refuses a negative value with `HeadsInFlightLimitMustNotBeNegative`; 0 is `OFF` and admits a build beside any count. `admitsABuildBeside(int)` admits a build while the count is below the limit; a negative count is refused with `HeadsInFlightCountMustNotBeNegative`. It bounds merge conflicts and CI load: heads waiting for CI or landing leave the reviewer free, but each needs a CI run.

**The setting.** A project's `heads_in_flight` (a whole number, 0 or more) is split off in `config/packages/ai.php` and validated per project by `Infrastructure\HeadsInFlightConfiguration::limitsOf()` under a fixed key, as the weekly share is. Any other value stops the boot. The parameter `intakt.lanes.heads_in_flight` (`Contract\LanesServices::HEADS_IN_FLIGHT`) holds null for a project without it.

`Infrastructure\LedgerOpenPullRequestCounts::limitOf()` reads null as the build slots (`intakt.build.slots`), because every slot may build for one project. Setting the limit to twice the review cap restores the default the design had before (issue #4460, decision 5).

**The count.** `WorkSource::openPullRequestCount(project)` counts every open pull request of the project, whoever opened it and whatever its branch is named. Drafts are not counted (`BranchPullRequest::$draft`, GitHub's `draft`, required in the branch listing), because a draft is how the owner parks a pull request. No label of an issue is read for the count.

GitHub's work source reads it from the branch listing checked against the tick's complete listing, so a listing that came back short, a failed read or a pull request the pages skipped answers null.

**The hold.** `UseCase\FillBuildSlot\HeadsInFlightCheck` holds fresh builds only (`Task::$reworkOf` null): a rework or a merge of main replaces a head already counted, so it starts at the limit.

`FillBuildSlotHandler` asks it once per configured project in each walk of a free slot, after every contender's first pick and whatever the project offers (`Walk::holdsNewTasksOf()`), so a pull request opened while a later contender was asked still counts, and a project with no task ready or a weekly share of 0 still records its count; the answer is applied only to a new task.

With every share at 0 there are no contenders, so no walk runs and nothing is counted.

A project counted before another in the walk is counted again (`HeadsInFlightCheck::stillHoldsNewTasksOf()`) only when its first count admitted new tasks and its limit is above 0, just before each attempt to claim a new task of it.

A recount that reaches the limit, or cannot be read, holds the task and no claim is tried, so a pull request opened while a later project was counted still holds it. The last project counted (`Walk::countedLast()`), a project its first count already held and a project with the limit off are not counted twice.

The forge count cannot be locked, so a pull request opened during a walk can let one fresh build start past the limit, and the next fill holds the project.

With the limit off it still counts and records, so the project page has a current total, but it never holds, also when the count is null.

At the limit, or with a count of null, a project whose limit is above 0 offers no new task and the next project is tried. The work source orders work on open pull requests before new tasks, so behind a held new task only new tasks wait.

The count is read before the admission lock, not under it: a start does not open a pull request, so no claim changes the count, and a forge read would hold every other slot's admission.

**The reason.** Each count read is appended to the ledger as `heads_in_flight_counted` (project, open, limit, `held`), and a hold is logged at `info` ("No new task of project {project} starts: ..."); a count of null is not recorded. GitHub's work source logs a failed forge read as a warning at any limit, 0 included; the hold on a null count is logged as a warning only when the limit is above 0. A refused append is only logged.

`LedgerOpenPullRequestCounts::of()` (behind `Contract\OpenPullRequestCounts`) returns `Contract\OpenPullRequests`: the limit configured now with the newest recorded count, so the project page shows "N of M open pull requests" (": new tasks wait" when held) without a forge read, "not counted yet" before a fill counted, and "no limit" at 0.

## Tests

`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (two slots in the given order; forced orders where slot 2 picks, records and claims a task between slot 1's pick and its claim, where slot 2 records the task just before slot 1 inserts it, and where a stale pick meets the unique index; two tasks on one pull request's branch; a task the work source does not pick; every slot busy; a slot beyond the count; on SQLite).

`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php` covers one fill per slot for each project with a share. `tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotHandlerTest.php` covers the park with its reason, the next task taken, one fill per project with a share queued inside the release's transaction, a release handed out again, another slot untouched, a task not building and a park not stored, on SQLite.

`tests/Core/Lanes/UseCase/ReleaseBuildSlot/ReleaseBuildSlotCommandTest.php`, and `tests/Core/Lanes/UseCase/KilledLaneConsumerTest.php` (a forked consumer killed with SIGKILL inside a claim, after a commit, inside a release and while the release queues its fill, also on a Doctrine transport on the consumer's own connection, then the message handled again; on a SQLite file).

The in-flight limit, in forced order on SQLite (`tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotAtTheHeadsInFlightLimitTest.php`): at the limit a free slot with only new tasks starts nothing and records the limit as the reason; a rework and a merge of main still start; 0 starts new tasks at any count, an unreadable one included, and records each count read.

It also covers: unset equals the build slots; an unreadable count holds new tasks; a held project leaves the slot to another; an urgent new task past a full review cap waits at the limit and starts below it.

The same file shows that a pull request opened while a later project is counted holds the earlier project's new task.

A negative or non-whole limit stops the boot (`tests/Core/Lanes/Infrastructure/HeadsInFlightConfigurationTest.php`, `tests/Application/ProjectTiersTest.php`).

The count on recorded forge answers in `tests/Plugin/GitHubWorkSource/GitHubWorkSourceTest.php` (drafts left out, also on the branch of an unlabelled issue; a person's counted, also on a task-shaped branch of an unlabelled issue; one for an issue labelled `idea` counted; a short or failed read gives null); the project page line, with and without a limit, in `tests/Core/Dashboard/UseCase/ShowProjectControllerTest.php`.

The rules and the machine: `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place survives a reload, on SQLite).

## The review lane's queue

Built in issue #4478 (part 1 of #4454). The watcher does not queue heads yet (#4475), and no step admits a queued head to review yet (the choice exists as `Domain\ReviewAdmission`, issue #4522; the step that calls it is part 2 of #4479), so nothing in a running install writes to the queue; the fill only reads it for the [review cap](#the-review-cap-in-the-fill).

**The queue.** `Domain\ReviewLaneHead` is one row of `review_lane_head` (migration `Version20261206110000`): a UUID, the project, the change (`change_id`), the head's commit, `look_again_at`, the nullable `pending_since` and `ci_finished_at` (the times in UTC), and the integers `looks` (default 0) and nullable `ci_mark_look` (`ci_finished_at`, `looks` and `ci_mark_look` from migration `Version20261206120000`), with one row per project and change (a unique index). `Infrastructure\ReviewLaneHeads` writes it with plain conditional statements on the connection, so two turns that read the same row never overwrite each other's facts.

- `queue(PushedHead, at)` (`Domain\PushedHead`: the project, the change and the head's commit) inserts the head, due at `at` and not pending. A different head for a queued change replaces the queued one under a new id and resets `look_again_at` to `at`, `looks` to 0 and `pending_since`, `ci_finished_at` and `ci_mark_look` to empty; the same head queued again keeps its id and times. It runs outside a caller's transaction.
- When a concurrent insert wins (a unique violation), `queue()` starts over: it replaces that head, or inserts again when a review took it meanwhile. After three lost attempts it rethrows the violation and the push may be left unqueued: the exception reaches the caller (#4475), which has to queue the head again.
- `takeForReview(entry)` removes the row only while it still has that entry's id. A head pushed for a change in review finds no row and is queued as the change's next turn, not dropped (unless `queue()` rethrows, as above). `queue()` does not remember heads already taken, so the same head queued again after its review is a new turn: the caller (#4475) queues each push once.
- `recordPending(entry, at)` sets `pending_since` only while it is empty, and `lookAgainAt(entry, at)` sets `look_again_at`; both match the entry's id, which every replacement renews, so a turn that read a replaced entry leaves the newer one alone, also after pushes A, B, A.
- `startLook(entry)` gives a look its number before the forge read: in one transaction it adds 1 to `looks` of the row with the entry's id and reads the sum back, so the row lock the increment takes keeps two looks from getting the same number. A replaced or taken entry matches no row and gives null.
- `recordFinished(entry, at, look)` sets `ci_finished_at` (only while empty) and `recordFailed(entry, look)` empties it. Both match the entry's id too, so a look at a replaced head leaves the newer head's mark alone.
- Both also write the look's number to `ci_mark_look`, and only `WHERE id = ? AND (ci_mark_look IS NULL OR ci_mark_look < ?)`. A look that started later saw CI at least as new, so its write wins whichever write lands last, and a write with the mark's own number changes nothing. The order does not depend on what the forge reports: a re-run on GitHub keeps its run's creation time, and an unchanged later check can hide which read is newer.
- A look whose forge read overlaps a later look can have its newer observation refused: look 1 takes its number, its read stalls, look 2 reads red and writes it, then look 1 sees green and is refused. The head then stays `ForCi`, outside the cap, until the next look takes a higher number and writes the mark.
- The store accepts that limit: no order kept only inside the store can tell which forge answer is newer, a number taken after the read fails the same way in the mirror case, and the forge's own run times cannot order the reads. The cost is one head too few in the cap until the next look.
- `waits()` gives the `HeadWait` of every queued head, of all projects: `ForReviewer` with `ci_finished_at` set, else `ForCi` ([The review cap in the fill](#the-review-cap-in-the-fill)).

**A look at a queued head.** `UseCase\LookAtQueuedHead\LookAtQueuedHead` reads the head's CI through the Forge contract `HeadChecks::ciStateOf()` and folds it with `Domain\HeadLook::of()`.

The fold first drops a cancelled or queued run that a newer run of the same origin on the same head replaced (`CiState::withoutReplacedRuns()`, the rule the watcher's `AdmissionDecision` uses too). Then no runs is `NoRuns`; a failed run is `Failed`, also while other runs still go; a queued, unfinished or cancelled run is `Pending`; anything else is `Finished`. A `ForgeReadFailed`, or an answer about another head, is `Unread`.

It takes its number with `startLook()` before the read and reads the clock (`ClockInterface`) once after it; a look that got no number writes no mark. `Pending` records `pending_since` (only while empty). No outcome moves `look_again_at`: when to look again is left to the admission step (part 2 of #4479), and the backoff of the design's pending-aware re-checks is not built.

So a failed read never clears or overwrites a `pending_since` another turn wrote, and a head with no CI run never gets one (the missed CI start is #4455).

`Finished` records `ci_finished_at` (only while empty) and leaves the times as they are, so the head now holds the review cap. The step takes no review slot and no lane lock: the head stays in its queue.

`Failed` empties `ci_finished_at` and leaves the times as they are: red CI goes back to the builder, not to a reviewer, so the head is `ForCi` and does not hold the cap (sending it back is not built).

That also frees the cap when a head an earlier look found green turns red on the same commit (a rerun, or a workflow that starts late). `Pending`, `NoRuns` and `Unread` keep the mark, because a running rerun or a failed read is no proof of red.

Both outcomes pass the look's number, so a red look that started earlier and writes after a green look that started later leaves the head in the cap, and the other way round.

**Which heads to take.** `Domain\ReviewAdmission::take(heads, now, freeSlots)` gets each queued head with its latest look (`Domain\LookedHead`) and returns at most `freeSlots` heads, writing nothing. It takes the `Finished` heads first, oldest `ci_finished_at` first (one without the mark counts as finished at `now`).

Free slots left over go to `Pending` heads whose `pending_since` is at least 30 minutes before `now`, oldest first, so a slow pipeline is not starved. `Failed`, `NoRuns` and `Unread` heads are never taken, whatever their times: a red head keeps an earlier `pending_since`, and a head with no CI run never ages in (#4455). Nothing calls it yet (part 2 of #4479).

Tests, on SQLite:

- `tests/Core/Lanes/Infrastructure/ReviewLaneHeadsTest.php` (a second head replaces the first and resets its times, the same head keeps them, a head for a change in review is queued next, a replaced head is not taken, `pending_since` written only while empty, a replaced entry's turn leaves the newer one alone, also after pushes A, B, A).
- Also in `ReviewLaneHeadsTest.php`: two looks on one entry take numbers 1 and 2, a look at a replaced or taken entry takes none.
- Also there: finished CI written only while empty, cleared by a new head and left alone by a look at the replaced one; finished CI emptied by a failed look, but not by a failed look at a replaced head, one that started earlier or one with the mark's own number, and not set by a green look that started earlier; the waits of a finished and an unfinished head, and none once a review took the head).
- `tests/Core/Lanes/Infrastructure/ReviewLaneHeadsRaceTest.php` (a competing insert forced between the update and the insert, taken by a review before the retry or left queued, and a queue that loses every attempt).
- `tests/Core/Lanes/UseCase/LookAtQueuedHead/LookAtQueuedHeadTest.php` (a pending head, replayed from a recorded GitHub answer, stays queued with its look-again time and holds nothing, an unreplaced cancelled run is pending, a queued run a newer green run replaced holds nothing, a head without runs keeps its look-again time and still has no `pending_since` 30 minutes later, the forced order where one turn records pending and the other turn's read then fails, an answer about another head).
- Also in `LookAtQueuedHeadTest.php`: finished CI, which records `ci_finished_at` so the head waits for a reviewer, while pending CI leaves it waiting for CI, and failed CI, also beside a green or a running run, which leaves the review cap admitting a build.
- Also there: a green head that a later look finds red leaves the cap, one found pending, without runs or unread keeps holding it, and one found green again holds it again; the forced orders where an older red or green read writes after a newer read of the other color and changes nothing.
- `tests/Core/Lanes/Domain/ReviewAdmissionTest.php` (looks folded from recorded GitHub answers, a controlled clock, no database): a finished head goes before a pending one, a head pending for 30 minutes is admitted and one pending for 29 minutes or without `pending_since` is not, a finished head taken first leaves no second free slot idle, no more heads than free slots, finished and aged heads oldest first.
- Also in `ReviewAdmissionTest.php`: a failed head pending long ago, a head without runs 30 minutes later, a head without runs whose `pending_since` lies 30 minutes back and an unread head are not taken.
- `tests/Core/Lanes/UseCase/LookAtQueuedHead/ReviewMarkOrderTest.php`: with a clock that never moves, an older red read written after the newer green one keeps the head in the cap, for a re-run that keeps its creation time and run number, a later run start, a re-run with the same start, and two reads that both include a later check.

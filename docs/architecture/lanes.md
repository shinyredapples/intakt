# The build lane: state machine, build slots, review cap and in-flight limit

The `Core/Lanes` module holds the state machine of a task in the build lane (plan T56, issue #4166, part 1 of #1568) and the two admission rules of the build lane: the review cap (issue #2573) and the limit on all heads in flight (issue #2574). The build slots on Messenger are built (plan T56, issue #4167, part 2 of #1568). The `urgent` exception, pause and drain are not built yet, so nothing calls either admission rule today, and no configuration key sets the rules. The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

## The task's state machine

`Domain\LaneTask` is the Doctrine entity of one task in the build lane (table `lane_task`, migration `Version20261128100000`): a UUID, the project, the issue number and its place, with one row per project and issue (a unique index). The `Workflow` component's state machine `lane_task` (`Infrastructure\LaneTaskStateMachine`, declared with `#[AsWorkflow]` and one `#[Transition]` constant per transition, names taken from the `LaneTaskState` and `LaneTaskTransition` enums) moves it. `Infrastructure\LaneTaskMarkingStore` reads and writes the place through `LaneTask::place()` and `moveTo()`, so the place is the row's `state` column: a task loaded again, also by a restarted consumer, continues from its stored place, and each change is stored when the entity manager flushes.

| Transition | From | To |
|---|---|---|
| `start` | `waiting` | `building` |
| `park` | `building` | `parked` |
| `resume` | `parked` | `building` |
| `push` | `building` | `pushed` |
| `fail` | `building` | `failed` |
| `send_back` | `pushed` | `waiting` |

A new task is `waiting`. A pushed task that is sent back for a rework takes `send_back` and waits for a slot again, keeping its one row; `failed` is the only end place. Any other pair is refused: `can()` answers false and `apply()` throws `NotEnabledTransitionException`, leaving the place as it was. `bin/console workflow:dump lane_task` draws the machine. Releasing a slot for a job that cannot start and resuming after a killed consumer are a later part of #1568.

## Build slots

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and, while it holds a task, the id of that `lane_task`, the project and the branch, or none. The rows appear on a slot's first use, so a changed count needs no migration: a slot that is filled with an empty order, an incomplete queue or no task the work source picks still gets its free row.

`intakt:lanes:fill <project>` (`UseCase\FillBuildSlot\FillBuildSlotsCommand`) dispatches one `UseCase\FillBuildSlot\FillBuildSlot` (the project and a slot number) per configured slot, and refuses a project that is not configured (`intakt.watcher.projects`) without dispatching anything. The message is routed to the `async` transport, so the slots fill in parallel queue workers. It is started by hand, not on a schedule, because a slot is not freed yet once its task is built (a later part).

`FillBuildSlotHandler` ignores a slot number below 1 or above the count, opens the slot's row and, while the slot is free, asks `WorkSource::nextWork(project, free, passedOver)` for the next task, so each pick goes through T47's order and its checks before a pick (write access, an item changed since its listing, a failure for good); it adds no share or priority logic. `passedOver` starts with the project's tasks in a place other than `waiting`, so they cost no forge call. For the task picked, the handler records a `waiting` row when the lane has not seen it, then in one transaction reads the row again under a row lock, and when it is still `waiting` claims the slot and applies `start`. A task that is not `waiting`, or that another slot already holds, is added to `passedOver` and the next pick is asked for. A pick of `nothing`, or a source that offers a passed-over task again, leaves the slot free.

**One task per branch.** Two tasks that rework one pull request share its branch, so the branch is `pull-request/<n>` for a task with an open pull request and `issue/<n>` otherwise. Every write is a plain statement that works on SQLite, PostgreSQL, MySQL and MariaDB (no `ON CONFLICT`, no `UPDATE` that reads its own table): a new slot or task row is inserted and a duplicate ignored, and `Infrastructure\BuildSlots::claim()` sets the slot's task, project and branch only where the slot is still free. The unique indexes on `build_slot.task`, on `build_slot (project, branch)` and on `lane_task (project, task)` decide between two workers that both read before either wrote, whatever the isolation level: the loser's claim fails with a unique violation, outside any open transaction, and counts as a lost claim, so that slot moves on to the next task of its order instead of being retried. A slot is freed by a later part.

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

Tests: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (two slots in the given order; forced orders where slot 2 picks, records and claims a task between slot 1's pick and its claim, where slot 2 records the task just before slot 1 inserts it, and where a stale pick meets the unique index; two tasks on one pull request's branch; a task the work source does not pick; every slot busy; a slot beyond the count; on SQLite), `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php`, `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place survives a reload, on SQLite).

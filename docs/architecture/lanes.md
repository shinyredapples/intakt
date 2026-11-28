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

The number of slots is the existing parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default). `Domain\BuildSlot` is one row of `build_slot` (migration `Version20261128110000`): the slot's number and the id of the `lane_task` it holds, or none. The rows appear on a slot's first use, so a changed count needs no migration.

`UseCase\FillBuildSlot\FillBuildSlot` (a project and a slot number) is routed to the `async` transport, one message per slot, so the slots fill in parallel workers. Its handler ignores a slot number below 1 or above the count, then reads the project's ready tasks from `WorkSource::queue()` before its transaction opens, in the order the source gives them: it adds no share or priority logic. In one transaction it opens the slot's row and, when the slot is free, walks the order: a task the lane has not seen yet becomes a `waiting` row, a task in any other place is skipped, and for the first `waiting` one the slot claims it and the `lane_task` machine applies `start`. A busy slot, an empty order or an incomplete queue changes nothing. Nothing dispatches `FillBuildSlot` yet.

**One task per branch.** A task is one branch, and `lane_task` has one row per project and issue. `Infrastructure\BuildSlots::claim()` is one `UPDATE` that sets the slot's task only when the slot is free and no slot holds that task, so of two slots racing for one task exactly one changes a row and the other moves on to the next task of its order. A unique index on `build_slot.task` is the backstop. A slot is freed by a later part.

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

Tests: `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (two slots, the given order, a lost claim forced by committing slot 1's claim first, every slot busy, a slot beyond the count, on SQLite), `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/LaneTaskStateMachineTest.php` (every transition and every refused one), `tests/Core/Lanes/Domain/LaneTaskPersistenceTest.php` (the place survives a reload, on SQLite).

# The build lane: build slots, review cap and in-flight limit

The `Core/Lanes` module runs the build lane (plan T56): its build slots on Messenger with a Workflow state machine per slot (issue #1568, part 1 of #338), and the two admission rules, the review cap (issue #2573) and the limit on all heads in flight (issue #2574). Admission by each project's share, the urgent build first, the review cap wait, pause and drain are not built yet (parts 2 and 3 of #338), so nothing calls either admission rule today, and no configuration key sets them. The design states both limits and why they differ in `docs/design/05-architecture/03-choosing-work.md` (step 5).

## Build slots

**Filling the slots.** `php bin/console intakt:lanes:fill <project> --remote=<remote> --image=<image>` (`UseCase/FillBuildSlot/FillBuildSlotsCommand`) queues one `FillBuildSlot` command per slot, numbered 1 to the parameter `intakt.build.slots` (`BuildServices::SLOTS`, 1 by default, the same number that sizes a build's gates at once; a value below 1 is refused and queues nothing), and prints `queued a fill of build slot <n>` for each. A blank `--remote` or `--image` is refused. The command is routed to the `async` Doctrine transport, so `messenger:consume async` runs the fills; a build runs up to an hour there.

**One fill.** `FillBuildSlotHandler` first takes the slot's lock (`lanes-build-slot-<n>`, Symfony Lock, without waiting): a fill of a slot whose worker is alive ends at once. It reads the slot's row again from the database. A free slot asks `WorkSource::nextWork(<project>, free, ...passed over)` for the next task in the work source's order, passing over the tasks other slots of the project hold, and claims the first one (the order is taken as given, see [Work intake](work-intake.md)). A rework of an open pull request is passed over with a notice, because the slot builds a fresh branch. The slot then starts the build through `Core/Build`'s `Contract\TaskBuilds::build(TaskBuildOrder)`, which `LaneBuildTask` implements over `BuildTask` ([Build task](build-task.md)), with the branch `intakt/<task>` and the clone folder `var/lanes/slot-<n>` (`LanesServices::CLONES_DIRECTORY`), removed before each build because a killed worker leaves its clone behind. A finished build frees the slot and queues the slot's next fill. A slot with no task ready stays free and queues nothing; a new `intakt:lanes:fill` fills it again.

**A build that cannot start.** `TaskBuilds::build()` answers a `TaskBuildEnd`: `notStarted(<reason>)` when the run failed at its `task` step or its remote was refused, before any clone or job. The slot then releases the task, logs `Build slot <n> passed over task #<t> of project <p>: its build could not start: <reason>` at notice level, and takes the next task in the same fill, passing that task over for the rest of the fill, so the slot never idles while ready work is left.

**Never two slots on one branch.** Each slot is one row of `lanes_build_slot` (`Domain\BuildSlot`: number, place, project, task, branch, remote, image), with a unique index on project and branch; a free slot holds none. Two slots whose claims both read a branch as free commit in some order, and the database refuses the second: `BuildSlots::take()` answers false, resets the entity manager, and the slot asks for the next task.

## The state machine

`Infrastructure\BuildSlotStateMachine` declares the `build_slot` state machine with the Workflow attributes (`#[AsWorkflow]` on the class, `#[Transition]` on its constants, names from the `SlotPlace` and `SlotTransition` enums), marking the `place` property of `BuildSlot`. [build-slot-machine.dot](build-slot-machine.dot) is the machine as `bin/console workflow:dump build_slot` generates it.

| Transition | From | To |
|---|---|---|
| `take` | `free` | `taken` |
| `start` | `taken` | `building` |
| `finish` | `building` | `free` |
| `release` | `building` | `free` |

`BuildSlots` applies every transition and flushes it at once, so the row always says where the slot stands.

## Crash recovery

A killed worker leaves its slot's row at `taken` or `building` with its task, and its lock ends with its process. The next fill of that slot (the `async` message handed out again after `redeliver_timeout`, or a new `intakt:lanes:fill`) finds the task in the row and builds it again without asking the work source, starting it first when the row says `taken`. Recovery reads only that slot's row, so another slot's row stays as it was.

## Admission rules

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

Tests: `tests/Core/Lanes/Domain/ReviewCapTest.php`, `tests/Core/Lanes/Domain/HeadsInFlightLimitTest.php`, `tests/Core/Lanes/Infrastructure/BuildSlotStateMachineTest.php`, `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandlerTest.php` (forced orders of two slots and resumed slots, on SQLite, group `persistence`), `tests/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotsCommandTest.php`.

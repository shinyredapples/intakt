# Merge: the landing slot

Issue #5313, part 1 of 4 of #344 (plan T62). The `Core/Merge` module holds each project's landing slot, the queue of heads ready to land, and the landing step. The landing step is a stub in this part: it records the hand-off and gives the slot back as merged. The re-read of the task and pull request with the green-CI check (part 2), the merge of main (part 3) and the signed fast-forward with its read-back (part 4) come later.

## The owner's rule

A project has one landing slot (maintainer decision 4 of #344). A head that is ready to land takes the slot; while the slot is held no other head of that project lands, though reviews and CI go on, because nothing outside this module reads the slot.

The slot is given back when its holder merges, when CI on its merged head fails, when it stops being ready, after the wait ceiling, or by recovery when its job died, and the oldest ready head takes it next. Projects do not block each other.

## The tables

Migration `Version20261219200000` adds two tables, mapped by `Domain\LandingSlot` and `Domain\ReadyHead` for the schema tool:

- `landing_slot`: one row per project (`project` is the key), opened on first use, with the holder's `change_id` and `head`, `taken_at` and `job_started_at`, all empty while the slot is free.
- `landing_head`: one row per project and change (the key), with the `head` and `ready_at` (UTC). The holder keeps its row while it holds the slot; the queue is every other row, oldest `ready_at` first, then by change.

`Infrastructure\LandingSlots` writes both with plain conditional statements. `take()` is `UPDATE landing_slot ... WHERE project = ? AND change_id IS NULL`, so of two workers that both read a free slot exactly one changes the row. `free()` matches the change and, when given, the head, so a release delivered again after the slot moved on leaves the new holder in place.

## Handing a head to landing

`Contract\LandingQueue` is the module's contract (implemented by `UseCase\HandReadyHead\HandReadyHead`):

- `handReadyHead(project, change, head)` queues the head at the clock's now and gives a free slot to the oldest ready head. The same head handed again keeps its place; a newer head of a change that is waiting replaces it with its own time, and a newer head of the change that holds the slot first gives the slot back as `no_longer_ready`. No budget is asked, because a budget back-off still merges approved heads.
- `release(project, change, reason)` takes the change's head out of the queue and, when it held the slot, gives the slot to the oldest ready head. It answers false when the change had no head waiting or landing.

Every hand-off and release runs in one transaction with its ledger lines (`LedgerEventKind::LandingSlotTaken`, `LandingHandedOff`, `LandingSlotReleased`, the last with the reason) and the next holder's queued `UseCase\Land\Land` message, which the Doctrine transport writes on the same connection. A ledger line that is not stored throws `LandingNotRecorded` and rolls the slot change back.

That transaction is `LandingSlots::inTurnOf(project)`: it locks the project's `landing_slot` row before it reads (`SELECT ... FOR UPDATE`; on SQLite an empty write takes the database write lock). A hand-off and a release of the same project therefore run one after the other, so a release cannot miss a head handed off meanwhile, and a release cannot act on a holder that has since changed.

The reasons are the backed enum `Contract\LandingRelease`: `merged`, `merged_head_ci_failed`, `no_longer_ready`, `wait_ceiling` and `job_died`.

## Who calls it

- **The lane.** `intakt:lanes:land <project> <change> <head>` (`Lanes\UseCase\HandToLanding`) hands a head whose checks a person confirmed; the review worker hands approved heads itself once part 2 reads readiness. It refuses a project that is not configured, an empty change and a head that is not a full lowercase hash.
- **A push.** `Lanes\UseCase\QueuePushedHead::queue()` releases the change as `no_longer_ready` after it queues the pushed head, because the approved head was replaced.
- **The landing step.** `UseCase\Land\LandHandler` releases as `merged` (below).
- **The timed check.** `UseCase\CheckLandingSlots` releases as `wait_ceiling` or `job_died` (below).
- **By hand.** `intakt:merge:release <project> <change> <reason>` releases with any reason; until part 3 reads CI on the merged head, it is the only caller of `merged_head_ci_failed`. It refuses an unknown reason (the values are case-sensitive), a project that is not configured and an empty change.

## The landing step

The `Land` message names the project, the change and the head, and goes to the `async` queue. `LandHandler` takes the project's landing lock (`Infrastructure\LandingJobLocks`, a Symfony Lock keyed by the project's hash) without waiting; a lock another worker holds throws `LandingJobBusy`, a recoverable failure retried after 5 seconds.

Then it sets `job_started_at` only while the slot still holds that head, and in one transaction frees the slot from that head, records `landing_handed_off`, records the release as `merged` and gives the slot to the oldest ready head. The lock is given back at the end.

A job handed out again after it committed finds the slot no longer holding its head and records nothing, so a crash after the record never records twice (the `test_lanes.py` case). A job killed inside the transaction leaves nothing, and its redelivery records the hand-off once, also within the second it started: when the update counts no row (MySQL counts changed rows only), `markJobStarted` reads the slot again.

## The timed check

`UseCase\CheckLandingSlots\LandingSchedule` (`#[AsSchedule('landing')]`) sends `CheckLandingSlots` every minute (`LandingSchedule::INTERVAL`); the image's scheduler consumer runs `messenger:consume scheduler_watcher scheduler_retention scheduler_landing`. For each held slot, `CheckLandingSlotsHandler`:

- releases a holder that took the slot 20 minutes ago or longer (`CheckLandingSlotsHandler::WAIT_CEILING`) as `wait_ceiling`;
- otherwise releases a holder whose job started (`job_started_at` set) while its project's landing lock is free as `job_died`, holding the lock during the release. The lock store frees a lock when its process ends, so a free lock beside a started job proves the job died. A job still queued has not started and is left alone, and so is one whose lock another worker holds.

A failed landing job (one that threw after it started) counts as died the same way; its retry then finds the slot no longer holding its head.

## Reading the slot

`Contract\LandingBoards::of(project)` (`Infrastructure\StoredLandingBoards`) reads the holder and the waiting heads in one transaction as a `Contract\LandingBoard`: the holder as a `Contract\LandingHead` (change, head, ready time and the time it took the slot) and the waiting heads oldest first. The project page shows it ([Dashboard](dashboard.md)), and `intakt:merge:queue <project>` prints it:

```
Landing: #7 at aaaaaaaaaaaa, ready 2026-12-19 10:00:00 UTC, since 2026-12-19 10:01:00 UTC
Waiting to land: #8 at bbbbbbbbbbbb, ready 2026-12-19 10:00:30 UTC
```

## Tests

`tests/Core/Merge/` (group `persistence`, on the test database with the mapped schema and the real ledger): `HandReadyHeadTest` (two heads ready at once land one after the other with one hand-off each; each reason hands the slot to the oldest ready head; projects do not block each other).

`LandHandlerTest` (a job handed out again records once, also in the second it started; a busy lock retries), `CheckLandingSlotsHandlerTest` (the ceiling at 20 minutes and one second before it; a died, a running and a queued job), `LandingSlotsTest` (two takes that both read a free slot; a release delivered again), `LandingTurnsInterleavingTest` (a second connection's release or landing forced in before a hand-off or release commits), and the command tests. `QueuePushedHeadTest` covers the push's release.

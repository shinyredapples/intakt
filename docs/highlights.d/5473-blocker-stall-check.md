## Symfony components

| Scheduler (blocker stalls) | the Maintainer's stall check (`#[AsSchedule('blocker_stalls')]`, one `RecurringMessage` every minute) raises an owner action for a blocker an open finding holds 30 minutes after it turned green, and ends it once the blocker moves; consumed beside the watcher by the image's scheduler process (`scheduler_blocker_stalls`) | in progress | #5473 (part 1 of #4885), `src/Core/Maintainer/UseCase/CheckBlockerStalls/BlockerStallSchedule.php` |

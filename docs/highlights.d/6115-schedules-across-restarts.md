## Symfony components

| Scheduler (checkpoints) | the six schedules of the image's scheduler process are `stateful()` on one cache pool with `processOnlyLastMissedRun(true)`, so every task keeps its interval and runs once per moment although the process ends every few minutes | done | #6115 (part 3 of #6110), `src/Core/Platform/Contract/SchedulesAcrossRestarts.php`, `tests/Application/SchedulerRestartTest.php` |

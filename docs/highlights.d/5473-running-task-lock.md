## Symfony components

| Lock per running task, shared | each build or rework of a task holds a shared lock (`acquireRead()`) until it ends, so a probe that cannot take it alone knows the task is being worked on, also when two runs overlap, and a killed run frees it | in progress | #5473 (part 1 of #4885), `src/Core/Build/UseCase/BuildTask/TaskRunMarker.php`, `src/Core/Build/UseCase/BuildTask/LockedTaskRuns.php` |

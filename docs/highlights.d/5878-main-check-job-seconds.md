## Symfony components
| Clock `MonotonicClock` for the check job's seconds | measures how long each check job ran, before a push and on main's head, rounded down to whole seconds once, so a wall clock set back or forward during the job does not change the count of `intakt:build:check-runs` | in progress | #4311, #5878, `src/Core/HandBack/UseCase/RunCheckJob/CheckHeadInJob.php` |

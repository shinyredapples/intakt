## Symfony components

| Lock (slow main check issue) | the watcher files or updates the issue about a slow `check` run on main while it holds the per-project lock of the main check durations, so a tick that overlaps a publication publishes nothing | in progress | #5429, `src/Core/Watcher/UseCase/WatchPullRequests/SlowMainChecks.php` |

## Symfony components

| Lock (slow check issue of main and pull requests) | the watcher reads the recorded issue, files or updates it and records the report under one per-project lock that main's checks and the pull requests' checks share, tried without waiting, so two overlapping ticks never file two issues; a busy lock leaves the report to the next tick | in progress | #5430, `src/Core/Watcher/UseCase/WatchPullRequests/SlowCheckIssue.php` |

## Symfony components

| Lock (main check durations) | the watcher reads and records the `check` job durations of main's recent CI runs under a per-project lock, tried without waiting, and checks the ledger for each attempt while it holds it, so two overlapping ticks write one `main_check_measured` line per attempt; a busy lock leaves the runs to the next tick | in progress | #5287 (part of #5281), `src/Core/Watcher/UseCase/WatchPullRequests/MainChecks.php` |

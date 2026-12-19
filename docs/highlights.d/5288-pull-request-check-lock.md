## Symfony components

| Lock (pull request check durations) | the watcher reads and records the `check` job durations of each open pull request's CI runs under a per-project lock of its own, tried without waiting, and checks the ledger for each attempt while it holds it, so two overlapping ticks write one `pull_request_check_measured` line per attempt; a busy lock leaves the runs to the next tick | in progress | #5288 (part of #5281), `src/Core/Watcher/UseCase/WatchPullRequests/PullRequestChecks.php` |

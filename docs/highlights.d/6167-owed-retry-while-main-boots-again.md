## Symfony components

| Clock, moved to the last second of main's back-off | a test moves the installed watcher's `ClockInterface` with `ClockSensitiveTrait` to one second before main's second boot is due: a head that is owed a retry still keeps it and is not booted; a minute later main and the head both boot and the head gets its review | done | #6167 (part 2 of #6165), `tests/Core/Watcher/UseCase/WatchPullRequests/WatchTickWithFailedBootTest.php` |

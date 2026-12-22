## Symfony components

| Clock `ClockInterface` for a stuck pending head | the watcher compares a `head_pending` line's read-again time with now: a due head with no stored retry and no started round is read again on the next tick, also on an unchanged listing | done | #5195 (part of #4946), `src/Core/Watcher/UseCase/WatchPullRequests/ChangedHeads.php` |

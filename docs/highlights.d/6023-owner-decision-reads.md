## Symfony components

| Cache (owner decision reads) | the pool `intakt.watcher.owner_decision_reads` keeps which open head's owner decision was read at the pull request's present update time, so a head nobody wrote on costs no comment and review requests for ten minutes instead of two on every tick | in progress | T64 (#6023, part 2 of #6017), `src/Core/Watcher/UseCase/WatchPullRequests/OwnerDecisionReads.php` |

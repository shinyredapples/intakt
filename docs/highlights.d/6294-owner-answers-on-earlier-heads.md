## Symfony components

| Cache (owner answers on earlier heads) | the pool `intakt.watcher.owner_decision_reads` also keeps which earlier heads sharing a decision with the open head were read at its update time, so they cost no request for ten minutes and are read at once when another one joins them | in progress | T64 (#6294), `src/Core/Watcher/UseCase/WatchPullRequests/OwnerDecisionReads.php` |

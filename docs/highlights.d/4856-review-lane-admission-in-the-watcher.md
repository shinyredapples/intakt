## Symfony components

| Lock for the review lane, not waited for | one turn of the review lane chooses its heads at a time; a turn that finds the lock held chooses nothing and leaves the heads due for the next turn; a chosen head leaves the queue only in its round start's transaction, and the watcher's tick starts a round for finished CI only on a head the turn chose | in progress | T57 (#4856, part of #4752), `src/Core/Lanes/UseCase/AdmitToReviewLane/AdmitToReviewLane.php`, `src/Core/Watcher/UseCase/WatchPullRequests/LookAtHeads.php` |

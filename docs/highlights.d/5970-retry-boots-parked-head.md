## Symfony components

| Console command that boots a parked head again | `intakt:review:retry` also accepts a head handed back for a failed boot: under the head's Symfony Lock, tried without waiting, it records one more boot retry that is due now and runs the watcher's tick on the command bus; the round starts only if the head boots | done | #5970 (part 3 of #5967), `src/Core/Watcher/UseCase/RetryReview/ParkedHeads.php` |

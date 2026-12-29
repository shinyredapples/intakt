## Symfony components

| Messenger worker event for a stamp a parallel worker loses | under `messenger:consume --concurrency` the bus runs in a worker process that reports a failure without the stamps its middleware added, so `VerdictStoreRetried` carries the finished answer too and `KeepPendingVerdictForRetry`, an `#[AsEventListener]` on `WorkerMessageFailedEvent` placed `before` the retry listener, stamps it on the message again | done | #5444, `src/Core/Review/UseCase/RunReviewRound/KeepPendingVerdictForRetry.php` |

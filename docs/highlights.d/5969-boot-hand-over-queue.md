## Symfony components

| Messenger message queued for a failed boot's hand-over | the watcher's pass queues one message for an open pull request whose head was handed back for a failed boot and does not show it yet, so the tick never waits on the forge write; a worker decides again under the publication lock, then posts one comment with the reason and the `intakt/review` status `error`, and a retry posts only what is missing | done | #5969, `src/Core/Review/UseCase/PublishVerdict/RecoverBootHandOver.php`, `src/Core/Review/UseCase/PublishVerdict/PublishBootHandOverHandler.php` |

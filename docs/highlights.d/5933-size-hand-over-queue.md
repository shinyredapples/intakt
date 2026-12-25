## Symfony components

| Messenger message queued with a size hand-over | a head past the review size limit is handed over, recorded and its answer queued on the Doctrine transport in one transaction, so a hand-over that rolls back publishes nothing; a worker then posts one comment and the `intakt/review` status `error`, and a retry posts only what is missing | in progress | #5933 (part 1 of #5928), `src/Core/Lanes/UseCase/QueuePushedHead/SizePushedHead.php`, `src/Core/Review/UseCase/PublishVerdict/PublishSizeHandOverHandler.php` |

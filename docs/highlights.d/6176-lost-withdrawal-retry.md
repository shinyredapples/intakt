## Symfony components

| Messenger with Clock (lost withdrawal) | when the forge refused the withdrawal of a review round that ended without a judgment on every delivery, the watcher's pass queues it again on the Doctrine transport, in the transaction that claims the round's next deadline, so two passes at one deadline queue one retry and an earlier approval's `pending` does not go on promising a request to the owner | done | #6176 (part 1 of #6173), `src/Core/Review/UseCase/PublishVerdict/RecoverVerdictPublication.php` |

## Symfony components

| Messenger (the round behind a landing) | the `ChangeLanded` message a landing queues names the review round that sent the head, so a round that judges the head again while the message waits cannot change the follow-up task; a message the release before queued has no round and is read as before | in progress | #6157 (part 2 of #6114), `src/Core/Merge/Infrastructure/AttemptRecords.php`, `src/Core/Review/UseCase/FileBudgetFollowUp/FileBudgetFollowUpHandler.php` |

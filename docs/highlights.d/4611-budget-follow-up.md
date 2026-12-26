## Symfony components

| Messenger (follow-up of a landing) | the transaction that records a landing queues `ChangeLanded` on the Doctrine transport, and the review module files the one follow-up task of a head merged at the round budget from it; `FollowUpNotFiled`, a `RecoverableMessageHandlingException` with a retry delay, brings a failed filing back for an hour | in progress | #4601 (part #4611), `src/Core/Merge/Infrastructure/AttemptRecords.php`, `src/Core/Review/UseCase/FileBudgetFollowUp/FileBudgetFollowUpHandler.php` |

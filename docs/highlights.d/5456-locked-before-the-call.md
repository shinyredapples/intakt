## Symfony components

| Messenger retry for a lock inside the vendor's review | a reviewer whose review meets a database lock before any model is asked goes back to the queue through the same `RetryLockedBrief` middleware and the same bound as a locked brief: the vendor tells it apart with `LockedBeforeTheCall`, and a lock after the call started never repeats the call | done | #5456 (part 2 of #5453), `src/Plugin/Vendor/Contract/LockedBeforeTheCall.php`, `src/Plugin/SymfonyAiVendor/Infrastructure/SymfonyAiVendor.php`, `src/Core/Review/UseCase/RunReviewRound/ReviewWithReviewerHandler.php` |

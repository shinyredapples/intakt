## Symfony components

| Messenger middleware for a locked brief | a reviewer whose brief met a database lock before its model call goes back to the queue instead of failing: the `RetryLockedBrief` middleware counts the locked briefs in a `LockedBriefs` stamp of its own, asks the `async` retry strategy for the bound and the delay, and ends the reviewer with its reason once the retries are used up | done | #5455 (part 1 of #5453), `src/Core/Review/UseCase/RunReviewRound/RetryLockedBrief.php` |

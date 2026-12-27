## Symfony components

| Messenger retries of a locked reviewer take | a database lock met while a reviewer is taken is counted in the `LockedBriefs` stamp by `RetryLockedBrief`, so the forced retries of a reviewer that waits for the others, which raise Messenger's `RedeliveryStamp`, leave the lock its own retries | done | #6104 (part 1 of #6100), `src/Core/Review/UseCase/RunReviewRound/ReviewWithReviewerHandler.php`, `src/Core/Review/UseCase/RunReviewRound/RetryLockedBrief.php` |

## Symfony components

| Messenger handler stamp arguments | `ReviewWithReviewerHandler` declares a `?DoctrineReceivedStamp` parameter, which Messenger fills from the received envelope, so a reviewer's hold records the Doctrine queue row that took it and the startup recovery ends only the hold of a delivery it proved abandoned | done | #4778 (part #4914), `src/Core/Review/UseCase/RunReviewRound/ReviewWithReviewerHandler.php`, `src/Core/Review/UseCase/RunReviewRound/AbandonedReviewerHolds.php` |

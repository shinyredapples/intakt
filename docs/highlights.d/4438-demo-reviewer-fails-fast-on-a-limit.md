## Symfony components

| Messenger | a reviewer of the demo project whose providers all rate-limited it is not handed back to the retry (`ReviewerRateLimited`, whose wait passed five minutes): it fails at once with a fixed busy reason, and one whose provider failed otherwise is blocked; every other project keeps the queued retry | in progress | #4438, `src/Core/Review/UseCase/RunReviewRound/ReviewerLimits.php`, `tests/Core/Review/UseCase/RunReviewRound/DemoScriptedProviderTest.php` |

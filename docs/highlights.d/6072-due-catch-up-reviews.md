## Symfony components

| Serializer (due catch-up review of a landing) | the named `stored` serializer writes the `CatchUpDue` payload, its landing time and tier included, in the transaction that records the landing, so a crash neither loses nor doubles a catch-up; running the catch-up review is planned | in progress | #6072 (part of #6034), `src/Core/Review/UseCase/RecordLandingCatchUps/RecordLandingCatchUps.php`, `src/Core/Review/UseCase/RunReviewRound/RoundLedger.php` |

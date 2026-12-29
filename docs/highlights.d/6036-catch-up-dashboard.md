## Symfony components

| DependencyInjection autowiring of a module contract (catch-up reviews) | the dashboard's Reviews page takes the review module's `CatchUpStates` interface, which `#[AsAlias]` wires to the class that orders the queue, so the page shows each catch-up's state without reading the ledger's catch-up rows itself | done | T66 (#6036, part of #348), `src/Core/Review/UseCase/RunCatchUp/DueCatchUps.php`, `src/Core/Dashboard/UseCase/ListReviews/ListReviewsController.php` |

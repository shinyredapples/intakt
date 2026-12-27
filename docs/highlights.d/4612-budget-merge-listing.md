## Symfony components

| DependencyInjection autowiring of a module contract | the dashboard's review list takes the review module's `LandedBudgetMerges` interface, which the container wires to its one implementation, so the page lists the completed merges at the round budget without knowing how they are stored | done | #4601 (part #4612), `src/Core/Dashboard/UseCase/ListReviews/ListReviewsController.php` |

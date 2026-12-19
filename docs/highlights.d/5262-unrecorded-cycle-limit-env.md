## Symfony components

| DependencyInjection env var processor | `int:default::` turns `INTAKT_UNRECORDED_REVIEW_CYCLE_LIMIT` into the review cycle limit confirmed for hand-overs recorded without one, 0 (none confirmed) when unset or empty | done | #5262, `config/services.yaml`, `src/Core/Lanes/UseCase/CatchUpCycleHandOvers/CatchUpCycleHandOvers.php` |

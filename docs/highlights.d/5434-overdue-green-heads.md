## Symfony components

| Clock measures how long a green head has waited | the watcher stamps the first green CI read and `intakt:status` takes one `ClockInterface` moment for `generated_at` and the 20-minute cutoff, so a controlled clock proves both | done | #5434, `src/Core/Dashboard/UseCase/ShowStatus/StatusReadModel.php` |

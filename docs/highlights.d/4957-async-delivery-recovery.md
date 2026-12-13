## Symfony components

| Lock (queue recovery claim) | `intakt:messenger:recover-async` takes the `async` fetch claim (a Symfony Lock on a `FlockStore` beside the delivery lock files) exclusively with `acquire(true)`, while every fetch takes it shared with `acquireRead(true)`, so recovery never judges a row Doctrine has handed out before its delivery lock exists | in progress | #4957 (part of #4913), `src/Core/Platform/Infrastructure/AsyncDeliveryLocks.php`, `src/Core/Platform/Infrastructure/AbandonedAsyncDeliveries.php`, `tests/Core/Platform/AsyncDeliveryRecoveryOnSqliteTest.php` |

## Symfony components

| Lock (early owner question) | the watcher asks about an owner decision on the first head that shows it, under the change's publication lock, tried without waiting | in progress | #6088, `src/Core/Review/UseCase/PublishVerdict/EarlyOwnerAsks.php` |
| Cache (unread heads) | the pool `intakt.review.unread_heads` keeps when a head whose owner decisions could not be read is tried again, so its tag lookups run once in ten minutes instead of on every pass | in progress | #6088, `src/Core/Review/UseCase/PublishVerdict/UnreadHeads.php` |

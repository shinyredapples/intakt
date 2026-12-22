## Symfony components

| Messenger (landing waits for CI) | the landing job raises `LandingHeld`, a `RecoverableMessageHandlingException` with a retry delay of one minute, while CI runs on the merged head, so no worker sleeps; a turn that ends without landing queues `MergeLeftUnlanded` on the Doctrine transport in the transaction of the release, and the watcher sends the merge back to review | in progress | T62 (#5377, part 3 of #344), `src/Core/Merge/UseCase/Land/MergedHead.php`, `src/Core/Watcher/UseCase/ReviewUnlandedMerge/ReviewUnlandedMergeHandler.php` |

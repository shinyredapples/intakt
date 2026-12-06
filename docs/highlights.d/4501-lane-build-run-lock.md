## Symfony components

| Messenger command sent after a commit, with a Lock held for the whole handler | a build slot's committed claim queues one `BuildClaimedTask` on the `async` transport; its handler holds a per-task lock, not waited for, for the whole build, so a copy the transport hands out again while the build runs ends, and fails for good through `UnrecoverableExceptionInterface` instead of retrying a build | in progress | T72 (#4501, part #4491), `src/Core/Lanes/UseCase/FillBuildSlot/FillBuildSlotHandler.php`, `src/Core/Build/UseCase/BuildTask/BuildClaimedTaskHandler.php` |

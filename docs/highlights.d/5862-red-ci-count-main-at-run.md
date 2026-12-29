## Symfony components

| Messenger query for an earlier state of a clone | before the review lane sends a red head back, it asks `query.bus` whether the head held main when its CI run started (`HeldBaseWhen`), so only such a red CI counts toward the review cycle limit | in progress | #5862, `src/Core/Lanes/Contract/HeldBaseWhen.php`, `src/Core/Lanes/UseCase/LookAtQueuedHead/MainAtCiRun.php`, `src/Plugin/LocalGitForge/UseCase/SizePushedHead/HeldBaseWhenHandler.php` |

## Symfony components

| Lock `LockFactory` marker per build claim, probed without waiting | `BuildClaimedTaskHandler` holds a lock keyed by the exact slot claim for the whole run (`ClaimRunLock`, waiting only on a probe); `DeployIdle` asks each held claim through a non-blocking `acquire()` that gives the lock back at once, so a slot held for parked work counts as idle and a running build keeps the deploy waiting | in progress | T69 (#5130, part of #4969), `src/Core/Build/UseCase/BuildTask/ClaimRunLock.php`, `src/Core/Budget/UseCase/Drain/DeployIdle.php` |

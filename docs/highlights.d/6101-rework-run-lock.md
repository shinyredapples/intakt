## Symfony components

| Lock per rework run, on a store of our own | one rework run per pull request and head: the lock is held from the accepted decision to the end of the build, and a second request is refused; a `PersistingStoreInterface` store opens its lock file close-on-exec, so the lock ends with a killed run although a command it started still runs | in progress | #6101 (part 4 of #6096), `src/Core/Build/UseCase/ReworkPullRequest/RunningReworks.php`, `src/Core/Build/Infrastructure/CloseOnExecFlockStore.php` |

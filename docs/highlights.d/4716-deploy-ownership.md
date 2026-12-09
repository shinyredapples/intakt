## Symfony components

| Lock for deploy ownership, not waited for | one deploy at a time owns the install through a `FlockStore` of its own on the data volume, held for the deploy's run; `intakt:undrain` takes the same lock around its delete and leaves a live deploy's drain, and the kernel drops a killed owner's flock, so the next undrain lifts its drain | in progress | T69 (#4716, part 1 of #4630), `src/Core/Budget/Infrastructure/DeployOwnership.php` |

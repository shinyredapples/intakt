# [Lock] `FlockStore` lock outlives its killed owner in the owner's child processes

Draft, not posted. Versions: `symfony/lock` v8.2.0, PHP 8.5.12, Linux.

## What happens

`FlockStore::openFile()` opens the lock file with `fopen($fileName, 'r+')` (or `'r'`, `'x'`), without PHP's `e` mode flag, so the descriptor has no close-on-exec flag. A process that holds the lock and then starts another program (`proc_open()`, and so `symfony/process`) passes the descriptor to it. A flock belongs to the open file description, so the child holds the lock as well. When the owner is killed, its own descriptor closes, but the lock stays until the child ends, and nobody else can acquire it.

`reproduce.php` starts an owner process that acquires a `FlockStore` lock and starts `sleep 30`, kills the owner with SIGKILL, then tries to acquire the same lock:

```
owner killed, its child (pid 1325112) alive: yes, lock acquired after the owner died: no
```

It exits 1.

## Expected

The lock is released when its owner process ends, whatever programs the owner started. Opening the file with `'r+e'` (and `'re'`, `'xe'`) keeps the descriptor out of exec'd children. A child that only forks (`pcntl_fork()`) without exec would still share it.

## Effect in Intakt

The deploy lock (`src/Core/Budget/Infrastructure/DeployOwnership.php`, issue #4716) is held for a deploy's whole run, and the deploy runs commands. With `FlockStore`, a killed deploy whose command still ran kept the lock, so `intakt:undrain` refused to lift its drain. `DeployOwnership` takes the lock with PHP's own `fopen(..., 'ce')` and `flock()` instead. `tests/Core/Budget/UseCase/Drain/DeployDrainTest.php` ("The owner undrains the drain of a killed deploy whose child process still runs") fails without the `e` flag.

## Upstream status

- **Checked:** 2026-12-09, `reproduce.php` against `symfony/lock` v8.2.0 (exit 1). No search of symfony/symfony issues or pull requests was possible from the build sandbox; a duplicate search is due before filing.
- **Decision:** draft, not filed.

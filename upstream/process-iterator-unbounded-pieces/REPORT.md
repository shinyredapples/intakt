# [Process] `Process::getIterator()` hands on pieces as large as the whole output when the process prints faster than it is read

Draft, not posted. Versions: `symfony/process` v8.2.0-BETA1, PHP 8.5.13, Linux.

## What happens

On Unix, `Process::getIterator()` calls `UnixPipes::readAndWrite()` with `$close` true. Its inner loop reads on while any data arrives:

```php
do {
    $data = @fread($pipe, self::CHUNK_SIZE);
    $read[$type] .= $data;
} while (isset($data[0]) && ($close || isset($data[self::CHUNK_SIZE - 1])));
```

While the process refills the pipe as fast as PHP empties it, the loop does not end, so one piece grows to the size of the output. `reproduce.php` reads 256 MiB that `dd bs=4096` prints:

```
256.0 MiB read, the longest piece 190.1 MiB, peak memory grew by 190.0 MiB
256.0 MiB read, the longest piece 166.2 MiB, peak memory grew by 166.1 MiB
256.0 MiB read, the longest piece 215.5 MiB, peak memory grew by 215.5 MiB
256.0 MiB read, the longest piece 149.7 MiB, peak memory grew by 149.6 MiB
256.0 MiB read, the longest piece 195.6 MiB, peak memory grew by 195.8 MiB
```

It depends on the producer: with `head -c 268435456 /dev/zero` the longest piece stayed between 0.1 MiB and 2.6 MiB in four runs, because `head` did not keep the pipe full.

## Expected

One piece stays bounded however fast the process prints, so a caller that iterates can read output of any size. `reproduce.php` asks for at most 1 MiB.

## Effect in Intakt

`BundleTrees` reads git's output for a bundle a builder wrote. Its memory test measured 87 MB to 405 MB against a limit of 32 MiB, and PHP stopped at a `memory_limit` of 128M. `src/Core/Build/UseCase/RunBuildJob/GitStream.php` reads those calls through `proc_open` in pieces of at most 64 KiB instead.

## Upstream status

- **Pinned versions:** still fails at `symfony/process` v8.2.0-BETA1 (c9fb4cfe), 5 of 5 runs.
- **Other lines:** still fails, 5 of 5 runs each, at `6.4.x-dev` (f83dad5e), `7.4.x-dev` (75193f4a) and v8.1.10 (08aa69fa).
- **Development branch:** still fails at `8.3.x-dev` (6090a388), 5 of 5 runs, 2026-11-29, in a scratch project. PHP 8.6 was not run; there symfony/symfony#68525 waits with `Io\Poll`.
- **Pull requests and commits:** none found that covers it (checked 2026-11-29). Searched `symfony/symfony` issues and pull requests, open and closed, for `UnixPipes`, `Process getIterator memory`, `Process output memory chunk`, `readAndWrite`, `Process memory` and `Process ITER`, and read the newest commits on `src/Symfony/Component/Process/Pipes/UnixPipes.php` (the last is e646b1a38, symfony/symfony#68525). Related: symfony/symfony#20594 (a timeout not triggered when iterating, closed) and symfony/symfony#65498 (waiting for output while the input iterator has more data, merged).
- **Open before filing:** the target branch, the form the project prefers, whether the project counts it as a bug (the documentation promises pieces as they arrive, not their size), and how a fix keeps `$close` reading the rest after the process ended.
- **Status:** `draft`, not filed; nothing is posted without the owner's approval.

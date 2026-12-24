# [Process] `Process::getIterator()` hands on pieces as large as the whole output when the process prints faster than it is read

`filed as pull request` [symfony/symfony#68974](https://github.com/symfony/symfony/pull/68974) on 2026-12-08, merged into `7.4` the same day, released in v7.4.26, v8.1.14 and v8.2.1. Versions of the first measurement, below: `symfony/process` v8.2.0-BETA1, PHP 8.5.13, Linux. <!-- upstream-link: the report points to the pull request that fixes its bug -->

## What happens

On Unix, before the fix, `Process::getIterator()` calls `UnixPipes::readAndWrite()` with `$close` true. Its inner loop reads on while any data arrives:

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

One piece stays bounded however fast the process prints, so a caller that iterates can read output of any size. `reproduce.php` asks for at most 1 MiB, which is slightly stricter than the merged fix (see `Pinned version` below).

## Effect in Intakt

`BundleTrees` reads git's output for a bundle a builder wrote. Its memory test measured 87 MB to 405 MB against a limit of 32 MiB, and PHP stopped at a `memory_limit` of 128M. `src/Core/Git/Contract/GitStream.php` reads those calls through `proc_open` in pieces of at most 64 KiB instead.

## Upstream status

- **Pinned version:** fixed at `symfony/process` v8.2.2 (c21d3df8), checked 2026-12-24 with PHP 8.5.12: in 5 of 5 runs the longest piece was 1.0 MiB and peak memory grew by 0.0 MiB. `reproduce.php` still exits with 1 there, and `intakt:upstream:run` prints `still fails`, because the script allows exactly 1 MiB. The fix stops after the read that reaches 1 MiB, so a piece can be longer by less than one read of 16 KiB: 1,052,672 bytes, 4,096 over, in 10 of 10 runs at v8.2.1. The upstream test allows that too.
- **Releases around the fix:** checked 2026-12-24 in scratch projects with PHP 8.5.12, 5 runs each: v8.2.0 has the bug (longest piece 49.7 to 256.0 MiB), v8.2.1 does not (1.0 MiB every run).
- **First measurements:** the bug was there, 5 of 5 runs each, at v8.2.0-BETA1 (c9fb4cfe), v8.1.10 (08aa69fa), `6.4.x-dev` (f83dad5e), `7.4.x-dev` (75193f4a) and, on 2026-11-29 in a scratch project, `8.3.x-dev` (6090a388).
- **Measured before filing (the owner's runs of 2026-12-08):** the longest piece of `reproduce.php`, 5 runs per branch:

  | PHP | Branch | Without the fix | With the fix |
  | --- | --- | --- | --- |
  | 8.4.27 | 6.4 | 56.7 to 201.9 MiB | not run |
  | 8.4.27 | 8.3 | 40.0 to 129.6 MiB | not run |
  | 8.5.12 | 7.4 | 11.0 to 101.3 MiB | 1.0 MiB every run |
  | 8.5.12 | 8.1 | 2.9 to 14.6 MiB | not run |
  | 8.5.12 | 8.2 | 2.4 to 8.5 MiB | not run |
  | 8.5.12 | 8.3 | 3.4 to 14.1 MiB | not run |
  | 8.6.0 | 7.4 | 86.5 to 256 MiB | 1.0 MiB every run |
  | 8.6.0 | 8.3 (waits with `Io\Poll`) | 122.1 to 256 MiB | 1.0 MiB every run |

- **Cause:** on Unix, `Process` passes `$close = true` while the process runs, so `UnixPipes::readAndWrite()` reads until the pipe is empty. The loop comes from symfony/process cba2f70 (2016-03-09) and 04e3a38 (2016-08-02).
- **Fix:** `UnixPipes` stops reading a pipe once 1 MiB was read in one call (`MAX_READ_SIZE`). `Process::updateStatus()` drains the pipes after the process ended, and `readPipes()` returns whether it read anything. A caller can notice one thing: `getOutput()` and `getIncrementalOutput()` on a running process add at most about 1 MiB per stream per call.
- **Questions of the draft, answered (2026-12-08):**
  - Target branch: `7.4`. symfony.com/releases.json lists 6.4 as security fixes only, and the pull request template names 7.4, 8.1 and 8.2 for bug fixes.
  - Form: a fix pull request with no issue. The template says no issue is needed when none exists.
  - Bug or feature: filed as a bug fix, with an offer to retarget to 8.3. It was merged as a bug fix.
  - Output after the process ended: `updateStatus()` reads again until nothing is left before the pipes close.
- **Pull requests and commits:** `symfony/symfony#68974` (Intakt's, merged). Before filing, the owner found no other that covers it (2026-12-08): `symfony/symfony` issues and pull requests for `UnixPipes`, `readAndWrite memory`, `getIterator memory Process`, `Process chunk size output`, `Process callback huge chunk`, `Process output large memory`, `Process memory`, `Process memory_limit output`, `Process big output` and `Process getIterator`. An earlier search on 2026-11-29 (`UnixPipes`, `Process getIterator memory`, `Process output memory chunk`, `readAndWrite`, `Process memory`, `Process ITER`, and the newest commits on `UnixPipes.php`) found none either. Related: `symfony/symfony#20594` (a timeout not triggered when iterating, closed), `symfony/symfony#65498` (waiting for output while the input iterator has more data, merged) and `symfony/symfony#68525` (waits with `Io\Poll` on PHP 8.6, commit e646b1a38).
- **Fix pull request:** filed as `symfony/symfony#68974`, "[Process] Read at most 1 MiB from a pipe at once", opened 2026-12-08 against `7.4`: one signed commit a68f2581fa on `7.4` f81688515a, 3 files, +61/-3. `fix.patch` holds that commit and `PR.md` its description, both as filed, not as merged.
- **Added before the merge:** Nicolas Grekas pushed a second commit, 5b65634656. It adds a test that reads 8 MiB from a real process and allows a piece less than 1 MiB plus one 16 KiB read, and shortens the comment on the constant. The merged change has 4 files, +80/-3.
- **Tests of the fix (the owner's checks of 2026-12-08):** the new `Tests/Pipes/UnixPipesTest.php` reads a 3 MiB file, so it does not depend on timing; it fails without the fix and passes with it. The Process suite passes on 7.4 with PHP 8.5 and 8.6 (222 tests, 12 skipped) and on 8.3 with the fix merged up, PHP 8.6 (241 tests, 13 skipped). php-cs-fixer with that repository's configuration finds nothing to fix. Merging up into 8.3 conflicted only where the new constant sits next to the `Io\Poll` properties; both are kept.
- **Status:** `filed as pull request` [symfony/symfony#68974](https://github.com/symfony/symfony/pull/68974) on 2026-12-08, approved and merged into `7.4` the same day (b309dcfeed), released on 2026-12-10 in v7.4.26, v8.1.14 and v8.2.1, and also in the branches `8.2` and `8.3`; `6.4` does not have it (read on GitHub 2026-12-24). Nothing more to file. `src/Core/Git/Contract/GitStream.php` was to stay until a release with the fix is pinned; `composer.lock` now pins one (v8.2.2), so whether to replace it is a task of its own. <!-- upstream-link: the recorded status points to the filed pull request -->

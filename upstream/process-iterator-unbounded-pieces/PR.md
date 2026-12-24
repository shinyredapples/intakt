Filed as [symfony/symfony#68974](https://github.com/symfony/symfony/pull/68974) on 2026-12-08 against `7.4`, merged the same day. The commit message and the description below are the filed ones, unchanged, read on 2026-12-24. `fix.patch` holds the filed commit a68f2581fa with one difference: the author line is the builder identity (as `upstream/README.md` asks). A second commit, which the Symfony maintainer added before the merge, is not in the patch; `REPORT.md` describes it. <!-- upstream-link: the record of the filed pull request points to it -->

Commit:

```
[Process] Read at most 1 MiB from a pipe at once

On Unix, UnixPipes::readAndWrite() is called with $close set to true
while the process runs, and then reads a pipe until it is empty. A
process that writes as fast as its output is read keeps the pipe from
running empty, so a single piece passed to the callback or yielded by
getIterator() could grow to almost the whole output.

Stop reading a pipe once 1 MiB was read in one call. Once the process
has exited, Process::updateStatus() reads again until nothing is left,
so no output is lost before the pipes are closed.
```

Title: `[Process] Read at most 1 MiB from a pipe at once`

| Q             | A
| ------------- | ---
| Branch?       | 7.4
| Bug fix?      | yes
| New feature?  | no
| Deprecations? | no
| Issues        | -
| License       | MIT

On Unix, `Process` calls `UnixPipes::readAndWrite()` with `$close` set to `true` while the process runs, and that call reads a pipe until it is empty:

```php
do {
    $data = @fread($pipe, self::CHUNK_SIZE);
    $read[$type] .= $data;
} while (isset($data[0]) && ($close || isset($data[self::CHUNK_SIZE - 1])));
```

When the process writes as fast as PHP reads, the pipe never runs empty, so one piece passed to the callback or yielded by `getIterator()` can grow to almost the whole output. Code that iterates to keep memory low gets no benefit from it:

```php
$process = new Process(['dd', 'if=/dev/zero', 'bs=4096', 'count=65536']); // 256 MiB
$process->start();

foreach ($process->getIterator() as $piece) {
    // before (7.4, 5 runs): the longest piece was 11 to 101 MiB, peak memory grew by 16 to 103 MiB
    // after (5 runs): the longest piece is 1 MiB, peak memory grows by 1.8 MiB
}
```

How large a piece gets depends on timing and on the producer, so it varies from run to run. Five runs each on the 8.1, 8.2 and 8.3 branches gave longest pieces of 2.9 to 14.6 MiB, 2.4 to 8.5 MiB and 3.4 to 14.1 MiB. A run on 8.3 under PHP 8.4 earlier the same day gave 40 to 130 MiB. On PHP 8.6, where 8.3 waits on the pipes with `Io\Poll`, five runs gave 86.5 to 256 MiB on 7.4 and 122.1 to 256 MiB on 8.3, so in some runs the whole output came as one piece.

This PR stops reading a pipe once 1 MiB was read in one call. Once the process has exited, `updateStatus()` reads again until nothing is left, so no output is lost before the pipes are closed. The pipes classes are `@internal`; the public API does not change. Reading 256 MiB this way took 0.41 to 0.62 s in 5 runs, against 0.53 to 1.13 s before.

One thing changes that a caller can notice: `getOutput()` and `getIncrementalOutput()` on a running process now add at most 1 MiB per stream per call, and the rest arrives on the next call. If you would rather keep that path draining, or prefer another limit than 1 MiB, I can change it. If you see this as a change for 8.3 rather than a bug fix, I can retarget it.

The new test reads a 3 MiB file through `UnixPipes`. A file stays readable until its end, like a pipe that is refilled as fast as it is read, so it does not depend on timing. It fails on 7.4 (one piece of 3 MiB) and passes with the fix. The Process test suite passes on 7.4 with PHP 8.5 and PHP 8.6 (222 tests, 12 skipped), and on 8.3 with this change merged up with PHP 8.6 (241 tests, 13 skipped), where a real process is read through `Io\Poll` and its longest piece is 1 MiB. php-cs-fixer with the repository's configuration finds nothing to fix. Merging up into 8.3 conflicts in `UnixPipes.php` only because the new constant sits where 8.3 added the `Io\Poll` properties; both are kept.

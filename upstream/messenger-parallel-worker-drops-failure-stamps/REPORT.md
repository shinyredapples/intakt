# [Messenger] A parallel worker drops the stamps a failed dispatch added, so a retry runs handlers that already succeeded

Filed as `symfony/symfony#70596`. Found by the concurrent consumer journey (#5444). Versions: `symfony/messenger` v8.2.2 and `8.3.x-dev`, `amphp/parallel` 2.4.0, PHP 8.5.12.

## What happens

`HandlerFailedException` carries the envelope as the bus left it: a `HandledStamp` for each handler that succeeded, and any stamp a middleware added. The serial `Worker` takes that envelope (`EnvelopeAwareExceptionInterface::getEnvelope()`), so the retry skips the handlers that are done.

Under `messenger:consume --concurrency` the bus runs in a worker process. When its dispatch throws, `Execution/DispatchTask::run()` answers with `$message->envelope`, the envelope it received, and `ParallelExecutionFailureSanitizer::sanitizeError()` rebuilds the `HandlerFailedException` around that one. The stamps of the failed dispatch are lost.

`reproduce.php` handles one message with two handlers, one that succeeds and one that fails, once with the serial worker and once with `ParallelExecutionStrategy` (`console.php` is the entry point its worker process loads). It prints:

```
Handlers a retry skips after messenger:consume: 1
Handlers a retry skips after messenger:consume --concurrency=2: 0
The parallel worker answers with the envelope it was sent, so the handler that succeeded runs again on the retry.
REPRODUCTION FAILS
```

## Expected

The failed envelope holds the same stamps with and without `--concurrency`, except the ones that cannot be sent between processes.

## Effect in Intakt

`RetryVerdictStore` puts a finished review on the failed envelope when its store met a database lock. Under `--concurrency` the answer was lost, so the redelivery found its reviewer held for an hour and its message stayed on the queue. `KeepPendingVerdictForRetry` takes the answer from the exception instead, and `KeepLockedBriefsForRetry` does the same for the count of locked briefs that `RetryLockedBrief` stamps (#5455), and `KeepFailedHandOffsForRetry` for the count of failed hand-overs to landing that `RetryFailedHandOff` stamps (#6116); all three can go once a release fixes this. The image runs plain consumers, which are not affected.

## Upstream status

- **Pinned version:** still fails at `symfony/messenger` v8.2.2 (992005f5d5), which is also the newest release (2026-12-22).
- **Development branch:** still fails on `8.3.x-dev` (531586cfdc), run in a scratch copy outside Intakt's `composer.json` (2026-12-22).
- **Existing issues:** none found (checked 2026-12-22). Related, all closed: symfony/symfony#67982 and #67983 (failures in a parallel worker).
- **Pull requests and commits:** none found (checked 2026-12-22). Searched symfony/symfony issues and pull requests, open and closed: `DispatchTask`, `ParallelExecutionStrategy`, `messenger concurrency HandledStamp`, `messenger parallel worker retry`, `messenger HandlerFailedException envelope concurrency`; and the 15 newest commits on `Execution/` of the `8.3` branch. Closest: #66554 and #66551 (which stamps go to a parallel worker), #67988 and #68597 (errors that cannot be serialized).
- **Checked:** 2026-12-28 against the `8.2` branch (3c6e4f873d): `reproduce.php` still fails there and passes with `fix.patch`. The component's suite passes with it (2,050 tests, 52 skipped, PHP 8.5); its `Tests/Execution` also pass on `8.3` (4c337af9a7). No duplicate found (issues and pull requests, open and closed).
- **Decision:** `filed as pull request` `symfony/symfony#70596` on 2026-12-28, against `8.2`, and merged the same day without changes (commit `e05c880c96`). Released in Symfony 8.2.3 on 2026-12-30 (the tag contains the commit, checked 2026-12-31). Next step: Intakt's update to 8.2.3; then the three listeners named under "Effect in Intakt" can go.

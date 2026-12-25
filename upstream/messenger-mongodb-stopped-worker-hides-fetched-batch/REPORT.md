# [Messenger][MongoDB] A worker that stops in the middle of a batch fetched with `--fetch-size` hides the rest of it until `redeliver_timeout`

Follow-up to `upstream/messenger-concurrency-limit-hides-fetched-message/` (Doctrine, `symfony/symfony#68358`). In its review, the maintainer asked for follow-ups for the other transports that fetch batches; this folder covers MongoDB. Tested on: `symfony/symfony` `8.3` at `4eed4982205` (contains the `symfony/symfony#68358` merge `e3ae70ab8a5`), MongoDB 9.0.9 (`mongo:latest`, the unpinned image the integration-tests workflow uses), ext-mongodb 2.5.10, mongodb/mongodb 2.5.2, PHP 8.4.27, 8.5.13 and 8.6.0.

## What happens

`MongoDbReceiver::get()` claims one document per iteration, and its docblock said a batch "is claimed as the worker consumes it, not before". The `Worker` reads the whole batch before it handles the first message (to keep the waiting ones alive), so it claims up to N documents, one after the other, before it handles the first one. When the worker stops after the first message, the others keep `deliveredTo`/`deliveredAt` and stay hidden until `redeliver_timeout` (3600 s by default).

`reproduce.php` sends three messages and runs a real `Worker` with `fetch_size` 3 and `StopWorkerOnMessageLimitListener(1)`. Then another consumer asks for the next message for 2 s. On 8.3 (`4eed4982205`), PHP 8.5.13 and 8.6.0, it prints:

```
The stopped worker handled: 1
Another consumer got [] within 2 s: the unstarted messages stay claimed by the stopped worker until redeliver_timeout (3600 s).
REPRODUCTION FAILS
```

The longer runs (second consumer polls every 250 ms; same on PHP 8.5.13 and 8.6.0):

- fetch size 1: messages 2 and 3 at 0.0 s.
- fetch size 2: message 3 at 0.0 s, message 2 not within 30 s.
- fetch size 2 with `redeliver_timeout=20`: message 2 at 20.4 s.
- fetch size 3: nothing within 30 s; the same within 20 s for `StopWorkerOnMemoryLimitListener`, `StopWorkerOnFailureLimitListener(1)` and SIGTERM to `messenger:consume --fetch-size=3`.
- `time_limit`: not affected, the worker finishes the batch before it checks the time limit.

## Expected

A message the worker fetched but never started is available to the other workers once the worker stopped, as `symfony/symfony#68358` does for Doctrine.

## Effect in Intakt

None: Intakt uses the Doctrine transport. Nothing in Intakt changes for this report.

## Upstream status

- **Checked:** 2026-12-15: `reproduce.php` on `8.3` `4eed4982205`: the output above, exit code 1; with the prepared fix: `REPRODUCTION PASSES`, exit code 0 (PHP 8.5.13 and 8.6.0). Bridge suite: 124 tests before, 137 after, green on PHP 8.4.27, 8.5.13 and 8.6.0 (MongoDB 9.0.9). The 13 new tests (5 unit, 8 integration) fail without the fix; removing the owner condition from `release()` makes 3 fail, removing `ReleasableReceiverInterface` from `MongoDbReceiver` makes 1 fail. Tests that depend on message order send at distinct `availableAt` values (`MockClock`). php-cs-fixer clean, PHPStan (static-analysis workflow method): 85 file errors before and after, none new, none in the MongoDB bridge.
- **Review (Codex, 2026-12-15) and round 2:** a stale release on the same connection (release, get again, release with the first envelope) frees the second delivery: confirmed with `scripts/stale-release.php` on MongoDB, and the Doctrine transport does the same (`scripts/stale-release-doctrine.php`, SQLite). The `Worker` never does this; kept as open point 2 in `PR.md` with an offer of a per-delivery token in `MongoDbReceivedStamp`. Late `ack()`/`reject()` deleting another worker's claim is pre-existing and named in one sentence as a separate issue. No release contains `ReleasableReceiverInterface` yet. Not run: 8.2 (the bridge was added in 8.2), other MongoDB versions, replica sets.
- **PHP 8.6 note:** the `php:8.6-cli` image has no `pecl` and no `mbstring`; ext-mongodb 2.5.10 was built from its PECL tarball and `mbstring` added with `docker-php-ext-install`.
- **Related:** `symfony/symfony#68358` (the interface, Doctrine), `symfony/symfony#68307` (closed); the Redis and SQS follow-ups are prepared separately.
- **Pull requests and issues:** none found (checked 2026-12-15, `gh search prs`/`gh search issues` on symfony/symfony: `ReleasableReceiverInterface`, `mongodb messenger release`, `MongoDb messenger fetch-size`, `MongoDb messenger redeliver`, `MongoDB messenger`; open pull requests with `MongoDb` in the title: only `symfony/symfony#67403` (HttpFoundation/Lock)). No commit touches the MongoDB bridge or `Worker.php` after `4eed4982205` (origin/8.3 tip on 2026-12-15).
- **Form and branch:** a feature pull request for `8.3`, like `symfony/symfony#68358`.
- **Fix pull request:** filed as `symfony/symfony#69520` on 2026-12-15 from `haraldpdl:messenger-release-fetched-mongodb` against `8.3` (2 signed commits, `e2c7651b6a6` and `23f9d936c20`, on `8.3` `4eed4982205`; GitHub shows them as verified). `fix.patch` is the combined diff of the pull request and `PR.md` its description, both as filed. The open points for the maintainers are in `PR.md`.
- **Decision:** filed as `symfony/symfony#69520` (2026-12-15, owner's OK); waiting for review. Once a release carries it, record that release here.
- **Status:** merged into `8.3` on 2026-12-22 as `08d14437a05` (read on GitHub on 2026-12-24), after the lines above were written. Before the merge the two commits became one, `2b6beb801b1`: 10 new tests instead of 13, a shorter docblock for `Connection::release()`, and `symfony/event-dispatcher` `^8.2` instead of `^7.4|^8.0` as development requirement; the update that releases a message is the same. `fix.patch` keeps the diff as filed, and `PR.md` the first description, which was replaced with a shorter one without the open points 22 minutes after filing. No release carries the fix yet (the newest is v8.2.2), and `reproduce.php` was not run again on the merged version. Next step: record the first release that carries it.

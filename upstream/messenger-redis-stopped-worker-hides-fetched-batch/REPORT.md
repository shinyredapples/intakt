# [Messenger][Redis] A worker that stops in the middle of a batch fetched with `--fetch-size` hides the rest of it until `redeliver_timeout`

Follow-up to `upstream/messenger-concurrency-limit-hides-fetched-message/` (Doctrine, `symfony/symfony#68358`). In its review, the maintainer asked for follow-ups for the other transports that fetch batches; this folder covers Redis. Tested on: `symfony/symfony` `8.3` at `4eed4982205` (contains the `symfony/symfony#68358` merge `e3ae70ab8a5`), Redis 7.4.12, Valkey 8.1.13, PHP 8.5.13 and 8.4.27 (phpredis 6.3.0) and 8.6.0 (phpredis development branch `4b2f460a819`, 6.3.0 does not compile on 8.6).

## What happens

With a fetch size above 1, `Connection::get()` reads a batch with one `XREADGROUP`, and every entry of the batch enters the consumer's pending list. The worker handles the first message, reaches `--limit=1` and stops. The second entry stays in that consumer's pending list. Another consumer claims it only once it has been idle for `redeliver_timeout` (3600 s by default). A consumer with the same name reads it at once.

`reproduce.php` sends two messages and runs a real `Worker` with `fetch_size` 2 and `StopWorkerOnMessageLimitListener(1)`. Then another consumer asks for the next message. On 8.3 (`4eed4982205`), it prints:

```
The stopped worker handled: 1
Another consumer got nothing within 2 s: message 2 stays in the pending list of worker-a until redeliver_timeout (3600 s).
REPRODUCTION FAILS
```

The longer runs (same setup, other consumer polling every 250 ms):

- fetch size 1: message 2 at 0.0 s.
- fetch size 2: nothing within 30 s.
- fetch size 2 with `redeliver_timeout=20`: message 2 at 20.6 s.
- fetch size 3: nothing within 15 s.
- fetch size 2, same consumer name: 0.0 s.

The 2026-11-20 runs found the same on 8.1 and v8.2.0-BETA2.

## Expected

A message the worker fetched but never started is available to the other workers once the worker stopped, as `symfony/symfony#68358` does for Doctrine.

## Effect in Intakt

None: Intakt uses the Doctrine transport. Nothing in Intakt changes for this report.

## Upstream status

- **Checked:** 2026-12-15: `reproduce.php` on `symfony/symfony` `8.3` (`4eed4982205`, after the `symfony/symfony#68358` merge `e3ae70ab8a5`), Redis 7.4.12, PHP 8.5.13: the output above, exit code 1; with the prepared fix: `REPRODUCTION PASSES`, exit code 0. The longer runs, the bridge suite (239 tests before, 260 after, PHP 8.5.13 and 8.4.27), php-cs-fixer, PHPStan, the mutations, the probes and the Valkey run gave the same results as on 2026-12-13. After the Codex review fixes (2026-12-15): 239 tests on `8.3`, 265 with the branch, green on PHP 8.4.27, 8.5.13 and 8.6.0; php-cs-fixer clean, PHPStan diff "No new PHPStan errors"; 8 mutations each caught; the ten Redis integration tests also pass on Valkey 8.1.13. After the second Codex review (2026-12-15): on Redis 6.2.8 with `lua-replicate-commands no`, `keepalive()` and `release()` both threw `Write commands not allowed after non deterministic commands` (the 6.2 default `yes` and Redis 7.4.12 worked); the script now starts with `redis.replicate_commands()`, which fixes it (a replica of that server shows the same pending entries), and a new integration test (skipped on Redis 7+, which removed the option) covers it. The upstream integration CI job runs Redis 6.2.8. The test helper now sets the consumer name, `redeliver_timeout` and `claim_interval` itself and derives names from the DSN consumer (with `.../messages/symfony/other-consumer?claim_interval=5000`: 5 failures before, none after), and the idle assertions use 3600000 ms instead of about 1.8e12. 267 tests green on PHP 8.4.27, 8.5.13 and 8.6.0 with Redis 7.4.12, and on PHP 8.5.13 and 8.6.0 with Redis 6.2.8; without `Transport/` 16 of 17 new tests fail on 6.2.8 (15 on 7.4.12); php-cs-fixer clean, PHPStan diff "No new PHPStan errors"; `RedisExtIntegrationTest` green on Redis 6.2.24 and Valkey 8.1.13; the `+@all -@scripting +eval` ACL user still works on 7.4.12 and 6.2.8. No release contains `ReleasableReceiverInterface` yet: `symfony/symfony#68358` is merged into `8.3`, which is not released. The reproduction on v8.2.0-BETA2 and 8.1 is from 2026-11-20 and was not rerun. After the third Codex review (2026-12-15): the verbatim replication test now asserts that `CONFIG SET` and its restore (in `finally`) succeed, and is skipped when the server denies `CONFIG GET` or `CONFIG SET` (both measured with ACL users on Redis 6.2.8); without `redis.replicate_commands()` it still fails on 6.2.8 and the option is restored. The helper also resets `redeliver_timeout` and `claim_interval` of the test's own connection (with `?redeliver_timeout=0`: `testAReleasedMessageWaitsBehindAnOlderMessageThatIsStillHandled` failed before, passes now; the existing `testConnectionBelowRedeliverTimeout` fails with that DSN either way). Measured for the PR text: with `?claim_interval=0`, a running connection whose pending cursor is exhausted got nothing in five `get()` calls after a release by another connection with the same consumer name; a fresh one got the entry at once. 267 tests green on PHP 8.5.13 and 8.6.0 (phpredis `4b2f460a819`) with Redis 7.4.12 and 6.2.8, and on PHP 8.4.27 with 7.4.12; php-cs-fixer clean, PHPStan diff "No new PHPStan errors".
- **Related:** `symfony/symfony#68358` (the interface, Doctrine), `symfony/symfony#68307` (closed), `symfony/symfony#68020` (Redis losing pending messages after a failed read), `symfony/symfony#68017` (Redis keepalive check), `symfony/symfony#63643` (Redis duplicate pending messages with batch handlers).
- **Pull requests and commits:** none found that release fetched Redis messages (checked 2026-12-13, `gh search prs` and `gh search issues` on symfony/symfony with these terms: `ReleasableReceiverInterface`, `redis messenger release fetched`, `redis fetch-size pending`, `redis messenger keepalive xclaim`, `redis messenger claim pending consumer`, `redis messenger redeliver_timeout`, `redis pending messages`, `redis keepalive`; open pull requests with `Redis` in the title: only `symfony/symfony#67358` (Cache)). Commits on the Redis bridge between the `symfony/symfony#68358` base `ca8f815b282` and `8.3` `53336f9d72d`: `bb6a5ce2611`, `88b3ed25156`, `2337bbcdf94`, `01071d18015` and their merges (DSN checks, serializer option). None of them touches the pending-list handling. No commit touches the Redis bridge between `53336f9d72d` and `4eed4982205` (checked 2026-12-15).
- **Form and branch:** a feature pull request for `8.3`, like `symfony/symfony#68358` itself. Source: the symfony/symfony pull request template (features target the feature branch, changelog entry in the bridge) and the maintainer's request for follow-ups on `symfony/symfony#68358`.
- **Fix pull request:** filed as `symfony/symfony#69519` on 2026-12-15 from `haraldpdl:messenger-release-fetched-redis` against `8.3` (9 signed commits, `ab2cad50804` to `fee32688fb6`, on `8.3` `4eed4982205`; GitHub shows them as verified). `fix.patch` is the combined diff of the pull request and `PR.md` its description, both as filed. The open points for the maintainers are in `PR.md`.
- **Merge note:** the commits sit on the `8.3` tip `4eed4982205`, so they have no conflicts. The first commit's Redis bridge files are identical to the 2026-12-13 variant `457bb43af5d`.
- **Decision:** filed as `symfony/symfony#69519` (2026-12-15, owner's OK); waiting for review. Once a release carries it, record that release here.
- **Status:** merged into `8.3` on 2026-12-22 as `9111eddc619` (read on GitHub on 2026-12-24), after the lines above were written. Before the merge a Symfony maintainer replaced the 9 commits with a single one, `e90b0e08001`: 251 additions and 25 deletions, where the filed diff has 399 and 25. The code in `Transport/` is the filed one with shorter comments. The changes are in the tests (10 new test methods instead of 17; the one for `lua-replicate-commands no` is gone, the `redis.replicate_commands()` call stays), in the wording of `UPGRADE-8.3.md`, in the changelog (without the `EVAL` line) and in one development requirement (`symfony/event-dispatcher` `^8.2` instead of `^7.4|^8.0`). `fix.patch` and `PR.md` keep the filed state; GitHub shows a shorter description. No release carries the fix yet (the newest is v8.2.2, and there is no 8.3 tag), and `reproduce.php` was not run on the merged version. Next step: record the first release that carries it.

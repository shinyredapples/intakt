# [Messenger][AmpSql] A worker that stops in the middle of a batch fetched with `--fetch-size` hides the rest of it until `redeliver_timeout`

Follow-up to `upstream/messenger-concurrency-limit-hides-fetched-message/` (Doctrine, `symfony/symfony#68358`, merged into 8.3 on 2026-12-14 as `e3ae70ab8a5`). There the maintainer asked for follow-ups for the other transports that fetch batches (Redis, SQS, MongoDB, AmpSql); this folder covers AmpSql. Tested on: `symfony/symfony` `8.3` at `4eed4982205`, PostgreSQL 16.16 and MySQL 8.4.13 (the images of the integration-tests workflow), SQLite 3.46.1, PHP 8.4.27, 8.5.13 and 8.6.0, amphp/postgres 2.x-dev, amphp/mysql 3.x-dev.

## What happens

`Connection::get()` selects up to `fetch_size` rows and sets `delivered_at` on all of them in one transaction. The worker handles the first message, reaches `--limit=1` and stops. The other rows stay hidden from every consumer until `redeliver_timeout` (3600 s by default).

`reproduce.php` sends two messages and runs a real `Worker` with `fetch_size` 2 and `StopWorkerOnMessageLimitListener(1)`. Then another consumer asks for the next message. On 8.3 it prints (PostgreSQL and MySQL, PHP 8.5.13):

```
The stopped worker handled: 1
Another consumer got nothing within 2 s: message 2 stays hidden until redeliver_timeout (3600 s).
REPRODUCTION FAILS
```

The longer runs (3 messages, other consumer polling every 250 ms, PostgreSQL and MySQL, PHP 8.5.13 and 8.6.0):

- fetch size 1: messages 2 and 3 at once.
- fetch size 2: message 3 at once, message 2 not within 30 s.
- fetch size 3: messages 2 and 3 not within 30 s.
- fetch size 2 with `redeliver_timeout=10`: message 2 after 10.1 s (10.2 s on PostgreSQL with PHP 8.6).

## Expected

A message the worker fetched but never started is available to the other workers once the worker stopped, as `symfony/symfony#68358` does for Doctrine.

## Effect in Intakt

None: Intakt uses the Doctrine transport. Nothing in Intakt changes for this report.

## Upstream status

- **Checked:** 2026-12-15: `reproduce.php` on `symfony/symfony` `8.3` (`4eed4982205`), PostgreSQL 16.16 and MySQL 8.4.13, PHP 8.5.13: the output above, exit code 1; with the prepared fix: `REPRODUCTION PASSES`, exit code 0. The longer runs above also on PHP 8.6.0. No release has `ReleasableReceiverInterface` yet: it comes with 8.3.
- **Related:** `symfony/symfony#68358` (the interface, Doctrine), `symfony/symfony#68307` (closed). Sibling follow-ups: Redis `symfony/symfony#69519`, MongoDB `symfony/symfony#69520`; SQS is still being prepared.
- **Pull requests and issues:** none found that release fetched AmpSql messages (checked 2026-12-15, `gh search prs` and `gh search issues` on symfony/symfony: `AmpSql release`, `AmpSql fetch-size`, `AmpSql keepalive`, `ReleasableReceiverInterface`, `amp-sql messenger`; open pull requests with AmpSql, AMPHP SQL or amphp in the title: only `symfony/symfony#68410`, an execution-strategy change that does not touch the bridge). Last commits on the bridge in 8.3: `f5565ee31f7`, `334ef893c11`; neither touches the claim.
- **Form and branch:** a feature pull request for `8.3`, like `symfony/symfony#68358`. Source: the symfony/symfony pull request template (features target the feature branch, changelog entry in the bridge) and the maintainer's request for follow-ups on `symfony/symfony#68358`.
- **Fix pull request:** filed as `symfony/symfony#69521` on 2026-12-15 from `haraldpdl:messenger-release-fetched-ampsql` against `8.3` (2 signed commits, `deab7dfe583` and `edfe52d7f56`, on `8.3` `4eed4982205`; GitHub shows them as verified). `fix.patch` is the combined diff of the pull request and `PR.md` its description, both as filed. The open points for the maintainers are in `PR.md`.
- **Decision:** filed as `symfony/symfony#69521` (2026-12-15, owner's OK); waiting for review. Once a release carries it, record that release here.
- **Status:** merged into `8.3` on 2026-12-22 as `34177988e5e` (read on GitHub on 2026-12-24), after the lines above were written. Before the merge the two commits became one, `85f9e27fafd`, with changes in `Connection.php`, the tests and one development requirement; `fix.patch` keeps the diff as filed. The `Fix pull request` line above says `PR.md` holds the description as filed and the open points for the maintainers: it holds the text GitHub showed on 2026-12-24, probably edited after filing, and no open points. `reproduce.php` was changed after the measurements above: without an argument it loads Intakt's autoloader, and it passes only if the stopped worker handled message 1 alone. No release carries the fix yet (the newest is v8.2.2), and `reproduce.php` was not run again on the merged version. Next step: record the first release that carries it.

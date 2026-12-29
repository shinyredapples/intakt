Filed as `symfony/symfony#69519` on 2026-12-15 against `8.3`. The title, the commit messages and the description below are the filed ones, unchanged, read from GitHub on 2026-12-24. `fix.patch` is the combined diff of the 9 filed commits (`ab2cad50804` to `fee32688fb6`, on `8.3` `4eed4982205`), with a mail header added on top.

GitHub now shows a later state. The author replaced the description with a shorter one 27 minutes after filing (the text below is the first revision in its edit history), and a Symfony maintainer replaced the 9 commits with a single one on 2026-12-22.

Commits (subjects only, none has a body):

```
[Messenger] Release the fetched messages a stopped worker did not start handling in the Redis transport
[Messenger] Throw when the keepalive script of the Redis transport fails
[Messenger] Test that a released Redis message waits behind an older message that is still handled
[Messenger] Cover keepalive before release, the released Redis entries of a stopped worker, the receiver interface and DSN consumer names in tests
[Messenger] Document that the Redis transport needs EVAL for keepalive() and release()
[Messenger] Connect to Redis inside the try block of the Redis claim script call
[Messenger] Replicate the effects of the Redis claim script, for Redis 6.2 with lua-replicate-commands disabled
[Messenger] Keep the Redis release tests independent of the consumer name and query options of the DSN, and of the platform's integer size
[Messenger] Skip the verbatim replication test of Redis when CONFIG is denied, check that the option is set and restored, and keep the claim defaults of the test connection
```

Title: `[Messenger] Release the fetched messages a stopped worker did not start handling in the Redis transport`

| Q             | A
| ------------- | ---
| Branch?       | 8.3
| Bug fix?      | no
| New feature?  | yes
| Deprecations? | no
| Issues        | -
| License       | MIT

Follows #68358, as suggested there.

### The problem

With a fetch size above 1, the Redis transport reads up to that many new entries with one `XREADGROUP ... >` (the consumer's own pending entries are read one at a time before). They all enter the consumer's pending list. When the worker stops before it starts the rest (`--limit`, `--memory-limit`, a signal...), they stay in that pending list. Another consumer claims them only once they have been idle for `redeliver_timeout` (3600 s by default).

Measured on 8.3 (`4eed4982205`), Redis 7.4.12, PHP 8.5.13, phpredis 6.3.0. A real `Worker` runs with `StopWorkerOnMessageLimitListener(1)` and `fetch_size` N, which is what `--limit=1 --fetch-size=N` gives it. Two messages are sent, then a second consumer with another consumer name calls `get()` every 250 ms:

| fetch size | second consumer | before | with this PR |
| --- | --- | --- | --- |
| 1 | other name | message 2 at 0.0 s | at 0.0 s |
| 2 | other name | nothing within 30 s | at 0.0 s |
| 2 | other name, `redeliver_timeout=20`, `claim_interval=500` | at 20.6 s | at 0.0 s |
| 3 | other name | nothing within 15 s | at 0.0 s |
| 2 | same name | at 0.0 s (reads its own pending list) | at 0.0 s |

### The change

`RedisReceiver` and `RedisTransport` implement `ReleasableReceiverInterface`. Redis cannot put a pending entry back into the "never delivered" state, so `Connection::release()` runs a script that, when this consumer still holds the entry, claims it again for itself with `TIME 0 JUSTID`. To the other consumers it then looks idle since the Unix epoch: its idle time is the current Unix time in milliseconds (about 1.8e12 today), longer than any realistic `redeliver_timeout`:

```lua
redis.replicate_commands()
if redis.call('XPENDING', KEYS[1], ARGV[1], ARGV[3], ARGV[3], 1, ARGV[2])[1] then
    return redis.call('XCLAIM', KEYS[1], ARGV[1], ARGV[2], 0, ARGV[3], unpack(ARGV, 4))
end
return {}
```

- Only entries that this connection's `get()` returned, and that were not acknowledged, rejected or released since, are released.
- The ownership check and the claim run in one script, so an entry that another consumer claimed in the meantime stays with that consumer.
- The released entry becomes eligible for claiming, subject to the existing scan order, interval and timeout: another consumer claims it when it looks for abandoned entries and the entry is the oldest pending entry of the group. Measured, two more consumers that call `get()` after the release: one gets it and the other gets nothing. Behind an older entry that a live consumer still handles, it waits until that entry is acknowledged (a test covers this, see the open points).
- The connection that released the entry reads it again from its own pending list. That read resets the idle time, so the entry is protected again as any delivered entry: until its next `redeliver_timeout`, unless a keepalive renews it.
- `keepalive()` now uses the same script with `JUSTID` only. Before, a late keepalive took the message back from a consumer that had claimed it after `redeliver_timeout`; measured on the same setup: `XPENDING` showed `c` as the owner, then `a` after `a`'s `keepalive()`. A release after that would hand the message to a third consumer while `c` handles it. With this PR, `c` stays the owner after both calls.
- The script starts with `redis.replicate_commands()`. Redis 6.2 with `lua-replicate-commands no` replicates a script verbatim, and refuses a write after a nondeterministic command such as `XPENDING`. Measured on 6.2.8 without the call: `keepalive()` and `release()` both throw `Write commands not allowed after non deterministic commands`. With the call, both work there, and a replica of that server lists the same pending entries and owners as the primary. The 6.2 default (`yes`, measured on 6.2.8 and 6.2.24) worked without the call. Redis 7.4.12 accepts the option at startup but does not list it in `CONFIG GET` and refuses it in `CONFIG SET`; there, and on Valkey 8.1.13, the script works with the call. The integration CI job runs Redis 6.2.8 in its own service container, so a new test switches the option off with `CONFIG SET` for its duration. It asserts that both the change and the restore (in `finally`) succeed, and is skipped when the server does not have the option or denies `CONFIG GET` or `CONFIG SET` (measured with ACL users on 6.2.8). No other test in the repository changes a Redis server setting: is that acceptable here, or would you rather have a unit test that the script starts with `redis.replicate_commands()`?
- Re-adding the entry to the stream would make it available right away, but every other consumer group reading that stream would receive it a second time. So this PR does not do that.
- `keepalive()` and `release()` throw a `TransportException` when the script fails in Redis (`eval()` returns `false`, for example `WRONGTYPE`), and when phpredis throws. An empty result (another consumer holds the entry) is not an error.
- The bridge now requires `symfony/messenger: ^8.3`, and `symfony/event-dispatcher: ^7.4|^8.0` (the constraint of the Doctrine and AMQP bridges) as a dev dependency for a test that runs a real `Worker`.

### What users notice

- The messages a worker fetched and did not start become eligible for claiming by the other consumers right away, instead of after `redeliver_timeout` (subject to the scan order and `claim_interval`, see the open points).
- Until a consumer claims a released entry, `XPENDING` lists it under the stopped consumer with an idle time of about the current Unix time in milliseconds (about 1.8e12). Monitoring that alerts on idle pending entries would see it.
- `keepalive()` sends `EVAL` instead of `XCLAIM`. A Redis ACL user needs the `@scripting` category or at least `+eval` (measured on Redis 7.4.12 and 6.2.8: `+@all -@scripting +eval` works). `UPGRADE-8.3.md` and the bridge changelog say so.

### Tests

17 new tests. Six are unit tests: four in `ConnectionTest` (the release script call, a Redis exception, a script error in `release()` and in `keepalive()`), and `testRelease()` in `RedisReceiverTest` and in `RedisTransportTest`. Eleven run in `RedisExtIntegrationTest` against a real Redis:

- another consumer claims a released message
- a released message is delivered once
- the releasing consumer reads it again
- a release, or a late keepalive, leaves another consumer's claim alone
- a release ignores messages this connection did not deliver
- a keepalive still renews the consumer's own message
- a message that was kept alive is released to another consumer
- a released message waits behind an older message that another consumer still handles, and is claimed once that one is acknowledged
- a real `Worker` with `fetch_size` 3 stops after one message: the two other entries stay pending with an idle time above the default `redeliver_timeout`, and other consumers receive them
- keepalive and release work when Redis replicates scripts verbatim (`lua-replicate-commands no`; skipped on Redis 7+)

Changed existing tests: four keepalive tests in `ConnectionTest` (three now expect `eval` instead of `xclaim`, `testKeepaliveWithTooSmallTtl` expects no `eval`), `testRedisClusterExceptionsAreWrapped` stubs `eval` too, and `testItIsATransport` asserts `ReleasableReceiverInterface`. The other consumers of the integration tests are named after the consumer of `MESSENGER_REDIS_DSN` with a suffix, so their names cannot collide with it, and the helper sets their consumer name, `redeliver_timeout` and `claim_interval` itself, because the path and query of the DSN win over the options. It also sets `redeliver_timeout` and `claim_interval` of the test's own connection back to their defaults. Measured with `MESSENGER_REDIS_DSN=redis://localhost:6379/messages/symfony/other-consumer?claim_interval=5000`: five of the new integration tests failed with the previous helper, none with this one. With `?redeliver_timeout=0`, `testAReleasedMessageWaitsBehindAnOlderMessageThatIsStillHandled` failed until the helper reset the test's own connection; the existing `testConnectionBelowRedeliverTimeout` fails with that DSN either way.

Without the changes in `Transport/`, 16 of the 17 new tests fail on Redis 6.2.8 (15 on 7.4.12, where the verbatim replication test is skipped), and so do 4 of the changed ones. The new test that passes checks that a keepalive still renews the consumer's own message, which must keep working. I also removed each guard in turn (ownership check, connection check, `TIME 0`, cursor reset, the in-flight removal, the keepalive script, the `false` check, the release claim, and now `redis.replicate_commands()` on Redis 6.2.8), and each removal made at least one test fail.

The bridge suite passes with Redis 7.4.12 on PHP 8.4.27 and 8.5.13 (phpredis 6.3.0) and on PHP 8.6.0 (phpredis 6.3.0 does not compile there, so its development branch at `4b2f460a819`), and with Redis 6.2.8, the image of the integration CI job, on PHP 8.5.13 and 8.6.0. On 8.3 it runs 239 tests on each; with this PR it runs 267, because the integration tests also run (skipped here) in `RelayExtIntegrationTest`. `RedisExtIntegrationTest` also passes on Redis 6.2.24 and Valkey 8.1.13. Sentinel, Cluster and Relay were not run: their tests are skipped locally. php-cs-fixer reports nothing, and the diff script of the PHPStan job reports no new errors on `src/Symfony/Component/Messenger`.

### Open points

- **Delay until another consumer takes a released entry.** A consumer looks for abandoned entries only once its pending cursor is exhausted (it has read its own pending entries to the end), and after a look that found nothing to claim, it waits `claim_interval` (60 s by default) before the next one. It also looks only at the oldest pending entry of the group. Measured: a fresh consumer got the released entry at once, and one that had polled just before got it 5.1 s later with `claim_interval=5000`. Released entries behind an older entry that a live consumer is still handling were not claimed within 30 s; `testAReleasedMessageWaitsBehindAnOlderMessageThatIsStillHandled` shows that they wait until that entry is acknowledged. The same holds for the rest of a batch when the first message of it is still handled elsewhere. Using `XAUTOCLAIM` or `XPENDING ... IDLE` (Redis 6.2+) in `claimOldPendingMessages()` would remove the second limit, also for entries abandoned by a crash. Should that be a separate pull request?
- **The `keepalive()` guard.** Since 7.3 (769b854c4bf), `keepalive()` has sent the same unconditional `XCLAIM`; I measured the late keepalive on 8.3 only. I kept the guard here because the release depends on it, as #68358 did for Doctrine. Should it go to 7.4 as a bug fix instead?
- **`EVAL` permission.** In 8.3 the transport sends `EVAL` only in `handleDelayedMessages()`. I measured a Redis user whose ACL denies `@scripting`. On 8.3 without this PR, `get()`, `keepalive()` and `ack()` work. With this PR, `keepalive()` throws `NOPERM User noscript has no permissions to run the 'eval' command`; the worker logs the failed keepalive and goes on, so the message can be claimed by another consumer after `redeliver_timeout`. `release()` runs the same script; when a release fails, the worker logs a warning and does not try the remaining envelopes of that transport, which stay pending until `redeliver_timeout`. `UPGRADE-8.3.md` and the changelog now document it. A fallback to a plain `XCLAIM` would bring back the late-keepalive race above, so I did not add one. Is the documented requirement acceptable for 8.3?
- **A keepalive or release of an earlier delivery.** The connection tracks deliveries by entry ID. Through the receiver API, measured: `get()`, `release()`, then `keepalive()` of the same envelope renews the released entry (idle 0 ms), so it is hidden again until `redeliver_timeout`. `get()`, `release()`, `get()` (the same entry again), then `release()` of the first envelope releases the second delivery, and another consumer gets it while this connection handles the second delivery. The `Worker` does neither: it drops the keepalive of a message before releasing it, and releases each fetched envelope at most once, when it stops. After the first failed release of a transport it does not try the rest of that transport's envelopes; those stay pending until `redeliver_timeout`, as before this PR. Telling deliveries apart would need a delivery marker in `RedisReceivedStamp`; should this PR do that, or is it fine as it is?
- **Shared consumer names.** The ownership check compares consumer names, so a release cannot tell workers that share the default `consumer` name apart. A fresh connection with that name reads a stopped worker's entries from its own pending list at once (last row of the table above). A running connection whose pending cursor is exhausted does not: it reads only new entries, and skips the oldest pending entry of the group when its own consumer name owns it. Measured with `?claim_interval=0`: after a release by another connection with the same name, a running connection got nothing in five `get()` calls over one second, and a fresh one got the entry at once.

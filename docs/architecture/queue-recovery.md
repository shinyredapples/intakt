# Queue recovery

Issue #4956, part 1 of 3 of #4913 (from #4778). This part records which consumer holds each message of the `async` queue. Giving back the messages of consumers that are gone (part 2) and running that recovery at startup before the consumers start (part 3) are not built yet. Until they are, a message whose consumer was killed is handed out again only after the transport's `redeliver_timeout` (5400 seconds, `config/packages/messenger.yaml`).

## Why startup recovery

A restart, an update or a host reboot must not stall reviews for 90 minutes. Two designs were open: give back the messages of earlier consumers at startup, or have each consumer give back its message on SIGTERM. Startup recovery was chosen because it also covers a hard kill and a host reboot, where no SIGTERM handler runs. It needs to tell a live delivery from an abandoned one, and that is what this part records.

## Ownership of a delivery

`Core/Platform/Infrastructure/TrackedAsyncReceiver` is the receiver every `messenger:consume async` takes its messages from. `RegisterTrackedAsyncReceiverPass` (registered in `Kernel::addApplicationPasses()`, after `MessengerPass`) replaces the `async` transport with it in `messenger.receiver_locator`. The transport service `messenger.transport.async` itself is unchanged: senders still use it, and it keeps its `messenger.receiver` tag, because Doctrine's schema listener finds the queue table through that tag. The pass stops the container build when the locator holds no `async` transport.

- **Fetch:** `get()` takes the fetch claim shared (`AsyncDeliveryLocks::claimForFetch()`), calls the transport's `get()` with the worker's fetch size, takes the delivery lock of every row it returned, and only then releases the claim and hands the envelopes out. Each envelope carries its lock as the stamp `HeldDelivery`, which is a `NonSendableStampInterface`, so a retried message is sent without it.
- **A row another consumer still holds:** when a handler runs past `redeliver_timeout` without keepalive, Doctrine hands its row to a second consumer. `hold()` then throws `DeliveryLockFailed` with `liveElsewhere` set, and `get()` skips that row, leaves its lock alone and carries on with the rest of the fetch, so the second consumer keeps running and fresh work in the same fetch is delivered. The skipped row's `delivered_at` has already moved forward, so it waits another timeout.
- **A row settled during the fetch:** the claim does not exclude `ack()` or `reject()`, so the consumer that held a row can settle it while a second fetch decodes it, and its release lets the second lock through. After taking each lock, `get()` asks the transport's `find()` for the row; a row that is gone is skipped and its lock released, so the work does not run twice.
- **A lock that cannot be taken:** any other `DeliveryLockFailed` (the lock directory or file cannot be reached, or the envelope has no numeric transport id) makes `get()` release the locks it already took for that fetch, release the claim and rethrow, so a fetch hands out held deliveries or none. The rows stay delivered and come back after `redeliver_timeout`.
- **Settle:** `ack()` and `reject()` call the transport, then release the lock whatever the transport did.
- **Keepalive:** `keepalive()` calls the transport's keepalive, which moves `delivered_at` forward, then touches the lock file with the time of `ClockInterface`, so the marker is never older than its row. The test environment's `in-memory://` transport has no keepalive; there only the marker is touched.
- **Listing and counts:** `all()`, `find()` and `getMessageCount()` go to the transport unchanged, so `messenger:show` and `messenger:stats` work as before.

## The lock files

`AsyncDeliveryLocks` keeps one file per delivered row, `<id>.lock`, and the claim's lock file in the directory of the parameter `PlatformServices::ASYNC_DELIVERY_LOCKS`: `var/data/locks/async-deliveries`, beside the database on the image's volume. The test environment uses `%kernel.share_dir%/locks/async-deliveries`, so a test never writes into an install's volume. The other locks stay on the application's `FlockStore` in `var/locks`.

- **One directory for every consumer:** recovery relies on every consumer of the queue sharing this directory on one host. Under `var/locks`, a second container on the same volume (an incoming one started before the outgoing one stopped) would see no locks and take live deliveries for abandoned ones. `flock()` locks do not cross hosts, so consumers on another host than the one running recovery are not supported.
- **Delivery lock:** `hold()` opens the file with `fopen()` mode `ce` and takes `flock(LOCK_EX | LOCK_NB)`. Mode `e` sets close-on-exec, so a job the consumer starts through `proc_open()` or Symfony Process does not inherit the lock. A killed consumer's lock ends with its process, even while its job still runs. After locking, `hold()` checks that the open file is still the one under that name, and opens the name again when a release removed it in between.
- **Release:** `HeldDelivery::release()` removes the file while it still holds the lock, then unlocks and closes it, so the directory does not grow with every message.
- **Claim:** a Symfony Lock on a `FlockStore` in the same directory (key `AsyncDeliveryLocks::CLAIM`), taken shared and waited for by every fetch. A recovery that takes it exclusively never runs between Doctrine marking a row delivered and the receiver taking its lock. Its file is opened without close-on-exec, which is safe because no job starts while the claim is held and its release unlocks it explicitly.
- **Probe:** `lockedAt(<id>)` returns null only while another open file holds the delivery's lock. Otherwise it returns the last time a holder touched the file (a killed holder leaves its file behind), or the Unix epoch when there is no file (never held, or released).
- **Fail closed:** every call makes the directory first and throws `DeliveryLockFailed` when the directory cannot be made, written or searched (an unsearchable parent included), or when a lock file exists but cannot be read. An unreachable lock never reads as a delivery nobody holds.

## Tests

- `tests/Core/Platform/AsyncDeliveryRecoveryOnSqliteTest.php` (group `persistence`) runs the receiver on a real Doctrine transport over a SQLite file, with a new receiver and lock set per step on the same directory, as two containers on one volume would build them.
- It covers the lock held until ack and released on reject, and a second instance that sees a live delivery as held on two probes and fetches nothing.
- It covers the claim refused to a second claimant while a pausing serializer holds the fetch inside the real `get()`, and a live row redelivered after the timeout that is skipped while fresh work in the same fetch is delivered, and a row its first consumer acknowledges inside a second fetch's paused decode, which that fetch does not hand out.
- It covers an unreachable lock during a two-row fetch, and keepalive moving both `delivered_at` and the marker.
- It covers a forced order of a consumer killed and reaped while the job it started still runs. That test fails with mode `c` instead of `ce`.
- `tests/Core/Platform/Infrastructure/AsyncDeliveryLocksTest.php` covers an unsearchable parent (probe and claim), a missing directory made on first use, a second hold refused, a non-numeric id, a probe while another process holds the lock, a holder killed without releasing, a released lock and an unreadable lock file.
- `tests/Core/Platform/Infrastructure/RegisterTrackedAsyncReceiverPassTest.php` covers the container's `async` receiver, the untouched `failed` receiver and a locator without `async`.

# Queue recovery at start

Symfony's Doctrine transport marks a row of `messenger_messages` delivered (`delivered_at`) when a consumer takes it, and deletes it when the consumer acknowledges or rejects it. A consumer that a restart, an update or a host reboot ends in the middle leaves its row delivered, and the `async` transport hands it out again only after `redeliver_timeout` (5400 seconds, see [Review rounds](review-rounds.md)).

Issue #4913 (part 1 of #4778) gives such rows back when the container starts, for every message except `ReviewWithReviewer`.

## Delivery locks

A delivery timestamp cannot tell a dead consumer from a slow one, so each consumer holds a file lock for each delivery it works on. A file lock dies with its process, also on SIGKILL or a reboot, so a free lock means no living consumer. The lock files are opened close-on-exec (`fopen()` mode `ce`), so a job or other program a consumer starts does not inherit the lock and keep a killed consumer's delivery looking alive while it runs.

- `Core/Platform/Infrastructure/TrackAsyncReceiverPass` (a compiler pass after `MessengerPass`) points the `async` entries of `messenger.receiver_locator`, which `messenger:consume`, `messenger:setup-transports` and `messenger:stats` read, at `intakt.async_receiver`. Sending, the failure transport and `messenger.transport.async` itself are unchanged.
- That service is `TrackedAsyncReceiver::around()`: on a `DoctrineTransport` it wraps the transport, on any other (the tests' `in-memory://`) it returns the transport as it is.
- `TrackedAsyncReceiver::get()` takes the claim (below), lets Doctrine deliver, holds `var/data/locks/async-deliveries/<row id>-<random>.lock` for each envelope (`AsyncDeliveryLocks::hold()`, a file of its own for each hold, so a row Doctrine hands out again after `redeliver_timeout` is held by both consumers and stays live until the last one ends) and only then releases the claim. The held lock rides on the envelope as the `HeldDelivery` stamp, a `NonSendableStampInterface`, so a retried or failed envelope is sent back without it.
- A delivery whose lock cannot be taken never reaches the worker: `hold()` throws for an id that is not digits (`UnexpectedValueException`) and for a lock file that cannot be opened or locked (`IOException`), and `get()` then releases the fetch's locks it holds and throws. The consumer stops; the rows stay delivered without a lock file and wait out `redeliver_timeout` ([below](#what-still-waits)). Only another process holding a lock file counts as a live consumer; any other `flock()` failure throws.
- `keepalive()` lets Doctrine move `delivered_at` forward and then touches the envelope's lock file (`HeldDelivery::touch()`), so the file stays at least as new as the row's delivery ([below](#the-recovery)).
- `ack()` and `reject()` end the delivery in Doctrine first and then release the lock, which removes the file before it unlocks it. Doctrine has deleted the row by then. When the acknowledgement or rejection fails, the lock is released and its file removed all the same, so the row stays without a lock file.
- The claim is the Symfony Lock `intakt-async-claim` on a `FlockStore` in the delivery directory itself, not on the install's store in `var/locks`. Without it, recovery could read a row Doctrine has just marked delivered before its consumer holds the row's lock, and give a live delivery back. A consumer or a recovery waits at most 30 seconds for it and then fails with a `LockConflictedException`, because a holder keeps it only for one fetch or one recovery pass.

Symfony's `FlockStore` keeps every file it makes, one per queued message here, so the delivery files are made and removed by `AsyncDeliveryLocks` itself; recovery lists only names of the form `<row id>-<hex>.lock`, so the claim's file beside them is neither a consumer nor removed. The directory is the `intakt.async_delivery_locks` parameter: `var/data/locks/async-deliveries`, on the data volume beside the database the image uses (`var/data/intakt.db`), and in the tests the worker's own cache directory.

Recovery relies on every consumer of the queue sharing that directory on one host. The queue lives on the volume, so a second container on the same volume (an incoming one started before the outgoing one has stopped) sees the outgoing consumers' delivery locks and claim there and leaves their live deliveries alone. File locks do not cross hosts, so consumers of one database on two hosts are not covered.

Recovery makes the directory before it lists the files (with the same `Filesystem::mkdir()` a hold uses), so a first start finds it empty. A directory that cannot be reached (a parent without search permission, where PHP's `is_dir()` is false although a consumer may hold a lock inside) or cannot be read throws an `IOException`, and recovery stops instead of giving a live delivery back.

## The recovery

`php bin/console intakt:messenger:recover` (`Core/Platform/UseCase/RecoverAsyncDeliveries`) calls `AbandonedAsyncDeliveries::giveBack()` and prints `<n> abandoned deliveries given back to the async queue.`

1. It does nothing when the `async` DSN is not `doctrine://`. Otherwise it reads the table, queue name and connection with Symfony's `Connection::buildConfiguration()` from the transport's own DSN and options, which the compiler pass hands over with the transport's serializer.
2. Holding the claim, it reads every row of that queue with `delivered_at` set. Delayed rows (not delivered) and the `failed` queue are never read.
3. It decodes each row with the transport's serializer. A row it cannot decode, and a `ReviewWithReviewer` (the `intakt.async_recovery_skips` parameter), stays delivered.
4. For each other row it tries every lock file of the row (`AsyncDeliveryLocks::holdWhenNoConsumerIsAlive()`). One held lock is a live delivery and the row stays, and so does a row with no lock file at all ([below](#what-still-waits)). When the row has lock files and all are free, it is abandoned: `delivered_at` is set to `NULL` only where it still holds the value read, so the row is handed out at once. `available_at`, the body and its retry stamps stay.
5. Last, it removes the files of locks no process holds.

A lock file carries only the row id, so a free file counts as proof that the row's current delivery was abandoned only when at least one free file of the row was written at or after its `delivered_at`, compared at whole seconds in UTC as Doctrine stores it. Otherwise, and when either time cannot be read, the row is left as a row without a lock file. This keeps a stale file of a killed consumer from giving back the row a consumer without delivery locks took again after `redeliver_timeout`.

A run changes no live delivery, so running it again, also beside working consumers, gives back only rows abandoned since.

## At start

`docker/entrypoint.sh` runs it on every start after the migrations, the container rebuild and the Docker job sweep (when that runs), before any consumer starts, and a failure ends the start ([Container image](container-image.md)). Consumers of the earlier start in this container are gone then. An outgoing container on the same volume may still run, also one of a release without delivery locks; its consumers make no lock files, so recovery leaves their rows alone.

## What still waits

- A row recovery cannot decode (the serializer returns an envelope that carries the decoding failure) waits out `redeliver_timeout` too, because only its message tells whether it may be given back.
- A `ReviewWithReviewer` row waits out `redeliver_timeout`, because its reviewer's hold (`ReviewerLeases`) must end together with it; part 2 of #4778 recovers both.
- A consumer killed while the container keeps running is given back only at the next start; until then its message waits out `redeliver_timeout`.
- A row with no lock file waits out `redeliver_timeout`: one a consumer of a release without delivery locks took (an outgoing container during the first upgrade to this release), one whose fetch failed or whose consumer died before its lock was taken, and one whose acknowledgement or rejection failed. A consumer holding the claim makes its file before recovery reads the row, so a delivery under the locks always has one.
- A row whose free lock files are all older than its `delivered_at` waits out `redeliver_timeout` as well: one a consumer without delivery locks took again after a tracked consumer was killed, and one whose consumer was killed between Doctrine's keepalive and the touch. A clock step can cause the same wait. None of these gives back a live delivery.

Recovery holds the claim for its whole pass, and consumers wait for it at most 30 seconds. At start no consumer runs yet; a manual `intakt:messenger:recover` over a delivered backlog that takes longer makes the running consumers' fetches throw a `LockConflictedException`, which ends those consumers.

## Tests

- `tests/Core/Platform/AsyncDeliveryRecoveryOnSqliteTest.php` (`persistence` group, skipped on the server engines because a forked consumer would share the parent's socket) runs each consumer in a forked process through the container's receiver lookup: a killed consumer's message comes back from Doctrine at once after recovery; a live delivery stays delivered over two runs and is acknowledged afterwards, leaving no delivery lock file.
- The same test: a receiver and a recovery built separately on the same lock directory, as two containers on one volume build them, leave a live delivery alone over two runs and give it back once its consumer ends.
- The same test: a row a consumer without delivery locks took (the raw Doctrine transport, as a release before them reads it) stays delivered over two runs.
- The same test: a row a killed tracked consumer left, set back past the timeout with its lock file and then taken again through the raw Doctrine transport, stays delivered with its `delivered_at` unchanged. A tracked delivery kept alive by `keepalive()` and then left by its consumer is given back.
- The same test: a reviewer delivery and the reviewer rows (with a hold) stay over two runs; delayed and failed rows stay. A row handed out again to a second consumer stays when the first consumer is gone; an undecodable row stays.
- The same test, in forced order: a consumer stopped inside `TrackedAsyncReceiver::get()`, in its serializer's decode (after Doctrine marked the row delivered, before the lock), makes recovery wait for the claim. Recovery's clock marks each wait, and the consumer goes on only after that mark; without the claim in `get()`, the mark never comes.
- `tests/Core/Platform/Infrastructure/AsyncDeliveryLocksTest.php`: each hold has its own lock file, so two consumers can hold a row that was handed out again, and either hold keeps recovery away; recovery takes the row only once every lock file is free. A released hold leaves no file, idle files go and the claim excludes. A hold dropped unreleased while a program it started still runs is free to recovery.
- The same test: an id that is not digits, and a lock file that cannot be made, are refused with an exception.
- The same test: free files all older than the row's `delivered_at` give nothing back, one written in the same second or later does, a held file keeps the row whatever the times, and a `delivered_at` that does not read back as `Y-m-d H:i:s` leaves the row alone. `TrackedAsyncReceiverTest` covers the touch in `keepalive()`.
- The same test: a claim another instance holds on the same directory is waited for 30 seconds and then refused, and its file is neither a consumer nor removed.
- The same test: a lock directory whose path contains brackets still shows a live consumer; an unreadable lock directory, and one behind a parent without search permission, stops recovery; a lock directory that does not exist yet is made empty.
- `AsyncDeliveryLockDirectoryConfigTest`: the install's directory lies under `var/data/`, where the image keeps the database.
- `TrackedAsyncReceiverTest.php`: another transport passes through, each received delivery carries its held lock, a delivery that cannot be locked stops the fetch and frees the locks already taken, and a serialized envelope drops `HeldDelivery`.
- `EntrypointProcessesTest` and `EntrypointSampleSeedTest`: the order at start.

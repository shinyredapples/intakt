Filed as `symfony/symfony#69520` on 2026-12-15 against `8.3`, merged on 2026-12-22. The title, the commit messages and the description below are the filed ones, unchanged, read from GitHub on 2026-12-24. `fix.patch` is the combined diff of the 2 filed commits (`e2c7651b6a6` and `23f9d936c20`, on `8.3` `4eed4982205`), with a mail header added on top.

GitHub now shows a later state. The author replaced the description with a shorter one 22 minutes after filing (the text below is the first revision in its edit history), and a Symfony maintainer replaced the 2 commits with a single one before the merge; `REPORT.md` says where it differs.

Commits:

```
[Messenger] Release the fetched messages a stopped worker did not start handling in the MongoDB transport
```

```
[Messenger] Make the MongoDB release tests independent of the order of equal sort keys

Send the messages at distinct availableAt values with a MockClock, query only
the test queue in the failure test, assert that the receiver implements
ReleasableReceiverInterface and release a message received with
getFromQueues() from another queue.
```

Title: `[Messenger] Release the fetched messages a stopped worker did not start handling in the MongoDB transport`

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

`MongoDbReceiver::get()` claims one document per iteration, but the worker reads the whole batch before it handles the first message, to keep the waiting messages alive (the transport implements `KeepaliveReceiverInterface`). So with `--fetch-size=N` the worker claims up to N documents, one after the other, before it handles the first one. When it stops before it starts the rest, they stay hidden from the other workers until `redeliver_timeout` (3600 s by default).

Measured on 8.3 (`4eed4982205`), MongoDB 9.0.9 (`mongo` image, as in CI), ext-mongodb 2.5.10, mongodb/mongodb 2.5.2, PHP 8.5.13 and 8.6.0 (same results). Three messages are sent. A real `Worker` with `fetch_size` N handles message 1 and stops, then a second transport calls `get()` every 250 ms:

| fetch size | how the worker stops | before | with this PR |
| --- | --- | --- | --- |
| 1 | `StopWorkerOnMessageLimitListener(1)` | messages 2, 3 at 0.0 s | at 0.0 s |
| 2 | `StopWorkerOnMessageLimitListener(1)` | message 3 at 0.0 s, message 2 not within 30 s | 2 and 3 at 0.0 s |
| 2 | same, `redeliver_timeout=20` | message 2 at 20.4 s | at 0.0 s |
| 3 | `StopWorkerOnMessageLimitListener(1)` | nothing within 30 s | at 0.0 s |
| 3 | `StopWorkerOnMemoryLimitListener` | nothing within 20 s | at 0.0 s |
| 3 | `StopWorkerOnFailureLimitListener(1)`, the handler throws | nothing within 20 s | at 0.0 s |
| 3 | SIGTERM to `messenger:consume --fetch-size=3` while it handles message 1 | nothing within 20 s | at 0.0 s |
| 3 | `time_limit` 1 s, each message takes 1.2 s | the worker handles the whole batch first, nothing is left | same |

### The change

`MongoDbReceiver` and `MongoDbTransport` implement `ReleasableReceiverInterface`. `Connection::release()` removes `deliveredTo` and `deliveredAt`, which leaves the document as `send()` created it, only where `deliveredTo` is still this connection's id:

```php
$this->collection->updateOne(
    ['_id' => new ObjectId($id), 'deliveredTo' => $this->uniqueId],
    ['$unset' => ['deliveredTo' => '', 'deliveredAt' => '']],
    $this->getWriteOptions(),
);
```

So a release never undoes a claim of another connection, e.g. after the redeliver timeout, and a second release of the same message after another connection claimed it does nothing. `keepalive()` already has this guard and is unchanged. `availableAt` is unchanged, so `get()` sorts a released message by the same value as before it was claimed.

The `get()` docblock said a batch "is claimed as the worker consumes it, not before"; the worker claims the batch before it handles the first message, so the docblock now only says one request per claimed message.

The bridge requires `symfony/messenger: ^8.3` (for the interface) and gets `symfony/event-dispatcher` as a dev dependency for the tests that run a real `Worker`.

### Tests

13 new tests: 5 unit tests (receiver, transport, connection incl. the exception wrapping) and 8 integration tests against MongoDB. One releases a message received with `getFromQueues()` from another queue. Two run a real `Worker` with `fetch_size` 3: one stops after the first message (2 and 3 are available again); in the other a `WorkerMessageHandledEvent` listener throws for the second message, before it is acknowledged (it stays claimed, the third is available again). The tests that depend on the order of messages send them at distinct `availableAt` values with a `MockClock`.

All 13 fail without the change. Removing the `deliveredTo` condition from `release()` makes 3 of them fail; removing `ReleasableReceiverInterface` from `MongoDbReceiver` makes 1 fail.

Bridge suite with MongoDB 9.0.9: 124 tests before, 137 after, green on PHP 8.4.27, 8.5.13 and 8.6.0 (5 skipped before and after: `ConnectionTest` cases that need a connected driver). php-cs-fixer: no changes. PHPStan as the static-analysis workflow runs it: no new errors.

### Open points

1. Nothing wakes up idle workers: they find the released messages at their next poll (`--sleep`), as they find newly sent ones. In the table the second consumer polls every 250 ms.
2. The owner check is per connection, not per delivery. A connection that releases a message, gets it again and then releases it again with the envelope of the first delivery makes its second delivery available to the other workers: measured, another connection then gets the message. The `Worker` does not do this, it releases each waiting message once, when it stops. The Doctrine transport behaves the same with this sequence (measured on SQLite), as it keeps the `delivered_at` value per message id on the connection. A per-delivery token in `MongoDbReceivedStamp`, checked by `release()`, would close it. Should I add it here or in a separate PR?

Separate and unchanged by this PR: `ack()` and `reject()` delete by `_id` only, so a worker whose claim expired and was taken by another worker still deletes the message.

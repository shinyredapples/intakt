Filed as `symfony/symfony#69521` on 2026-12-15 against `8.3`, merged on 2026-12-22.

- **Description:** the title and text below are the ones GitHub showed on 2026-12-24, unchanged. They were probably edited after filing: they name the tests of the merged version (the real worker on SQLite only), while the filed tests also ran it on MySQL and PostgreSQL. The earlier text was not available to this record, so open points it may have raised are missing here.
- **Patch:** `fix.patch` holds the combined diff of the two filed commits, `deab7dfe583` and `edfe52d7f56`, unchanged. Its mail header was added here: the hash is the second commit's, the date and the subject are the first commit's, and the author is the builder identity (as `upstream/README.md` asks).
- **Merged version:** one commit, `85f9e27fafd`, which differs from the patch; `REPORT.md` says where.

Title: `[Messenger] Release the fetched messages a stopped worker did not start handling in the AmpSql transport`

| Q             | A
| ------------- | ---
| Branch?       | 8.3
| Bug fix?      | no
| New feature?  | yes
| Deprecations? | no
| Issues        | -
| License       | MIT

Follows #68358, as suggested there.

With `--fetch-size=3 --limit=1`, the worker handles one message and stops. The other two stay hidden from every consumer until `redeliver_timeout` expires, one hour by default.

`AmpSqlReceiver` and `AmpSqlTransport` now implement `ReleasableReceiverInterface`, so a stopping worker releases the messages it fetched but did not start handling. This requires `symfony/messenger` 8.3.

As in Doctrine, the connection remembers the `delivered_at` value it wrote for each message `get()` returned. `release()` and `keepalive()` only update the row while it still holds that value, so a late call leaves the claim of a consumer that received the message after the redeliver timeout. A keepalive of a message the connection did not deliver renews it as before. When a fetched row cannot be decoded, its database claim stays in place; the connection just keeps no entry for that batch. The value is kept per message ID: releasing an old envelope after the same connection received the message again releases the new delivery.

AmpSql uses database time: the claiming query reads it with the rows, and the guarded keepalive reads it in a separate query because MySQL has no `UPDATE ... RETURNING`. No schema change is needed.

Tests run a real worker stopping mid-batch on SQLite, and release, a late keepalive and release after redelivery on SQLite, MySQL and PostgreSQL.

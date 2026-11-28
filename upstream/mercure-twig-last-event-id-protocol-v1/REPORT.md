# [Mercure] `mercure()` asks a protocol 1.0 hub for missed updates with query parameters it ignores

Draft, not filed. Versions: `symfony/mercure` v0.10.0, FrankenPHP v1.13.4 (its built-in hub, protocol 1.0), PHP 8.5.12.

## What happens

`MercureExtension::mercure()` writes the `lastEventId` option as `lastEventID=<id>&Last-Event-ID=<id>` whatever protocol the hub speaks, while it already writes the protocol 1.0 `match` parameters for a `ProtocolVersion::V1` hub. A protocol 1.0 hub reads the cursor only from the `Last-Event-ID` header or the `last_event_id` query parameter, so the address replays nothing. `reproduce.php` prints:

```
https://localhost/.well-known/mercure?match=dashboard%2Fhistory&lastEventID=urn%3Auuid%3A1&Last-Event-ID=urn%3Auuid%3A1
the address of a protocol 1.0 hub has no last_event_id
```

Against FrankenPHP's built-in hub with the bolt transport (the repository's `Caddyfile`), two updates published with ids and a subscription with `lastEventID=<first id>` received nothing within 10 seconds; with `last_event_id=<first id>` it received the second update at once (`tests/Core/Dashboard/Infrastructure/HistoryHubTest.php`, run with each name on 2026-11-28).

## Expected

For a `ProtocolVersion::V1` hub, `mercure()` writes `last_event_id=<id>`, as it writes `match` instead of `topic`.

## Effect in Intakt

`templates/dashboard/base.html.twig` writes the History page's stream source itself and appends `last_event_id` to the address `mercure()` returns, instead of passing the `lastEventId` option, so the hub replays the rows published between the page's ledger read and its subscription. `assets/controllers/connection_controller.js` sets the same parameter when it reconnects.

## Upstream status

- **Pinned versions:** still fails (`php bin/console intakt:upstream:run`: `still fails  mercure-twig-last-event-id-protocol-v1`).
- **Development branch, pull requests and issues:** not checked from this build's sandbox; the duplicate check is the owner's before anything is filed.
- **Status:** `draft`, waiting for the owner's duplicate check.

# Notifier

Part 3 of #349 (plan task T67). Owner notices go through the `Plugin/Notifier` contract, pushed only for owner actions, once per item and state, and every attempt is recorded in the ledger. The first implementation is Home Assistant mobile push. Design: [Notices and "Waiting on you"](../design/05-architecture/13-dashboard.md#notices-and-waiting-on-you).

```mermaid
flowchart LR
  ho[HandOverTask] --> n[Notices::send]
  t[intakt:notifier:test] --> n
  n -- not owner --> x[nothing pushed]
  n -- confirmed row for the key --> x
  n -- lock held --> x
  n --> d[Notifier::deliver]
  d -- 2xx --> ok[notice_delivered]
  d -- refused, unreachable, not configured --> f[notice_delivery_failed]
```

## The contract

`Plugin/Notifier/Contract`:

- `NoticeKind`: `owner`, `maintainer` or `info`, set by the caller, never read from the text.
- `Notice`: kind, project, item, state and message. `key()` is `notice-` and a hash of the length-prefixed kind, project, item and state; the message is left out, so new wording is no new notice.
- `Delivery`: the notifier's name and, for a failed push, the reason. `confirmed()` is true when there is no reason.
- `Notifier::deliver(Notice): Delivery`: one transport. It never throws for a failed push; it returns `Delivery::failed()`.
- `Notices::send(Notice): ?Delivery`: what other modules call. It returns null when nothing was pushed.

## Sending once and recording

`Plugin/Notifier/Infrastructure/LedgerNotices` implements `Notices`:

1. A notice that is not `owner` returns null: it is neither pushed nor recorded.
2. It takes the Symfony Lock `notice-lock-<key>` without waiting; a held lock returns null, so two senders never push one notice twice.
3. Under the lock, a `notice_delivered` row about the key returns null: an item notifies once per state.
4. Otherwise it calls `Notifier::deliver()` and appends `notice_delivered` or `notice_delivery_failed` with the key as subject and `project`, `item`, `kind`, `notifier` and, for a failure, `reason`.

A failed push is tried again by the next `send()` of the same notice. A row the ledger refuses is logged as a warning and the delivery is still returned, because the push already happened. There is no retry with back-off, no fallback notifier and no "not delivered" mark on the card yet.

## Home Assistant

`Plugin/HomeAssistantNotifier/Infrastructure/HomeAssistantNotifier` (name `home_assistant`) is the alias of `Notifier`. It reads `HOME_ASSISTANT_URL`, `HOME_ASSISTANT_TOKEN` and `HOME_ASSISTANT_NOTIFY_SERVICE` (all optional, through `default::`) and POSTs `{"title":"Intakt: <project>","message":...}` with the token as bearer to `<url>/api/services/notify/<service>` through Symfony HttpClient, with a 10-second timeout. A base address with a path keeps it before `/api`.

A failed delivery, never an exception, comes from:

- an empty setting: `Home Assistant is not configured: <variable> is empty.`;
- an address that is not `http` or `https` with a host, or has a query or fragment;
- a service name that is not lowercase letters, digits and underscores (it becomes a path segment);
- a transport error: `Home Assistant was not reached: ...`;
- a status outside 2xx: `Home Assistant answered HTTP <status>.` (the body is not read).

## Callers

- `HandOverTask` sends one `owner` notice after the comment and before `hand_over_completed`, with the hand-over's key as the state, item `#<issue>` and the message `Task #<issue> of <project> needs you: <cause>.` See [Hand-overs](hand-overs.md).
- `intakt:notifier:test` sends a test `owner` notice (project `intakt`, item `test notice`, a random UUID as state, so every run is new, also two runs within the same second) and prints `delivered through <notifier>` (exit 0) or `not delivered through <notifier>: <reason>` (exit 1).

Outage notices (`Core/Budget`) and the watchdog's notices are not sent through it yet.

Tests: `LedgerNoticesTest`, `HomeAssistantNotifierTest`, `TestNoticeCommandTest`, `HandOverTaskTest`.

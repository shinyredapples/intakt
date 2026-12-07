# Notifier

Part 3 of #349 (plan task T67). Owner notices go through the `Plugin/Notifier` contract, pushed only for owner actions, at most once per item and state, and every attempt is recorded in the ledger before the push. The first implementation is Home Assistant mobile push. Design: [Notices and "Waiting on you"](../design/05-architecture/13-dashboard.md#notices-and-waiting-on-you).

```mermaid
flowchart LR
  ho[HandOverTask] --> n[Notices::send]
  t[intakt:notifier:test] --> n
  n -- not owner --> x[nothing pushed]
  n -- confirmed or unfinished attempt for the key --> x
  n -- lock held --> x
  n -- attempt row refused --> x
  n -- notice_sending --> d[Notifier::deliver]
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
3. Under the lock, a `notice_delivered` row about the key returns null: an item notifies once per state. So does a newest `notice_sending` row about the key that no `notice_delivery_failed` row names by its `attempt`: an attempt whose result was not recorded may have been pushed. A failure row without `attempt` answers no numbered attempt, so it never hides a newer one. When the newest `notice_sending` row has no `attempt` (written before attempts were numbered), the rows without `attempt` pair up by count: the notice may be pushed again only when there are at least as many such failure rows as such attempt rows.
4. Otherwise it appends `notice_sending` (key as subject, `project`, `item`, `kind`, and `attempt`: the number of earlier `notice_sending` rows about the key plus one). When the ledger refuses it, nothing is pushed: it logs a warning (`Notice <item> of <project> was not pushed, because its attempt was not recorded: ...`) and returns null.
5. It calls `Notifier::deliver()` and appends `notice_delivered` or `notice_delivery_failed` with the same fields, `notifier` and, for a failure, `reason`.

A failed push is tried again by the next `send()` of the same notice. A result row the ledger refuses is logged as a warning and the delivery is still returned, because the push already happened; its `notice_sending` row keeps the notice from being pushed again, so a notice is pushed at most once per state. There is no retry with back-off, no fallback notifier and no "not delivered" mark on the card yet.

## Home Assistant

`Plugin/HomeAssistantNotifier/Infrastructure/HomeAssistantNotifier` (name `home_assistant`) is the alias of `Notifier`. It reads `HOME_ASSISTANT_URL`, `HOME_ASSISTANT_TOKEN` and `HOME_ASSISTANT_NOTIFY_SERVICE` (all optional, through `default::`) and POSTs `{"title":"Intakt: <project>","message":...}` with the token as bearer to `<url>/api/services/notify/<service>` through Symfony HttpClient, with a 10-second idle timeout, a 20-second deadline for the whole request (`max_duration`) and no redirects (`max_redirects` 0), so a redirect to a login page is a failed delivery. A base address with a path keeps it before `/api`.

A failed delivery, never an exception, comes from:

- an empty setting: `Home Assistant is not configured: <variable> is empty.`;
- an address that is not `http` or `https` with a host, or has a query or fragment;
- a service name that is not lowercase letters, digits and underscores (it becomes a path segment);
- a token with a space or a character outside printable ASCII: `HOME_ASSISTANT_TOKEN is not a bearer token ...`, checked before the request, because HttpClient's own refusal quotes the token;
- a transport error: `Home Assistant was not reached: ...`, with the token replaced by `<token>` should the message quote it;
- a status outside 2xx, a redirect included: `Home Assistant answered HTTP <status>.` (the body is not read).

## Callers

- `HandOverTask` sends one `owner` notice after the comment and before `hand_over_completed`, with the hand-over's key as the state, item `#<issue>` and the message `Task #<issue> of <project> needs you: <cause>.` Right before the notice, it checks again that the hand-over is still the current one; a build step recorded since refuses it as superseded, without a push. A run of a completed hand-over sends no notice, not even after a failed push, because a build step can land after its last check and the push would then announce an item that is gone. See [Hand-overs](hand-overs.md).
- `intakt:notifier:test` sends a test `owner` notice (project `intakt`, item `test notice`, a random UUID as state, so every run is new, also two runs within the same second) and prints `delivered through <notifier>` (exit 0), `not delivered through <notifier>: <reason>` (exit 1), or, when nothing was pushed, `not sent: another test notice is being sent right now, or the ledger did not record the attempt (see the log)` (exit 1).

Outage notices (`Core/Budget`) and the watchdog's notices are not sent through it yet.

Tests: `LedgerNoticesTest`, `HomeAssistantNotifierTest`, `TestNoticeCommandTest`, `HandOverTaskTest`.

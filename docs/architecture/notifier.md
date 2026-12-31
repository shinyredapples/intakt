# Notifier

Part 3 of #349 (plan task T67). Owner notices go through the `Plugin/Notifier` contract, pushed only for owner actions, at most once per item and state, and every attempt is recorded in the ledger before the push. The first implementation is Home Assistant mobile push. Design: [Notices and "Waiting on you"](../design/05-architecture/13-dashboard.md#notices-and-waiting-on-you).

```mermaid
flowchart LR
  ho[HandOverTask] --> n[Notices::send]
  s[CheckBlockerStallsHandler] --> n
  a[AdvisoryAlertsOfMain] --> n
  c[GivenUpCatchUps] --> n
  u[UnfiledCatchUpTasks] --> n
  b[BuildHolds] --> n
  t[intakt:notifier:test] --> n
  n -- not owner --> x[nothing pushed]
  n -- earlier attempt for the key --> x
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
3. Under the lock, any `notice_sending` row about the key returns null, whatever result follows it: an item gets one attempt per state. A recorded failure is not tried again, because a build step is recorded without the caller's lock and a second push could land after it, and an attempt whose result row is missing may have reached the owner.
4. Otherwise it appends `notice_sending` (key as subject, `project`, `item`, `kind`). When the ledger refuses it, nothing is pushed: it logs a warning (`Notice <item> of <project> was not pushed, because its attempt was not recorded: ...`) and returns null.
5. It calls `Notifier::deliver()` and appends `notice_delivered` or `notice_delivery_failed` with the same fields, `notifier` and, for a failure, `reason`.

A failed push is recorded and not tried again by a later `send()` of the same notice.

A result row the ledger refuses is logged as a warning and the delivery is still returned, because the push already happened; its `notice_sending` row keeps the notice from being pushed again, so a notice is pushed at most once per state. There is no retry (the design's retry with back-off is not built), no fallback notifier and no "not delivered" mark on the card yet.

## Home Assistant

`Plugin/HomeAssistantNotifier/Infrastructure/HomeAssistantNotifier` (name `home_assistant`) is the alias of `Notifier`. It reads `HOME_ASSISTANT_URL`, `HOME_ASSISTANT_TOKEN` and `HOME_ASSISTANT_NOTIFY_SERVICE` (all optional, through `default::`) and POSTs `{"title":"Intakt: <project>","message":...}` with the token as bearer to `<url>/api/services/notify/<service>` through Symfony HttpClient, with a 10-second idle timeout, a 20-second deadline for the whole request (`max_duration`) and no redirects (`max_redirects` 0), so a redirect to a login page is a failed delivery. A base address with a path keeps it before `/api`.

A failed delivery, never an exception, comes from:

- an empty setting: `Home Assistant is not configured: <variable> is empty.`;
- an address that is not `http` or `https` with a host, or has a query or fragment;
- an address with user information (`user@` or `user:password@`): `HOME_ASSISTANT_URL has a user name or password in it; give the token in HOME_ASSISTANT_TOKEN instead.`, refused before the request so a password never reaches a client message, and named without its value;
- a service name that is not lowercase letters, digits and underscores (it becomes a path segment);
- a token with a space or a character outside printable ASCII: `HOME_ASSISTANT_TOKEN is not a bearer token ...`, checked before the request, because HttpClient's own refusal quotes the token;
- a transport error or a request the client refuses as invalid (an out-of-range port, for example): the fixed reason `HomeAssistantNotifier::NOT_REACHED`, `Home Assistant was not reached (connection refused, timeout, TLS failure or an address the client refused).` The client's own message is neither recorded nor logged, because it can quote the address and the token;
- a status outside 2xx, a redirect included: `Home Assistant answered HTTP <status>.` (the body is not read).

## Callers

- `HandOverTask` sends one `owner` notice after the comment and before `hand_over_completed`, with the hand-over's key as the state, item `#<issue>` and the message `Task #<issue> of <project> needs you: <cause>.` Right before the notice, it checks again that the hand-over is still the current one; a build step recorded since refuses it as superseded, without a push. See [Hand-overs](hand-overs.md).
  - A build step recorded after that last check and before the push can still leave one notice that is out of date, because a push to an outside service cannot be part of a ledger transaction. This window is accepted: the notice points to the dashboard, which shows the current state.
  - A run of a completed hand-over sends no notice, not even after a failed push, because a build step can land after its last check and the push would then announce an item that is gone.
- `CheckBlockerStallsHandler` sends one `owner` notice per stalled head and hold, item `#<pull request>`, with the message `Blocker #<pull request> of <project> is held by <hold> <address>`. The hold reads `an open finding, <severity>: <title>`, `a missing approval` or `a red check`. The state is the head and the finding's id, or `missing_approval` or `red_check` and the head.

  It calls `send()` on every check while the stall stands, so a check that died after it recorded the stall loses no notice; the key keeps it to one push. See [The Maintainer](maintainer.md#the-blocker-stall-check).
- `AdvisoryAlertsOfMain` sends one `owner` notice per filed advisory blocker, item `#<issue>`, state `advisory_blocker`, with the message `Main of <project> has security advisories, and no build starts by itself. Blocker #<issue> waits for a repair: <address>`. See [The alert](maintainer.md#the-alert).
- `GivenUpCatchUps` sends one `owner` notice per catch-up review that failed three times, item `#<pull request>`, state `catch_up_given_up <reviewer id>`, with the message `The catch-up review of merged pull request #<pull request> of <project> by <role> failed three times and is given up; the merge stands: <address>`. It calls `send()` on every `RunCatchUp` message, and the key keeps it to one push. See [Review rounds](review-rounds.md).
- `UnfiledCatchUpTasks` sends one `owner` notice per catch-up rejection whose task a try an hour or more after the rejection could not file, item `#<pull request>`, state `catch_up_task_unfiled <run id>`. The message is `The task of the catch-up review of merged pull request #<pull request> of <project> by <role> was still not filed an hour or more after the review asked for changes; the merge stands: <address> Reason: <reason>`.

  The reason is that of the rejection's newest `catch_up_task_unfiled` row. It calls `send()` on every `RunCatchUp` message for each rejection with such a row, also one settled since, and the key keeps it to one push. See [Review rounds](review-rounds.md).
- `BuildHolds` sends one `owner` notice per fresh build that waits for a place in the owner's queue, item `#<issue>`, state `build waits for a place <commit>`, with the message `The build of task #<issue> of <project> waits: it needs your decision, and your queue is full. It can start once a place frees.`

  The commit is the one that showed the need. It calls `send()` on every fill that defers the build, and the key keeps it to one push. See [The build lane](lanes.md#the-owners-full-queue-in-the-fill).
- `intakt:notifier:test` sends a test `owner` notice (project `intakt`, item `test notice`, a random UUID as state, so every run is new, also two runs within the same second) and prints `delivered through <notifier>` (exit 0), `not delivered through <notifier>: <reason>` (exit 1), or, when nothing was pushed, `not sent: another test notice is being sent right now, or the ledger did not record the attempt (see the log)` (exit 1).

Outage notices (`Core/Budget`) and the watchdog's notices are not sent through it yet.

Tests: `LedgerNoticesTest`, `HomeAssistantNotifierTest`, `TestNoticeCommandTest`, `HandOverTaskTest`, `CheckBlockerStallsTest`, `AdvisoryAlertsOfMainTest`, `RunCatchUpHandlerTest`, `SubstitutedRoundLandsTest`, `FillBuildSlotOwnerCapTest`.

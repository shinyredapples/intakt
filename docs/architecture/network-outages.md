# Network outages

A step that ends during a network outage waits for the network instead of failing (#2839, part 3 of #2678). Today the one step classified this way is a reviewer's review; the builder's steps come with later parts of #1284.

## The classification

A reviewer step counts as interrupted only when both signals hold: the agent ended without a result, and `Connectivity::reachability()` ([Connectivity check](outage.md)) reports `Reachability::Offline` right after. The exception's class and the agent's own text never decide it.

The rule lives in `ReviewWithReviewerHandler`, and only `isOffline()` there asks `Connectivity`. An agent ends without a result in two ways:

- `Vendor::review()` throws something the typed catches do not take, and the handler's last catch (`Throwable`) calls `recordEndedWithoutResult()`. The typed catches keep their own outcomes: a rate limit or a busy account queues the reviewer again, `NoProviderLeft` blocks it, a full account moves it to another account, and `VerdictUnreadable` fails it, because the agent did answer.
- `Vendor::review()` returns Intakt's own blocked verdict for a cut stream (`Verdict::isCutBeforeItsResult()`). `SymfonyAiVendor` turns a Claude Code or Codex CLI that exits before its final result into that verdict. Online, it is recorded as before.

"Ended without a result" means any throw from `Vendor::review()` that the typed catches do not take, including one before the agent starts (for example a refused usage reservation), so an interruption does not prove that an agent ran. Telling the two apart needs a new signal on the `Vendor` contract, which belongs to the watcher and resume part of #1284.

The brief is built before the agent runs, in `requestOrFailure()`: a throw there fails the reviewer without asking `Connectivity`. A real result never asks it either, so a failing probe then changes nothing.

```mermaid
flowchart TD
    brief["requestOrFailure()"] -->|throws| unbuilt["recordFailure(): Failed"]
    brief --> call["Vendor::review()"]
    call -->|result| verdict["recordVerdict(): Verdict"]
    call -->|"rate limit, busy, no provider, account out, unreadable"| own["their own outcome, as before"]
    call -->|"any other throw"| ask{"isOffline()"}
    call -->|"cut-stream verdict"| askCut{"isOffline()"}
    ask -->|Online| failed["recordFailure(): Failed, reviewer_failed"]
    askCut -->|Online| blocked["recordVerdict(): blocked, as before"]
    ask -->|Offline| interrupted["recordInterrupted(): Interrupted, outage_began + step_interrupted"]
    askCut -->|Offline| interrupted
```

## What an interruption records

`ReviewerLeases::recordInterrupted()` moves the reviewer to `ReviewerState::Interrupted` through `ReviewerMoves::interrupt()` ([Review rounds](review-rounds.md)). It adds one to `interruptions`, keeps `agentSessionId`, and leaves `restarts` and `failure` as they are. So an outage advances no failure count, grows no back-off, escalates nothing and hands nothing to a person.

In the same transaction `RoundLedger::stepInterrupted()` appends two rows, with the round as their subject:

- `outage_began` (`Outage/Contract/OutageBegan`): the offline `OutageState`, as `reachability` and `since` (UTC), with the cause `network outage`, the step and the session.
- `step_interrupted` (`Outage/Contract/StepInterrupted`): the cause, the step and the session.

The step is the reviewer's id; the session is the agent's own opaque id, or `null` when the agent stored none, never a path or a token. `LedgerEventKind` also holds `outage_ended` and `step_resumed`, which nothing writes yet: the watcher of #1284 writes them.

A refused append rolls the move back and the record is tried again, as for every other move. On SQLite, a snapshot another worker made stale is refused at the ledger's flush, the ledger resets the shared entity manager, and the next transaction stores the move and both rows (`ConcurrentInterruptionTest`).

## What does not happen yet

The handler acknowledges the message after an interruption, so nothing delivers it again yet; `ReviewerLeases::take()` would resume the reviewer if it came. The watcher that notices the network is back and resumes the step, and the dashboard reading `step_interrupted`, are later parts of #1284. `Core/Budget`'s `OutageWatch` watches usage readings and is unrelated.

# Network outages

## In short

While the network is offline, the start gate answers `offline` to a new review round, a queued reviewer and a watcher round; steps already running go on (#4360). The watcher looks at no heads, and failed head steps record nothing (#4361). A reviewer step ending without a result is interrupted, not failed (#2839).

An outage is a wait: it counts no failure, grows no back-off and asks no one. The first passing connectivity check resumes every interrupted step in its own agent session (#4362).

A step that ends during a network outage waits for the network instead of failing (#2839, part 3 of #2678). Today the one step classified this way is a reviewer's review; the builder's steps come with later parts of #1284.

## Starts wait while offline

`Budget/Contract/StartGuard::decideRound()` takes no account, because a round starts before any account is picked. `BudgetGuard` answers `StartDecision::Offline` while `Outage/Contract/OutageStatus::isOffline()` is true, else `Start`; holds and halts do not enter it ([Measured use](measured-use.md#cooldowns-shared-holds-and-outage-notices)). Three starts ask it:

- **A review round:** `RunReviewRoundHandler` throws `Budget/Contract/StartRefused` (a `ReportableFailure` carrying the decision) before the round is stored, so nothing is opened or queued.
- **A queued reviewer:** `ReviewWithReviewerHandler` asks before `ReviewerLeases::take()`, so a refused delivery takes no lease. Its `StartGateWait` queues the same `ReviewWithReviewer` again with a `DelayStamp` of `START_WAIT_SECONDS` (60) and returns. Nothing is thrown, so Messenger's retry, whose delay grows and whose last failure blocks the reviewer, never sees it.

  The one exception is a reviewer in `Interrupted` (a resume refused because the network dropped again before its worker took it): `ReviewerLeases::recordInterruptedAgain()` counts a new interruption on the locked row (`ReviewerMoves::interruptAgain()`: `interruptions` plus one, `outage_began` and `step_interrupted` again, no transition) and queues nothing, so the next passing check resumes it at once instead of after the delay (see [Resuming after the outage](#resuming-after-the-outage)). A reviewer in any other state is left alone.
- **A watcher round:** `RoundStarts::startFor()` returns without dispatching, so nothing is stored and the head stays due for the next tick. The gate can turn between this question and the round's own: `command.bus` unwraps the handler's own exception (`unwrap_exceptions`, [Conventions](conventions.md)), so the start's refusal reaches `startFor()` as a bare `StartRefused`, which it catches as a wait too, never a head failure (`WatchPullRequestsHandlerTest` drives this through the container's `command.bus`).

A reviewer already running is not asked again, so it runs to its verdict when the network drops (`OfflineStartOrderTest`). The answer is read anew on each question, so starts are allowed again as soon as the network is back, without any clock advance. `intakt:budget:replay` builds its guard with `OnlineThroughTheReplay`, because the network at replay time is not part of the replayed day.

## The watcher waits while offline

Two places of `Core/Watcher/UseCase/WatchPullRequests` ask `Connectivity::reachability()` (#4361):

- **The tick:** `WatchPullRequestsHandler` asks first and returns on `Offline`, before the status pass, the listing, `ChangedHeads::enqueue()` and `LookAtHeads::lookAtDue()`. Nothing is read or stored, so every head stays as it was and the first tick after the outage looks at it. `WatcherSchedule` is unchanged: it only sends the ticks.
- **A failed head step:** `HeadBackOff::tryAlone()` asks only after a step threw, also after a `ForgeRateLimited` pause, because a pause cached before the network dropped must not push the head to the forge reset. On `Offline` it logs one info line, reopens a closed entity manager and stores nothing: no `FailedHeads::backOff()`, no `PendingHeads::waitUntil()`, no `head_failed` line, no `InstallWideFailures` report and no new read-again time. Online, the disk-hold and back-off paths run as before.

So a healthy tick probes once for the watcher's own check; each round start also asks `Connectivity` through the start gate. `WatchPullRequestsHandlerTest` covers both places, and a failure while online still counted once; `HeadBackOffOfflineRateLimitTest` covers the offline rate-limit pause.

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
    interrupted --> poll["ResumeInterruptedStepsHandler, every 5 s, under its lock"]
    poll -->|"no waiting step and no open outage"| idle["returns without probing"]
    poll --> check{"Connectivity::reachability()"}
    check -->|Offline| wait["writes nothing, next poll"]
    check -->|"Online, outage open"| ended["outage_ended"]
    check -->|"Online, outage already ended"| dispatch
    ended --> dispatch["one ResumeInterruptedStep per waiting step"]
    dispatch --> resumed["ReviewWithReviewer queued + step_resumed, one transaction"]
    resumed --> gate{"start gate on delivery"}
    gate -->|Start| take["take(): resume, --resume or exec resume with the stored id"]
    gate -->|Offline| again["recordInterruptedAgain(): new interruption, nothing queued"]
    again --> poll
```

## What an interruption records

`ReviewerLeases::recordInterrupted()` moves the reviewer to `ReviewerState::Interrupted` through `ReviewerMoves::interrupt()` ([Review rounds](review-rounds.md)). It adds one to `interruptions`, keeps `agentSessionId`, and leaves `restarts` and `failure` as they are. So an outage advances no failure count, grows no back-off, escalates nothing and hands nothing to a person.

In the same transaction `RoundLedger::stepInterrupted()` appends two rows:

- `outage_began` (`Outage/Contract/OutageBegan`): the offline `OutageState`, as `reachability` and `since` (UTC), with the cause `network outage`, the step and the session. Its subject is `outage` (`OutageBegan::SUBJECT`), shared by every outage row.
- `step_interrupted` (`Outage/Contract/StepInterrupted`): the cause, the step and the session, with the round as its subject.

The step is the reviewer's id; the session is the agent's own opaque id, or `null` when the agent stored none, never a path or a token. `outage_ended` and `step_resumed` are written when the step resumes (see below).

A refused append rolls the move back and the record is tried again, as for every other move. On SQLite, a snapshot another worker made stale is refused at the ledger's flush, the ledger resets the shared entity manager, and the next transaction stores the move and both rows (`ConcurrentInterruptionTest`).

## Session ids and resume

A reviewer on a subscription CLI keeps its conversation in a session the CLI saves, so a step an outage cut off can go on in the same conversation (#2679, part 2 of #1284).

- **The carrier:** `ReviewWithReviewerHandler` puts an `Ai/Contract/AgentSession` on the `ReviewRequest`: a resume of the stored `agentSessionId` and `agentSessionAccount`, or a first run. Either way it carries a recorder that stores an id and the account's key through `ReviewerLeases::recordAgentSession()` on the locked row, only while this worker's attempt still holds it. Like a result, that write and the restart below start over in a new transaction (up to three tries) when another reviewer's commit made the snapshot stale (`ConcurrentSessionWriteTest`).
- **Only to a CLI:** `SymfonyAiVendor` passes the session as a call option to Claude Code and Codex only; an API provider never gets it. A retry inside the vendor starts a new session (`AgentSession::anew()`).
- **Bound to its account:** `AccountPlatform` binds the session to the account the call goes to (`AgentSession::on()`), so a first run stores that account's key (`claude_code.default`, `codex.team`) with its id. A resume stays a resume only on that account; on any other account or provider the call starts a new session and stores that, which uses no retry, because the old session was not lost.
- **The holder first:** `AccountFailoverPlatform` puts the session's account first while it is free, ahead of the ranking by measured room; when it is cooling down, the review starts over on the next account. The tier still picks the provider at each call, so a resume after the tier moved to a substitute starts over there.
- **Claude Code:** `ConfinedClaudeCodeClient` chooses a UUID and stores it before the CLI starts, then passes `--session-id <uuid>`. A resume passes `--resume <id>` with the short continue prompt `AgentSession::CONTINUE` instead of the first prompt.
- **The continue prompt:** it asks the reviewer to read the files its answer relies on again through the review tools, because an `approve` counts only with a read in the resumed call's own stream (`readOrRefused()` in `SymfonyAiVendor`); the cut-off call's reads were never seen (`ClaudeCodeReviewerTest`).
- **Codex:** the CLI chooses the id, so `StartedCodexThread` reads it for `IsolatedCodexCli` from the first event of the `codex exec --json` stream, `{"type":"thread.started","thread_id":"<uuid>"}`, while the process runs and before the model is asked anything. An id that is no UUID fails the call (`CodexSessionIdUnreadable`), and so does a turn that exits successfully without that event, once it has exited; a CLI that fails without it keeps the bridge's own failure and its account errors.
- **The Codex recording:** the event and field names come from a stream recorded with CLI 0.171.0 (`tests/Fixtures/Codex/first-run.jsonl`); the current pin is in `docker/job/cli/package.json`. The bridge always ends its command with the prompt, so `ResumingCodexClient` starts a resume itself as `codex exec --json <the same options> resume <id> <continue prompt>`.
- **Saved only when stored:** `--no-session-persistence` (Claude Code) and `--ephemeral` (Codex) are dropped only for a call that carries a session; every other call, such as the judge or the Codex probe, keeps them.
- **The same home:** a resume runs with the same `HOME` and working directory as the first run (the Claude Code client's directory, the Codex account's call home), because each CLI keeps its sessions there. Another account of the same provider has another home, which is why a session is bound to its account.
- **Expiry of the saved files:** a saved session is a full transcript (the prompt, the diff, untrusted task and pull request text, the review server's answers). `ExpireConversationsHandler` passes the cutoff of `retention.conversation_days` to `Ai/Contract/SavedAgentSessions`, whose `SavedAgentSessionFiles` deletes every file under `var/claude-code*/.claude/projects/` and `var/codex/homes/*/sessions/` that last changed before it; `forever` deletes none.
- **Judged by the file:** it judges by the file's own time and not by the round, so a session left idle longer than the retention (an outage of more days) is gone at its resume and starts over (`SavedAgentSessionFilesTest`).
- **Never outside the stores:** the agent under the CLI can write these folders, so the expiry skips a session folder whose path below the real `var/` has a symbolic link in it, and does not enter a linked folder inside it. An expired linked file loses only its link; what it points to stays (`SavedAgentSessionFilesTest`).
- **Checked before each deletion:** right before each delete, the expiry checks that the real path of the file's folder is still inside a session folder, as a guard against a link left in the store.
- **Unreadable folders skipped:** a home or session folder that cannot be both read and entered is skipped, and a file whose status cannot be read (its folder can be listed but not entered) is kept, both without a warning, so the expiry still reaches the other stores (`SavedAgentSessionFilesTest`).
- **Listed by name:** the session folders are found by listing folder names, never by using the configured `var/` path as a pattern, so a path with pattern characters such as `[` never selects a sibling folder (`SavedAgentSessionFilesTest`).
- **Never another session:** no client passes `--continue`, `--last` or `--fork-session`, because they pick the newest session or a copy, and two jobs can share an account.
- **A session that is gone:** `ResumedRun` reads the CLI's error output on a failed resume (`No conversation found with session ID` from Claude Code, `no rollout found for thread id` from Codex) and throws `AgentSessionNotFound`. It is never counted as an outage, because the CLI answered.
- **Its restart:** the handler then calls `ReviewerLeases::restartAfterLostSession()`: the restart move under the one-retry rule (one more restart, the session id and its account cleared, `reviewer_started` again), and the new attempt runs at once as a first run. A reviewer that has already restarted is blocked instead.

`ReviewerLeases::take()` loads the round of the reviewer it hands out, because a resume writes no ledger row that would load it, and a later read clears the entity manager.

Tests of the clients: `ClaudeCodeSessionTest` and `CodexSessionTest` cover the command lines of a first run, a resume and a call without a session, the same working directory and `HOME`, and no `--continue`, `--last` or `--fork-session`. `StartedCodexThreadTest` holds a run until its exit was checked and covers a failed, killed and timed-out run.

The same two tests also cover the id stored before the Claude Code CLI starts and while the Codex CLI runs, the Codex id read from the recording, a Codex turn without it, and a gone session. `AgentSessionTest` and `AccountSessionRoutingTest` cover the binding to an account and the account put first.

Tests of the step: `AgentSessionResumeTest` covers the id and account stored mid-call, an interrupted reviewer resuming its session on its account, and a gone session restarting once and then blocking. `ClaudeCodeReviewerTest` and `CutStreamRetryVendorTest` cover the session option in the vendor.

## Resuming after the outage

`ResumeInterruptedStepsSchedule` (`#[AsSchedule('resume')]`, every 5 seconds) sends `ResumeInterruptedSteps`. It is run by `messenger:consume scheduler_resume`, which `docker/entrypoint.sh` starts as a process of its own, because a watcher tick waits on the forge for its whole run and would hold the next check back; the doctor checks that process too ([Doctor](doctor.md)). Its handler in `Core/Watcher/UseCase/ResumeInterruptedSteps`:

1. Takes the lock `resume-interrupted-steps` (Symfony Lock, the `LockFactory` that `config/services.yaml` wires over the `FlockStore` in `var/locks`) without waiting. When another poll holds it, it returns, so two polls never read the same waiting steps.
2. Reads `Review/Contract/InterruptedSteps::waiting()` (the reviewers in `Interrupted` whose current interruption count has no `step_resumed` row) and `WatcherLedger::openOutage()`. With neither, it returns without probing, so a healthy install never probes for this task.

   `openOutage()` reads two rows through the subject index, never the outage history: the newest `outage_began` and the newest `outage_ended` of the subject `outage`. The outage is open while that `outage_ended` does not name the `outage_began` row, because the ids of two rows written by two workers in the same millisecond do not tell which came first (`OpenOutageTest`).
3. Asks `Connectivity::reachability()`. On `Offline` it returns and writes nothing.
4. On the first passing check it writes one `outage_ended` row (`reachability` online, `since`, and `ends`, the id of the `outage_began` row it closes, subject `outage`) while an outage is open, then sends one `Review/Contract/ResumeInterruptedStep` per waiting step. The outage is read from the ledger and not from the waiting steps, so it also ends when a delivery already finished every interrupted step, and a resume that failed to queue is queued by the next poll without a second `outage_ended`.

   A resume that fails does not stop the others: every waiting step is tried, then the poll raises the first failure, and each failed step stays waiting for the next poll.

`ResumeInterruptedStepHandler` asks again whether the interruption has a `step_resumed` row, then queues the step's `ReviewWithReviewer` and writes `step_resumed` (`Outage/Contract/StepResumed`: step, session, the interruption count, with the step as the ledger subject) in one transaction of the default connection, which also holds the Doctrine queue: either both commit or neither, and the step stays waiting for the next poll.

The command has no queue route, so the row exists before the next poll; a step still waiting for its worker is therefore not resumed twice, and one interrupted again gets a new count and its own resume. That includes a resume the start gate refused because the network dropped again before its worker took it (see [Starts wait while offline](#starts-wait-while-offline)). The worker's `ReviewerLeases::take()` then resumes the stored session as described above.

The poll is the only clock: no step waits for a back-off time, no failure or restart is counted, nothing is escalated and no text of the agent is read. No table is added: the open outage is read from the ledger, the waiting steps from the reviewer rows and the ledger.

Tests: `ResumeInterruptedStepsEndToEndTest` drives it with a fake Claude Code CLI and a fake Codex CLI. Each CLI ends without a result while offline, and the reviewer is interrupted with no failure row: no `reviewer_failed`, `head_failed` or `head_handed_over`, no pending head with a failure count, no `budget_item_failure` row and no shared hold.

The check then flips to online and the next poll queues the resume with no delay. The CLI starts again with `--resume <stored id>` (Claude Code) or `exec ... resume <stored id> <continue prompt>` (Codex), in the same working directory and `HOME`, and the reviewer reaches its verdict with the clock never advanced.

`ResumeInterruptedStepsTest` covers the poll without a waiting step, an offline check, one `outage_ended` and one `step_resumed` per step, no double resume, a resume after a new interruption, a resume the start gate refused, an overlapping poll, an outage ended by a delivery, a failed queue, a failed resume beside another step that still resumes, and the 5-second schedule. `OfflineStartOrderTest` shows a new reviewer and a new watcher look start on the first passing check without any clock advance.

### The build job's contract

A build job is not written here. When it is, it must: store its agent session id with its step before the agent starts (as `ReviewerLeases::recordAgentSession()` does for a reviewer); keep the work branch and the worktree of an interrupted build untouched; and resume in that same worktree with the stored id and the same `HOME`.

`BuildJobResumeContractTest` holds these shared parts: the stored id, its account and the step's checkout stay as the interruption left them, and the resume carries the stored id on its account.

The dashboard reading `step_interrupted` is a later part of #1284. `Core/Budget`'s `OutageWatch` watches usage readings and is unrelated.

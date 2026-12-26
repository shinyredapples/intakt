# Network outages

## In short

While the network is offline, the start gate answers `offline` to a new review round, a queued reviewer and a watcher round; steps already running go on (#4360). The watcher looks at no heads, and failed head steps record nothing (#4361). A reviewer step ending without a result is interrupted, not failed (#2839); a review job that failed, timed out or exited cleanly with no readable answer (after its one retry) still fails it (#4512, #4513).

An outage is a wait: it counts no failure, grows no back-off and asks no one. The first passing check of a five-second poll resumes each interrupted step (#4451).

A step that ends during a network outage waits for the network instead of failing (#2839, part 3 of #2678). Today the one step classified this way is a reviewer's review; the builder's steps come with later parts of #1284.

## Starts wait while offline

`Budget/Contract/StartGuard::decideRound()` takes no account, because a round starts before any account is picked. `BudgetGuard` answers `StartDecision::Offline` while `Outage/Contract/OutageStatus::isOffline()` is true, else `StartDecision::Paused` while a `pause` is among the shared holds in effect (issue #4637), else `Start`; other holds and halts do not enter it ([Measured use](measured-use.md#cooldowns-shared-holds-and-outage-notices)). Three starts ask it:

- **A review round:** `RunReviewRoundHandler` throws `Budget/Contract/StartRefused` (a `ReportableFailure` carrying the decision) before the round is stored, so nothing is opened or queued.
- **A queued reviewer:** `ReviewWithReviewerHandler` asks before `ReviewerLeases::take()`, so a refused delivery takes no lease. Its `StartGateWait` queues the same `ReviewWithReviewer` again with a `DelayStamp` of `StartGateWait::START_WAIT_SECONDS` (60), and the handler returns. An interrupted reviewer's `offline` refusal instead records a new interruption (`outage_began` and `step_interrupted`, once per refused resume) and queues nothing ([Resume on the passing check](#resume-on-the-passing-check)). Nothing is thrown, so Messenger's retry, whose delay grows and whose last failure blocks the reviewer, never sees it.
- **A watcher round:** `RoundStarts::startFor()` returns without dispatching, so nothing is stored and the head stays due for the next tick. The gate can turn between this question and the round's own: `command.bus` unwraps the handler's own exception (`unwrap_exceptions`, [Conventions](conventions.md)), so the start's refusal reaches `startFor()` as a bare `StartRefused`, which it catches as a wait too, never a head failure (`WatchPullRequestsHandlerTest` drives this through the container's `command.bus`).

An interrupted reviewer refused `paused` is queued again like any other and records no interruption, because the check keeps passing during a pause and each refused resume would record an outage that never happened (`PausedReviewStartTest`).

A reviewer already running is not asked again, so it runs to its verdict when the network drops (`OfflineStartOrderTest`). The answer is read anew on each question, so starts are allowed again as soon as the network is back, without any clock advance. `intakt:budget:replay` builds its guard with `OnlineThroughTheReplay`, because the network at replay time is not part of the replayed day.

## The watcher waits while offline

Two places of `Core/Watcher/UseCase/WatchPullRequests` ask `Connectivity::reachability()` (#4361):

- **The tick:** `WatchPullRequestsHandler` asks first and returns on `Offline`, before the reads of main's and the open pull requests' check durations (`MainChecks`, `PullRequestChecks`), the listing, `ChangedHeads::enqueue()`, `LookAtHeads::lookAtDue()`, the status pass and the audit of main (`MainAudits`). Nothing is read or stored, so every head stays as it was and the first tick after the outage looks at it. `WatcherSchedule` is unchanged: it only sends the ticks.
- **A failed head step:** `HeadBackOff::tryAlone()` asks only after a step threw, also after a `ForgeRateLimited` pause, because a pause cached before the network dropped must not push the head to the forge reset. On `Offline` it logs one info line, reopens a closed entity manager and stores nothing: no `FailedHeads::backOff()`, no `PendingHeads::waitUntil()`, no `head_failed` line, no `InstallWideFailures` report and no new read-again time. Online, the disk-hold and back-off paths run as before.

So a healthy tick probes once for the watcher's own check; each round start also asks `Connectivity` through the start gate. `WatchPullRequestsHandlerTest` covers both places, and a failure while online still counted once; `HeadBackOffOfflineRateLimitTest` covers the offline rate-limit pause.

## The classification

A reviewer step counts as interrupted only when both signals hold: the agent ended without a result, and `Connectivity::reachability()` ([Connectivity check](outage.md)) reports `Reachability::Offline` right after. Beyond the typed catches below, the exception's class and the agent's own text never decide it.

The rule lives in `ReviewWithReviewerHandler`, and only `isOffline()` there asks `Connectivity`. An agent ends without a result in two ways:

- `Vendor::review()` throws something the typed catches do not take, and the handler's last catch (`Throwable`) calls `recordEndedWithoutResult()`. The typed catches keep their own outcomes: a rate limit or a busy account queues the reviewer again, `NoProviderLeft` blocks it, a full account moves it to another account, `VerdictUnreadable` fails it, because the agent did answer, and `ReviewJobFailed` fails it in its fixed words, because Intakt saw its review job fail or time out.

  A `codex` or `claude_code` job that ended on a spent plan is the rate limit or the full account here ([Review job](review-job.md#account-errors-of-a-job)).

  A demo reviewer (project `sample`) is the exception to the queued rate limit. When every provider carries the limit mark (`ReviewerLimits`, read through `isRateLimited` only), it fails at once as `DemoProviderBusy`. Providers cooling down after transient failures (no limit mark, also a limit beside a transient failure) leave a demo reviewer blocked with the outage, never failed as busy.
- `Vendor::review()` returns Intakt's own blocked verdict for a cut stream (`Verdict::isCutBeforeItsResult()`). `SymfonyAiVendor` turns a Claude Code or Codex CLI that exits before its final result into that verdict. Online, it is recorded as before.

"Ended without a result" means any throw from `Vendor::review()` that the typed catches do not take, including one before the agent starts (for example a usage reservation the ledger refused), so an interruption does not prove that an agent ran. A database lock before the model call is told apart (`LockedBeforeTheCall`). Telling the other cases apart needs a new signal on the `Vendor` contract, which belongs to the watcher and resume part of #1284.

The brief is built before the agent runs, in `requestOrFailure()`: a throw there fails the reviewer without asking `Connectivity`, except a database lock, which starts the reviewer again ([Review rounds](review-rounds.md), Brief after a lock). A real result never asks it either, so a failing probe then changes nothing.

```mermaid
flowchart TD
    brief["requestOrFailure()"] -->|throws| unbuilt["recordFailure(): Failed"]
    brief --> call["Vendor::review()"]
    call -->|result| verdict["recordVerdict(): Verdict"]
    call -->|"rate limit, busy, no provider, account out, unreadable"| own["their own outcome, as before"]
    call -->|"failed or timed-out review job, no account error"| jobFailed["recordFailure(): Failed in fixed words"]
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

The step is the reviewer's id; the session is the agent's own opaque id, or `null` when the agent stored none, never a path or a token. The resume poll writes `outage_ended` and `step_resumed` ([Resume on the passing check](#resume-on-the-passing-check)).

A refused append rolls the move back and the record is tried again, as for every other move. On SQLite, a snapshot another worker made stale is refused at the ledger's flush, the ledger resets the shared entity manager, and the next transaction stores the move and both rows (`ConcurrentInterruptionTest`).

## Session ids and resume

A reviewer on a subscription CLI in Intakt's own process keeps its conversation in a session the CLI saves (one in a [review job](review-job.md) keeps none and reviews again from the start), so a step an outage cut off can go on in the same conversation (#2679, part 2 of #1284).

- **The carrier:** `ReviewWithReviewerHandler` puts an `Ai/Contract/AgentSession` on the `ReviewRequest`: a resume of the stored `agentSessionId` and `agentSessionAccount`, or a first run. Either way it carries a recorder that stores an id and the account's key through `ReviewerLeases::recordAgentSession()` on the locked row, only while this worker's attempt still holds it. Like a result, that write and the restart below start over in a new transaction (up to three tries) when another reviewer's commit made the snapshot stale (`ConcurrentSessionWriteTest`).
- **Only to a CLI:** `SymfonyAiVendor` passes the session as a call option to Claude Code and Codex in Intakt's own process only; an API provider and a review job (whose CLI runs with `--no-session-persistence`) never get it. A retry inside the vendor starts a new session (`AgentSession::anew()`).
- **Bound to its account:** `AccountPlatform` binds the session to the account the call goes to (`AgentSession::on()`), so a first run stores that account's key (`claude_code.default`, `codex.team`) with its id. A resume stays a resume only on that account; on any other account or provider the call starts a new session and stores that, which uses no retry, because the old session was not lost.
- **The holder first:** `AccountFailoverPlatform` puts the session's account first while it is free, ahead of the ranking by measured room; when it is cooling down, the review starts over on the next account. The tier still picks the provider at each call, so a resume after the tier moved to a substitute starts over there.
- **Claude Code:** `ConfinedClaudeCodeClient` chooses a UUID and stores it before the CLI starts, then passes `--session-id <uuid>`. A resume passes `--resume <id>` with the short continue prompt `AgentSession::CONTINUE` instead of the first prompt.
- **The continue prompt:** it asks the reviewer to read the files its answer relies on again through the review tools, because an `approve` counts only with a read in the resumed call's own stream (`readOrRefused()` in `SymfonyAiVendor`); the cut-off call's reads were never seen (`ClaudeCodeReviewerTest`).
- **Codex:** the CLI chooses the id, so `StartedCodexThread` reads it for `IsolatedCodexCli` from the first event of the `codex exec --json` stream, `{"type":"thread.started","thread_id":"<uuid>"}`, while the process runs and before the model is asked anything. An id that is no UUID fails the call (`CodexSessionIdUnreadable`), and so does a turn that exits successfully without that event, once it has exited; a CLI that fails without it keeps the bridge's own failure and its account errors.
- **The Codex recording:** the event and field names come from a stream recorded with CLI 0.171.0 (`tests/Fixtures/Codex/first-run.jsonl`); the current pin is in `docker/job/cli/package.json`. The bridge always ends its command with the prompt, so `ResumingCodexClient` starts a resume itself as `codex exec --json <the same options> resume <id> <continue prompt>`.
- **Saved only when stored:** `--no-session-persistence` (Claude Code) and `--ephemeral` (Codex) are dropped only for a call that carries a session; every other call, such as the verdict step's call or the Codex probe, keeps them.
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

## Resume on the passing check

`ResumeSchedule` (`#[AsSchedule('resume')]`, in `Core/Watcher/UseCase/ResumeInterruptedSteps/`) sends `ResumeInterruptedSteps` every five seconds (`ResumeSchedule::INTERVAL`). Its own consumer runs it, `messenger:consume scheduler_resume`, so a long watcher tick cannot hold it back ([Container image](container-image.md)).

`ResumeInterruptedStepsHandler` takes the lock `watcher-resume-interrupted-steps` without waiting; while another poll holds it, the poll does nothing. Under the lock it reads:

- **The outage state:** `WatcherLedger::openOutage()` returns the id of the newest `outage_began` row unless the newest `outage_ended` row names it in its `outage` field, and `null` otherwise. `Ledger::newestOfKind()` fetches each of those two rows alone, whatever its subject, never the outage history. The ended row is read first, so an end and a newer began committed between the two reads leave the newer outage open (`OutageReadBetweenCommitsTest`, `persistence` group).
- **The waiting steps:** `Review/Contract/InterruptedSteps::waiting()` lists every reviewer in `ReviewerState::Interrupted`, with its session and its count of interruptions. A step whose newest `step_resumed` row (the step is its subject) names the same interruption is left out.

With neither, the poll returns without asking `Connectivity`. Otherwise it asks once. On `Offline` it returns and writes nothing: no failure is counted, nothing backs off or escalates, and no one is asked. The poll is the only clock; the agent's text is never read.

On the first `Online` answer, one transaction reads the outage state again. When it changed during the check (a reviewer recorded a newer `outage_began`), the poll writes and resumes nothing, so the newer outage waits for a check of its own.

Otherwise the transaction writes `outage_ended` when an outage is open (`outage` the id of the began row it read, then `Outage/Contract/OutageEnded::online()`: `reachability` `online`, `since` the clock's time in UTC, no subject). For each waiting step it then calls `InterruptedSteps::resume()` and writes `step_resumed` (`StepResumed`: `step`, `session`, `interruption`, with the step as subject).

A database that reads only committed rows, such as PostgreSQL, can take a newer `outage_began` after that second read. The ended row names only the outage the poll read, so the newer one stays open and waits for a check of its own.

`Review/UseCase/RunReviewRound/InterruptedReviewers` resumes a reviewer by queueing `ReviewWithReviewer` again; `ReviewerLeases::take()` resumes it on its locked row with its session ([Session ids and resume](#session-ids-and-resume)). The reviewer stays interrupted until a worker takes that message, so the interruption number keeps a later poll from resuming it twice; a new interruption after the resume is resumed again.

When the network drops again before a worker takes the resume, the start gate refuses it. For an interrupted reviewer, `StartGateWait` then calls `ReviewerLeases::recordInterruptedAgain()`: on the locked row, the interruption count goes up by one and `outage_began` and `step_interrupted` are written. The message is not queued again with the gate's delay, so a flapping network leaves no delayed copies; the next passing poll resumes the new interruption.

A step interrupted after the poll read the outage open, and before it wrote `outage_ended`, still waits, so the next poll checks and resumes it. Tests: `ResumeInterruptedStepsHandlerTest`, `ResumeOnTheDatabaseTest` (the rollback, a refused resume, a flapping network), `ResumeScheduleTest`, `InterruptedReviewersTest`, and `DoctrineLedgerTest` for the one-row read.

`ResumeInTheSameSessionTest` (`persistence` group) runs one reviewer through the real Claude Code and Codex clients on fake CLIs, in a forced order: the network goes while the CLI runs, and a poll while offline starts nothing. The first passing poll starts the CLI once more with `--resume <id>` or `exec ... resume <id>`, in the same working directory and `HOME`. No failure, back-off or install-wide record is written, and the step ends with its verdict.

`PassingCheckReopensStartsTest` puts `ProbedOutageStatus` behind the start gate and never advances the clock: after a step was interrupted offline, a new reviewer is refused and the watcher tick looks at no head. Once the check passes and the poll ends the outage, the reviewer starts and the first online tick looks at the due head and starts its round.

```mermaid
flowchart TD
    poll["ResumeSchedule: every 5 seconds"] --> lock{"lock free?"}
    lock -->|no| none["nothing"]
    lock -->|yes| read["open outage or waiting steps?"]
    read -->|neither| none
    read -->|yes| ask{"Connectivity::reachability()"}
    ask -->|Offline| wait["write nothing, wait for the next poll"]
    ask -->|Online| again{"outage state unchanged?"}
    again -->|no| none
    again -->|yes| open{"an outage is open?"}
    open -->|yes| ended["outage_ended"]
    open -->|no| each
    ended --> each["for each waiting step"]
    each --> queue["InterruptedSteps::resume(): queue the step"]
    queue --> resumed["step_resumed"]
    resumed --> take["a worker takes it: same worktree, stored session"]
```

## The build job's contract

The build job does not exist yet; a later part of #1284 writes it against these rules, which the shared parts already hold. `InterruptedStepContractTest` checks the poll's side.

- **Stored first:** the build job stores its agent session id with the step before the agent starts, so an interruption always finds the id the agent used, or none.
- **Left as it was:** an interrupted build keeps its work branch and worktree untouched. Nothing cleans, resets or removes them while it waits.
- **Resumed in place:** the resume runs in that same worktree with the stored id. It is handed back unchanged, `null` when none was stored, and never replaced by a made-up one.
- **Only the check:** a step is resumed on the passing check, once per interruption, never on a timer and never from the agent's text.

## What does not happen yet

The dashboard reading `step_interrupted` and `step_resumed`, and the builder's steps, are later parts of #1284. `Core/Budget`'s `OutageWatch` watches usage readings and is unrelated.

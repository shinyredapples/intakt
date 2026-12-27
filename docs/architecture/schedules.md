# Schedules across restarts

Six Symfony schedules share one consumer in the container image, and that process ends often. This page says how each task still runs at its interval (#6115) and why the process ends so early.

## The shared consumer

`docker/entrypoint.sh` starts one `messenger:consume` for these receivers and starts it again within about a second after it ends ([Container image](container-image.md)):

| Receiver | Schedule | Interval |
| --- | --- | --- |
| `scheduler_watcher` | `WatcherSchedule`, one message per watched project | 1 minute |
| `scheduler_landing` | `LandingSchedule` | 1 minute |
| `scheduler_blocker_stalls` | `BlockerStallSchedule` | 1 minute |
| `scheduler_stranded_claims` | `StrandedClaimsSchedule` | 5 minutes |
| `scheduler_main_check` | `MainCheckSchedule` | 5 minutes |
| `scheduler_retention` | `RetentionSchedule` | 10 minutes |

Without a checkpoint, each start counted every interval from zero, so a process that lived two or three minutes never reached a five-minute task.

## The checkpoint

`Core/Platform/Contract/SchedulesAcrossRestarts::repeating()` builds all six schedules. It makes each one `stateful()`, so Symfony Scheduler stores the start of the schedule and its last run, and a new process goes on from there.

- **Where:** the cache pool `intakt.schedule_checkpoints` (`PlatformServices::SCHEDULE_CHECKPOINTS`, on `cache.app`), under `scheduler_checkpoint_<schedule>`. The pool lies in the share directory (`APP_SHARE_DIR`), which the entrypoint's container rebuild leaves alone. A test uses a pool in memory.
- **Kept rhythm:** the moments stay where the first start put them. A task due at minute 5 runs at minute 5, 10 and 15, whichever process is running then.
- **Once per moment:** the checkpoint moves on after each message, also one whose handler failed. When the process ends between two messages due at the same moment, the next one sends only the message that is left.
- **After a longer stop:** `processOnlyLastMissedRun(true)` runs a task once for everything it missed, because each task looks at how things stand now.

The rhythm starts afresh when the pool is lost: with a new container, or after the pool is cleared. When the checkpoint cannot be saved, Symfony ends the consumer with an error instead of repeating runs.

One case can repeat a run: a process killed in the middle of a message (SIGKILL, or a fatal error) never moved its checkpoint, so the next process sends that message again.

`scheduler_resume` keeps no checkpoint. Its interval is five seconds and it has a consumer of its own.

## Why the process passes its memory ceiling

Messenger ends the consumer once `memory_get_usage(true)`, the memory PHP has allocated from the system, is above `WORKER_MEMORY_CEILING_MB`. It asks right after each message, before the services are reset. Measured with a recorded forge, a SQLite ledger and the production container, on watcher ticks that each found a new head:

| Judged rounds in the ledger | In use after the tick | Allocated at the check |
| --- | --- | --- |
| 2,500 | 43 MB | 93 MB |
| 5,000 | 44 MB | 143 MB |
| 10,000 | 44 MB | 237 MB |
| 12,000 | 51 MB | 281 MB, so the consumer stops after its first tick |

Each round held one reviewer call and eight findings of about 1 KB.

- **Nothing leaks:** the memory in use stayed at 43 to 47 MB over four or five ticks, and the services reset and `gc_collect_cycles()` freed next to nothing.
- **The cause is a peak:** about 39 MB were allocated once the tick itself was done. The rest came from the dashboard pushes that follow a tick that moved a head (`BoardWatcherUpdates`, `ProjectCardsWatcherUpdates`).
- **What fills it:** both pushes load every `review_started`, `judge_done`, `head_forgotten` and `head_reopened` row of the ledger at once, each with its full findings. At 10,000 rounds the rows took 145 MB and the cards built from them 38 MB.
- **It costs time too:** on the measuring machine the pushes took about 30 seconds a tick at 2,500 rounds and about 100 at 10,000. The other tasks of the process wait that long.
- **Why it stays:** PHP hands freed memory back only in part, so the ceiling sees the peak of the push and not what is still in use.

So the memory grows with the reviews an install has judged, and a busy install passes the ceiling after one or two ticks. The ceiling is left as it is, because the restart now costs no task its turn. Reading the placing rows in pages, without the findings, would lower the peak; that is not built.

## Tests

- `tests/Application/SchedulerRestartTest.php` runs Symfony's own worker and transports on a `MockClock` and builds every process anew over checkpoints on disk: processes of two minutes, a process that ends after every single message, and a long stop. It also checks that each receiver the entrypoint names has the container's checkpoint pool.
- `tests/Core/Watcher/UseCase/WatchPullRequests/WatcherPassOnALargeLedgerTest.php` holds the peak of one pass over fifty thousand ledger events below 128 MB.

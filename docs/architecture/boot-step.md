# Boot step

## In short

The boot step boots one commit and answers `booted`, `failed` or `crashed`, never an exception. A pull request head boots with main's `bin/instance`, so a head that changes the harness does not certify itself. `BootResults` caches main's result per project, main commit and tool fingerprint, records `boot_result_computed` and raises `main_boot_failed` once per failing pair. Main's crash, refused download or first empty-log timeout is [kept for 5 minutes only](#a-result-kept-only-for-a-back-off) and raises no alert.

`BootGate` runs before the round of a green head or of a pending head the review lane admitted by age: it boots nothing for an untrusted author (`head_boot_skipped`) and sends a head back like red CI (`head_red`) only when main boots and the head fails; anything else lets the round start. After a fresh pass of main and after a head's pass, Intakt's probe canary runs through `bin/probe`; a failure records `probes_unavailable`, and a broken probe path the alert `probe_path_broken`.

A boot that timed out with an empty log gets one [retry](#the-boot-retries), one whose package download was refused up to three; then only a pass lets the round start. `intakt:review:retry` [boots a parked head again](#a-boot-someone-asks-for).

## Details

The boot step boots one commit of a project once with `bin/instance` ([Instance and probes](instance-and-probes.md)) and reports the outcome (plan task T58, part 1). It is the harness side of the boot gate in [Reviews](../design/05-architecture/07-reviews.md). `BootGate` ([below](#the-gate-decision)) decides from it whether a head goes back.

The watcher passes every head whose CI is green, and a pending head the review lane admitted by age, through `BootGate` before that head's round starts, and boots the head only when its pull request author is trusted ([In the watcher](#in-the-watcher)). One exception: a fresh green head, or one that waits for a retry, is not booted while the lane has not admitted it, only at its admission.

## Contract

In `src/Core/Review/Contract/`:

- `BootAt`: the project, the repository and base (`ChangeSource`), the exact commit (`CommitId`) to boot and the id of the image it boots in (`sha256:...`): the project's review job image, or the default boot image for a project without one.
- `BootHarness`: a query that boots `BootAt` with the `bin/instance` that commit carries itself, as main is booted.
- `BootHarnessAtMain`: a query that boots the head in `BootAt` with the `bin/instance` of main's commit, so a head that changes the harness does not certify itself ([Merge](../design/05-architecture/08-merge.md), "Harness from main").
- `BootOutcome`: the answer to both, a `BootState` (`booted`, `failed`, `crashed`) and a reason (empty when booted). `downloadRefused` is true only on a `failed` outcome whose install ended on a [refused download](#a-refused-download).

`failed` is the commit's own result: its harness reported `{"status":"failed","reason":"..."}`, or `composer install` failed in it, or `composer install` (600 seconds) or `bin/instance` (180 seconds) passed its time limit, or the boot job itself passed its limit. The reason names the process and the limit, because otherwise a head that hangs could switch the gate off for itself.

`crashed` is the boot step's: no status could be read, or the step itself failed (the repository or the commit is missing, main has no `bin/instance`, or git, the job runner or a process could not run, or the boot job's start check failed). A crash is an outcome, never an exception, so a crashing boot step does not stop the review it gates, except on a head's [retry](#the-boot-retries).

## Main's cached result

`BootResults::ofMain(BootKey, ChangeSource)` in `src/Core/Watcher/UseCase/WatchPullRequests/` (part 2) answers main's boot result from the table `watcher_boot_result` and boots only on a miss. `BootKey` is the project, main's commit and a tool fingerprint (a string the caller passes; nothing computes one yet), so main's result is reused while both stay the same and recomputed when either changes.

On a miss it asks the query bus with `BootHarness`, stores the row of a `BootRecord` (the state, the reason, whether a download was refused, whether main timed out once, and the moment, from `ClockInterface`) and appends the ledger event `boot_result_computed` (project, main commit, tool fingerprint, state, reason).

A cache hit appends a line only when the board shows otherwise: `WatcherLedger::failingMainOf()` reads the project's boot lines (`readOfKindsMentioning` with the kinds `boot_result_computed` and `main_boot_failed` and the text `"project":<the JSON-encoded project>`) and applies the board's own rule to them (`FailingMains` in `src/Core/Watcher/Contract/`, which the board uses too, see [Dashboard](dashboard.md)), so a line the board passes over (a late computed `booted` line of a pair already seen) is passed over here as well.

A stored `booted` result while the board shows the project's banner, or a stored `failed` result while the board shows no banner or the banner of another main commit and tool fingerprint pair, appends `boot_result_computed` with the same payload plus `read_from` `store` (`WatcherLedger::bootResultReadFromStore()`), after any pending alert is claimed, so the board follows main when it or the tools go back to a pair whose result is stored.

The read and the append run while holding a Symfony Lock named after the project (`watcher-main-boot-` and the SHA-256 of the project), so two hits that read the board at once record the change once; the lock is tried without waiting, and a hit that finds it busy appends nothing. The board then ends as if the dropped hit had come just before the holder's, and the next hit of the current main reads the board again and corrects it.

Repeated hits of the same state and a stored result [kept only for a back-off](#a-result-kept-only-for-a-back-off) append nothing; a ledger that refuses the line, or a lock store that fails, is logged (`Main's stored boot result could not be recorded in the ledger.`) and the stored outcome is still answered. This line never raises a second alert: the alert stays once per pair.

Some results are stored [only for a back-off](#a-result-kept-only-for-a-back-off) and raise no alert. When the stored result is any other `failed`, its row is stored with `alert_pending` true (migration `Version20261114120000`), and the owner alert `main_boot_failed` (the same payload without the state) is appended by the worker that claims it: one conditional update sets `alert_pending` from true to false, so of two workers only the one whose update changed the row appends it.

The update and the append run in one transaction on the entity manager's connection, which the ledger writes through too, so the claim and the ledger line are committed together or not at all. The worker that stored the row claims it at once; a cache hit claims it only while the row still says pending.

A ledger that refuses the alert, a claim that cannot be written and a commit that fails are logged and roll the transaction back; the entity manager is then reset through `ManagerRegistry::resetManager()`, as `DoctrineLedger` does after a failed flush, because a ledger line flushed before the rollback would stay managed although the database no longer holds it. A cache hit forgets its row after the claim, so the next ask reads the row again.

A worker that stops before the commit loses the transaction with its connection: `alert_pending` stays true and a later ask of the same key appends the alert, so it comes once per main commit and tool fingerprint, also after a ledger failure or a killed worker.

That migration sets `alert_pending` to true on every `failed` row stored before it, because none of them has raised the alert yet, so the first ask of such a key after the upgrade appends it; a crash or a refused download raises none.

Main's outcome is returned in every case, inside its `BootRecord`, because only the record tells main's [first empty-log timeout](#mains-first-empty-log-timeout) from the second. When main does not boot, a head is reviewed as if the gate were not there (`BootGate` returns the green decision), unless it is owed a [retry](#the-boot-retries).

The board shows the alert as a banner for the project until a `booted` result is recorded for a main commit and tool fingerprint pair the project has not booted or failed before (a late `booted` line of an older main does not clear it), or a `boot_result_computed` line marked `read_from` `store` says `booted`; a marked line that says `failed` shows the banner again with its reason.

A query bus that throws is turned into a `crashed` outcome with the exception's class and message. Before the reason is stored, logged in the ledger or returned, bytes that are not UTF-8 are replaced with `?` and it is redacted through the `Redactor` as a log line is, so a token in a tool's output or an exception message is neither stored nor shown.

The record is read through the entity manager but written with one insert on the connection, inside a savepoint, and its `alert_pending` with one conditional update on the connection (in the transaction that also holds the alert's append), never with a flush of the record: the default entity manager is the ledger's, and a failed flush would close it. When two workers miss the same key at once, the one whose insert loses (a unique constraint violation) still returns its own outcome. Nothing in `ofMain` throws: a cache that cannot be read is treated as a miss, a result that cannot be stored or a ledger line that cannot be written is logged as an error, and main's outcome, computed or stored, is returned in every case. `BootResults::ofHead(BootAt, CommitId main)` boots a head with `BootHarnessAtMain` through the same dispatch, crash and scrubbing steps, and stores and records nothing.

`ofMain` takes a third argument, the image id main boots in (null by default), and passes it on in the `BootAt` of its `BootHarness`, so main boots in the image its key was made for.

### A result kept only for a back-off

Three results of main say nothing lasting about its commit (`BootRecord::isTemporary()`):

- a crash, which is the boot step's fault;
- a [refused download](#a-refused-download), which is the registry's (issue #5991);
- main's [first timeout with an empty log](#mains-first-empty-log-timeout), because one slow boot proves nothing (issue #6166).

`BootRecord` lets them answer for 5 minutes (`BootRecord::BACK_OFF`, counted from the row's moment), so a broken tool or a busy registry does not run main's `composer install` for every green head.

- **Inside the back-off** `ofMain` answers the stored result without booting and appends no ledger line.
- **After it** `ofMain` reads the row again from the database, because another worker may have stored a fresh result over it meanwhile, and that one answers. A row that is still expired counts as a miss: main boots again and the new result replaces it.
- **The new result** starts a new back-off when it is one of the three again. A `booted` result and any other `failed` one, a second empty-log timeout included, are kept for good.

A refused download stays `failed` in the row, with the column `download_refused` set (migration `Version20261225100000`). So a release from before the column can still read the row after a rollback, as a failure like any other, and can still insert its own rows, because the column defaults to false. A `failed` row stored before the migration has no mark and stays for good.

It raises no `main_boot_failed` alert. Its `boot_result_computed` line carries `download_refused` true, and `FailingMains` passes over such a line, so it puts up no banner. The line does not count as a result of its pair either, so the `booted` line that follows clears the banner of an older main.

#### Main's first empty-log timeout

It is a `failed` result whose reason is exactly the one `FailedBoot::isEmptyLogTimeout()` matches (`no answer within 30 seconds: the server log is empty`), the first of its main commit and tool fingerprint. Within the back-off it answers like the other two; the next ask after it boots main once more.

- **Main boots:** `booted` is kept for good, without an alert or a banner, and the next head is gated again.
- **The second empty-log timeout** of the pair is kept for good and raises `main_boot_failed`, so a main that really hangs is reported and not booted again.
- **Any other failure,** such as a server that exited or a timeout with log output, is kept for good at once, before or after a first timeout.

The row stays `failed` with the column `first_timeout` set (migration `Version20261228100000`, false by default), so the count survives a restart. A crash or a refused download that replaces the row keeps the mark, so the timeout after it is the second one.

A release from before the column reads the row after a rollback as a failure like any other, without an alert, and still inserts its own rows. A timeout stored before the migration has no mark and stays for good.

Two workers may time out on the same main at once. The first store wins. The other's insert fails on the key, because a row that carries the mark is replaced only by a lasting result or by one computed from a marked row (`BootRecord::mayReplaceAFirstTimeout()`). So the pair counts one timeout, and the back-off runs from the first store.

The `boot_result_computed` line carries `first_timeout` true (`WatcherLedger::mainTimedOutOnce()`), and `FailingMains` passes over it as over a refused download: no banner, and no result of its pair. Meanwhile a green head is reviewed unbooted, as while main does not boot, and a head that is owed a [retry](#the-boot-retries) keeps it (issue #6167).

Tests: `BootResultsTest` (`tests/Core/Watcher/UseCase/WatchPullRequests/`, `persistence` group) covers:

- each back-off, and what two workers store in forced order;
- main's first and second timeout across restarts, also with a crash or a refused download in between;
- the orders failed, booted, back to failed and booted, failed, back to booted, each with one alert and the banner following main;
- the same after a late computed `booted` line, and two hits that read the board at once.

Also `FailingMainsTest`, `BootKeyTest`, `BootRecordTest` and, for the two columns, `BootResultDownloadRefusedMigrationTest` and `BootResultFirstTimeoutMigrationTest` in `tests/Application/`.

## The gate decision

`BootGate::admit(WatchedProject, HeadDecision)` in `src/Core/Watcher/UseCase/WatchPullRequests/` takes the decision of a head whose CI is green, or of a pending head the review lane admitted by age, and answers the decision the head gets after its boot. It implements `HeadGate` and is the install's gate (`#[AsAlias(HeadGate::class)]`, [In the watcher](#in-the-watcher)). For every watched project:

1. it asks `Plugin/Forge/Contract/AuthorTrust::isAuthorTrusted()` for the change at that head (issue #1975, decision 1), because booting runs the head's code, in a job container that still reaches the package registries ([Threat model](../design/05-architecture/14-threat-model.md)).

   It is not trusted for a person GitHub's steering check calls `NonWriter` or `ForeignBot`, an App that had not pushed to the branch itself when the head arrived or whose head was pushed by neither itself, a person with write access nor another App (#4967, #5102, #6210), any other author type, a head in a fork (even deleted), or a check that fails or cannot answer, which the contract answers `false`.

   A check that throws anyway counts as untrusted too and logs the warning `The pull request author counts as untrusted, because the trust check failed.` For an untrusted author the gate boots nothing, neither main nor the head, appends `head_boot_skipped` (project, change, head and `cause` `boot_skipped_untrusted_author`, `BootGate::UNTRUSTED_AUTHOR`) through `WatcherLedger::headBootSkipped()`, and answers the green decision unchanged.

   So the round still starts: failing closed means never running the code, not never reviewing. A `head_boot_skipped` line the ledger refuses is a failure of the gate (below), so the head is still not booted. The install's `AuthorTrust` is `GitHubAuthorTrust` (`config/services.yaml`), because the watcher lists pull requests through `GitHubWatchReads`; the test environment binds it to `tests/Core/Watcher/RecordedPullRequests` (below);
2. it asks the query bus for `MainCommit(ChangeSource)`, the commit the base branch points at, answered by the local git forge's `MainCommitHandler` (`git show-ref` of the base branch in the project's `repository` path);
3. it resolves the project's `review_job.image` (`ReviewServices::JOB_IMAGES`) to the id the engine names for it now, through Job's `JobImages::idOf()` (`EngineJobImages`, `GET /images/<name>/json`, an `Id` that is not `sha256:` and 64 hex digits is refused). A project without one gets the default boot image `ReviewServices::BOOT_IMAGE` (`intakt-boot`, [below](#how-a-commit-boots)) resolved the same way; an image the engine does not know, or an engine it cannot reach, is a failure of the gate (below). `INTAKT_CONTAINER_ENGINE` is not read: it only moves reviews into jobs;
4. it asks `BootResults::ofMain` for main's result under the `BootKey` of the project, that commit and a tool fingerprint. The fingerprint is the constant `BootGate::BOOT_TOOLS` (`boot-job-3`, which stands for `docker/job/boot.sh`, because nothing computes a fingerprint of the script yet), a space and the SHA-256 of the image id.

   So main's result from another image, from an image rebuilt under the same tag, or from an earlier boot script, never judges a head;
   `ofMain` also gets the canary at main ([below](#the-probe-canary)), which it runs only when main booted now, never for a result read from the store;
5. only when main is `booted`, it boots the head with `BootResults::ofHead` in the same image id, so main and the head boot in one image even when the tag moves meanwhile;
6. only when the head is `booted`, it runs the canary at the head ([below](#the-probe-canary)); the canary never changes the decision.

| main | head | decision |
| --- | --- | --- |
| not booted | not booted (author not trusted) | the green decision unchanged, with a `head_boot_skipped` line: the round may start |
| booted | failed | `HeadDecision::sentBackFor(FailedBoot)`: `HeadAdmission::FailedBoot` with the redacted reason in `FailedBoot`; it starts no round, like red CI |
| booted | booted or crashed | the green decision unchanged: the round may start |
| failed or crashed | not booted | the green decision unchanged: the gate is off for the head |

A project without `bin/instance` has the gate off: main's boot crashes because main has no harness (before any `composer install`), and a crash is stored only for its 5-minute back-off, so main's tree is read for `bin/instance` again once it has passed. Any `Throwable` from the gate (also a `MainCommit` answer that is not a commit) is logged as the error `The boot gate failed, so the review starts without it.` and the green decision is returned, so a crashing gate never stops the review.

### The boot retries

The table and the rule above judge a head no retry is owed to. Two failures of a head whose CI is green are tried again on the same head. `HeadDecision::bootsAgainAt()` sends it back with the time of the retry:

| failure | retries | wait |
| --- | --- | --- |
| the reason is exactly `no answer within 30 seconds: the server log is empty` (`FailedBoot::isEmptyLogTimeout()`, issue #5401) | one, and only as the head's first | 60 seconds |
| the install ended on a [refused download](#a-refused-download) (`FailedBoot::$downloadRefused`, issue #5968) | up to three | 2, 10 and 30 minutes |

Both count against one budget per head: a refused download gets the wait after the number of retries the head was promised so far, whatever they were for. Any other failure, for example a server exit with an empty log, a timeout with log output or a lock file that does not match, gets no retry. Neither does a head admitted by age.

`BootRetries` reads the state and the count from the head's own ledger lines, so a restart or a relisting grants no extra retry. A promise is a `head_red` line with cause `boot_failed` and a `read_again_at`. The newest one decides, and one written again with the same time counts once:

| state | ledger lines of the head | what the gate answers |
| --- | --- | --- |
| available | no `boot_failed` line; or a `round_queued` line after the newest promise | the head is judged as above, with the retries that are left |
| owed | a promise, and none of the lines named in the other rows after it | before its time the same wait again; then the head boots, unless main waits to be booted again (below), and only `booted` admits it |
| exhausted | after the newest promise, a `boot_failed` line without a `read_again_at` | sent back with that line's reason, not booted |
| spent | a `boot_failed` line without a `read_again_at`, with no promise before it or with a round in between | the head is judged as above, without another retry |

While a retry is owed, a failure earns the next promise only when it is a refused download and a retry is left. Anything else sends the head back: another failure, a crash, a gate that throws, a main that crashes or whose failure is kept for good, an untrusted author and an admission by age. A head the clone cannot fetch yet keeps its retry.

So does a head whose main waits to be booted again, because the head itself was not tried. That is so after two results of main (`FailedBoot::$mainBootsAgain`):

- a refused download (issue #5991);
- the [first empty-log timeout](#mains-first-empty-log-timeout) of its commit and tool fingerprint (issue #6167). The second one is kept for good and sends the head back.

`HeadDecision::keepsItsRetry()` looks at the head again every 60 seconds and keeps the time it was promised, which is what its ledger line names and what `BootRetries` counts, so the wait uses up no retry. The wait has no limit of its own: it ends when main boots, crashes or fails for good.

Because main's download may be refused again and again, the head does not hold the [review cap](lanes.md#the-review-cap-in-the-fill) meanwhile (issue #6133). `SettleHead` has `RoundStarts::noteWaitForMain()` mark the admitted head's lane entry with `ReviewLaneAdmission::startWaitForMain()`. The entry keeps its `ci_finished_at` and its due time, so the head keeps its place.

Every other answer to an admitted head takes the mark away with `endWaitForMain()`: main boots, crashes or fails for good. So a head that waits for its own next retry holds the cap, which is one reason those waits stay under an hour in all. A look that fails before this step leaves the mark as it was for the next one.

A head the lane looks at and does not admit loses the mark in the admission itself: its CI is no longer green, or no review slot is left for it. Limit: when several heads wait for main in one project, the oldest takes the free slot's admission first. The others count against the cap until they are admitted, so with fewer free slots than such heads they can still fill it.

A boot takes minutes, so both writes match the entry's id and the number of the look that admitted the head. They change nothing once a push replaced the entry, also when the same commit was pushed again, or once a later look at it started: that entry and that look decide for themselves.

The reason of that hand-back is the failure the last retry was promised for, then `; its one retry did not recover it: ` or `; the last of its <n> retries did not recover it: `, then what the last try said.

`BootGateTest` covers these answers, and `WatchTickWithFailedBootTest` runs the retries through whole ticks.

### A boot someone asks for

`intakt:review:retry` accepts a head that is parked for a failed boot (issue #5970). `ParkedHeads` in `src/Core/Watcher/UseCase/RetryReview/` recognizes it with `HandedBackBoots`: the newest `head_red` line is the hand-back of exactly this head.

The ask is one more promise: a `head_red` line with cause `boot_failed`, the reason of the hand-back and a `read_again_at` of now. So the head is owed a retry that is due, and the rules above hold unchanged. It boots once the review lane admits it, and only `booted` starts its round.

The promise counts against the same budget. A head whose retries ran out is therefore handed back at once when the asked boot fails. A head parked without a retry gets those that are left if its download is refused. After another hand-back the command may be run again.

A head that still waits for a boot retry (`BootRetries` answers `Owed`: an earlier ask, or a retry Intakt promised itself) gets no second ask. The command only makes it due and runs the tick, and the retry keeps its time. It never sets `retry_requested`.

That flag may be set already: someone asked for a [review retry](forge-contract.md#retrying-a-review), and the boot before the fresh round met a refused download (issue #6132). The failed boot then withdraws the old round, which publishes a `failure`. The flag outlives that withdrawal, so the promised boot, once it passes, starts one fresh round.

Only a published verdict that still stands, other than `error`, stops the round. The command refuses with it during the wait and after the promised boot, because the flag then stays on the withdrawn round.

`HeadLocks::whileFree()` writes the ask under the lock a tick holds while it settles the head. Otherwise a tick that boots the head right then would write its hand-back after the ask and end it. A lock that is taken refuses the command.

`WatchTickWithFailedBootTest` runs the installed command on a parked head: it boots and gets its first round, fails or crashes and stays parked, waits for a review slot, is replaced while it boots, is being booted by a tick, or is asked again while it waits. With `WATCH_TASK_EVIDENCE` set, it writes files that start with `manual-retry`, and files that start with `asked-review` for a review retry that met a refused download.

### A refused download

`RefusedDownload` in `src/Plugin/LocalGitForge/UseCase/BootHead/` reads the end of Composer's log, and only when the job's exit code says that the install failed. It looks at the last exception box, which names the failure that ended the install, joined back from the 80 columns Composer cuts it to. Without a box it takes the last line.

That failure is a refused download when it names a URL on one of the job's registry hosts and says one of these:

- HTTP 429 or 5xx, for a file or a clone;
- a curl or git failure to resolve or reach the host, a timeout or a lost connection;
- curl error 18: the transfer of a file ended before all announced bytes arrived (issue #6138);
- a proxy tunnel that failed with 429 or 5xx. Any other tunnel status, such as the egress proxy's 403, is a host the job may not reach.

The head's code can write that log too, because its Composer plugins run during the install. So the log can only mark a failure for a retry: the outcome stays `failed`, and only a later boot that is `booted` starts a round.

Main's own refused download answers only for [a back-off of 5 minutes](#a-result-kept-only-for-a-back-off); the next ask after it boots main again. Meanwhile a head without an owed retry is reviewed unbooted, as while main does not boot. Tests: `RefusedDownloadTest`, `InstanceBootTest`.

Tests: `tests/Core/Watcher/UseCase/WatchPullRequests/BootGateTest.php` (`persistence` group; also an untrusted author's head booted neither with main nor alone, also when it would fail to boot, its `head_boot_skipped` line, a trust check that throws booting nothing, a skipped boot the ledger refuses booting nothing, a trusted author's head booted, and the container's `HeadGate` being `BootGate`), `tests/Core/Watcher/Domain/HeadDecisionTest.php` and the main commit case of `tests/Plugin/LocalGitForge/BootHeadHandlersTest.php`.

`BootGateTest` also covers the image: main's result kept for another review job image, or for an image rebuilt under the same tag, not reused while the same image's is; main and the head booted in the resolved id; a project without an image booting main and its head in the default boot image, where a head that fails while main boots still goes back; and an unknown image failing the gate.

## The probe canary

The canary checks the probe path after a boot that passed (plan task T58, part 3; [Reviews](../design/05-architecture/07-reviews.md)). `ProbeCanaries` in `src/Core/Watcher/UseCase/WatchPullRequests/` sends Review's `RunProbe` query with Intakt's own fixed probe, `ProbeCanary::SCRIPT` (in `src/Core/Review/Contract/`) as `tests/Probe/IntaktProbeCanary.php`, at the booted commit with main's commit as the harness. The local git forge runs it through `bin/probe` ([Instance and probes](instance-and-probes.md#how-a-probe-runs-at-a-commit)).

The probe requests `/` of the instance `bin/probe` booted and prints `intakt probe canary: the instance answered`. It passes only when it ran, exited with 0 and printed that line as a line of its own. A head's canary runs within a fresh `ProbeBudget::forOneReview()`; main's canary after main's fresh pass gets a budget of its own.

- **After main's fresh pass:** `BootResults::ofMain` runs it only when this worker stored main's fresh result, so a pass read from the store runs none, and of two workers booting the same main only one does. A failure appends the alert `probe_path_broken` (project, `main`, `tool_fingerprint`, `reason`), a pass `main_canary_passed` (project, `main`, `tool_fingerprint`).
- **After a head's pass:** a failure appends `probes_unavailable` (project, change, head, `reason`): the head's reviewers run with probes marked unavailable.
- **The alert for a head:** `probe_path_broken` (project, change, head, `reason`) is appended too when the path is broken: main's own canary for the same `BootKey` failed (`WatcherLedger::mainCanaryFailed` reads main's alert or pass line), or, with that line stored, the install failed on main's unchanged `composer.json` and `composer.lock` (`main_lock_failed`).

- **One run of main's canary:** the row of main's fresh pass is inserted with a claim on it (`canary_claimed_at`). A head whose canary failed (on main's lock file too), finding no stored line for that `BootKey`, runs main's canary only if `MainCanaryClaims` takes over a claim older than `HOLD` (20 minutes, above the install plus probe limits); otherwise it records only `probes_unavailable`, so one main raises one alert.
- **No alert:** a failed install with a `composer.json` or `composer.lock` that differs from main's (`head_lock_failed`), or a failure only the head shows, raises no alert, because the head may have broken its own path.

Known limit: the canary is not part of the boot job. It runs through the local probe sandbox, whose install keeps network access and runs the commit's Composer plugins ([Instance and probes](instance-and-probes.md)). Only a head that passed the gate's trust check reaches it, and the local `review` command's canary runs on a repository the operator picked ([Threat model](../design/05-architecture/14-threat-model.md)). Running that install in an isolated job environment is follow-up #4766.

The reason is the probe step's reason, or `the canary probe ended with exit code <n> without its line: <output>`, scrubbed to UTF-8 and redacted as a log line is. A query that throws is a broken path named by the exception's class and message.

A ledger line that cannot be written is logged as the error `The probe canary could not be recorded, so the review goes on without it.`; nothing the canary does stops the review or sends a head back. A reviewer in a review job runs a canary of its own before its first probe ([Review job](review-job.md#the-probe-tool)), so `probes_unavailable` is a record for the owner, not a note in a reviewer's prompt.

Tests: `tests/Core/Review/Contract/ProbeCanaryTest.php` (the pass rule on both sides) and `tests/Core/Watcher/UseCase/WatchPullRequests/BootGateTest.php`:

- the canary at main after a fresh pass, none after a pass read from the store, and none after a crashed head boot;
- the head's canary in a fresh budget, a failed head canary compared with main's stored canary without running it again, and main's failed canary of another tool fingerprint raising no alert for a head;
- main's canary claimed once: a head canary failing (also on main's lock file) while another worker's main canary runs (forced order) starts no second run or alert, and a claim older than its hold is taken over;
- a passing canary at the head recording nothing, one failing at the head after main's own canary failed with one `probes_unavailable` line and the alert at the head, and one failing only at the head with no alert;
- a Composer failure on main's lock file alerting without asking main again, and one on the head's own lock file not alerting;
- a failing canary at main's fresh pass alerting, a query that throws, a redacted credential, and a ledger that refuses the line.

## In the watcher

`SettleHead` (plan task T58, part 2) passes every head whose CI is green, and every pending head the review lane admitted by age, through its `HeadGate` before anything else, after the withdrawals the head owes.

The one exception is a green head with no matching admission this tick (`SettleHead::waitsForAdmission()`). It is not booted when it holds no approval to lose; the gate then runs once the lane admits it, before its round starts. `StartedRounds::canWaitForAdmission()` says so when the pull request owes no withdrawal and one of these holds for the project, change and commit:

- **No stored round.** A stale or ended round counts as stored.
- **A requested [review retry](forge-contract.md#retrying-a-review)** on a stored round that is over, ended or stale (`StartedRound::waitsToBeRetried()`, issue #6003). A retry is refused while a published verdict stands, so no approval of that round waits with it. The request stays stored until the lane admits the head, for example while it conflicts with main.

A green head that is owed a [boot retry](#the-boot-retries) waits for its admission the same way, also over a withdrawn round. When its boot passes but no round can start (the slots filled meanwhile), the retry stays owed and the head boots again at its next admission.

The promise of a retry is stored before the withdrawal of the head's round. So every settling of a head that is owed one first owes and sends that withdrawal if an earlier settling stopped between the two (`SettleHead::withdrawBeforeTheRetry()`). The head's own owed `round_queued` line is written before that (`RoundStarts::recordQueuedAt()`), so the line of an older round never counts as the retry's.

A failed boot at admission still sends it back and starts no round. A head with any other stored round, an owed withdrawal, an admission by age, or an admission of its own is booted as before, so a previously approved head that stops booting loses its approval without waiting for a slot. The cost is deferred feedback: a head that waits for a slot shows its boot result only at admission.

In the install that gate is `BootGate` (`#[AsAlias(HeadGate::class)]`), which boots a head only when its pull request author is trusted ([above](#the-gate-decision)); any other author's head goes to review unbooted, with a `head_boot_skipped` line.

A trusted author's head runs `composer install` (with the plugins the commit allows) and main's `bin/instance` in a job container, away from the install's home, keys and database ([below](#how-a-commit-boots)). In the test environment `AuthorTrust` is `tests/Core/Watcher/RecordedPullRequests`, which answers trusted only for a recorded pull request with `"author_trusted": true`, so a recording without the key (as the journeys write) boots nothing.

`tests/Core/Watcher/UseCase/WatchPullRequests/WatchTickWithFailedBootTest.php` runs one whole tick of the installed watcher (the container's `WatchPullRequestsHandler`, its `BootGate` and `BootResults`, the boot query handlers and the SQLite ledger) over a `WATCHER_RECORDING` pull request.

Every test scripts the job runner, the image lookup, the panel and the forge's labels and authorship, because the sandbox has no container engine and no forge. A trusted author's green head that fails to boot while main boots leaves `boot_result_computed` (`state` `booted`) and `head_red` with `cause` `boot_failed`, and no `round_queued`. An untrusted author's head in the same tick boots nothing, records `head_boot_skipped` and gets its round.

It also scripts main's install log with a 429 from `codeload.github.com`: main boots once within the back-off and passes after it, the next head boots before its round, and a head with an owed retry keeps it until both boot. With `WATCH_TASK_EVIDENCE` set, it writes main's row and the ledger lines to `main-refused.txt`, `main-recovered.txt`, `main-definite.txt`, `owed-retry-kept.txt` and `owed-retry-recovered.txt`.

Main's harness is scripted to time out with an empty log too: once, after which main boots and the next head boots before its round, and twice, after which main is not booted a day later. Both read the banners of the installed board page. With `WATCH_TASK_EVIDENCE` set, they write files that start with `main-timed-out`.

A third test lets main time out once while a head is owed a retry. The head keeps its one promise, is not booted and holds no review cap until main's back-off ends; then main boots, and the head boots and gets its round. With `WATCH_TASK_EVIDENCE` set, it writes three files that start with `owed-timeout-`.

Its tests with `WhileMainWaits` in their name fill a build slot with a review cap of one. While the head waits for its own retry, no normal build starts. After main's download was refused for more than an hour, one does, and the head gets its round once both boot. The head counts again for its own next retry and while no review slot is free.

`testTheSameHeadPushedAgainWhileMainBootsDoesNotInheritTheWaitForMain` lists a replacement and then the same commit again while main boots for the first push. The first of these tests writes three files that start with `cap-`.

After the failed boot, the same test runs the installed `intakt:lanes:handed-over` on that SQLite database. It lists the head with its full commit and reason; the head's lane entry has no finished mark and is due a year later, and the head was booted once. With `WATCH_TASK_EVIDENCE` set, the test writes both to `hand-back.txt`.

The rest of this section is what `SettleHead` does with `BootGate` as its gate, as `WatchPullRequestsHandlerTest` wires it, for a trusted author's head. A head boots before its round starts and no reviewer runs on a head that fails while main boots. A pending or red head is not booted.

A head that already has a round is booted again whenever the listing names it again, because a head that stopped booting must lose that round's approvals; only a requested retry waits for its admission (above). The boot runs inside the tick, while the head's lock is held.

A `FailedBoot` decision goes back like red CI (`HeadDecision::goesBack()` is true for red CI, cancelled CI and a failed boot), but unlike red or cancelled CI it carries no read-again time (`HeadDecision::isReadAgain()` is false), because a CI rerun can turn red CI green on the same head while it does not change whether the head boots. Only a boot that is retried has one, the time of its next look ([retries](#the-boot-retries)):

1. `HeadsWithoutRound` records it, and `WatcherLedger` writes it as `head_red` with `read_again_at` (the promised time, `null` without a retry), `cause` `boot_failed` (`FailedBoot::CAUSE`) and the redacted `reason`, so a reader tells it from red CI.
2. `StaleVerdicts::noteRefusedHead()` takes the round already started on the refused head itself (`StartedRounds::roundAt()`) and only owes its withdrawal; `SettleHead::withdrawAndHandBack()` then sends it and, in a `finally`, hands a failed boot back (below the steps).

   This runs before the check of the earlier heads and reads no repository, only the round's row, so the withdrawal is owed and sent even when step 3 then throws; otherwise a next boot that passes or crashes would leave the approval on the forge.

   `StartedRounds::oweWithdrawalOnce()` runs one transaction: one `UPDATE` sets `stale` where it is unset, and `verdicts_stale` is written only when that changed the row; a second `UPDATE` sets `withdrawal_requested` and `withdrawal_owed` where `withdrawal_requested` is unset (migration `Version20261114100000`).

   So the withdrawal is owed once per round, also when a move already found the round stale before its head returned (A, then B, then A failing to boot), whose approval may still be on the forge, and that round's `verdicts_stale` is not written a second time.

   Then `StaleVerdicts::withdrawOwed()` sends Review's `MarkVerdictsStale(roundId)` on the command bus for every round of the pull request that still owes its withdrawal, which withdraws an approval already published on the forge ([Review flow](review-flow.md#a-round-marked-stale)), and clears `withdrawal_owed` only after Review took it. So an approved head that does not boot keeps no approval, neither in Review nor as a status on the forge.
3. `StaleVerdicts::noteMovedHead()` checks the rounds of the change's earlier heads with Review, as for any head that moved; those heads booted, so they are not withdrawn. It asks `IdentityAtHead` for each of those rounds, and a repository read that fails there (`ForgeReadFailed`) throws.
4. `HeadsWithoutRound::settled()` removes the pending head unless it waits for its retry, so it is read again only when the listing names the pull request again (a red CI head stays queued instead and is read again every 60 seconds, see [Open pull request listing](forge-contract.md#open-pull-request-listing)).

   For red or cancelled CI, it first has Lanes clear the review lane's finished mark of exactly this commit (`ReviewLaneQueue::clearFinishedMarkOfRedHead()`, [The review lane's queue](lanes.md#the-review-lanes-queue)), so the refused head stops holding the review cap; a failed boot's hand-back in step 2 already cleared it.

Every failed boot that is not retried is handed back to the Maintainer in step 2, with or without a round on the head (issue #5418; before it, only a head without a round was). `HeadsWithoutRound::handBackFailedBoot()` calls `ReviewLaneQueue::handBackFailedBoot()`, which clears the mark, parks the entry for a year and stores the redacted reason ([Lanes](lanes.md#the-review-lanes-queue)). `intakt:lanes:handed-over` then lists the head with its full commit and reason. A push replaces the entry and its reason.

The hand-back runs in the `finally` around `withdrawOwed()`, so a withdrawal Review refuses still leaves the head with its owner: the refusal stays owed and throws, the head stays pending, and the next try sends the withdrawal again. A hand-back the lane refuses throws too and leaves the head pending, so the next tick hands it back.

A reviewed head usually has no lane entry left, because its round start took it and a listing at the same commit queues it no second time. The hand-back then creates the parked entry with its reason (issue #5419), so the Maintainer still gets the head once. An entry of a newer head is left alone.

The hand-back runs inside `PendingHeads::whileStillPending()`. A pull request that a listing closed, or moved to another head, while the old head booted gets no hand-back of the old head.

Red or cancelled CI and a rewritten text withdraw a round without a hand-back. A head that was handed back gets no automatic retry: it waits for a push or for [someone to ask for a boot](#a-boot-someone-asks-for).

Since #4793, the owed withdrawal also keeps its cause. `StartedRounds::oweWithdrawalOnce()` sets `withdrawal_cause` with `withdrawal_owed` (migration `Version20261215161000`, `failed_check` by default), and `withdrawOwed()` sends `MarkVerdictsStale(roundId, cause)`.

The cause is `ci_cancelled` for a cancelled CI run, `text_rewritten` when `StaleVerdicts::noteRewrittenText()` (run between steps 2 and 3, and before a round starts) finds the pull request text of the round's unchanged head rewritten by more than Intakt's own open findings section ([Forge contract](forge-contract.md#open-pull-request-listing)), and `failed_check` otherwise, a failed boot included, so Review's withdrawal says which ([Review flow](review-flow.md#a-round-marked-stale)).

Any failure in steps 1 to 3 (for example a `MarkVerdictsStale` that throws) leaves the head due and backs it off alone through `HeadBackOff`. A `MarkVerdictsStale` that throws is rethrown as `VerdictsWithdrawalRefused` (in `src/Core/Watcher/UseCase/WatchPullRequests/`, the original kept as its previous exception), so the `cause` of the `head_failed` line, and of `head_handed_over` after four failures in a row, reads `Intakt\Core\Watcher\UseCase\WatchPullRequests\VerdictsWithdrawalRefused: Review refused to withdraw the verdicts of the head's round:` followed by Review's own exception class and message; for the command bus's `HandlerFailedException` that is its first wrapped exception (for example Review's `RoundNotFound`). The message leaves out the round id, so the same refusal on two pull requests still reads as the same error to Budget's install-wide failure check. A withdrawal Review did not take stays owed on the round's row, whatever the next boot says: `SettleHead` calls `StaleVerdicts::withdrawOwed()` first on every try for that pull request (a head that boots again, a crashed boot, a head that moved), before the boot and the round start, and a refusal again leaves the head due without a fresh round. A head whose round was withdrawn this way and that later boots gets a fresh round, as a head that returns to a stale round does. Main's boot result and `boot_result_computed` come from `BootResults` as above.

While the network is offline, `HeadBackOff` records nothing for such a failure: the head stays due as it was ([Network outages](network-outages.md#the-watcher-waits-while-offline)).

Tests: `tests/Core/Watcher/UseCase/WatchPullRequests/WatchPullRequestsHandlerTest.php` (`persistence` group: a green head booted with main's harness before its round starts, an untrusted author's green head never booted while its round still starts after its `head_boot_skipped` line, a trust check that fails booting nothing while the round starts, a trusted author's head booted with no `head_boot_skipped` line, a pending or red head not booted, a head that fails to boot recorded `head_red` with its reason and forgotten, not read again until its pull request changes, a failed boot withdrawing the round already started on that head, a withdrawal that fails sent again on the next try also when the head then boots, crashes or moved, no fresh round while it is still refused, a refused withdrawal named as the `head_failed` cause with Review's reason, also through the command bus's wrapper, and as the `head_handed_over` cause after four refusals, a withdrawal taken once not sent again, also when the head fails to boot again, a head that returns (A, B, A) and fails to boot withdrawing its round a move already found stale with no second `verdicts_stale`, that returning head withdrawn although the stale check of the head between throws on a repository read, staying due, and withdrawn once when its next boot crashes or passes, a moved head that fails to boot leaving the earlier head's round to the stale check, a fresh round once the head boots again, a crashed head boot, a main that does not boot, and a gate that throws all still starting the round).

Also there: a head without a round that fails to boot is handed back with its reason and parked a year, and so is a reviewed head, withdrawn at once. A reviewed head whose withdrawal Review refuses is still handed back; its withdrawal stays owed and is sent once Review takes it, with one receipt.

A hand-back the lane refuses leaves the head pending until the next tick hands it back (a reviewed head's withdrawal is not sent twice). Red CI and a rewritten text withdraw a reviewed head's round without a hand-back.

A retried head that conflicts with main is not booted over several ticks and keeps its retry; once the lane admits it, it boots once and starts one round. A head that owes a withdrawal boots without an admission.

For a reviewed head without a lane entry: it is withdrawn, handed back once and not booted again; an insert the lane refuses leaves it pending until the next tick; a pull request closed while the head boots gets no hand-back.

`WatchTickWithFailedBootTest` forces the order of issue #5418 on the installed SQLite watcher: a round opened on head A, A queued again and relisted, its boot failing with a log. The round is marked stale (`failed_check`) and `intakt:lanes:handed-over` lists A once with its reason.

A later passing `instance/boot` CI run and the old round's completion leave that one receipt and the stale mark.

For the completion, the test judges the round with every reviewer approving and has the container's `PublishVerdictHandler` services publish it, given the reviewer-for-loop mode and a recording forge: the forge receives only the withdrawal's `failure`. The same publication on a head that boots gives `success`, so the fixture does publish a decided approval. Red CI and a rewritten text withdraw without a receipt. With `WATCH_TASK_EVIDENCE` set, it writes `reviewed-hand-back.txt` and `reviewed-hand-back-after-success.txt`.

It also forces the order of issue #5419: the same, but A has no lane entry when it is relisted and its boot gives no answer within 30 seconds with a server log. The receipt, the withdrawal and what a later passing status and the old round leave are the same, and A is not booted again.

Also in that order: a withdrawal Review refuses stays owed beside the one receipt and is taken on the next try. Red CI and a rewritten text create no receipt. A head B listed while A boots leaves A without a receipt. A push of B after the hand-back removes the receipt, and B gets its own round. With `WATCH_TASK_EVIDENCE` set, each order writes its own file.

### The published boot hand-over

Where Intakt publishes its reviews (`Watcher/Contract/PublishedReviews`), the pull request shows the hand-back too (issue #5969). After each pass has settled its heads, `RecoverBootHandOver` asks `HandedBackBoots` for every open pull request: is the newest `head_red` line a failed boot of this head without a `read_again_at`, and has no round of the head been queued since? When the forge does not show the answer yet, it queues `PublishBootHandOver`.

A head that still waits for a retry shows nothing, also while [main waits to be booted again](#the-boot-retries), because its line names the time of that retry.

Only the newest hand-over of a head stands, so no two answers overwrite each other's status. A later hand-over by the review lane ([cycle limit](lanes.md#the-published-hand-over), [size](lanes.md#the-published-size-hand-over) or a missed CI start) ends the hand-back, and a later hand-back ends the lane's. Red CI after a hand-back brings no older answer back.

So a head parked by an older release is caught up as well. `PublishBootHandOverHandler` decides again under the change's publication lock. It then posts one comment with the recorded reason and the `intakt/review` status `error`, `This head failed to boot; handed over to the Maintainer`. A verdict of the head published after the hand-back, unless withdrawn, keeps both from being posted.

The head's code can word the reason. `BootHandOverAnswer` therefore redacts it, cuts it from the middle to 10,000 characters and quotes it in a code block without backticks or comment openers. The status never holds it. A reason the secret scan refuses is left out, and the comment names `intakt:lanes:handed-over` instead.

A comment without a reason answers only the hand-back it was posted for (issue #6027). Its marker names that hand-back by the time of its first `head_red` line, never by the reason, because the marker is public. A head that only fails again in other words keeps that time and gets no second comment.

After red CI, a round, a promised retry or another hand-over, the next hand-back of the head is a new one. A comment that left an earlier reason out does not count for it, so the next pass queues its own answer.

Tests: `PublishBootHandOverTest`, `RecoverBootHandOverTest`, `HandedBackBootsTest` and, for the three hand-overs together over several passes, `NewestHandOverTest`. `WatchTickWithFailedBootTest` follows a refused download and a definite install failure from the tick to the published comment and status, with the project in `reviewer-for-loop` mode and a recording forge. With `WATCH_TASK_EVIDENCE` set, it writes both to files ending in `-on-the-pull-request.txt`.

## How a commit boots

The handlers `BootHarnessHandler` and `BootHarnessAtMainHandler` (query bus) live in the local git forge, in `src/Plugin/LocalGitForge/UseCase/BootHead/`, and both call `InstanceBoot`. The boot is a separate job on the job runner ([Job containers](job-containers.md)), not a review job: it needs PHP, Composer and the package registries, where a review job needs a reviewer's CLI.

1. `BootGate` names the image: the project's `review_job.image` (which `intakt:job:build-image --kind=review` builds with the project's PHP), or, for a project without one, the default boot image of the container parameter `ReviewServices::BOOT_IMAGE` (`intakt-boot`, built from `docker/boot/` on the engine's host: PHP 8.5.12 CLI, Composer, `git`, `unzip`, `curl` and the extensions `intl`, `zip`, `bcmath`, `pcntl`).

   `JobImages::idOf()` resolves the tag to its id; an image the engine does not know fails the gate, which the review then starts without. `INTAKT_CONTAINER_ENGINE` is not read, so with the shipped `.env` every project's heads boot in a job.
2. It reads `bin/instance` at the harness commit (the commit itself for `BootHarness`, main's for `BootHarnessAtMain`). A harness the forge names as binary (a NUL byte anywhere) is `crashed` with `bin/instance is a binary file of <n> bytes, not a harness.`, because the forge hands over its size, not its bytes.

   Before the snapshot, a pull request head of a GitHub watch that the clone lacks is fetched (`LocalGitForge::bringHeadIn()`). A head still missing is no crash: its `ForgeReadFailed`, caused by `HeadNotFetched`, goes up through `BootResults` and `BootGate` to the watcher, which waits for the head and tries again a minute later, so no round starts unbooted on it.

3. It takes a detached worktree of the commit in the temp directory, as a review snapshot is taken ([Forge contract](forge-contract.md)), and copies it (links stay links) with the harness into a folder of its own, `var/boot-inputs/boot-<16 random hex digits>` (mode 0700, named like the job), because the engine resolves a mount's source on its own host, where the install's temporary directory may not exist. The folder and the worktree are removed after the job, whatever the outcome.
4. It starts one job in the image id of `BootAt`, with the copied snapshot and the harness mounted read-only at `/input/snapshot` and `/input/instance`, no environment of the install, and egress to the registries only (`repo.packagist.org`, `packagist.org`, `api.github.com`, `codeload.github.com`, `github.com`). The job's limit is the two step limits plus 60 seconds. The job's command is `docker/job/boot.sh`.
5. When the job's [start check](job-containers.md#start-check) failed (`INTAKT_REDUCED_MODE` is set, for example a registry is not reachable through the proxy), the script exits with 89 before anything is installed, which is `crashed` with `The boot job's start check failed, so the commit was not installed.`, because a fault of the infrastructure must never send a head back like red CI (`docker/job/review.sh` refuses a reduced mode too).

   Otherwise it copies the snapshot into the job's work area and runs `composer install --no-interaction --no-progress --no-scripts` there (at most 600 seconds). Composer plugins the commit allows still run, because `symfony/runtime` writes `vendor/autoload_runtime.php` as a plugin and `bin/instance` needs that file.

   Both steps run under `timeout -k 10`: a step past its limit gets TERM, and KILL 10 seconds later, so a process that ignores TERM cannot hold the script until the job's own limit ends the container; `timeout`'s exit code 124 or 137 (its KILL) is the step's time limit.

   Passing the limit is `failed` with `composer install passed its time limit of 600 seconds.`; a composer that cannot be found or executed (exit code 127 or 126) is `crashed` with `composer could not run: ` and the end of its error output, because that is the image's fault, not the commit's; any other failure is `failed` with `composer install failed: ` and that output, marked when it ended on a [refused download](#a-refused-download).
6. Then the script places the harness at `bin/instance`, so nothing the install wrote there replaces it. A `bin/instance` the commit holds (also a symbolic link or a folder) is removed first, so writing never follows a link; a `bin` that is a symbolic link or a file is `failed` without writing anything.
7. It runs `php bin/instance` through `sh -c 'exec "$@" 3>&1 1>&2'` (at most 180 seconds; passing the limit is `failed` with `bin/instance passed its time limit of 180 seconds.`), so the status line of descriptor 3 is kept apart from the log and no log line can pass for it.
8. The step the script reached is its exit code, the cases of `BootStep` in `src/Plugin/LocalGitForge/UseCase/BootHead/`: 80 not prepared, 81 install timed out, 82 install could not run, 83 install failed, 84 `bin` not plain, 85 boot timed out, 86 and 87 the harness exited with 0 or another code, 88 output not cleared, 89 start check failed.

   The commit's code runs as the same user and can write the output directory, but cannot set the exit code of the container's first process, which the script is.

   Before it exits, the script stops every process the commit left running (also once after the install, before it places the harness) with `kill -KILL -1`. That skips the script itself, and no process inside can kill the container's first process; outside a container, as in the tests, nothing is killed.

   It then gives itself back the rights on everything in the output directory (`chmod -R u+rwx`), removes it, and exits with 88 when anything is left. Last, it writes the last 4000 bytes of Composer's error output to `install.log` and the first 4000 bytes of the status line to `boot-status`.

   Those two files only explain the step. The status line is what the harness wrote, and the head's code, which the harness boots in its own process, could have written it too.
9. `InstanceBoot` reads the job's exit code. A job that passed its own limit or was killed for memory is `failed` (`The boot job ended with <cause>.`), so a head that hangs cannot switch the gate off with a crash.

   80, 88 and 89, an exit code that is no step (`The boot job exited with <code>, which is no step of its script.`), or a runner that refuses or fails the job or refuses its output (`JobOutputRefused`, with the runner's reason), is `crashed`.
10. After 86 or 87 it reads `boot-status`. 87 is always `failed`, because the commit's code can write that file and must not turn a failure into a crash: the reason is the one of a failed line of the contract (below), else `bin/instance exited with an error; its status line: <line>` (also for a line the 4000-byte cut broke), or `bin/instance exited with an error and reported no status line.`.

    With 86, exactly `{"status":"ready"}` or `{"status":"ready","mode":"worker"}` (the two lines `bin/probe` accepts) is `booted`; `{"status":"failed","reason":"..."}` or `{"status":"failed","mode":"worker","reason":"..."}` with a non-empty reason is `failed` with that reason; no status line, more than one line, or any other status, key or mode (also `ready` with an undefined mode or an extra key) is `crashed`.

What this does not do: the job container is the whole isolation, so what it holds back is described in [Job containers](job-containers.md#the-container). The watcher's `BootGate` still boots only a trusted author's head ([In the watcher](#in-the-watcher)).

The inputs folder sits under `var/` beside the runner's own output directories (`var/jobs`), the review clones and the prompts. So like every job's mounts it relies on the orchestrator running Docker inside its own container, where the paths it mounts are the paths the engine sees ([Job containers](job-containers.md#the-engine-client)).

The boot reuses the project's review job image when the project names one, and every review image has Composer: a generated one copies it, and one from the project's own Dockerfile gets Intakt's pinned Composer last on its `PATH` ([Job images](job-images.md)).

Any other project boots in `intakt-boot`, which the owner builds by hand (`docker build -t intakt-boot docker/boot`).

`intakt-boot` belongs to the release: after an update that changes `docker/boot/` the owner builds it again, because its fixed name says nothing about the release it came from (the [egress proxy image](job-containers.md#the-proxy-image) does, and Intakt builds that one).

A project whose install needs an extension that image lacks fails on main as on its heads, so its gate stays off rather than sending a head back.

Tests: `tests/Plugin/LocalGitForge/InstanceBootTest.php` covers each outcome through a recording job runner: the image id of `BootAt`, the inputs staged under the inputs folder, the snapshot and main's harness mounted, the registry hosts, every exit code, verdict files the commit planted that do not overrule the exit code, the time-limit, memory and crash cases, the status lines inside and outside the contract, a ready line, no line or a cut failure line with 87 being `failed`, the removed harness file and snapshot.

`tests/Plugin/LocalGitForge/BootScriptTest.php` runs `docker/job/boot.sh` with a stub Composer and checks its exit code: the harness placed after the install, the link and folder cases, files the install planted in the output removed (also in a folder it made unwritable, and with the output directory itself made unwritable), the install and boot limits, a failure line past 4000 bytes cut while the exit code stays 87, a missing snapshot. `tests/Plugin/LocalGitForge/BootHeadHandlersTest.php` covers which harness each query uses, and the commit `MainCommitHandler` answers.

`InstanceBootOnTheContainerTest` boots a head through the container's `InstanceBoot` under the shipped `.env` and checks that one job starts.

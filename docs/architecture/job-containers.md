# Job containers

`Core/Job` runs each job (a build, a check, a review) in a fresh container through the Docker Engine API (plan task T44). A `claude_code` reviewer runs in a [review job](review-job.md) (`ReviewJob`) on an install with a container engine, and the watcher boots each head and main in a boot job (`InstanceBoot`, `docker/job/boot.sh`, [Boot step](boot-step.md)).

 `intakt:check:run` and `intakt:check:main` run a [check job](check-job.md) through it, `intakt:build:run` a [build job](build-job.md). Part 2 added the egress allowlist with a per-job proxy ([Egress](#egress)); part 3 added the [start check](#start-check) and its reduced mode. How this differs from the build loop that developed Intakt is in [Differences from the earlier loop](differences-from-the-earlier-loop.md).

## Surface

- `Contract/JobRunner::run(JobSpec, ?JobWatcher): JobResult`, implemented by `Infrastructure/ContainerJobRunner`. The optional `JobWatcher` is asked while the job runs ([A watched job](#a-watched-job)); only the build job passes one.
- `Contract/JobMountProbe::probeEveryFolder(): list<JobMountProbeResult>`, implemented by `Infrastructure/DockerJobMountProbe` ([Mount probe](#mount-probe)). Each `JobMountProbeResult` holds the folder's absolute path and a failure, `null` when a container saw the folder. `intakt:doctor` calls it through `Server/Infrastructure/JobMountsCheck` when an engine is configured ([Doctor](doctor.md)).
- `JobSpec`: a `JobId`, the image, the command (a `JobCommand`: the program and its arguments, in order), a list of `JobInput` (a host path mounted read-only at a container path), `JobLimits` (memory in bytes, CPUs, run time in seconds), a `JobEgress` and, optionally, a `JobKeptFolder`. It has no environment field, so nothing the orchestrator holds (forge token, signing key, API keys) can be passed to a job.
- `HeldLogin` (`JobSpec::$heldLogin`, optional): the secret values of the login the job signs in with. It is never handed to the job; the runner uses it to keep the login out of the [recorded refusals](#refused-requests). A Codex review job, which gets its login as an input, and a build or Claude Code review job, whose login only its proxy holds, set it.
- `JobKeptFolder` (`JobSpec::$kept`): an absolute host folder, mounted writable at `/kept`, so a job can hand back more than its output directory may hold. The caller makes and removes it, never the runner. Two jobs use one: the dependency install job (`DependencyJobs`) and a check job with a gates cache (`CheckGatesCache`).
- `JobSpec::$optionalOutput` (optional): the name of one output file the caller's result can do without. When the output fits its limits only without that file, the runner leaves it out instead of refusing the output, and `JobOutput::$leftOut` names it (null otherwise, also when the job wrote no such file). Only the build job names one, its [`conversation.log`](build-job.md#conversation-left-out).
- `JobEgress`: `JobEgress::none()` (no network at all, for probe jobs and a check job whose gate names no registry) or `JobEgress::to(EgressHosts)`, the exact host names the job may reach (each kept once).

  A check job passes its gate's registry hosts ([Check job](check-job.md)), a build job its vendor's API and the gate's registry hosts ([Build job](build-job.md)), with the login for its proxy when it has one ([The login gateway](#the-login-gateway)), and a review job its vendor's host alone, for Claude Code with the login for its proxy too ([Review job](review-job.md)).
- `JobResult`: a `JobEnd` (the `JobCause` and the exit code) and the `JobOutput` (the files the job left in its output directory, each a `JobOutputFile` with its name and contents; `files()` lists them, one per name with the last contents winning, and `contents()` reads one by name), the start checks that failed (`failedStartChecks`, see [Start check](#start-check)) and the requests the egress proxy refused (`egressRefusals`, see [Egress](#egress)); the ledger records both too.
- `JobRefused` for a job id that is not 1 to 63 of `a-z`, `0-9`, `.`, `_`, `-` starting with a letter or digit, for a job id that is already running, for a limit of zero or less, for an image that declares volumes, for a kept folder whose host path is relative, and for an input whose host path is relative or whose container path is relative, `/`, or on or under `/work`, `/output` or `/kept` (after `..` is resolved).

  Also for an empty allowlist, and for an allowlisted host that is not a lowercase host name of at most 253 characters with labels of 1 to 63 of `a-z`, `0-9`, `-` (not starting or ending with `-`) and a top-level domain of 2 to 63 letters (so no address, wildcard, leading or trailing dot, port, space or line break).
- `DockerEngineFailed` when the socket is missing, the engine does not answer, refuses a call (with the engine's message) or answers a body this client cannot read (a proxy log whose frames do not add up included).
- `JobOutputRefused` for an output entry that is a link, a folder or anything else but a plain file, or that cannot be read, and for an output of more than 1000 entries or 16 MiB, its optional file not counted (`JobOutputDirectories::MAX_FILES`, `MAX_BYTES`).
- `JobEventNotRecorded` when the ledger refuses the job's end.

## The container

`Infrastructure/JobContainerDefinition::of()` builds the create request and returns it with its start check's mark as a `JobContainerRequest`:

| Setting | Value | Why |
|---|---|---|
| `ReadonlyRootfs` | `true` | nothing outside the work area, the output directory and a kept folder can be written |
| `Tmpfs` | `/work` (`rw,exec,nosuid,nodev,uid=<uid>,gid=<gid>,mode=0700`, the ids of `User`) | `exec`, because Docker otherwise mounts a tmpfs `noexec` and no job could run a script of the project, such as `bin/check` (exit code 126, #6011); the job runs code it is given anyway, so `noexec` would protect nothing. The work area, gone with the container, and only the job's own: Docker otherwise gives the tmpfs the mode of the folder it creates for `WorkingDir` in an image without `/work`, root's 755, and the job could not write (#4700) |
| `Entrypoint` | `/bin/sh -c <docker/job/start-check.sh> intakt-start-check <mark>`, the script's text read from the project folder for each job, and a mark of 32 hex digits from `random_bytes()`, new for every run | the [start check](#start-check) runs before the job's command in any image with a POSIX shell; the image's own entrypoint is not used |
| `Cmd` | the inputs' container paths, `--`, then the job's command | the start check checks each input, then runs the command with `exec` |
| `Env` | `HOME=/work`, `TMPDIR=/work`, `INTAKT_JOB_ID=<id>`, `INTAKT_JOB_OUTPUT=/output` only, with a kept folder `INTAKT_JOB_KEPT=/kept`, and with an allowlist `INTAKT_JOB_EGRESS=<hosts, space-separated>` and `HTTP_PROXY`, `HTTPS_PROXY`, `http_proxy`, `https_proxy` set to `http://egress-proxy:3128`, and `NO_PROXY` and `no_proxy` set to `localhost,127.0.0.1,::1` | a wiped home and own caches per job, no credential; requests to the job's own container do not go to the proxy ([Egress](#egress)) |
| `WorkingDir` | `/work` | |
| `Mounts` | each input as a read-only bind, then the job's own output directory as a writable bind at `/output`, and, only for a job with a kept folder, that folder as the one other writable bind at `/kept`; the output limits of `JobOutputDirectories` apply to `/output` only | |
| `User` | the orchestrator's uid and gid | the job can write its output directory, which only that user can read, and never runs as root |
| `Memory`, `MemorySwap` | the job's limit, both equal | a runaway job is killed at its own limit instead of swapping |
| `NanoCpus` | CPUs times 10^9, rounded; `JobLimits` refuses a value that is not finite, rounds to less than 1 or does not fit a PHP integer | 0 would turn the engine's CPU limit off |
| `NetworkMode`, `NetworkDisabled` | `none`, `true` for `JobEgress::none()`; with an allowlist the job's own internal network `intakt-job-<id>`, `false` | no network at all, or one whose only way out is the job's proxy |
| `CapDrop`, `SecurityOpt` | `ALL`, `no-new-privileges` | least privilege: a job needs no capability and cannot gain one. As a consequence the kernel refuses to exec a file with file capabilities, so the review and generated job images strip them at build ([Job images](job-images.md#the-generated-dockerfile), #4714). Like the proxy's tmpfs ids (#4659), this shows only on a real engine: the step ran on one for #4714, outside the tests, where `frankenphp version` of the release base failed under these options without it and ran with it |
| `LogConfig` | `json-file`, `mode=blocking`, `max-size=10m`, `max-file=3` | the engine can read the start check's lines back and drops none of them, whatever log driver and mode the daemon defaults to; `10m` is the per-file rotation threshold and `3` the number of files kept, so a chatty job cannot fill the daemon's disk (a write can cross the threshold before rotation, so about 30 MB is the aim, not a strict maximum); a job that writes past it rotates the check's lines away, which counts as a failure |
| `Labels` | `intakt.job=<id>`, `intakt.install=<install id>` (added by `DockerEngine::create()`) | finds the job's containers after a crash, and only this install's ([Two installs on one engine](#two-installs-on-one-engine)) |

The container is named `intakt-job-<id>`. Before it is created, the image is inspected (`GET /images/<name>/json`, the name URL-encoded into the path) and a job whose image declares volumes (`Config.Volumes`) is refused with `JobRefused::forImageVolumes()`, which takes the volumes as `ImageVolumes`: a volume the image declares stays writable under `ReadonlyRootfs`, so the job could write outside its work area and output directory. An absent or `null` `Config.Volumes` means none.

## A run

```mermaid
flowchart TD
  lock[Take the job's lock without waiting] -->|busy| refused[JobRefused: already running]
  lock --> sweep[Remove orphaned jobs, and any container of this job]
  sweep --> prepare[Create var/jobs/id, mode 0700]
  prepare --> inspect[Inspect the image]
  inspect -->|declares volumes| volumes[JobRefused: image volumes]
  inspect -->|allowlist| open[Create the internal network, create and start the proxy, wait until it is healthy]
  open --> create
  open -->|stopped, unhealthy or still starting after 30 s| notready[DockerEngineFailed, no job container, no job_ended]
  notready --> failclose
  inspect -->|none| create[Create and start the container]
  create --> wait[Wait for exit, at most the run time left]
  wait --> state[Read the state: OOMKilled, ExitCode]
  state -->|still running, time left| look[Watched job, look due: read the output, ask the watcher; SIGUSR1 when it says wind down]
  look --> pause[Pause one second]
  pause --> wait
  state -->|still running, run time over| kill[Kill, read the state again]
  state --> log[Read the head of the container's standard error]
  kill -->|stopped: cause oom or timed_out| log
  log --> remove[Remove the container]
  kill -->|still running| failed[Remove the container, DockerEngineFailed, no job_ended]
  failed --> failclose[Allowlist only: remove the proxy and the network]
  failclose --> clean
  remove --> refusals[Allowlist only: read the proxy's log, ledger: job_egress_refused]
  refusals --> close[Allowlist only: remove the proxy and the network]
  close --> check[Read the start check's lines from that log, ledger: job_start_check_failed per failure]
  check --> record[Ledger: job_ended]
  record --> read[Read the output files]
  read --> clean[Remove the output directory, release the lock]
```

- The cause is `oom` when the engine reports `State.OOMKilled`, `timed_out` when the container still ran after the run time, and `exited` otherwise. A container still running after the run time is killed, and its state is read once more after up to 10 more seconds: a memory kill found then (the job hit its limit in the last pause, and the kill was answered 409) is recorded as `oom`, any other stopped state as `timed_out`, both with the exit code from that state. A container that still runs after the kill and those 10 seconds fails the run with `DockerEngineFailed`: no exit code and no `job_ended` are recorded, and the container is still removed. The ledger gets `job_ended` with `job`, `cause` and `exit_code`.
- The run time is measured with the `ClockInterface` from the start. After each wait the state is read, and only a state that says the container no longer runs records an end: the wait's own answer never does, because the engine sends the 200 header before the wait ends and reports a wait that failed on its side (a daemon shutdown, a cancelled wait) as `{"StatusCode":-1,"Error":{...}}` while the job still runs. `DockerEngine::waitForExit()` answers true only for a 200 whose body holds an integer `StatusCode` and no `Error`; an `Error`, an empty or unreadable body, a broken connection and the deadline count as no answer. A container that still runs after a wait, with time left, is waited for again one second later, for the time left; only a container that still runs when the run time is over is killed.
- <a id="a-watched-job"></a>A watched job is looked at every 30 seconds while it runs: each wait lasts at most until the next look (at least one second), and a look reads the output directory with the same bounds as at the end and asks `JobWatcher::shouldWindDown()` with that `JobOutput`. When the runner would refuse that output, the look still asks the watcher, through `JobWatcher::shouldWindDownSeeingNothing()`, so an unreadable output skips no look; the refusal at the end still applies.

  When the watcher answers true, the runner sends `SIGUSR1` to the job's first process (`DockerEngine::signal()`, `POST /containers/<id>/kill?signal=SIGUSR1`, which returns true for a 204 and false for a 409, the answer for a container that stopped meanwhile). Only when the engine took it does the runner call `JobWatcher::signalled()`.

  The runner then goes on waiting: the job's command decides how to wind down, and the job still ends, is recorded and hands back its output as any job does. The signal is sent again at each look that asks for it. Waits that break off at once do not bring the looks closer than 30 seconds. A job run without a watcher waits for the whole run time left, as before.
- The container is removed (`DELETE /containers/<id>?force=true&v=true`, so the anonymous volumes it may own go with it) whatever happened after it was created, also when a later call fails. The output directory is removed after it was read, also when reading it fails.
- The output directory is `var/jobs/<id>` under the project folder. A directory of the same id left from an earlier run is removed before the job starts. No other job's output directory is mounted into a job, so a job cannot read another job's output.
- The output is read with bounds checked before anything is allocated, because the job's memory limit does not cover what it writes to the host bind mount and the orchestrator holds the output in memory: the entries are counted as they are listed and refused past 1000, and each file's size is added before it is read and the output refused once the total exceeds 16 MiB. A link in the output directory is refused rather than followed, because the job wrote it and could point it at a file of the orchestrator.

  The job's optional file (`JobSpec::$optionalOutput`) is read after all others, whatever order the folder lists them in, and only into the room they leave: it is left out when it would be entry 1001 or pass the 16 MiB, also by growing after its size was read. A link or a folder in its place always refuses the output: its type is checked before the room for it.

  A look at a running job reads the output the same way.

  Because a watched job is read while it runs and can change a file after any check by its path, each file is opened without waiting (`fopen` mode `rbn`, so a named pipe never holds the read).

  A file is read only when the opened handle and the path, checked again after the open, are both a regular file of the same device and inode (a file renamed away in between is refused too, with the stat warning muted so the error handler does not end the run).

  At most one byte past what the 16 MiB leave is read; a file that grew past them is refused, or left out when it is the optional one.
- Before an output directory is removed (after the run, or by the sweep), every folder under it that is not a link is set to mode 0700, because a job can leave a folder without any permission, which would otherwise stop its own cleanup and every later sweep. Links are never touched: `chmod` would follow one to the file it points at.

## Egress

A job with `JobEgress::none()` (a probe job, or a check job whose gate names no registry) gets `NetworkMode` `none` and no proxy. A job with an allowlist gets two things of its own, both labeled `intakt.job=<id>` and `intakt.install=<install id>`, for the time the job runs (`Infrastructure/EgressProxy::around()`, which `JobContainers::runToEnd()` runs the job's container in):

- **An internal network** `intakt-job-<id>` (`POST /networks/create` with `Internal: true`, `EnableIPv6: false` and the bridge option `com.docker.network.bridge.inhibit_ipv4`), which the engine gives no route out, and which no other job is on. With `inhibit_ipv4` the host gets no address on the network's bridge, so a job cannot reach a service on the host through the gateway address past its proxy; the proxy and the job still reach each other on the bridge.
- **A proxy container** `intakt-egress-<id>` from the release's [proxy image](#the-proxy-image) (Debian's Squid, run as its `proxy` user), on the engine's default `bridge` network and on the job's network under the alias `egress-proxy` (`NetworkingConfig.EndpointsConfig`, two networks at create, which needs Engine API 1.44). It runs with a read-only root, a tmpfs at `/run/squid`, 256 MiB of memory without swap, no capabilities and `no-new-privileges`.

The proxy and the job's container name the job's network by the id its create returned, not by its name, because the engine does not keep network names unique when two are created at once.

The proxy is started before the job's container, and that container is created only once the proxy is healthy: its health check (`bash -c 'exec 3<>/dev/tcp/127.0.0.1/3128'`, every 250 ms during a 30-second start period, which needs Engine API 1.44) passes once Squid accepts connections and, for a job with a login, once the gateway on port 3129 does too.

`EgressProxy::around()` reads `State.Health.Status` through `DockerEngine::health()` every 250 ms, measured with the `ClockInterface`. A proxy that stopped, is `unhealthy` or still `starting` after 30 seconds fails the run with `DockerEngineFailed::proxyNotReady()` (no job container, no `job_ended`), and a state without a health status with `DockerEngineFailed::unexpected()`. The proxy and the network are removed in both cases.

The proxy's own log goes with it. For a review job the failure's message stays in Intakt's log and in the ledger, without the login ([Container engine errors](review-job.md#container-engine-errors)).

The proxy's tmpfs at `/run/squid` belongs to its `proxy` user with mode 0700 (`uid=13,gid=13,mode=0700`, from `EgressProxyDefinition::PROXY_UID` and `PROXY_GID`), because Docker otherwise creates it for root with mode 755 and the proxy could not write its config. The image runs as `USER 13:13` and checks at build that Debian's `proxy` user has these ids.

The proxy is the job's only way out. `Infrastructure/EgressProxyDefinition::squidConfigOf()` writes its whole Squid config, which reaches the container in `INTAKT_EGRESS_SQUID_CONF`; `docker/egress-proxy/entrypoint.sh` (made executable by a `chmod` step of the Dockerfile, whatever mode the checkout gave it) writes it to `/run/squid/squid.conf` and runs `squid -N`.

The config allows exactly one thing, a `CONNECT` to port 443 of a host on the allowlist (`dstdomain -n`, so an address in a request is never looked up to match a name), and ends with `http_access deny all`: a plain HTTP request, another port, an address or any other host is refused with 403. The image holds no allowlist of its own.

A request to the job's own container does not go to the proxy, which would refuse it (#6062): `EgressRoute::through()` sets `NO_PROXY` and `no_proxy` to `localhost,127.0.0.1,::1`, so a test reaches the server it started. That opens nothing, because the job's network still has no other way out than the proxy. `review.sh` unsets both, and `build.sh` appends the host of the [login gateway](#the-login-gateway).

### The proxy image

The proxy's image and the release stay together by the image's tag. `Infrastructure/EgressProxyImage::ready()` names it `intakt-egress-proxy:<digest>`: the name from the container parameter `JobServices::EGRESS_PROXY_IMAGE`, and the SHA-256 of the names and contents of all files in the release's own `docker/egress-proxy/` (`EgressProxySources`). A symbolic link in that folder is refused, so the build context holds no file from outside it.

A job's proxy and the [mount probe](#mount-probe) both ask `ready()`. When the engine has that image, it is used. When it does not, Intakt builds it from the same files (`POST /build`, the engine's classic builder, so the Dockerfile uses no `COPY --chmod`). The first job after an update that changes a source therefore builds the image and waits for it.

An image of an earlier release, or one built by hand as `intakt-egress-proxy` without a tag, is never selected and never removed. Its owner removes it with `docker rmi`.

Only one process builds an image: the others wait on the lock `intakt-image-<image>`, without a time limit of their own, and then use what was built. Nothing of the job exists on the engine yet, neither its network nor its proxy.

**Reviews wait for the image (#6053).** `Contract/ReviewProxy::requireReadyFor(project, tiers)` looks for the release's image (`EgressProxyImage::missing()`, at most 3 seconds) and never builds it. Without the image it queues one `PrepareReviewProxy` on `async`, unless one still waits or runs, and throws `ReviewProxyUnavailable`. A lock keeps two starts at once from queueing two. A worker then builds the image; a failed build is logged as a warning, and the next review that asks queues it again.

`UseCase/PrepareReviewProxy/ReviewProxyCheck` refuses only when a reviewer would run in a job: the install names an engine, and `claude_code` or `codex` answers one of the tiers asked about. Those are the tiers of the round's own panel, or the stored tier of the one reviewer or catch-up. So a round of API reviewers starts although a panel rule adds a reviewer on a CLI to other changes, and a queued reviewer waits also after the panel dropped its tier.

Who answers is the model selection's own rule, read ahead with `TierInvoker::couldAnswer()` ([Capability tiers](capability-tiers.md)). So a tier on an API provider waits only while its `claude_code` or `codex` substitute is the one that answers, and a `codex` tier without any login does not wait while an API substitute answers it. Without substitutes that `codex` tier still waits.

While every provider of a tier with substitutes is out, the tier waits when a `claude_code` or `codex` model is among those a wait brings back. An engine that does not answer, or sources that cannot be read, refuse too, with the reason and no command.

Three places ask with tiers: `RunReviewRoundHandler` before it stores a round, `ReviewProxyWait` before an unfinished reviewer is taken (queued again after 60 seconds, no attempt counted), and `RunCatchUpHandler` before a catch-up review (it stays due).

The watcher's `RoundStarts` does not know the panel before it reads the change. `requireReadyForEveryPanelOf(project)` spares that read only when a CLI answers every tier the project's reviewers can reach (`CliCallSites::sendsReviewersToAJob()`). Otherwise the round's own check decides. Either way a refused head stays due.

That check runs inside the start's transaction, whose rollback also removes the queued build. `RoundStarts` and the escalation's re-review (`ReReviewHeldBack`) therefore queue it again after the rollback with `queueBuildAfter()`.

The board shows `ReviewProxy::problem()`, which queues nothing ([Dashboard](dashboard.md)). It goes by the tiers the configured panels can reach, so it also shows while only some changes need the image. It does not show for a queued reviewer or catch-up whose tier no panel reaches any more.

A refused start and the board name the same `docker build` command, because both take it from `ReviewProxyUnavailable::imageMissing()`. `RefusedReviewOnTheBoardTest` puts one engine that holds only an earlier image behind both (#6095): no round is stored, no reviewer is queued, and the board's button copies the refusal's command. Other tests: `ReviewProxyCheckTest`, `ReviewProxyAdmissionTest`, `ReviewProxyOnTheBoardTest`, `RoundStartsTest`, `EscalateRecurringP1Test`, `RunCatchUpHandlerTest`.

For any other job, a failed build fails the job with `DockerEngineFailed::proxyImageNotBuilt()`: the reason, the build's last 20 lines and the command that builds the image by hand. The next job tries again. The build needs the engine to reach the image registry and Debian's mirrors; what it can reach is in the [threat model](../design/05-architecture/14-threat-model.md#job-image-build-inputs).

### The login gateway

A job whose `JobEgress` holds an `EgressLogin` (a build or a Claude Code review with a login; `JobEgress::signedInWith()` refuses a host outside the allowlist) gets a second listener in the same proxy container: `docker/egress-proxy/login-gateway.mjs`, run by `node` on port 3129. `EgressProxyDefinition` passes the port, the vendor's `https://` origin, the job's pass and the login in the proxy's environment. The entrypoint pipes the pass and the login to the gateway's standard input and unsets the login.

The gateway accepts only a request whose `Authorization` is `Bearer <pass>` (401 otherwise). It replaces that header with the login, drops `x-api-key`, and streams the request and the answer between the job and that one host, whatever host the request names.

With the pass, it forwards only what the login's CLI needs and answers every other request with 403, before it opens a connection to the vendor. For a Claude Code login that is two operations:

- `POST /v1/messages`: a turn of the model, also for the CLI's sub-agents and its web search;
- `POST /v1/messages/count_tokens`: the size of a text, which the CLI asks for before it takes a large file into the session.

**A Codex build (#6218).** An `EgressLogin` with a ChatGPT account id makes the gateway forward `POST /backend-api/codex/responses` alone. It sets the `chatgpt-account-id` header itself and drops the job's own, with its cookies and the `openai-organization` and `openai-project` headers. That operation stands for `POST /v1/messages` in what follows about limits and rejections.

The list is `OPERATIONS` in the gateway, and no setting changes it. The method and the path must match exactly as sent: another letter case, an encoded letter, a slash more or a `..` is refused. A query such as the CLI's `?beta=true` is forwarded and not judged. Neither is the body.

The two of Claude Code come from its version 2.1.354, the version of the job image, run with a made-up token against a local stand-in for the vendor. Its session used `Bash`, `Read`, a sub-agent, `WebFetch` and `WebSearch`. `WebFetch` also asked `api.anthropic.com` whether a domain is safe, through the job's proxy and not the gateway, so that request never carries the login. A review session of the same version, through `review.sh`, sent `POST /v1/messages` alone.

The gateway answers 502 when the vendor cannot be reached or its certificate is not trusted. The image installs Debian's `ca-certificates` for that check. A job without a login gets none of this.

**A vendor limit (#4169).** The gateway sees the vendor's real answer, which the job cannot forge. When `POST /v1/messages` gets a 429, it writes `login gateway: the vendor limits the account until <seconds since 1970>` to standard output, or `with no end named`. The end comes from `retry-after` in seconds, else from `anthropic-ratelimit-unified-reset`.

A 2xx answer to a message sent after the refusal arrived writes `login gateway: the vendor answers the account again`. Only a change of state writes a line, or a later 429 that names an end more than 60 seconds after the one written (or the first end). At most 20 lines about a limit or a rejection (below) are written, so a job cannot flood the log.

**Answers out of order (#6135).** Messages can overlap, and the vendor's answers can overtake each other. The gateway counts the 429 and 401 answers to messages, a repeated one that writes no line too, and remembers the count when it forwards a message. If the count has moved when the answer arrives, that answer changes nothing, whatever its status: it writes no line, ends no limit or rejection and is not counted. The job still gets it unchanged.

After those 20, a 401 that follows a limit, or a 429 that follows a rejection, writes only the `answers the account again` line: the old state ends and the new one is not reported.

`EgressLog::limitIn()` takes the last of the gateway's lines about the account, and `JobResult::$vendorLimit` holds a `VendorLimit` (its `resetsAt`, or null) only while a limit still stood when the job ended.

**A login the vendor rejects (#6078).** When the vendor answers `POST /v1/messages` with a 401, the gateway writes `login gateway: the vendor rejects the login of the account`, once until its state changes. The 401 it gives a request without the pass writes nothing, and neither does a rejected token count.

`EgressLog::rejectsTheLoginIn()` reads it, and `JobResult::$loginRejected` is true only when it is the last of those lines. An answered or limited message ends it when it was sent after the rejection arrived, because the vendor took the login then. A build takes the account out, a Codex one only after a refresh did not help ([Build task](build-task.md#the-account-of-a-build-start)); a review job does not read it.

The gateway judges the status alone. So a command whose own request the vendor answers with 401 for another reason is counted too, unless a message sent after that 401 is answered.

A failure to create the proxy shows no login: `DockerEngine` marks a request's options `#[SensitiveParameter]`, and `DockerEngineFailed::unreachable()` keeps only the message of the HTTP client's exception, whose trace holds the request.

#### The owner's check

Done with a made-up login (Docker Engine 29.6.1, 2026-12-26): in the container of an automated build, a command found the login in no input, environment or command line, while the same search found the branch name. Its request through the gateway came back with the vendor's own `authentication_error`, and nothing was pushed.

No real login has been tried through the gateway, and no session with either real vendor has shown that the operations above are enough. Only the owner can check these.

Nothing in the code waits for the check: an automated build (#5976) and a Claude Code review in a job (#5975) sign in here as soon as an account has a login. So do it before the first of either with a real login:

1. Build the image under a name of its own: `docker build -t intakt-login-check docker/egress-proxy`.
2. Write a file with two lines: any pass, then the real login. Start the gateway with it: `docker run --rm -i --entrypoint node -p 127.0.0.1:3129:3129 intakt-login-check /usr/local/lib/intakt/login-gateway.mjs 3129 https://api.anthropic.com < <file>`.
3. In another shell, set `ANTHROPIC_BASE_URL` to `http://127.0.0.1:3129`, `CLAUDE_CODE_OAUTH_TOKEN` to the pass and, as the job does, `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC` to `1`, then run `claude -p "Run the command date and tell me its output" --allowedTools Bash`.
4. Expect an answer with the date, and `login gateway: listens on port 3129` as the gateway's only output. A 502 means that the gateway got no trusted connection to the vendor, a 403 with `the gateway does not forward this operation` that the CLI needs an operation the list lacks, and the output line `login gateway: the vendor rejects the login of the account` that the vendor refused the login.
5. Run `curl -i -H "Authorization: Bearer <pass>" http://127.0.0.1:3129/v1/models` and expect that 403. Then stop the container and delete the file.
6. Decide whether the vendor's terms allow this use of the login ([what its documentation says](../design/05-architecture/14-threat-model.md#the-login-of-a-build)).

**With a Codex login,** steps 1 and 6 are the same. In step 2 the file has three lines: a pass, the access token and the account id from the login file. The vendor's address that ends the command is `https://chatgpt.com`.

In step 3, set `INTAKT_GATEWAY_PASS` to the pass and `CODEX_HOME` to a new empty folder. Then run the command below. It leaves out the job's `--dangerously-bypass-approvals-and-sandbox`, because no container surrounds it.

```sh
codex exec --skip-git-repo-check --ignore-user-config --model <model> \
  --config 'model_provider="intakt"' --config 'model_providers.intakt.name="intakt"' \
  --config 'model_providers.intakt.base_url="http://127.0.0.1:3129/backend-api/codex"' \
  --config 'model_providers.intakt.env_key="INTAKT_GATEWAY_PASS"' \
  --config 'model_providers.intakt.wire_api="responses"' \
  --config 'web_search="disabled"' --config 'analytics.enabled=false' \
  'Run the command date and tell me its output'
```

Expect what step 4 says, and the same 403 in step 5.

### Refused requests

Only refused requests are logged (`access_log none` for the allowed tunnels and for the health check's connections from `localhost`, then Squid's native format on standard output). The login gateway's [lines about the account](#the-login-gateway) go to the same log. After the job's container is removed, `EgressProxy::around()` reads the proxy's last 1000 log lines (`GET /containers/<name>/logs?stdout=true&tail=1000`, the engine's 8-byte frame headers removed by `EngineAnswer::demultiplexed()`), and `Infrastructure/EgressLog` picks the `TCP_DENIED` lines, for example:

```
1762855200.123      0 192.0.2.3 TCP_DENIED/403 3924 CONNECT outside.example:443 - HIER_NONE/- text/html
```

Each distinct refusal (method and target, a target of printable ASCII, cut to 255 bytes) becomes one `job_egress_refused` event (`job`, `method`, `target`) before `job_ended`, at most 20 per job (`EgressLog::MAX_REFUSALS`).

A Codex review job can put its login in an address it asks for, and the ledger is append-only. A build or Claude Code review job cannot read its login, so for it this is a second fence. So `HeldLogin::redactedIn()` replaces the login in the whole target with `[redacted]` first; only then are equal refusals dropped and the target cut, so a cut inside the login leaves no part of it.

The login is found in any letter case, because Squid logs a host in lower case, and with any of its bytes percent-encoded. It is looked for from every place in the address, because decoding the whole address takes the first letters of a login after a stray `%` or `%3` as part of an encoded byte (#6086). A login the job split or encoded in another way, for example percent-encoded twice, is not found.

The same list (`Job/Contract/EgressRefusal`) reaches the caller as `JobResult::$egressRefusals` (empty for a job without egress), so a caller can read its job's failure from a refusal without querying the ledger; the review job does so for a refused Codex refresh ([Review job](review-job.md)).

Then the proxy and the network are removed by the ids their creates returned (`DELETE /containers/<id>?force=true&v=true`, `DELETE /networks/<id>`, 404 accepted), also when the run failed. Each is removed only once its create succeeded: a run that failed half-way leaves nothing behind, and a create the engine refuses because the name is taken (409) removes nothing, so a same-named proxy or network of another install stays.

A container on an internal network gets no DNS answers for outside names from Docker Engine 25.0.5 on (the fix for CVE-2024-29018); an older engine forwards them, so a job could send data out in DNS queries.

## Start check

Every job checks at start that what it was told it can do works, and runs in a reduced mode that says so otherwise. `docker/job/start-check.sh` (POSIX `sh`, using only shell built-ins, `rm` and `curl`) is the container's entrypoint. It takes the run's mark as its first argument, first turns the shell's `allexport` option off with `set +a` (so an image whose `sh` is bash and whose environment sets `SHELLOPTS=allexport` does not export the script's variables), then unsets `intakt_mark` (so a variable of that name the image exports cannot carry the mark into the job's environment), keeps the mark in that shell variable without exporting it, and shifts it off, so the job's command sees it neither in its arguments nor in its environment. It then runs these checks in order, each one logged to standard error as `intakt-start-check <mark>: <check>: ok` or `intakt-start-check <mark>: <check>: <reason>`:

| Check | What it does | Failure reasons |
|---|---|---|
| `output` | writes a probe file into `INTAKT_JOB_OUTPUT` (`/output`), reads it back and removes it | `cannot write a probe file in <dir>`, `the probe file in <dir> read back differs` |
| `work` | the same in `TMPDIR` (`/work`) | the same |
| `input` | for each input path before `--`: it exists, is readable and, for a folder, can be entered | `<path> is missing`, `<path> is not readable` |
| `egress` | for each host in `INTAKT_JOB_EGRESS`: `curl --silent --output /dev/null --max-time 10 https://<host>/` through the job's proxy; any HTTP answer passes | `<host> is not reachable through the proxy (curl exit <n>)`, `curl is missing, so <host> cannot be checked` |

It writes nothing else: no report file is left in the output directory. It then logs `intakt-start-check <mark>: full mode`, or, when a check failed, exports `INTAKT_REDUCED_MODE` (the failed checks' names, each once, space-separated, for example `output input egress`) and logs `intakt-start-check <mark>: reduced mode: <names>`. A job that runs in its reduced mode therefore finds out from its own environment. Then it runs the job's command with `exec`; without a command (no `--`) it logs `no command to run` and exits with 64. For example, with an unwritable output directory, an unreadable input and a proxy that lets nothing through (the mark shortened here):

```
intakt-start-check 3f9c…: output: cannot write a probe file in /output
intakt-start-check 3f9c…: work: ok
intakt-start-check 3f9c…: input: /input/repository: ok
intakt-start-check 3f9c…: input: /input/memory is not readable
intakt-start-check 3f9c…: egress: api.vendor.example is not reachable through the proxy (curl exit 7)
intakt-start-check 3f9c…: reduced mode: output input egress
```

The result is read from the container's own log, which the job cannot rewrite. After the job has stopped and before its container is removed, `Infrastructure/DockerEngine::standardErrorHead()` reads its standard error (`GET /containers/<id>/logs?stderr=true`, no `tail`), and keeps for parsing at most the first 64 KiB of the engine's answer (`StartCheckLog::MAX_BYTES`, frame headers included); it stops reading once that much has arrived, so a chunk that crosses the limit may still be received, but the bytes past it are dropped, and a frame the limit cuts keeps what arrived of it. `Infrastructure/StartCheckLog::failuresIn()` then takes only the complete lines that start with `intakt-start-check <mark>: ` for this run's mark, up to the first `full mode` or `reduced mode: <names>` line. The script logs that line before it runs the job's command with `exec`, so everything the job prints after it (a forged `full mode` line included) is ignored, and the job, which starts only after it, cannot change the lines before it. The job never learns the mark, so a line it prints cannot carry it: if the engine dropped the script's own lines (the job's explicit logging configuration, `max-size` and `max-file`, rotates the `json-file` log while the job floods its standard error, and rotation can remove the start-check lines), the head holds no marked mode line and the check reads as failed, never as passed. The run records one `job_start_check_failed` event (`job`, `check`, `reason`) per failure before `job_ended`, at most 20 per job (`StartCheckLog::MAX_FAILURES`):

- each `<check>: <reason>` line before the mode line whose reason is not `ok` (and does not end in `: ok`, as `input: <path>: ok` and `egress: <host>: ok` do) is a failure of that check, its reason cut to at most 255 bytes, never inside a character;
- a line that is not `output`, `work`, `input` or `egress`, a colon and a space and a reason of valid UTF-8 without control characters (so `/input/café` passes) is a `log` failure naming the line's number in the log;
- a log without a marked mode line (empty, cut before it, a check that never ran, or the check's lines rotated away) is a `log` failure (`no mode line in the first 65536 bytes of the log: the check did not finish, did not run, or its lines were rotated away`), never a pass;
- a mode line that does not name exactly the checks that failed before it (`full mode` after a failure, or `reduced mode:` with other names) is a `log` failure as well.

An engine that refuses the log call fails the run with `DockerEngineFailed`, as any other refused call does. A missing `docker/job/start-check.sh` fails the run with Symfony Filesystem's `IOException` before the job's container is created.

## After a crash

Each run holds a lock named after its job (`intakt-job-<id>`, Symfony Lock on the shared `FlockStore`, without expiry) from before its container is created until it is removed. A file lock ends with its process, so a job whose lock is free has no living orchestrator process.

`Infrastructure/OrphanedJobs::removeAll()` lists the containers labeled `intakt.job` (`GET /containers/json` with a label filter), tries each job's lock without waiting, and for each free lock removes the container and its output directory and records `job_container_removed` (`job`, `container`); a job's proxy carries the same label and goes the same way. It then lists the networks labeled `intakt.job` (`GET /networks` with a label filter) and removes each one whose lock is free, recording `job_network_removed` (`job`, `network`), after the containers, because the engine removes no network a container still uses. Last, it removes every `var/jobs/<id>` directory whose lock is free. A busy lock is skipped: that job is still running. A label that is not a valid job id is ignored, since Intakt did not write it.

Every run calls it before it starts its own container, so the next job cleans up after a crash. The run passes its own job id (`removeAll(JobId)`): since it holds that job's lock and has not created its container yet, every container and network of this install labeled with that id is a crashed run's and is removed without the lock (`job_container_removed` and `job_network_removed` as well).

Otherwise the engine would refuse the names `intakt-job-<id>` and `intakt-egress-<id>` with 409 Conflict and a retry of that job would fail. `php bin/console intakt:job:sweep` runs it on demand and lists the containers it removed (the networks it removed are in the ledger only).

The sweep leaves the kept folders (`JobKeptFolder`) alone, because their caller owns them. The next check job removes the gates cache folder of a killed check, by that folder's own lock ([The gates cache store](check-job.md#the-gates-cache-store)). The next install of the same lock files and platform removes a leftover install folder.

### The sweep at start

A restart, an update or a host reboot ends the workers before they can remove their jobs, and the next job of each id would only clean up when it runs. So `docker/entrypoint.sh` runs `intakt:job:sweep --no-interaction` once, in the foreground, after the migration and the container rebuild and before the web server and any consumer start, when `INTAKT_CONTAINER_ENGINE` (read as `bin/console` sees it, `.env` files included) is `docker` ([Container image](container-image.md)).

A failed sweep ends the start with its reason; any other value skips the sweep.

The lock check above still applies, so a job another live process holds keeps its container, proxy and network. `tests/Core/Job/SweepJobContainersOnSqliteTest.php` shows an orphaned container, proxy and network removed and a held job's kept, with the removals in the install's SQLite ledger.

### Two installs on one engine

Locks are per install, so a lock alone cannot tell another install's live job from an orphan. Every job container, proxy and network therefore carries `intakt.install` with the install's id, and both sweeps (at start and before each job) take only resources labeled with this install's id. Another install's are never removed, also without any lock held and also when the job id is the one this run holds.

The id is 32 hexadecimal digits from `random_bytes()`, kept in the file in `JobServices::INSTALL_ID_FILE` (`var/data/install-id`, beside the database on the image's volume, so it survives an update and a new container; `%kernel.share_dir%/install-id` in tests). `Infrastructure/JobInstall` makes it on first use, writing it aside and linking it into place, so of two first starts only one id lands. It is not a setting.

A file that is unreadable or holds anything else fails every engine call that needs the id with `DockerEngineFailed::installUnknown()` and is never replaced: a new id would turn this install's leftovers into another install's, which no sweep removes.

A resource without `intakt.install` predates the label. During a rolling upgrade on a shared engine it may be a live job of an older install, whose locks this install cannot see, so neither automatic sweep takes it.

The reverse is not protected: an install that predates the label sweeps every resource labeled `intakt.job` and checks only its own locks, so while it still runs on a shared engine it can remove a live job container, proxy and network of an upgraded install.

On a shared engine, every older install's workers must stop (or finish their jobs and stop) before an upgraded install starts jobs there.

The older installs stay stopped (no restart, no manual sweep) while upgraded jobs run: a restarted older install sweeps at start even without workers. A rollback to a version without the label needs the same order the other way: every labeled install's workers on that engine stop before the older version starts, because its sweep runs at start.

`intakt:job:sweep --legacy` (`SweepScope::WithUnlabeled` through `removeAll()`, `DockerEngine::jobContainers()` and `jobNetworks()`) adds the unlabeled resources, still only while their lock is free; the owner runs it once after every install on the engine runs this version. An unlabeled leftover that holds the name of a job this install runs makes that create fail with 409, as another install's would.

Names stay `intakt-job-<id>` and `intakt-egress-<id>`. When two installs run a job of the same id at once, the engine refuses the second create with 409 and that run fails; nothing of the first install's is removed ([Egress](#egress)). `SweepJobContainersOnSqliteTest` keeps another install's container, proxy and network and an unlabeled orphan in the start sweep, and keeps another install's while removing the unlabeled orphan with `--legacy`; `ContainerJobRunnerTest` covers the refused creates.

## Mount probe

The engine looks for a bind mount's source on its own host, so a job folder that is not mounted at the same path there only shows when a job fails with `bind source path does not exist` (#4713). `DockerJobMountProbe::probeEveryFolder()` checks each folder of `DockerJobMountProbe::FOLDERS` (the `var/` folders the [user manual](../reference/user-manual.md#running-intakt-in-docker-with-job-containers) lists, under the project folder) in turn:

1. It writes a marker file `.intakt-mount-probe-<run>` into the folder, holding a token of 32 hex digits and a newline. The run id (16 hex digits) and the token come from `random_bytes()`, new for every folder and every probe, so two probes at once never meet.
2. It creates the container `intakt-mount-probe-<run>` from the [egress proxy image](#the-proxy-image), with the folder as its only mount, a read-only bind at the same path. The entrypoint is `/bin/sh -c 'IFS= read -r seen < "$1" && [ "$seen" = "$2" ]' intakt-mount-probe <marker> <token>`.
3. The container runs with the orchestrator's uid and gid, `ReadonlyRootfs`, `NetworkMode` `none` with `NetworkDisabled`, `CapDrop` `ALL` and `no-new-privileges`, and is labeled `intakt.job=mount-probe-<run>`. The probe holds that job's lock (`JobLocks`, taken without waiting) from before the create until the removal, so the [sweep](#after-a-crash) leaves a running probe alone and removes one a crash left behind.
4. It starts the container, waits at most 30 seconds and reads its state.
5. It removes the container and the marker, also after a failure.

A folder that does not exist is reported as `the folder does not exist` and is never created, because the classes that own these folders create them owner-only.

Any other failure is the message of `DockerEngineFailed` (the engine's refusal with its message, an engine that does not answer), of Symfony Filesystem's exception when the marker cannot be written or removed, of Symfony Lock's exception when the lock store fails, `the lock of <job> is held by another process`, `marker not found` when the check exits with anything but 0, or `the probe container did not finish within 30 seconds`. A failure never stops the folders after it.

The image is asked for once, before the first folder. When it cannot be built or the engine does not answer, `probeEveryFolder()` throws `DockerEngineFailed` and probes nothing, because that failure says nothing about a folder.

A job that meets such a folder fails with the engine's refusal. `DockerEngineFailed::refusedTheContainer()` is true for a refused create or start only, so a caller knows that none of the job ran and may run it again. Only the check job does, without [its gates cache](check-job.md#the-gates-cache-store).

`tests/Core/Job/JobMountSourcesTest.php` keeps `FOLDERS` equal to the folders the job-building classes take from their settings.

## The engine client

`Infrastructure/DockerEngine` talks to the Engine API version 1.44 (Docker Engine 25 or later; 25.0.5 or later for a job with an allowlist, see [Egress](#egress)) over the Unix socket in the container parameter `JobServices::DOCKER_SOCKET` (`/var/run/docker.sock`, set in `config/services.yaml`), through Symfony HttpClient with `bindto` set to the socket, which the curl client uses as its Unix socket. A missing socket fails at once with its path, because the curl client would otherwise read `bindto` as a network interface. The orchestrator runs Docker inside its own container, so the paths it mounts are paths the engine sees. The same client builds job images (`POST /build`, see [Job images](job-images.md#the-build)).

Tests run against `tests/Core/Job/FakeDockerEngine.php`, a `MockHttpClient` callback that answers the same calls (the image inspection, the networks, the framed proxy log and the job's framed standard error included, each only for the streams the call asks for) and plays a job by writing into the output directory the create request mounts, because the build sandbox has no Docker daemon; unless a test sets the job's standard error, it answers a passed start check (`intakt-start-check <mark>: full mode`, with the mark the create request carries in place of `FakeContainerLogs::CHECK`, so a test tells the script's lines from lines the job forges). No test has run against a live engine yet. `tests/Core/Job/EgressProxyTest.php` checks the proxy's Squid config and reads refusals from lines in Squid's native log format. `tests/Core/Job/StartCheckScriptTest.php` runs the real `docker/job/start-check.sh` with `sh -c` as the entrypoint does, on temporary folders and a stand-in `curl`, `tests/Core/Job/StartCheckLogTest.php` reads well-formed, cut, forged, unmarked and malformed logs, and `tests/Core/Job/ForgedStartCheckOnSqliteTest.php` shows a forged pass stored as the failure in the install's SQLite ledger.

For a mount probe the fake refuses a bind source a test names with the engine's `bind source path does not exist` message, and passes the check only when the marker the entrypoint names is in the container's one mount and holds its token (`FakeMountProbes`). `tests/Core/Job/DockerJobMountProbeTest.php` runs the probe against it and runs its check with the host's `/bin/sh`.

`EgressProxyTest` also reads a refused target that holds the job's login, with the length cut before, inside and after the login. `ContainerJobRunnerTest` shows neither the ledger nor the result holding it, and `Contract/HeldLoginTest` covers the login's spellings.

`tests/Core/Job/EgressProxyTest.php` also checks that the image runs as the ids that own `/run/squid` and installs `ca-certificates`. The proxy image ran on a real engine for #4659, outside the tests: it started, and refused a host off its list with 403.

`tests/Core/Job/LoginGatewayTest.php` runs the proxy's real entrypoint and gateway before a local stand-in for the vendor (`LocalEgressProxy`, which skips without `node`) and speaks to it over a plain socket.

It covers the operations forwarded and refused, a request without the pass, the swapped headers, a streamed, a given-up and a broken-off answer, a vendor that is down, the lines about a vendor limit and a rejected login, an older answer that arrives after a refusal, and a start without a usable pass and login.

The work area's ids ran on a real engine for #4700, outside the tests, in an image without `/work`: with `rw,nosuid,nodev` alone the start check failed `work` in the PHP probe of `intakt:job:build-image`, and with the job's ids and mode 0700 the check passed in full mode.

The need for the work area's `exec` comes from a run that issue #6011 records, made on a real engine before the option was in this code: release v0.5.39 without `exec` ended `bin/check` with `Permission denied` and exit code 126, and with `exec` added and nothing else changed `bin/check --fast` ran all its gates.

With `exec` in this code, one build job ran on a real engine ([the owner's check](#the-owners-check)), but that run does not record a file run from the work area. `ContainerJobRunnerTest` checks only that the create request names `exec`, because the fake engine mounts nothing. The proxy's tmpfs keeps `noexec`, because it only holds a config.

# 8. When something goes wrong

*Chapter 8 of 9 in [the Intakt user guide](README.md).*

## A review that will not finish

It is Friday afternoon. A review started half an hour ago, and one reviewer still shows as running. This chapter lists common surprises.

## First steps

1. In the folder with Intakt's `compose.yaml`, run `docker compose exec intakt php bin/console intakt:doctor`. It works even when the dashboard does not start, and it changes nothing.
2. Read its six lines: the web server (the dashboard answers), the worker threads (a worker is ready to take a request), the server metrics (its figures can be read), the Mercure hub (live updates work), the workers (the background workers that move reviews and builds run) and the forge (the GitHub App works). Each says `pass`, or `fail` with the problem and, after `fix:`, what to do. Fix those first. The forge line also fails when you cleared only `GITHUB_APP_ID`: to run without a GitHub App, empty all three App settings.
3. Open **You** in the menu. Anything only you can decide shows up there, oldest first. If it says **Nothing needs you**, see the cases below.

![The Waiting on you page: the octopus above "Nothing needs you, Intakt keeps building and reviewing. When it needs a decision, it shows up here", then the sections Meanwhile, "No review is running now", and You handled today](../assets/guide/waiting-on-you.webp)

## Why a task did not end in a merge

- **What you see:** a task has no pull request, or an unmerged one.
- **Why:** each such outcome records a cause: `no_progress` or `ceiling` (over its allowance), `failed_checks` (a refused bundle, a failed check, or a bug fix without a working regression test), `conflict` (with main), `question`, `review_cycles` (rework runs or review cycles used) or `protected_paths` (waits for the owner). A failed clone, a mirror failure or a refused push records none.
- **What to do:** a task out of rework runs gets a **You** item with its cause, noting the label `intakt:needs-you` and comment once written. Else run `php bin/console intakt:ledger:events` and read `cause` in the failed `build_step_ended` row, the `asked` step before `task_parked`, `task_needs_person`, `owner_asked` or `review_cycles_handed_over`.

## Intakt stops at start with "not a log level"

- **What you see:** Intakt does not start; the output says "INTAKT_LOG_LEVEL is set to a value that is not a log level: use one of emergency, alert, critical, error, warning, notice, info, debug."
- **Why:** `INTAKT_LOG_LEVEL` holds something other than one of those levels in lower case, or is empty. The message omits the value, so a key set there by mistake is not printed.
- **What to do:** set `INTAKT_LOG_LEVEL` to one of the listed levels (`warning` is the usual one, `info` shows more), or remove it from `.env.local` and your environment to get `warning`, then start Intakt again.

## The setup wizard says no provider has a key

- **What you see:** step 3, **Add an AI account**, says "No provider has a key yet", with lines such as Provider "openai" is disabled: set OPENAI_API_KEY to enable it.
- **Why:** no provider has a key, so no reviewer can run.
- **What to do:** add a key as in [chapter 3](03-your-first-real-review.md), then restart Intakt.

## The setup wizard refuses your key

- **What you see:** "The provider refused the key", or "The key has the form of no listed provider".
- **Why:** the provider said no, or the text is not a whole key of a provider Intakt knows.
- **What to do:** copy the whole key again from the provider's page and check it is still valid.

## A reviewer reads Blocked

- **What you see:** **Blocked** beside a reviewer, with a reason such as "Every provider of the tier is out: anthropic for 300 s."
- **Why:** every account of that provider cools down after a rate limit or failed calls, and the tier has no substitute.
- **What to do:** wait, or add a second account or a substitute ([chapter 7](07-keys-providers-and-costs.md)). The demo instead fails at once: "The AI provider is busy", exit 1.

## A reviewer reads Failed

- **What you see:** **Failed** with a plain reason, such as "stopped at its output limit" or "the model endpoint could not be reached".
- **Why:** no usable verdict came, even after one more try (an unreadable answer, say); a timed-out review job fails at once, even offline. It never approves.
- **What to do:** for the output limit, raise the tier's `max_output`; for the endpoint, check your network and the provider's status. Then start the next round.

## Main does not boot: "Operation not permitted"

- **What you see:** the boot gate says main of your project does not boot, and its log shows `exec: /usr/local/bin/frankenphp: Operation not permitted` (or another program's name).
- **Why:** a job runs with no capabilities, and the kernel then refuses to start a program that carries a file capability. Review images built by an older Intakt kept the one FrankenPHP's base image gives `frankenphp`.
- **What to do:** build the review image again with `php bin/console intakt:job:build-image --kind=review` (the same arguments as before, [Job images](../reference/user-manual.md#job-images)); its last step removes file capabilities from every program on its `PATH`. If that build stops with `file capabilities left on: <files>` or `getcap failed on <file>`, the image's `setcap` or `getcap` did not work on that file: fix it in your Dockerfile and build again.

## The network is down

- **What you see:** a start is refused ("offline"), or a reviewer shows **Waiting for the network** and its interruptions.
- **Why:** offline, nothing new starts and a cut-off reviewer waits, then resumes its conversation.
- **What to do:** wait. Start a refused start again; the rest goes on by itself.

## The round ends with "no outcome in time"

- **What you see:** the review ends blocked with the reason "no outcome in time".
- **Why:** the round did not end within its upper wait. Most often no background worker was running.
  Rarely, its verdict step failed and was parked behind over 500 other messages, so Intakt waited instead of reporting "the judging failed".
- **What to do:** the container runs its workers for you. Outside it, start one with `php bin/console messenger:consume async`, then review again.

## The cost reads "unknown"

- **What you see:** "Cost: unknown, no price for" and a model name.
- **Why:** you set no price for that model.
- **What to do:** add it under `budget.prices` ([chapter 7](07-keys-providers-and-costs.md#reading-the-cost)).

## A finding you expected is not on the list

- **What you see:** a reviewer mentioned a problem, but it is not under To fix.
- **Why:** the finding quoted code that is not in the change, so it was dropped, or the owl deferred or rejected a P3.
- **What to do:** look for its card marked **Quote not found in the code** or **Dropped**, and open **Quoted code**.

## Your agent cannot start a review

- **What you see:** an MCP error when your agent calls `start_review`.
- **Why:** the token is missing or wrong, or writes are off.
- **What to do:** on the demo, export `INTAKT_MCP_TOKEN` again ([chapter 5](05-let-your-agent-drive.md)). On your own install, set `MCP_OWNER_ACCESS=mcp_tool_write` and `MCP_OWNER_TOKEN` in `.env.local`.

## You want to know which part of Intakt is failing

- **What you see:** reviews stall, or the Projects page shows a red broken count beside **Health**.
- **Why:** a part of Intakt itself is broken: the web server, the live-update hub, the GitHub connection or an account's Codex login.
- **What to do:**
  1. Open **Projects**, then **Health**. The broken count on Projects comes from Intakt's last background check (opening Health does not update it), so it can be a minute old; before the first check it shows none.
  2. Read the red rows first. Each gives the cause, since when it fails, and a fix when there is one. For the server and GitHub rows, **See it on the board** shows the server figures, also on a phone.
  3. Fix it as the row says; the row turns back once the part answers. While a project is watched, the page refreshes itself about once a minute. With none watched, Health is fresh each time you load it, and the count on Projects updates with the next background job.
  4. A fixed login turns grey, never green: the page makes no model call to prove it works. A login the AI vendor refused stays red while Intakt waits to try again, then turns grey, and red again if that try is refused.

## The dashboard is slow

- **What you see:** pages take seconds to load.
- **Why:** the server is busy, or GitHub answers slowly: about once a minute, loading the board checks the GitHub App connection and can wait up to 15 seconds, even when the server's figures look fine.
- **What to do:** look at the row of server figures under the board: busy and idle threads, waiting requests, worker restarts, the hub and the forge. A figure that reads `down` says why it could not be read. Inside the container, `php bin/console intakt:server:status` shows the server's figures; `php bin/console intakt:doctor` checks the forge and says what to fix.

## A check before a push stops with one error line

- **What you see:** `intakt:check:run` or `intakt:hand-back:check` prints a single error line and exits with 1, with no stack trace.
- **Why:** either the project's mirror holds an `info/attributes` file (git reads it over every other attributes source, and nothing turns it off), or, for `intakt:check:run`, the ledger could not record a job event.
- **What to do:** for the first, remove the file named in the message from the mirror and run the command again. For the second, fix the reason in the message (for example a full disk) and run it again.

## A step stops because the disk is low

- **What you see:** a mirror update or a build clone stops with "holds new work", naming the folder, the free space and the floor. While the disk of the mirrors folder or of a project's mirror is low, the Status page (`/lanes`) says "New work is paused" too.
- **Why:** that disk is below `disk.min_free_bytes` or `disk.min_free_inodes`. Intakt starts no new work there, so nothing fails half-way. A watched pull request held this way waits, not counted as failing.
- **What to do:** free space on that disk, then run the step again. Of Intakt's own folders, remove only build folders no build still uses.

## Docker says the container is unhealthy

- **What you see:** `docker ps` or `docker inspect` shows Intakt as `unhealthy`.
- **Why:** the health check failed three times in a row: the dashboard did not answer, the live-update hub reported a problem, no worker was ready to take a request, or the server's figures could not be read.
- **What to do:** run `docker compose exec intakt php bin/console intakt:doctor`; each `fail:` line names one problem and what to do. `docker compose exec intakt php bin/console intakt:server:health` shows what the health check itself sees: each `unhealthy:` line names one problem and why.

## The dashboard says "Open the dashboard on localhost"

On another device, the server's address shows a page asking you to open the dashboard on localhost. The dashboard has no login, so by default it answers only `http://localhost:7781` (or your `DASHBOARD_PORT`) on its machine: another address could let a page you visit act for you ([adding a name](../reference/user-manual.md#behind-a-reverse-proxy)).

1. On the machine that runs Intakt, open `http://localhost:7781`.
2. From another device, open a tunnel first: `ssh -L 7781:localhost:7781 you@your-server`.
3. Keep that terminal open and open `http://localhost:7781` on the device.

With another published port, say 8080, use it in all three places: `http://localhost:8080` and `ssh -L 8080:localhost:8080 you@your-server`.

## The page waits for live updates

- **What you see:** a held button notes "Connecting to live updates…", then "No live connection, so this waits."; or a red line "Live updates can't connect."
- **Why:** the page has no live connection.
- **What to do:** follow it, then reload: open `http://localhost:7781`, or set `MERCURE_PUBLIC_URL` as it says and restart Intakt.

## The demo run did not play

`/demo` already says when the run cannot play: in place of **Play the demo run** it shows the reason, such as "No demo recording is installed" or "The demo run is in the ledger", and what to do.

After **Play the demo run**, "The demo run is starting" shows above the title, then changes to "The demo run did not play." with a reason.

- **What you see:** that line, with a reason such as "The demo recording could not be read.", "Another Play or a demo removal is running.", "An earlier Play has already played the run." or "Another review in the ledger already used a model call of the demo recording."
- **Why:** the reason says it. File names are only in the install's log. The model call reason means a review in your ledger (of another project, or of another recording you played) already has a model call id this recording uses, so the review list has no run of it.
- **What to do:** fix what the reason names.
  - **Another Play or a removal is running:** wait until it has ended, reload the page and press Play again.
  - **An earlier Play has already played the run:** follow it in the review list.
  - **Another review used a model call, and it was an earlier demo run of another recording:** remove the demo project with `intakt:demo:remove`, then press Play, which creates it again.
  - **Another review used a model call, and it is another project's review that must stay:** install a recording made with other model calls. The log names the call.
  - **You removed the demo project with `intakt:demo:remove`:** press Play again. It creates the project again.
  - **The page still shows the completed run after a removal:** reload it. A page that opened after the refusal does not show it.

## A page says "The form token is missing or wrong"

- **What you see:** after pressing a button, a page with that sentence and "Go back, reload the page and press the button again."
- **Why:** the dashboard could not match the press to the page that showed the button, for example a page from another browser session. Nothing happened.
- **What to do:** do what it says: go back, reload, press again.

More cases, and the exact wording of every reason, are in the [complete reference](../reference/user-manual.md).

## Trying the install the way a stranger does

`bin/install-check` runs, in a temporary folder, every command of the README's install block as written, including its `git clone` (of the repository you name). Then it plays the demo run in a browser and checks every dashboard page. When the clone has `bin/journey-check`, it removes the played run and, if that worked, walks the journeys. A `cd` carries to the next README line. Its commands never see your checkout, your keys or a GitHub token.

When you have set `ANTHROPIC_API_KEY` or `OPENAI_API_KEY`, it also runs one review with that key: it writes the key to the clone's `.env.local` and starts the container again, as the README's key path does.

```
bin/install-check                     # the GitHub repository's default branch
bin/install-check .                   # the repository you are in, for trying a change
```

It prints one line per step (`passed`, `failed` or `skipped`) and, under a failed step, the last lines of its log, with keys, the MCP owner token, and any user, password, query or fragment in an address shown as `[redacted]` (from an address's `?` or `#` the rest of that line is hidden with it). It exits 0 when every step passed, 1 when a step failed (also a step that ran longer than 30 minutes, which is stopped with everything it started, or containers that would not stop) and 2 when it could not run (no `docker compose`, a clone that fails, a README without the install block) or could not report. It needs Docker, Node.js 22, Playwright and `setsid` (part of util-linux on Linux), and port 7781 free. The logs, the screenshots and `report.json` are kept in `var/install-check/<date>-<time>-<6 hex digits>/`. The containers are stopped and the clone is removed at the end, also when a step failed. Each run has its own Docker Compose project, so it never stops or removes another install's containers.
A check that could not run still exits 2 and writes `report.json`, with one failed step `could not run`, so a reporting run files a task for it too. A later run that gets as far as the install commands closes that task, even when one of them fails.

When `GITHUB_REPOSITORY=owner/name` and `GH_TOKEN` are set, the check reports itself through `bin/journey-alarm`: one urgent task per failing step, updated while the step keeps failing and closed when it passes again. An install command is known by its place in the README block; after adding or removing one, the next run in which every install command passes closes the tasks of steps it no longer has.

The check only updates or closes tasks the token's account opened. A workflow's or a GitHub App's token also needs `INSTALL_CHECK_ALARM_ACCOUNT`, the account the issues are filed as (for example `github-actions[bot]`); without it the check files nothing and exits 2 ([details](../architecture/install-check.md)). Without `GITHUB_REPOSITORY` it only prints.

The `install-check` workflow also runs it daily and by hand.

Next: [Running it for a team](09-running-it-for-a-team.md)

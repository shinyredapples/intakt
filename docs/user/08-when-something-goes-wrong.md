# 8. When something goes wrong

*Chapter 8 of 9 in [the Intakt user guide](README.md).*

## A review that will not finish

It is Friday afternoon. You started a review half an hour ago, and the page still says one reviewer is running. Nothing looks broken, but nothing moves either. Most surprises in Intakt have a reason written on the screen. This chapter lists the common ones: what you see, why, and what to do.

## First steps

1. In the folder with Intakt's `compose.yaml`, run `docker compose exec intakt php bin/console intakt:doctor`. It works even when the dashboard does not start, and it changes nothing.
2. Read its six lines: the web server (the dashboard answers), the worker threads (a worker is ready to take a request), the server metrics (its figures can be read), the Mercure hub (live updates work), the workers (the background workers that move reviews and builds run) and the forge (the GitHub App works). Each says `pass`, or `fail` with the problem and, after `fix:`, what to do. Fix those first. The forge line also fails when you cleared only `GITHUB_APP_ID`: to run without a GitHub App, empty all three App settings.
3. Open **You** in the menu. Anything only you can decide shows up there, oldest first. When the page says **Nothing needs you**, the hold-up is somewhere else, and the cases below will find it.

![The Waiting on you page: the octopus above "Nothing needs you, Intakt keeps building and reviewing. When it needs a decision, it shows up here", then the sections Meanwhile, "No review is running now", and You handled today](../assets/guide/waiting-on-you.webp)

## Intakt stops at start with "not a log level"

- **What you see:** Intakt does not start, and the output says "INTAKT_LOG_LEVEL is set to a value that is not a log level: use one of emergency, alert, critical, error, warning, notice, info, debug."
- **Why:** `INTAKT_LOG_LEVEL` holds something other than one of those levels in lower case, or is empty. The message does not repeat the value, so a key set there by mistake is not printed.
- **What to do:** set `INTAKT_LOG_LEVEL` to one of the listed levels (`warning` is the usual one, `info` shows more), or remove it from `.env.local` and your environment to get `warning`, then start Intakt again.

## The setup wizard says no provider has a key

- **What you see:** step 3, **Add an AI account**, says "No provider has a key yet", with lines such as Provider "openai" is disabled: set OPENAI_API_KEY to enable it.
- **Why:** no provider has a key, so no reviewer can run.
- **What to do:** add a key as in [chapter 3](03-your-first-real-review.md), then restart Intakt.

## The setup wizard refuses your key

- **What you see:** "The provider refused the key", or "The key has the form of no listed provider".
- **Why:** the provider said no, or the text is not a whole key of a provider Intakt knows.
- **What to do:** copy the whole key again from the provider's page, and check that it is still valid.

## A reviewer reads Blocked

- **What you see:** **Blocked** beside a reviewer, with a reason such as "Every provider of the tier is out: anthropic for 300 s."
- **Why:** every account of that provider is cooling down after a rate limit, and the tier has no substitute.
- **What to do:** wait for the time it names, or add a second account or a substitute ([chapter 7](07-keys-providers-and-costs.md)).

## A reviewer reads Failed

- **What you see:** **Failed** with a reason in plain words, such as "stopped at its output limit" or "the model endpoint could not be reached".
- **Why:** the reviewer could not give a usable verdict, even after Intakt asked it once more. A failed reviewer never counts as an approval.
- **What to do:** for the output limit, raise the tier's `max_output`; for the endpoint, check your network and the provider's status. Then start the next round.

## The network is down

- **What you see:** a start is refused ("offline"), or a reviewer shows **Waiting for the network** and its interruptions.
- **Why:** offline, nothing new starts or counts as failed. Nothing resumes that reviewer yet: its round ends ["no outcome in time"](#the-round-ends-with-no-outcome-in-time).
- **What to do:** once online, start the review again. Queued reviewers and the watcher retry themselves.

## The round ends with "no outcome in time"

- **What you see:** the review ends blocked with the reason "no outcome in time".
- **Why:** the round did not end within its upper wait. Most often no background worker was running.
  Rarely, its judging failed and was parked behind more than 500 other messages, so Intakt waited instead of reporting "the judging failed".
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
  1. Open **Projects**, then **Health**. The broken count on Projects comes from the last check Intakt made in the background (opening Health does not update it), so it can be a minute or so old; before the first check it shows no count.
  2. Read the red rows first. Each gives the cause and since when it was first seen failing, and a fix when one is available. For the server and GitHub rows, **See it on the board** shows the board's server figures, also on a phone.
  3. Fix it as the row says; the row turns back once the part answers. While at least one project is watched, the page refreshes by itself about once a minute. With no watched project, Health is fresh each time you load it, and the count on Projects updates with Intakt's next background job.
  4. A login you fixed turns grey, never green: the page makes no model call, so it cannot prove a login works. A login the AI vendor refused shows red while Intakt waits before trying it again; then it turns grey, and turns red again if the next try is refused too.

## The dashboard is slow

- **What you see:** pages take seconds to load.
- **Why:** the server is busy, or GitHub answers slowly: about once a minute a load of the board checks the GitHub App connection and can wait up to 15 seconds for it, also when the server's own figures look fine.
- **What to do:** look at the row of server figures under the board: busy and idle threads, waiting requests, worker restarts, the hub and the forge. A figure that reads `down` says why it could not be read. Inside the container, `php bin/console intakt:server:status` shows the server's figures, and `php bin/console intakt:doctor` runs the forge check and says what to fix.

## A check before a push stops with one error line

- **What you see:** `intakt:check:run` or `intakt:hand-back:check` prints a single error line and exits with 1, with no stack trace.
- **Why:** either the project's mirror holds an `info/attributes` file (git reads it on top of every other attributes source and nothing switches it off), or, for `intakt:check:run`, the ledger could not record a job event.
- **What to do:** for the first, remove the file named in the message from the mirror and run the command again. For the second, read the reason in the message (for example a full disk) and run the command again once it is fixed.

## You want to know why a task did not merge

- **What you see:** a build or a pull request ended without a merge.
- **Why:** Intakt records a cause for the outcomes it can tell apart today: a build step that failed because the session was stopped (`no_progress`, `ceiling`), because the checks failed (`failed_checks`) or because the branch conflicts with main (`conflict`); a build that asked a question (`question`); a pull request whose rework runs are used up (`review_cycles`); and a handed-over head that touches protected paths (`protected_paths`). A failure that says nothing about the work (a clone or a job that could not run, for example) has no cause.
- **What to do:** run `php bin/console intakt:ledger:events` and read `cause` in the event that names the outcome: the failed `build_step_ended` row; for a question, the `build_step_ended` row with the outcome `asked`, just before `task_parked`; `task_needs_person` when the rework runs are used up; `owner_asked` for protected paths. Nothing else shows the cause yet.

## A step stops because the disk is low

- **What you see:** a mirror update or a build clone stops with "holds new work", naming the folder, the free space and the floor. While the disk of the mirrors folder or of a project's mirror is low, the Status page (`/lanes`) says "New work is paused" too.
- **Why:** that disk is below `disk.min_free_bytes` or `disk.min_free_inodes`. Intakt starts no new work there, so nothing fails half-way. A watched pull request held this way waits and is not counted as failing.
- **What to do:** free space on that disk, then run the step again. Of Intakt's own folders, remove only build folders you have confirmed no build is still using.

## Docker says the container is unhealthy

- **What you see:** `docker ps` or `docker inspect` shows Intakt as `unhealthy`.
- **Why:** the health check failed three times in a row: the dashboard did not answer, the live-update hub reported a problem, no worker was ready to take a request, or the server's figures could not be read.
- **What to do:** run `docker compose exec intakt php bin/console intakt:doctor`; each `fail:` line names one problem and what to do. `docker compose exec intakt php bin/console intakt:server:health` shows what the health check itself sees: each `unhealthy:` line names one problem and why.

## The dashboard says "Open the dashboard on localhost"

You type the server's address into another device. Instead of the board, a page tells you to open the dashboard on localhost. Nothing is broken: the dashboard has no login, so it answers only `http://localhost:7781` (7781 is the default; if you publish another port, use that port, the value of `DASHBOARD_PORT`) on the machine it runs on. Any other address could let a web page you visit act for you.

1. On the machine that runs Intakt, open `http://localhost:7781`.
2. From another device, open a tunnel first: `ssh -L 7781:localhost:7781 you@your-server`.
3. Keep that terminal open and open `http://localhost:7781` on the device.

With another published port, say 8080, use it in all three places: `http://localhost:8080` and `ssh -L 8080:localhost:8080 you@your-server`.

## A button says "Connecting to live updates…"

- **What you see:** a button stays disabled with that line below it, and after a few seconds "No live connection, so this waits."
- **Why:** the page has no live connection to Intakt, and actions wait for it.
- **What to do:** open the dashboard on `http://localhost:7781` (or your published port) as above, then reload the page.

## The demo run did not play

Before you press anything, `/demo` already says when the run cannot play: instead of **Play the demo run** it shows one sentence with the reason, such as "No demo recording is installed" or "The demo run is in the ledger", and what to do about it.

You press **Play the demo run**, the page comes back with "The demo run is starting" above the title, and then that line changes to "The demo run did not play." with a reason.

- **What you see:** that line, with a short reason such as "The demo recording could not be read.", "Another Play or a demo removal is running.", "An earlier Play has already played the run." or "Another review in the ledger already used a model call of the demo recording."
- **Why:** the reason says it. The details, with file names, are only in the install's log. The model call reason means a review in your ledger, of another project or of another recording you played, already has a model call id that this recording uses; the demo run did not play, so the review list has no run of it.
- **What to do:** fix what the reason names.
  - **Another Play or a removal is running:** wait until it has ended, reload the page and press Play again.
  - **An earlier Play has already played the run:** follow it in the review list.
  - **Another review used a model call, and it was an earlier demo run of another recording:** remove the demo project with `intakt:demo:remove`, then press Play again. Play creates the project again.
  - **Another review used a model call, and it is a review of another project that must stay:** install a recording made with other model calls. The log names the call.
  - **You removed the demo project with `intakt:demo:remove`:** press Play again. It creates the project again.
  - **The page still shows the completed run after a removal:** reload it. A page that opened after the refusal does not show it.

## A page says "The form token is missing or wrong"

- **What you see:** after pressing a button, a page with that sentence and "Go back, reload the page and press the button again."
- **Why:** the dashboard could not match the press to the page that showed the button, for example a page opened in another browser session. Nothing happened.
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

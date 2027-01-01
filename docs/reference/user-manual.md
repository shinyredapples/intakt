# Intakt user guide

The complete reference, kept as it was; the user guide starts at [docs/user/README.md](../user/README.md).

For owners who run Intakt. Each feature gets a page here, written in the same change as the feature: what it does, how to set it up, and what to do when it goes wrong.

Intakt runs on PHP 8.5.12 or later and Symfony 8.2: an install holds Symfony 8.2.0 or a later 8.2 patch release.

The [README](../../README.md) opens with a picture of the whole team: the octopus conducts, then the Tech lead, Developer, Code reviewer, Judge, Security engineer, Designer, AI engineer, Maintainer and Technical writer, in that order. It follows your light or dark color scheme and is decoration only.

The path from a clone to a first verdict, in order:

1. **Set up:** run `docker compose up -d --wait`; no file needs editing to start, and a provider key (or a Hugging Face token, `HF_TOKEN`) goes in `.env.local` ([the demo](#the-demo-with-docker-compose)). Without Docker: `composer install`, `php bin/console doctrine:migrations:migrate`, and the keys as described in [Configuring providers and API keys](#configuring-providers-and-api-keys).
2. **Choose the panel:** copy `config/intakt.example.yaml` to `config/intakt.yaml` and set the project's tiers and its `review:` section ([Capability tiers per project](#capability-tiers-per-project)); `php bin/console intakt:review:panel <project>` shows the panel a change would get without calling a model.
3. **Start the workers:** `php bin/console messenger:consume async` ([Background work](#background-work)); the container already runs them.
4. **Review a branch:** `php bin/console intakt:review <branch> --project=<project> --task="..."` ([Reviewing a branch](#reviewing-a-branch)) and read the outcome ([Reading a verdict](#reading-a-verdict)).
5. **Watch or script it:** the [dashboard](#the-dashboard) shows each round; an agent starts and reads reviews through [MCP](mcp.md).

What the guide covers today, feature by feature; the parts marked planned arrive later:

- Running the demo with `docker compose up`: it seeds a sample project and a sample repository with a change to review (see [The demo](#the-demo-with-docker-compose)); the timing from the start to the first verdict is on the [timed run](../bench.md#timed-run) once it is measured from a clean clone
- Choosing the Code reviewers by the size or paths of a change, and the dry run `intakt:review:panel` (see below). A project's panel and its quorum policy (`all`: every reviewer approves; `majority`: more than half approve; `one-strong-plus-one`: at least two approve, one of them a strong reviewer) are set in the configuration file (see below), and `intakt:review` runs it (see [below](#reviewing-a-branch)).
- Reviewing a branch of a local repository with `intakt:review` (see [below](#reviewing-a-branch)); reviewing a pull request is planned
- Checking whether a verdict still counts for a branch of a local repository, with `intakt:verdict:identity` (see [below](#checking-whether-a-verdict-still-counts))
- Watching a project's open pull requests: the code that lists them with conditional requests and returns only those whose head or update time changed exists, as does the code that reads a head's CI state and decides to wait (CI running, or a run queued and not run again), skip (CI red, or a run cancelled and not run again, which the ledger records as `head_red` with the cause `ci_cancelled`, apart from a failed test) or review (CI green):
  - A queued workflow run that never started, or a queued check suite with no check run yet, is ignored once a newer run of the same workflow or check for the same event and pull request exists on the head.
  - A check suite of a workflow run is the same check as another only when their runs have the same workflow, event and pull request, and only a newer check suite replaces it, never a workflow run, not even its own.
  - A check suite of no workflow run is never replaced, but one still queued with no check run more than 30 minutes after GitHub created it is ignored, because an app that started nothing by then would otherwise keep every head waiting.
  - A queued pull request run whose pull request GitHub does not name, as from a fork, and its check suite keep the head waiting. A queued check suite that already has check runs or shows no count keeps the head waiting, and any running run (a requested rerun included) keeps the head waiting.
  - A cancelled run a newer one of the same workflow, event and pull request replaced is ignored as before, started or not.
  - A `watch` section makes a tick run them every minute (see [Capability tiers per project](#capability-tiers-per-project)); the GitHub App identity reads the pull requests and CI from GitHub for a project whose `watch` section names its `github` repository
  - A check suite of no workflow run that is still queued with no check run is also ignored before those 30 minutes, as soon as every other run on the head has finished, because a suite that never starts is not CI; such suites alone on a head keep it waiting until the 30 minutes pass
  - Before a cancelled run makes a head red, its pull request is read again, and a head a push moved on or whose pull request closed waits instead; the review lane does the same.
- Project mode per project: `live`, the default, or `reviewer-for-loop`; `mode: shadow` is no longer a mode and stops Intakt from starting (see [below](#project-mode))
- Reviewer-for-loop mode per project: a project set to `mode: reviewer-for-loop` has Intakt's panel review the heads of the build loop that developed Intakt in place of the loop's own reviewers; its verdicts count, and it writes to the forge only the verdict on each head, a split approval's open P2 section, the `status:` label (with a restoration comment) and, on a handed-over pull request, an owner ask (see [below](#reviewer-for-loop-mode))
- Running a job in a fresh container of its own, with its own memory limit and a start check of its folders and allowed hosts, and cleaning up after a crash with `intakt:job:sweep` (also run at every Docker image start with `INTAKT_CONTAINER_ENGINE=docker`); build jobs and `intakt:check:run` run in one, and so does every `claude_code` review with `INTAKT_CONTAINER_ENGINE` set (see [Job containers](#job-containers))
- Checking a build's bundle before a push with `intakt:check:run`: the project's check in a fresh clone, starting from a saved dependency install of the same lock files when one fits, and a stop for a file that lost most of its content, and checking a build's pull request text with `intakt:check:pull-request-text` (see [The check before a push](#the-check-before-a-push))
- Checking the head of main with `intakt:check:main`: the analysers over every file in a fresh clone, whose results later checks start from, or your own check command (see [The check of main's head](#the-check-of-mains-head))
- Scanning one GitHub Actions workflow file for anything beyond a hosted runner with a read-only token and no secrets, with `intakt:forge:workflow-risk` (see [below](#scanning-a-workflow-file-for-ci-risk)), listing the changed files that are part of the CI definition with `intakt:forge:ci-paths`, and scanning the head's, main's and the merged workflows of a change with `intakt:forge:ci-scan`, and holding a risky CI change until your `approve <sha>` with `intakt:forge:push-approval`, which shows its complete diff on the task's issue; `intakt:build:task` does not call it yet, although it pushes builds (see [below](#holding-a-risky-ci-change-for-your-approval))
- Building a project's job image with `intakt:job:build-image`, from its devcontainer, its Dockerfile or `composer.json`, and checking that it has the project's PHP and extensions, and with `--kind=review` the image of a review job, which a project names in its `review_job` section; with `INTAKT_CONTAINER_ENGINE` set the `claude_code` reviews run in that image (see [Job images](#job-images))
- Taking tasks from GitHub issues: the code that chooses the next task feeds the build lane, which starts the build of each new task it claims (reworks come later; [Running a build](#running-a-build)). `intakt:queue:show` ([Showing the queue of tasks](#showing-the-queue-of-tasks)) and `intakt:umbrellas:close` ([Closing finished umbrellas](#closing-finished-umbrellas)) read it too.

  It considers an open issue with the project's eligibility label (`intakt`, unless the project's `watch` section names another `eligibility_label`), applied by an account with write access, and passes over one that also has the `idea` label. Before it picks a task it asks GitHub again whether the issue's author and its last editor still have write access, and it passes over a task when either has lost it.

  It picks nothing in a round where that check fails, where the stored state cannot be read, or where the issue changed since it was listed in a way that steers the queue; the reason goes to the log. A task marked failed for good, and every task that waits for it, is never picked, and neither is a task that was split into parts ([Sizing a new task](#sizing-a-new-task)).

  Today `Waits for #n` holds a task while the named issue is open. A wait on a trusted pull request (one whose author and last editor both have write access) holds the task while the tasks that pull request closes are open, or, when the pull request names no task it closes, while the pull request itself is open; a wait on any other pull request holds nothing.

  Holding a task until a waited-for pull request is merged into main is planned.

  Intakt will learn whether a waited-for issue is closed only from the one list of open issues and pull requests it reads each round (a list that comes back incomplete releases no wait), never by reading each waited-for issue on its own. The one exception is a waited-for pull request: once a complete list no longer shows it open, Intakt reads that pull request once by its number to learn whether it merged.

  Only a merge releases the wait. A failed read is tried again the next round, and after three failures in a row at most once a day; a pull request found open again keeps the wait and is watched in the listing as before, and while a pull request closed without a merge still holds a wait it is read again at most once a day.

  A worker with no room for new work will ask GitHub nothing, so routine reads do not use up GitHub's hourly allowance (see the [design](../design/05-architecture/03-choosing-work.md)).
- Running builds on their own (the build lane) is partly in place: a new task that takes a build slot is built, and its slot takes the next task when that build ends; reworks get no build yet. Its review cap is in use: a build slot stays free while the finished work with green CI waiting for a reviewer, across all projects, reaches the cap (2 by default, the `intakt.lanes.review_cap` parameter in `config/services.yaml`).

  Work that waits for CI, whose CI failed, that did not start, that waits for a CI runner or to be merged does not count, so Developers will not wait while no review is due. Work whose pull request closed or merged leaves the queue at the next listing. Work being reviewed leaves the queue when its review starts and does not count yet, and one urgent build at a time still starts past a full cap ([The build lane](../architecture/lanes.md)).

  An urgent task starts there also when it waits behind a project's normal work, such as a fix to an open pull request, or when a pull request of another of the project's tasks could not be read; the normal work it passes keeps its place.
- Holding a project's new tasks at its limit on open pull requests when a build slot is filled; reworks and merges of main still start (see [The in-flight limit](#the-in-flight-limit)).
- Keeping every free build slot free while a pause or a drain is in effect; a slot holding a task keeps it until its build ends, then stays free too (see [Running a build](#running-a-build)).
- A queue for the review lane, partly built: the watcher puts each pushed head in it, one per project and change, and a newer push of a change replaces the one queued before. On each watcher pass a step picks that project's heads, without reading another project's CI: a marked blocker first (see [The blocker label](#the-blocker-label)), then finished CI, then one pending for 30 minutes.

  A picked head stays queued and is picked again next turn until a review start that is saved takes it out with the same save, so a start that is put off or fails leaves it queued, also when the database ended that save on its own. A newer push of the change means that save takes nothing, and no review starts.

  A review starts only for a head this pass picked, with finished, green CI or pending for 30 minutes; the watcher keeps reading the CI of the pending one, and red CI then withdraws that review's approvals (see [The review lane's queue](../architecture/lanes.md#the-review-lanes-queue)).

  Before reading a head's CI, the step asks GitHub whether the pull request conflicts with main. A conflicting head reads no CI and leaves the queue at once, so the other heads of the pass are picked as usual. A pull request a build of this install opened goes back to be merged with main; any other pull request gets one comment naming the files both it and main changed since they parted.

  A very long file list is cut to fit one comment, with a count of the files left out. A pull request into another branch than the default branch never takes this path. When GitHub cannot say yet (its `mergeable` is still unknown) or the read fails, the head's CI decides as before (see [A head that conflicts with main](../architecture/lanes.md#a-head-that-conflicts-with-main)).
- Review slots: at most `intakt.lanes.review_slots` reviews run at once across all projects (a whole number of 1 or more in `config/services.yaml`, the number of build slots by default; any other value stops Intakt from starting). While every slot holds a review, a head with finished, green CI stays queued and is picked on a later pass.

  A review frees its slot when it ends: its verdict is saved, its judging fails for good, a newer push replaces its head, its pull request closes or merges, its head is handed over, or it runs past its time limit (each reviewer's limit plus the judge's) (see [Review slots](../architecture/lanes.md#review-slots)).
- The same queue's step for a missed CI start runs when that step looks at a head: a head with no CI run for 10 minutes has its pull request read once. A closed or merged one is handed over; an open one is closed and reopened once, and is handed over if still no run started 10 minutes later.
- A pull request that step cannot read is read again on each look, and handed over once the head has had no run for 30 minutes. A head it hands over leaves the queue and the hand-over is written to the ledger.
- The same step sends a head with red CI back to the builder before any reviewer, with one line giving its number of failed jobs; the ledger row `red_ci_sent_back` records it. A head whose count of failed jobs, or whose main, cannot be read stays queued for the next look, and so does a head whose only failure is the dependency audit while a blocker is open (see [The blocker label](#the-blocker-label)).
- Before that, a head whose only failed job failed for a reason outside the code gets its failed jobs run once more and waits for them like pending CI, its 30 minutes counted again from the rerun. The reasons: a registry or GitHub that does not resolve, times out, resets the connection or answers a server error, or a runner that shut down or lost the server.
- That rerun needs the failed job's log excerpt (below) and the GitHub App's `actions:write` permission. A second failure of the same head, a test or check finding, a cancelled run, or anything else goes back at once; a rerun GitHub refuses sends the head back too. A head an open blocker holds (above) gets no rerun.
- Where another tool already reruns a project's failed CI, set `rerun_transient_ci: false` for that project in the project file (`true` when left out; anything but `true` or `false` stops Intakt from starting), so only one of them asks GitHub for a rerun. Intakt then asks for none: it waits while a rerun the other tool started is running, and sends a red head back as above.
- Only when the check of the workflows finds every job on a forge-hosted runner with a read-only token and no secrets does that row also keep a redacted excerpt of the failed step's log, which the builder's next instructions carry; a workflow it cannot read, or a check that fails, gives the count alone.
- When an unreplaced cancelled CI run made the head red (a job ran out of time, or someone stopped the run), that row has the cause `ci_cancelled` and the builder's line says the run was cancelled.
- The same step hands a head over, instead of picking it, once its change has used its review cycles: the reviews of the loop that asked for changes and every third counted red-CI send-back in a row, counted as in [Reworking a sent-back pull request](#reworking-a-sent-back-pull-request). The limit is 4, the `intakt.lanes.review_cycle_limit` parameter in `config/services.yaml` (at least 1). The ledger row `review_cycles_handed_over` names the cause `review_cycles`.
- In a `reviewer-for-loop` project, or on a pull request handed to Intakt, a head handed over at the cycle limit or past the [review size limit](#the-review-size-limit) also gets the `error` status and the one-line comment described in [Reviewer-for-loop mode](#reviewer-for-loop-mode).
- The count is taken again when the picked head's review starts, so a review that asked for changes in between and used the last cycle hands the head over instead of starting it.
- `php bin/console intakt:lanes:handed-over` lists such heads, whichever step handed them over; `php bin/console intakt:ledger:events` shows why; once you started CI by hand, `php bin/console intakt:lanes:handed-over <project> <change>` puts the head back in the queue, unless its change has used its review cycles: then it fails and the head stays handed over. No notice tells you yet (planned with the other hand-overs, T67) (see [A missed CI start](../architecture/lanes.md#a-missed-ci-start)).
- The same list also shows the heads handed back after a failed boot, with their reason ([Checking that an install boots](#checking-that-an-install-boots)).
- Looking at projects, reviews, the page of one review and the steps of one task in the browser (see [below](#the-dashboard)); the button that starts the next round of a change is described [below](#the-dashboard)
- Connecting an agent through MCP: the owner's server answers `list_projects`, `review_status`, `review_verdicts` and `review_act_list`, serves a round's findings, and starts a review of a branch with `start_review` when the owner's token is sent and writes are allowed (see [Connecting an agent through MCP](mcp.md)); starting a review of a pull request is planned

The highlights page (the Symfony and Symfony AI features Intakt uses) is assembled from small pieces and published from main when its pieces, its generator or its workflow change, daily and by hand, at <https://shinyredapples.github.io/intakt/highlights/> ([how](../architecture/highlights-page.md)); `bin/highlights` builds it locally as `docs/highlights.md`. The journey page is published beside it at <https://shinyredapples.github.io/intakt/journey/> ([how](../architecture/journey-page.md)). The site opens on a front page at <https://shinyredapples.github.io/intakt/>. `bin/pages` builds the front page and both pages each time the `highlights` workflow runs: daily, on a manual run, and on pushes to main that touch its paths.

For whoever maintains a copy of the Intakt repository: [Running Intakt's CI on your own runner](self-hosted-ci.md).

For moving a project from that loop to Intakt, and back: [Taking over from the earlier loop](takeover.md).

## Reading a change from a local repository

Intakt can treat a branch of a local git repository as a pull request: the branch is the change and the repository's base branch is what it is compared with. It reads the branch's latest commit, the diff against the point where the branch left the base, the list of changed files and any file as it was at that commit (by its exact name, even one starting with `:`; a binary file only by its size), ignoring git's replacement refs (`git replace`) and graft file (`.git/info/grafts`), which could otherwise show other content under the same commit or hide commits. It reads the repository with its own git settings: the repository's configuration and attributes cannot run a program (a hook, a filter, a diff or signature tool, or a fetch from a remote the repository names for an object it lacks: such an object is an error, never fetched) or change what is read, every file in the diff is shown as text except a binary file (one with a NUL byte anywhere, before or after the change), which the diff names as binary with its size at the base and at the head instead of showing its bytes (in a text file, a byte that is not valid UTF-8 is shown escaped, such as `�{E9}`; a branch that adds, changes or deletes a file whose name is not valid UTF-8 cannot be read, and the error names the file with such escapes; a file whose permissions alone changed shows only its old and new mode, never as binary), and the git configuration of the user running Intakt (`~/.gitconfig`, even a broken one) is not read. A repository whose `.git/info/attributes` file exists cannot be read, because that file could hide a change and git offers no way to ignore it: remove it first. It notices when the branch has moved to a newer commit since it was read. A name that is not a valid branch name (such as `../tags/v1`) is treated like a branch that does not exist. It only reads; it never changes the repository. `php bin/console intakt:change:summarize <branch>` prints what it reads (see [Summarizing a branch](#summarizing-a-branch)); for an invalid name it prints the same error as for a missing branch and exits with 1.

The one exception to reading only: when a watched GitHub pull request's head is not in the clone, Intakt fetches it, see the `watch` section under [Capability tiers per project](#capability-tiers-per-project). That fetch reads the clone's own configuration, so a credential helper the clone names runs: the watched clone is yours and is trusted for it.

## The dashboard

Intakt serves eighteen pages in the browser, among them the Status page at `/lanes`, reached from the board's status line, the Health page at `/projects/health`, a finding's own page under its review, and the demo run's `/demo` (see [Playing the demo run in the dashboard](#playing-the-demo-run-in-the-dashboard)).

They are built from the ledger of review events and of the steps of `intakt:build:task` (no model call). The forge budget on `/reviews` comes from the budget GitHub's own answers last reported (no forge call).

The dashboard's own address (`/`, for example `http://localhost:7781` in the container) shows the board. The exception is the demo (an install with the sample repository) before any review has run: there it sends you to the setup wizard's Ready step (`/setup?step=5`, see [The demo with docker compose](#the-demo-with-docker-compose)).

On a phone (a browser that sends the hint `Sec-CH-UA-Mobile: ?1`, or whose user agent contains `Mobi`, as iPhone Safari and Firefox on Android do), the address opens **Waiting on you** (`/waiting`) instead, also from a link in another app. The exception is a quiet install: when the board holds at least one review, every card on it is Done, nothing is running (no review and no build) and nothing waits on you, it opens the newest review instead.

So a board with no review yet still opens Waiting on you, and the demo's Ready step still comes first. The Now entry of the menu, **Back to the board**, **Show N more** and **Show the newest 12** open the board on a phone too (they link to `/?board=1`, the column links with the page added), while the Intakt logo opens the dashboard's address.

The board has nine columns (Waiting on you, Backlog, Ready, Planned, Building, Checking, In review, Merging, Done) and shows them side by side, each with its name and the number of cards in it across all projects. Waiting on you, In review and Done are always shown. The other six hold the tasks of features that do not run yet, so while one of them holds no card it is left out.

One line above the columns, starting with a small **Coming next** chip, names the left-out ones instead, for example "Backlog, Ready, Planned, Building, Checking and Merging show here once a task is in one of them"; the line is text, not a button. Once such a column holds a card, the next load of the board shows it again in its place.

Under the title "Board", one line in muted text says what is going on. On a new install it is "Nothing is running yet. Start the first review.", a link to the setup wizard. Otherwise it names which changes the Code reviewers are reviewing. With no review running, it says "A build is running." or "N builds are running." while builds work on tasks, else "Nothing is running.".

The line says nothing of what waits for you, which the Needs you card says.

While something waits for you (an item the Waiting on you page, below, lists: a task handed over to you, an outage, a long drain, a stalled blocker or a filed advisory blocker), a **Needs you** card under the title and any banners shows the waiting octopus and the number of decisions ("1 decision", "3 decisions").

The card also shows "Oldest since" the time the oldest one began waiting (UTC, with its date when it is from an earlier day), and opens the Waiting on you page; the board's own octopus is then hidden.

Between the status line (below) and the columns, **Working now** shows one card per change in progress: each review whose latest round runs and each task a build of `intakt:build:task` works on. A card has its title, its project, a chip saying "Reviewing" or "Building" and the path Plan, Build, Check, Review, Merge, done steps filled and later ones outlined.

The role doing the work stands on the current step: the beaver on Build, the meerkat on Review, with the hedgehog beside it while the reviewer named `security` still reads; a screen reader reads it as, for example, "Code reviewer, now on Review". A review's card opens its latest round; a build's card opens nothing. With no change in progress, Working now is one line: "Nobody is working yet: reviewers appear here while they review a change".

While a review runs, the part that names what the Code reviewers are reviewing is a link: clicking it opens the review page of the first change it names. It keeps up as reviewers start and rounds change while the live connection is up. On a phone (narrower than 761 pixels) it counts the running changes instead of naming them ("The Code reviewers are reviewing 3 changes."), so it stays within two lines; the Status page names them.

Each change under review is one card, in In review while its latest round runs and in Done once that round is judged.

Once the forge took the verdict, a pull request's card and its status label ([The status label of a pull request](#the-status-label-of-a-pull-request)) both follow the status Intakt stored with that publication: a request for changes stays in In review while it waits for its builder, and an approval goes to Done while it waits for CI or the merge.

Only an action of yours on the pull request's current version goes to Waiting on you: your approval of a protected head, or of a finding only you can settle that is open on it, or your answer to a question a rework of that version parked. A parked question places the card there even while a review round of the pull request is still running.

A finished review goes to Done once the watcher's next listing no longer names its pull request (closed or merged), whatever the status said; the watcher records that close in the ledger as `head_forgotten`. If the pull request is reopened, the watcher records `head_reopened` and the card goes back to the column of its status. A verdict published before this upgrade has no stored status: its card stays in Done, as before, until the next publication.

The card shows the change's number and its project. Once the latest round has an outcome, that outcome is its headline (**Approved**, **Changes requested**, **Blocked** or **Failed**, with its icon, in larger type on its own line above the title).

The card then shows "Review of" the change, its round (with the word's explanation when you point at it), the number of reviewers and the cost so far, and opens the review page of its latest round. A round from before Intakt recorded its change shows its round id instead.

When the latest round left the pull request's title and description out for want of trust, the card says why in one sentence (see the watched round's task under [Capability tiers per project](#capability-tiers-per-project)).

A card whose latest round (the one it shows and opens) was stored as a replay (a recording played back for the demo) carries a **Replay** label beside its project: that round's verdicts were never given on the change and never count as one.

Each round keeps its own mark: a round started before its project was marked as a replay stays live, so a card whose latest round is live has no label. A replay round started after a live round of the same change gives its card the label.

Waiting on you is pinned as the first column and is a little wider than the others. It is meant for cards that wait for you.

Today its only cards are pull requests that wait for you (a `status:waiting-on-you` label): a protected head or a finding only you can settle, or a question a rework parked on the current version; hand-overs, outage notices, a long drain, stalled blockers and filed advisory blockers are listed on the Waiting on you page, below, not as cards, so the column usually holds no card and counts 0.

Every column on the board without a card, on a new install and after, says in one line what will appear in it and when, for example "What only you can decide appears here when Intakt asks you" in Waiting on you and "Reviews appear here while a panel reviews a change" in In review.

On a new install, before any review has run, a **Set up Intakt** button beside **Open the review list** opens the setup wizard at its first step (`/setup`, below). Once a review has run, the button is on the Projects page instead, and `/setup` still answers at its address. The project filter hides the cards of other projects; the counts stay the totals.

A column with more than 12 cards shows its newest 12 and a **Show 12 more** link under them (the number is the cards of the next page, at most 12), which opens the board on that column's next page. A later page also has **Show the newest 12**, back to the first page.

The counts and Working now still include every card, also those on a later page; a card's cost and **Replay** mark are worked out only for the cards a column shows.

Reviewers and AI calls are read only for the cards a column shows and the reviews in Working now. Reviewers are found by their review, but finding the AI calls still goes through every AI call record since the oldest of those cards started, as it does for reviewer records written before this version.

The banners read only pull requests' watcher lines and main's boot lines, never a reviewer or AI call record, except [Reviews in containers wait](#job-containers), which asks Docker. The project filter's reviewed projects come from the review starts alone, never from a review's outcome or diff.

Working now and the filter's projects with build work come from each task's kept latest state. The board places its cards and reads builds and project banners at one moment; the cards' costs and reviewers are read just after.

Opening any card, also an older one, shows its whole review.

With a project chosen, the column shows that project's newest 12 and its own **Show more**, which keeps the project, also when other projects have many newer cards; choosing another project or **All projects** switches the page without reloading.

When a column changes while the board is open (a review starts or is judged), the live update brings its newest 12 cards across every project and each project's newest 12, so with a project chosen the column shows that project's newest 12 and its own **Show more** link, as on a loaded board. A column showing a later page shows its first page again.

A page that **Show more** or **Show the newest 12** opened shows its column open, Done too, and shows **All projects** when the link names no project, whatever project you chose before. Choosing a project there takes the page out of the address, so a reload opens the first page.

A long title wraps to at most three lines and a long change number or project name on a card is cut short with "…"; pointing at the number or the project name shows it whole.

With many projects (the board is checked with six), every card, Working now card and project banner names its project in words, never by a color. The project filter is a list that holds any number of them, and only the columns scroll sideways, never the whole page.

Backlog (once it holds a card and is shown) and Done start collapsed, each to a 108 pixel strip with its name and count side by side. Clicking the strip opens the column with its cards, and **Hide** in its heading collapses it again (each page load starts them collapsed).

Only when every other column is empty, as after the demo, does Done start open, and the board starts scrolled to its right end, where Done is, so its cards show without a click or a scroll.

When the columns are wider than the window, the side with hidden columns fades out (the right edge first, the left one too once you scroll right), so you can see there is more. On a phone (narrower than 761 pixels) they are not collapsed: every column shows its cards. **Open the review list** leads to `/reviews`.

From 1700 pixels of width every dashboard page and its top bar leave 48 pixels at the sides instead of 32; the board has no maximum width and grows with the window at every width.

On a phone the word "Round" on a card, which the keyboard reaches on its own, is 44 pixels tall like every other control. The row of columns itself takes the keyboard's focus with Tab, so the arrow keys scroll it sideways, also when it has no card yet; the board passes the UI check (below) at every width in both themes.

When the board is wider than its space, a map above the columns names those in view, such as "Columns 1 to 2 of 3", and marks them in green. Click a segment, or press Enter on it, to scroll to its column: the next Tab then goes to the column's first control. The map is hidden while every column fits, and on a phone.

On a phone (narrower than 761 pixels) the board shows one column at a time under a row of buttons that stays at the top (but scrolls in a window under 321 pixels high): each names a shown column with its count, and Waiting on you, In review and Done follow live updates.

Tap a button or swipe; a bar marks the column you see. Until the page's script has loaded, the row is hidden and each column shows its own heading.

Escape folds a column you opened from its strip and puts the focus back on the strip. On a glossary term in that column, Escape only closes the term's tip: the column stays open and the focus stays on the term.

Above the columns, the board shows one quiet status line: "Running smoothly · N reviewers working" ("1 reviewer" for one). While builds of `intakt:build:task` are in flight, ", N builds running" ("1 build") is added, and with no reviewer running the line reads "Running smoothly · 1 build running". While neither runs, it reads "Quiet · nobody working".

Once the watcher has measured CI's `check` job, the line also lists **Check times**: for each project in name order, main's last ten durations, then each open pull request's last five (by its number, such as `#7`), the one whose check ended last first.

Each list is newest first, written as minutes and seconds (`19m 47s`, or `45s` under a minute). A closed pull request leaves the line, and comes back when reopened. A line with no measurement shows no check times.

The line links to the **Status** page (`/lanes`), which repeats the line and lists the lanes, newest review first; Now stays marked in the menu. A lane is a reviewer still running in the latest round of a review. That round is one the Code reviewers' verdict step has not decided and that has not ended as **Blocked** (see the review page below).

A reviewer that started an hour ago or more (the review ceiling) is no longer counted, in the lanes or in the line, even when its round was never decided. Each lane shows a green dot and a small meerkat head (only a picture, which screen readers skip) before its role and tier, then the time it started (UTC), its change, its project and its round.

Each lane links to the review page of the round it is working on. In a narrow lane the role, tier and start time wrap onto further lines instead of running into the next lane. With no lane, the page says what will appear there: "No reviewer is working right now: reviewers appear here while they review a change".

The project filter hides the lanes of other projects, but the count stays the total over all projects. Build slots, runners and budgets are not part of it yet, so there is no idle count and no total.

Above the status line, the board shows one red banner for each pull request whose head failed in the watcher (the failed heads of "Pull requests that failed" on `/reviews`; cancelled CI heads appear only there): "Pull request 7 of alpha failed.", then how many failures in a row and the next try (UTC), or that it was handed over to the Maintainer, and the cause, with any credential in it replaced by `[redacted]`.

**See the failed pull requests** opens that section of `/reviews`, and **Open health** opens `/projects/health`, as does the same link on a `Main of <project> does not boot` banner.

The project filter hides the banners of other projects; [Reviews in containers wait](#job-containers) belongs to no project, so it always shows.

The board does not update banners live: a pull request's banner goes away on the next load of the board after the watcher reads the head again, starts its round or forgets the pull request. Below 761 pixels a banner is one line with its headline; tapping it shows the rest, also on a board without the live connection, and tapping it again closes it.

**Waiting on you** (`/waiting`) lists every item only you can act on, oldest first. Today these are:

- tasks handed over to you when their pull request used all its rework runs (see [Reworking a sent-back pull request](#reworking-a-sent-back-pull-request));
- usage outages: an AI account whose usage Intakt has not read for 3 hours since its last reading (the same outage it warns about in its log, see [Cooldowns, pauses and outage notices](#cooldowns-pauses-and-outage-notices));
- a drain older than two hours;
- stalled blockers: a pull request that fixes a gate failing on main and that a red check, an open finding or a missing approval holds 30 minutes after its CI turned green (see [The blocker label](#the-blocker-label));
- filed advisory blockers: an open issue Intakt filed because packages main locks have security advisories (see [The blocker label](#the-blocker-label)).

All of them count on the board's Needs you card and in the You badge.

An outage item stays only while the outage lasts: once a newer usage reading of that account arrives, the item leaves the page (nothing is deleted). An open page changes by itself while live updates run, otherwise on its next load.

The newest reading counts by the time it was taken, not by when it was stored: an older reading that is stored late, after a newer one has cleared the outage, never replaces the newer one, so the item does not come back.

An outage item is a card with the Maintainer (a tortoise, with its name "Maintainer" written beside it) and these parts:

- A first line saying what waits ("No usage of account claude_code.main has been read since 2026-11-02 08:00 UTC").
- A line with "All projects" (an outage concerns every project, so the project filter never hides it) and how long it has waited ("Waiting 2 h 5 min").
- What happens meanwhile (the budget guard starts at most one call at a time on that account, and none while any of its five-hour or weekly windows that has not reset yet stands at its limit, so builds queue).
- One button saying what happens next.

The button opens the public status page of the account's provider (Anthropic's for Anthropic and Claude Code accounts, OpenAI's for OpenAI and Codex accounts) and says that it shows whether the provider reports trouble. Other providers have none, so their button reads "See the queue on the board" and says that it shows the build queue on the board (the board has no filter for one account).

Both outage buttons add that the card leaves when readings return, because readings usually return by themselves.

A drain is meant for the minutes an update takes, so one that has held new builds for more than two hours gets a Maintainer card for all projects. Its start is the earliest of the drains in effect, or of an earlier drain that was still in effect when one of them began.

- A first line with the drain's start ("A drain has held new builds since 2026-11-02 08:00 UTC, more than two hours").
- "All projects" and how long it has waited, counted from two hours after the drain's start.
- What is held: no free build slot takes a task until the drain ends (its UTC end is named; for a deploy's drain, what lifts it). Running builds finish, and so do review rounds already started. Once a deploy finds the install idle, it holds new review rounds back until that deploy or `intakt:undrain` lifts the drain. Check whether the update it was placed for has stalled.
- The button "See the queue on the board", which says that the build queue waits while the drain lasts and that the card leaves when the drain ends.

The card appears on the next load of a page once the drain is more than two hours old (at exactly two hours it does not), and leaves on the first load after the drain ends. It is never listed under You handled today. You place a drain with `intakt:drain` ([Draining and undraining](#draining-and-undraining)).

A hand-over item is a card with the Developer (a beaver, with its name "Developer" written beside it) and these parts:

- A first line naming the task, its project and why it was handed over ("Issue 7 of alpha was handed over to you (review_cycles)").
- A line with the project's name and how long it has waited.
- What happens meanwhile. Once the hand-over is done: Intakt stopped working on the task, labelled the issue and commented once why; a person decides what happens next. Before that: the hand-over is not finished, Intakt has not confirmed the label and the comment, so they may be missing, and Intakt tries again on the next rework request of its pull request.
- One button, "See the task on the board", which opens the general board at `/?board=1`, where the task's cards are if it still has any.

With Home Assistant set up, a hand-over also pushes one notice to your phone, "Task #7 of alpha needs you: review_cycles." (see [Notices on your phone](#notices-on-your-phone)).

A hand-over item shows as soon as Intakt records the hand-over, also when writing the label or comment fails. It leaves the page when the task is built again. A task gets one item per hand-over: a commit a person pushes at the run limit, or a second pull request of the same issue, adds no second item, and only a new build of the task can lead to a new one.

A stalled blocker is a card with the Maintainer and these parts:

- A first line naming the pull request, its project and the one thing that holds it: "Blocker #7 of alpha is held by a red check", "... by an open finding: P2: Vulnerable release still locked" (the most severe one) or "... by a missing approval".
- A line with the project's name and how long it has waited, counted from the check that raised it.
- When its CI turned green (UTC), what holds it now, and that no review, build or CI run is working on it.
- One button, "Open the pull request".

The card leaves at the next check, at most a minute later, once the pull request merges, closes or gets a new commit, once a review, a build or a CI run works on it, or once nothing named above holds it any more. It is never listed under You handled today. If the work ends and something still holds the pull request, the card comes back.

With Home Assistant set up, a stalled blocker also pushes one notice to your phone with what holds it and the link, once per commit and hold (two findings are two holds).

A filed advisory blocker is a card with the Security engineer (a hedgehog, with its name "Security engineer" written beside it), who owns such a blocker, and these parts:

- A first line naming the issue and its project: "Advisory blocker #5 of alpha waits for a repair".
- A line with the project's name and how long it has waited, counted from the first filing.
- What happens meanwhile: the audit gate can fail on every pull request, and no build starts by itself. A repair you start yourself needs no free build slot.
- One button, "Open the issue".

There is one card per issue. It leaves once Intakt finds the issue closed (it looks at most every ten minutes) and is never listed under You handled today. An open page shows this card come and go without a reload.

The octopus waits once at the top, beside how many things need you; a card has an amber edge. From 1100 pixels wide the button sits on the right of the words; on a narrower window everything is one column with the button last. When nothing waits, the page says **Nothing needs you**. Answering an item on the page itself comes later.

Beside the list, from 1500 pixels wide, or under it on a narrower window, the page shows two panels. **Meanwhile** lists the reviews running now, longest running first, each as "`<change>` of `<project>` is in review, round `<n>`" with a link to its review page and how long it has run ("No review is running now." when none runs); building tasks join it later.

**You handled today** lists the outages that ended today (the UTC day), newest first, each as "Readings of account `<account>` came back" with the UTC time of the reading that ended it ("Nothing has left the list today." when none did). The items and both panels come from one read, so an outage that ends while the page loads is listed either as waiting or as handled, never as both.

While the page is open, it updates itself when an outage starts or ends, when the card of a stalled or an advisory blocker comes or goes, and when a review round opens, changes or is judged, without a reload. Without live updates (no hub running, or no `MERCURE_JWT_SECRET`) it shows what was true when it loaded, so reload it to see changes.

Every page sits in the same frame. On the left, the menu shows the Intakt logo, which opens the dashboard's address, and one entry per page that is built. Today these are **Now** (the board), **You** (Waiting on you, with an amber count of what it lists when that is not zero), **History** (also highlighted on its Trends sub-tab) and **Projects**, **Team** and **Settings**, each highlighted while you are on it (the Status page keeps Now highlighted).

**Collapse** at the menu's bottom narrows it to its icons; this browser remembers it. The bar along the top holds the search field, with the hint `Ctrl K` (`⌘K` on a Mac): clicking it, or pressing Ctrl K (Cmd K on a Mac) on any page, opens the search window over the page (see Search, below). Beside it, the moon or sun button switches between the light and the dark look and remembers the choice in this browser.

Below 761 pixels of width (a phone) the menu becomes a 68 px bar at the bottom of the screen, each entry an icon over its name (Now, You with its count on the icon's corner, History and Team). The top bar holds only the logo (it opens the dashboard's address), a **Search** button (it opens the search as a full-screen sheet, described under Search below) and the theme button.

The project filter is hidden on a phone, so every project is shown (History is the exception: its toolbar has its own project picker on a phone), and the choice comes back on a wider window. Projects and Settings sit behind **More** at the end of the bar, which opens a sheet with them above the bar (tap beside it or press Escape to close it).

- An address that does not exist (for example `/does-not-exist`) shows a "Page not found" page in the same frame, with a **Back to the board** button. If Intakt itself fails on a page, the page says so in plain words and shows a short reference to quote when you report it; the details are in Intakt's log under the same reference.

  Under an address the dashboard does not answer (another name or another port, see below), such a page is plain: the message and the link without the frame, and without the name of any project.
- `/components` shows each building block of the dashboard (buttons, a button with only an icon, segmented tabs, filter chips, cards, banners and the one-line phone banner, inputs, a number stepper, a command with a Copy button, usage bars including a dimmed "Last known" one, the four review outcomes, and so on) in the light and the dark look side by side, with a "Switch theme" button that flips the look and remembers it in this browser.

  It loads no font, style or script from another website. A review outcome is one of four labels, each with its own icon: "Approved" (the only one with a green check mark), "Changes requested", "Blocked" and "Failed" (the only red one). "Checked" and "In progress" say where a round stands, not how it ended.

  The reviews list (`/reviews`) shows the same four labels on its rows, and the review page shows them in the one-line heading of each judged round and for each reviewer in a round's table (a reviewer still running or stopped shows that instead, and one that answered without a decision shows "answered").

  Its "Characters" section shows the team's drawings in both looks, each next to its name: the code reviewer (a meerkat with a magnifying glass), the Code reviewers' verdict step (an owl with a gavel) and the maintainer (a tortoise with a toolbox).

  It also shows the developer (a beaver with a wrench, which the setup wizard's Ready step shows beside "To fix" and the board's Working now card shows on a build) and the security engineer (a hedgehog with a shield, which stands beside the meerkat on a Working now card while the reviewer named `security` still reads), and the octopus waiting, conducting, bowing and asleep. They are decoration only: screen readers skip them and they never move.

  The review page's "Now" block shows them too: a small meerkat head before each reviewer's line and an owl beside "The Code reviewers' verdict step", and so do the live log (a small meerkat head before each reviewer's heading) and each round's "Findings and the Code reviewers' verdict step" heading (a small owl), and on the Status page each lane (a small meerkat head after the green dot, before the role).

  The words stay as they were, and the outcome is still told only by the words and labels.

  The board shows a tinted block, "Give Intakt its first task", with the octopus waiting inside it, above its heading, until a review or a task has run, and again, without a reload, once the board has no review left (on the compose demo, after `intakt:demo:remove` took away the only replayed one); and the reviews list (`/reviews`) shows it above "No reviews yet" while it has no review.

  Once a review or a task has run and nothing is running now (every card in Done, no review in progress and no build working on a task, since a running build also keeps the octopus awake), the board shows the octopus asleep under its title instead, 144 pixels high (120 on a phone).

  While one project rests and another works, the sleeping octopus shows only while the project filter shows a resting project, so never on a phone, which has no filter.

  The block's three steps say to choose **Set up Intakt** and add an AI provider and a project, to start the first review there (it shows up in In review while the Code reviewers review the change, then in Done once the Code reviewers' verdict step decides), and that reviewers show up on the Status page while they review it. The board keeps its one **Set up Intakt** button.

  The setup wizard's Ready step (`/setup?step=5`) shows the octopus conducting above its title **See a real review**, and bowing once any round of the first review was approved, even when a later round starts or is sent back.

  On a review's page, the newest round shows a small bowing octopus beside its outcome line once it is approved, also when it is approved while you watch; older rounds and other outcomes show none, and the "Approved" label in the round's heading and the outcome line stay what tell you the outcome.

  Its sample sentence explains three words when you point at them or reach them with Tab: "version" says that an approval covers that exact commit only and that a new push needs a new approval, unless it leaves what you approved exactly as it was. That exception is marked planned (for a limit like secrets: the same files, unchanged).

  Approving a merge is planned too, and the one approval Intakt asks you for today is the push of a risky CI change, for its exact commit, see [Holding a risky CI change for your approval](#holding-a-risky-ci-change-for-your-approval). "version" also says that a revised CI push held for you always needs its own approval.

  The segmented tabs, the filter chips and the stepper only show how they look for now: no page uses them yet, so pressing one changes nothing.

  The Copy button works, here and on the Waiting on you page: pressing the button puts the command on the clipboard and the button says "Copied", or "Copy failed" when the browser offers no clipboard (it does so only in a secure context it allows: HTTPS or a loopback address such as localhost) or refuses it.

  The button says "Copy" again two seconds after it showed its answer, a new press while it shows one starts the two seconds again, and so does the answer to that press when it arrives, and going Back to the page shows "Copy" too.
- `/projects` shows one card for each project the watcher or the model tiers configure and each project that started a review. A card has its name (linked to its reviews, the full name in a tooltip), Running, Quiet or Failing with the redacted cause of a pull request the watcher still retries, the model each tier resolves to (or why it does not), and the cost and tokens its reviews used.

  It also counts the reviews running and judged, and the pull-request heads that keep failing and are still retried (Failing; a head can fail before any review of it starts). It names the changes in review now and its last three decided changes. The amber count says how many of its reviews wait on you and links the board's Waiting on you column.

  A pull request handed over to the Maintainer waits on the Maintainer, so it neither counts there nor makes the card Failing.

  Each card's **Open project page** link opens `/projects/<name>`, or `/projects/<name>/overview` when that address is already another page, such as `/projects/new` for a project named `new`. A project named `.` or `..` has no such link, because a browser drops those names from every address.

  Neither has a name with any other `.` or `..` path segment, such as `team/./alpha` or `team/../alpha`, because the router refuses a path that holds one; `...`, `alpha/.hidden` and `a..b/c` keep the link.

  That page has a breadcrumb "Projects / <name>" back to the list, the full name as its title, its state, how many reviews are running and judged and how many heads keep failing, its cost and tokens, the model of each tier, the changes in review now and the ones decided last, and a link to all its reviews.

  It is updated live with the cards and shows everything without the hub; a name no project has answers "Page not found". The `/overview` ending keeps a project named `new` apart from Add a project. Nothing can be changed from it.

  `/projects` has no weekly share, pause, boot state or task list yet. When there is no project, it says "No project has started a review yet." with a **Set up Intakt** button. Once it lists a project, a **Set up Intakt** button at its top opens the setup wizard, and the primary **Add a project** button beside it opens `/projects/new`.

  The cards are replaced by a live update when a reviewer starts, when a review round changes, when a verdict is published, and after a watch tick that recorded a pull request's state (a failure, a hand-over, a queued round, a closed pull request); without the hub the page still shows everything when it loads, and a reload shows later changes.

  A card also lists, under **Green, verdict overdue**, the heads that [`overdue_green_heads`](#the-status-document) reports for its project: `#<number>` for a GitHub pull request (any other change as recorded), the first 12 characters of the commit and why it waits. A head that turns 20 minutes old shows with the next update or reload. The project page does not list them.
- `/projects/health` is Health, the second sub-tab of Projects (both sub-tabs show the number of broken pieces beside **Health**; on Projects it is the count of the last reading, kept by the scheduler's push, and no count shows before the first one). It only reads, and lists one row per piece of Intakt's own machinery, broken pieces first: Worker threads, Server metrics and Hub from the server's admin API (all three broken, with the reason, when `FRANKENPHP_ADMIN_URL` is refused), Forge (the GitHub App check the board uses, at most once a minute; idle without an App or while another load checks it), and `Account login: <name>` for each Codex account. A login is broken when its `var/codex/logins/<name>/auth.json` is missing or unreadable, or while the account waits out the cooldown after the vendor refused it (once the cooldown ends, Intakt calls it again and a new refusal marks it broken again); otherwise it is idle, because the page makes no model call: `bin/console intakt:codex:probe <name>` proves it with one. A broken row gives its cause, since when it was first seen failing (UTC) and what to do, with any credential replaced by `[redacted]`; a broken server or forge row links **See it on the board** to the board's server figures (`/?board=1#infrastructure`, so a phone opens the board, not Waiting on you). The page updates by itself at most once a minute, after the scheduler's consumer handles a message, and works the same without live updates. The boot gate, the sandbox, package installs and the build and memory limits are not on it yet.
- `/projects/new` is Add a project: five steps, one per page, chosen by `?step=` (1 Repository, 2 Install the App, 3 Check, 4 Share and label, 5 Start; anything else opens step 1), with the same numbered markers, Back and Continue as the setup wizard, a breadcrumb back to Projects and **Cancel** on step 1. Step 1 checks a posted repository address exactly as the wizard's step 1 does. Step 2's **Install the App on GitHub** button is disabled; the installation comes from `GITHUB_APP_INSTALLATION_ID`. Step 3 lists each project whose main failed to boot, with the redacted reason (the board's boot banner reads the same lines), or "No failed boot of main recorded", and **Run again** reloads it. Step 4 checks a posted weekly share, set with a slider from 0 to 100 that starts at 20 and shows its percent beside it ("Enter the weekly share in percent.", "The weekly share is a whole number from 0 to 100."; after a refused share the slider is back at 20), and issue label, prefilled with `intakt` ("Enter the issue label.", "A GitHub label is one line of text, without tabs or line breaks.", "A GitHub label has at most 50 characters."). Step 5's **Start** is disabled. Nothing is kept: a project, its repository and its `watch.eligibility_label` are still set in the project file.
- `/trends` shows figures about the reviews of every project as tiles and three charts, and under them what is running or waiting to start now, see [The Trends page](#the-trends-page).
- `/team` ("Team and accounts") lists the same accounts, states and roles as `intakt:team` (see Listing the team, under [More than one account of a provider](#more-than-one-account-of-a-provider)). It shows no reset time or ceiling.
  - Under **Accounts**, one row per account with its name, `Subscription` or `API key` and its provider, its state (**Ready**, **Cooling down**, **Key rejected** or **No key set**) and "Serves:" with its roles, or "Serves no role.".
  - Under **Roles**, beside the accounts from 1500 pixels wide and under them below, each role once with the names of the accounts it runs on, with the provider in parentheses when two of them share a name.
  - Each row shows a bar for each usage window Intakt has measured for the account (five-hour, then weekly), with the share used and how long ago it was measured, or "No window measured yet." for a subscription without one.
  - An API key's row shows its paid spend of today and of this week (from Monday 00:00 UTC), priced as a round's cost is, each known figure followed by "(estimated, prices of <date>)". It reads "unknown" when a call's input or output tokens are missing, or when the usage of one of a call's rounds could not be read.
- `/settings` lists every setting in force, read-only, in four groups with an index beside them from 1100 px wide: **General**, **Project defaults**, **Notifications** and **Danger zone**.

  General has the dashboard port, phone access, the project file's path, the five-hour and weekly ceilings, `github.reserve_percent`, `retention.conversation_days`, the model prices with every rate of each model, `disk.min_free_bytes`, `disk.min_free_inodes`, `maintainer.urgent_share`, the two `composer_policy` lists, the AI accounts (names only) and the Codex model and effort.

  Project defaults has `watch.eligibility_label`, `build.tier`, `build.sensitive_paths`, `build.escalate_on`, `protected_paths` (with the files of `approval_floors`), `review_size_limit`, `clean_other_branches`, `keep_branches`, `watch`, `tiers`, `review` (with its rules and technical writer), `review_job`, `mode` and the weekly share and reserve.

  A credential in any of them is shown as `[redacted]`, and so is a text that may hold an address with a sign-in. A `watch.task` that may hold one says so and that the project file has it.

  Each value names its origin: `Default`, `Project file` (the file sets the key, in either spelling the file accepts, even to the default value) or `Config` (the port, from `DASHBOARD_PORT`). The project file's row says `Set by INTAKT_CONFIG` when that variable names it. A project whose section sets its own value is listed under that row.

  The page shows the values the running container was built with: after editing the project file, run `php bin/console cache:clear` before they change. Each row says how to change it today (a key or a variable), or that it is not built yet (phone access, the share and reserve, notification channels, pausing). Notifications states the fixed rule that only what waits on you notifies. A link at the bottom opens `/components`.
- `/setup` is the setup wizard: five steps, one per page, at `/setup?step=1` to `/setup?step=5`; no step, or anything that is not 1 to 5, opens step 1. Above the step, five numbered markers (1 Repository, 2 GitHub App, 3 AI account, 4 Check, 5 Done) each link to their step; the ones before the shown step are marked done, since the wizard keeps no record of finished steps. On a phone only the bars show, with the line "Step 3 of 5: AI account" under them, and the step's buttons stay at the bottom above the tab bar. Each step has **Back** (except step 1) and **Continue** (except step 5; step 3 shows **Skip** in its place while it offers the key field).
  - Step 1, **Connect your repository**: paste an address and press **Check the address**. An empty field gives "Paste the repository address."; another host gives "Only a repository on GitHub can be connected."; anything that is not `https://github.com/owner/name` (a trailing `.git` or slash and `www.` are fine) or `owner/name` gives "This is not a repository address: use https://github.com/owner/name or owner/name." A good address shows "GitHub, repository owner/name". Intakt does not keep it yet: a project's repository is set as `github` under its `watch` section in the project file that `INTAKT_CONFIG` names.
  - Step 2, **Create Intakt's GitHub App**: the **Create the app on GitHub** button is disabled, because creating the app from the page is not built yet; Intakt reads its app from `GITHUB_APP_ID`, `GITHUB_APP_INSTALLATION_ID` and `GITHUB_APP_PRIVATE_KEY` (see [Intakt's GitHub App](#intakts-github-app)).
  - Step 3, **Add an AI account**: which providers have a key; while none has and none is kept, one field to paste a key with **Keep the key**, which comes back to step 3 with what happened, and **Skip** (see [Running the demo on a Hugging Face token](#running-the-demo-on-a-hugging-face-token)); the variable for each provider without a key; and the first project's tiers. A kept key that cannot be read shows as the step's error.
  - Step 4, **Check the project**: for each configured project, its Code reviewers (or why it has none, marked broken) and whether a boot of its main branch failed, with the reason as the board's boot banner gives it, or "no failed boot of main recorded". With no project, "No project is configured yet: ..." is the step's error. **Run again** reads it again.
  - Step 5, **Ready to start**: **See a real review**, with **Play the demo run** as the step's one main button and "1 minute · no key" above it while the recorded review can play; once it has played, "The recorded review has played. Its rounds are in the review list."; otherwise one plain line says the install has no recorded review and, while the key field of step 3 is shown, "Add a key in step 3, AI account, to run one live.", else that a live review can be started or opened below, or that nothing below can start one yet. Then Read, Check, To fix (the reviewer, the judge and the developer), and **First review**: on the compose demo **Start the first review** reviews the sample change; once a review ran, **Open the review** opens it.

  The wizard shows no command to copy and no MCP address: connecting your own agent is described in [MCP](mcp.md). Keeping the repository address, creating the GitHub App and adding more than the one key from the browser are not built: they are done in configuration today.
- `/reviews` lists every round, newest first, one row each, titled by its change and round number ("sample-change, round 2"; "Unnamed change" or "round not numbered" for a round started before Intakt recorded them). A round with an outcome leads its row with it, before the title, as a label with its icon in larger type (**Approved**, **Changes requested**, **Blocked** or **Failed**).

  Under the title the row shows the project, before there is an outcome the round's state (**In progress** with a green dot, or **Checked**, without a check mark, for a judged round without a recorded quorum), the number of findings once judged, the number of reviewers, and when it started as a relative time ("just now", "5 min ago", "2 h ago", "3 d ago"; hover it for the stamp in UTC).

  The whole row is one link to the round's review, at least 44 px tall. The round id is below the link in small type; one click selects it for copying. `/reviews?project=<name>` chooses that project in the top bar's project filter (below); each project on the first page links there.

  Above the rounds, under "Merged at the review budget", a table lists every completed merge of a head the [round budget](#reviewing-a-branch) marked `merge`: the project, the change, the reviewed commit and when it merged (UTC), newest first. A head that has not landed, or that landing refused, is not listed. The project filter applies to it, and the section is absent while there is no such merge.

  Under it, "Catch-up reviews" lists the [catch-up reviews](#substitutes) that are due or done. The project filter applies to it too, and the section is absent while none is due.

  Also above the rounds, under "Pull requests that failed", a card for each watched pull request whose head failed last time it was tried names the pull request and whether it is backing off or was handed over to the Maintainer ("Pull request 7: backing off"), shows the cause in red, then the failures in a row and the next try (UTC).

  A pull request whose cancelled CI run no newer run replaced has a card on `/reviews` too (the board shows no banner for it): "Pull request 7: CI cancelled" with the recorded reason, and no failure count or next try. Any later watcher line for that pull request clears it.

  The card goes once the head is read, its round is queued or its pull request is closed. When the project filter hides every round or every such card, the list says "No review for this project yet" or "No failed pull request for this project" instead of leaving an empty list. The cause is redacted like a log line, so a configured key or token never appears on it.

  When a GitHub App installation is set (`GITHUB_APP_INSTALLATION_ID`), the section "Forge budget this hour" at the top lists it with its calls used and calls remaining this hour, from the latest answer GitHub sent, and marks the forge reserve **In force: routine reads wait** while less than the reserve is left (see [Intakt's GitHub App](#intakts-github-app)), else **Not in force**; before an answer of this hour reported the budget it says "No reading this hour".

  The section shows what was known when the page loaded; reload to see newer figures.
- `/search?q=<words>` answers the search window of the top bar: not a page but a piece of one, a list of results in groups, in this order: **Actions**, **Reviews** (each round titled by its change and round number, such as "sample-change, round 2", with its project and state and, once it has an outcome, that outcome first in the row as the same icon-and-words chip the review page uses (Approved, Changes requested, Blocked or Failed), and, on a line below in small type, its round id, which one click on the id itself selects for copying; a round whose change has no name reads "Unnamed change", one without a number "round not numbered"; the whole row, at least 44 pixels tall at every width, links to its review, all but the id's own text; a round id typed into the search still finds its round), **Projects** (each with its number of review rounds, linking to its reviews) and **Pages** (Reviews, Projects, Trends, Team and Components). Words are separated by any white space, including a no-break space or an em space, and spaces of that kind at the start or end of what you typed are ignored. A result is found when every word you typed appears in its name, its line under the name, its group's name or, for a review round, its round id, in any case; each group shows at most 10. Every result names its project, or says "All projects". With no words it shows **Recent**, the 5 newest review rounds, then the actions. When nothing matches it says "No results for" your words, suggests what to try (a project of yours by name, a round id or a page), and offers **Clear the search**, which asks again with no words. The actions today are "Add a project", which links to `/projects/new`, and "Switch light or dark theme".
- **Search**: the search window opens over the page, which stays behind a dark veil and cannot be reached until the window closes. The cursor is in its field, whose focus ring follows its rounded edge with room between the ring and the text, which starts empty and shows Recent and the actions; every letter you type asks `/search` again and shows its groups. The first result is highlighted: the Up and Down arrows move the highlight (past the last result it starts again at the top), Enter opens the highlighted result (a review, a project's reviews, a page or Add a project) or runs it ("Switch light or dark theme" switches the look and closes the window), and Escape, Ctrl K (Cmd K) again or a click beside the window closes it and puts the cursor back where it was. A click on a result does the same as Enter, and pressing the mouse on a result leaves the cursor in the field, so the arrows and Enter keep working after it. The round id under a review is the exception: a click on the id itself selects it for copying and neither opens the review nor closes the window, while a click elsewhere on its line, such as on the words "Round id" or beside the id, opens the review like the rest of the row. Until the results for what you just typed have arrived, the arrows and Enter do nothing, so Enter never opens a result for other words. If you type with an input method that composes text, such as Japanese, Chinese or Korean input, Enter and the arrows go to it while it composes, so Enter confirms your text instead of opening a result. Tab stays inside the window. When nothing matches, **Clear the search** empties the field and shows Recent again. If Intakt does not answer, the window says "Search did not answer."; typing again asks again. On a phone (narrower than 761 pixels) the window fills the whole screen, shows a **Cancel** button next to the field instead of the key hints, and has result rows at least 52 pixels tall; Cancel closes it like Escape does, and Tab then also stops on Cancel. Matching words are not highlighted in the results yet.
- `/reviews/<round id>`, linked from each round on `/reviews`, shows the whole review the round belongs to: every round of the same change in the same project, in round order. A pull request's rounds count as one change whatever letter case names it (`acme/widgets` or `Acme/Widgets`), and also with a `#fragment`, a `?query` or a trailing `/` after its number, so they are numbered 1, 2, 3 in one sequence and shown as one review, also across an upgrade; rounds an older install stored under two spellings of one pull request (two letter cases, or an address with a `?query`, a `#fragment` or a trailing `/`) keep their own numbering and their own review. Such an old review kept apart is history only: its page offers no **Start round**, and new rounds of the pull request start from the review under its plain lowercase address. Two local branches whose names differ only in letter case (`feat/Widget` and `feat/widget`) are two changes, as git treats them, on SQLite and PostgreSQL; MySQL and MariaDB compare names without letter case, so there they share one numbering. While a round runs, a reviewer's heading in the live log, its role and model, appears with that reviewer's first live update of any kind: a tool call, streamed text, an answer or a retry notice. When a reviewer is asked again, the new try's text replaces the old one and the heading already shown stays as it is; a reload shows the model of the latest try. Each round stored as a replay carries a **Replay** label beside its heading in the timeline, and beside "Now: round N" while it runs; a live round has none, also in a review that mixes live and replay rounds. Only when every round of the review was stored as a replay does a **Replay** label under the title say "A recording played back: its verdicts were never given on this change and never count as one." While the latest round is not judged yet and has not ended (see the end of this item), a current state block, "Now: round N in review", shows how many of its reviewers finished, each reviewer's role, model (its tier and `model not recorded` for a reviewer started before Intakt recorded the model or whose start recorded an empty model, as in the reviewer table, so the cell is never empty) and its outcome (or, while it has none, its state in muted words), the open findings (the act list of the newest judged round: every P1 and P2 finding that passed the quote check, whatever the judge marked, and the P3 findings the judge marked `act`, each linking to its card in the Full record (see [The review page's main view and Full record](#the-review-pages-main-view-and-full-record)), which opens with that card's pass open and shows the card just under the top bar (on a phone under the Timeline and Live log switch too), and each at least 44 pixels tall on a phone; "No finding is open." before any round is judged) and that the judge has not judged the round yet; on a page the live updates reach, the finished count changes as reviewers answer, a stopped reviewer turns `stopped`, and once the judge decides the block goes without a reload: the owl's card states the call and the finding groups take the block's place, while in the Full record the round's heading shows its outcome with "Judged" in muted words and the timeline shows its findings and calls. The round's outcome line (the outcome and the quorum policy) also appears there without a reload. The Timeline, the Live log, the session summary, the line of facts and the round tables described next are on the Full record. Under "Timeline", every round the judge has decided has a one-line heading (after the round number, its outcome as a label with its icon: "Approved", "Changes requested", "Blocked" or "Failed"; then "Judged" in muted text, `outcome not recorded` when the round has no recorded outcome, its number of findings, and the time it started and the time it was judged, in UTC) ending in a chevron that turns when the round is open; a click or Enter on the heading opens or closes the round, and Escape anywhere in an open round closes it and puts the keyboard back on its heading. The newest round of the review starts open when the judge has decided it, so a judged review shows its verdict and findings without a click; every other decided round starts folded to its line, also the newest judged one while a newer round is still in review; a round judged before Intakt kept the findings says `findings not recorded` there instead of a count, with how many ids the judge marked (`2 marked by the judge`) when it marked any; the round still running stays open. While the latest round is not judged and has not ended, a "Live log of round N" panel sits beside the timeline (under it on a screen 1100 pixels wide or narrower; on a phone, 760 pixels or narrower, a Timeline and Live log switch that stays under the top bar shows one of the two, the timeline first (Tab reaches the chosen one of the two tabs and then the chosen pane, also a live log with nothing in it yet; the Left and Right arrow keys choose and focus the other tab, Home always chooses Timeline and End always chooses Live log, also when that tab is already chosen), and choosing a finding id brings the timeline back when the finding has an entry there (a finding of a round still running has none yet, so the live log stays); from 1500 pixels wide the page grows and the log scrolls within 520 pixels, and from 2200 pixels wide the session summary below becomes a column beside the log) with each started reviewer's tool calls in plain words (`read src/discount.js`, `listed src/`, `searched for "discount" in src`, never a tool's name, and `[redacted]` in place of a recognized credential, a known token or key format, in a searched text or a path) and text under its role and model, and once its answer is read, its verdict and one line per finding (severity, file and line, and text written as on the finding cards); when a reviewer is asked again (its first try broke off, was stopped at its output limit, could not reach the model endpoint, or gave no usable verdict), the second try's text replaces what the first try wrote, under one line "First try gave no usable answer, so the reviewer was asked again.", so the two answers are never read as one (the first try's tool calls stay in the list, because the log shows what each reviewer did); before any reviewer starts it says they will appear there, and once every round is judged the timeline takes the whole width. A session summary stays at the bottom of that panel while the log scrolls above it: the round's tool calls by kind in plain words ("File reads", "Directory listings", "Searches") with their total (just "No tool call yet." until there is one), the cost of the round and of the whole review so far (each figure sits under its label, and a long one such as `0.0140 USD, prices of 2026-11-13` wraps at its spaces, never letter by letter), each file the reviewers read, and the findings this round (each open finding the round checks, marked `Checked, resolved` once the round resolved it or `Open`, and each other finding it reported, marked `Reported`; each shows its kind's symbol and its short title, or its whole text and no symbol when it was recorded without them; reported findings appear once every reviewer is in; code the reviewer marked with backticks is shown as code and bold or italic marks are left out, as on the finding cards). Each finding id stays on one line beside its text, also on a phone; a long finding text wraps in its own column instead. Choosing a finding id there highlights that finding's entry in the timeline, opens its folded round and scrolls to it, moving the highlight off the earlier one, also on a page the live updates do not reach; a finding the judge has not marked yet has no entry, so nothing changes. The figures come from what Intakt recorded for the round, summed over its reviewers, kept up to date on a page the live updates reach: the tool calls, the cost of the round, the files read (with `[redacted]` in place of a recognized credential, a known token or key format, in a path) and the findings change as the reviewers work, without a reload (the cost of the whole review so far changes after a reload). Without the live updates the page shows them as of when you loaded it. A tool call whose record could not be saved is left out of those figures (the reviewer carries on and gets its answer as usual, and Intakt logs an error), so a total can be one short. A round Intakt holds no record of says so instead. For each round: its number with its outcome beside it ("Approved", "Changes requested", "Blocked" or "Failed", with its icon; while it has none, its state in muted words such as "In progress"; a judged round adds "Judged" in muted text after its outcome, unlike `/reviews`, whose rows show only the outcome), then its id and start; a reviewer table with one row for each reviewer that started: its role, the model it runs on (for a reviewer started before Intakt recorded the model or whose start recorded an empty model, its tier and `model not recorded`), its outcome (a green dot and muted `running`; once it answered, its outcome with its icon, "Approved" with the check mark, "Changes requested" or "Blocked", also for one recorded while the project was in the former shadow mode; "Failed" with why it failed in muted words; "Blocked" with why; or muted `stopped`, followed by the substitute that answered for it when there is one; a failure in plain words, such as `stopped at its output limit`, never an error's class name) and its number of findings (`no answer yet` while it runs, `no answer` when it gave none), with a Stop column only while a reviewer of a round that is neither judged nor ended (also by a failed judging) is still running, so no column is empty; once the judge has decided, the round's outcome line ("Outcome: Approved", "Changes requested" or "Blocked"), decided by the panel's quorum policy over all its reviewers exactly as `intakt:review` decides it, with how many reviewers failed: a failed reviewer gives no approval, so a two-reviewer panel never quietly becomes a one-reviewer approval (a round started before Intakt recorded its quorum policy says so instead of an outcome); once the judge has decided, every finding as a card: its severity as a chip (`P1`, `P2` or `P3`), its id (`F1`, `F2`, ...) and, as its title, the reviewer's stored short title, after its kind symbol when a kind is recorded, or, for an older finding recorded without a title, the first sentence of the text's first line and no symbol (a sentence never ends inside code the reviewer marked with backticks, so `` Keep `Ready? yes` as the prompt. More. `` gets the title "Keep `Ready? yes` as the prompt."), with the whole text below the title when it goes on, and `Text not recorded.` as the title when the text is missing or only white space; the text is written with code the reviewer marked with backticks shown as code and without the delimiting backticks (backticks quoted inside code, in a longer run such as ``` `x` ```, stay) (a backtick the reviewer did not close marks the word after it as code) and with the bold or italic marks the reviewer put around words left out (`**greater than**` reads as greater than, `*why*` as why; marks inside a word or a code span, such as `max_retry_count`, stay), its file and line (`src/A.php:7`, or `File and line not recorded`), and the judge's call on it (`Fix now`, `Dropped: deferred to a follow-up issue` or `Dropped: rejected or not marked by the judge`; a finding that plain code dropped before the judge is listed after them as "Quote not found in the code", with the quotes the check counted (under each, the lines of the change recorded as closest to it, with their file and line), a line saying file names, numbers and suggested-fix blocks are not checked, and `Dropped before the judge:` with its reason behind a closed **Quoted code** disclosure; findings at one place, or with one cause the judge named within one changed part (hunk) of one file and at most five lines apart, that are all on the act list are one card with one finding number, `F1`, and the other numbers below it as `Also reported as F4`, so a merged finding has no card of its own); the cards are one column, and on a phone each takes the full width with its text under the chip; and the tokens the round's model calls used (prompt, cache read, cache write, cached, completion and total, the same figures as the [token line](#reviewing-a-branch) of `intakt:review`). On the main view, the owl's card gives the answer first (see [The review page's main view and Full record](#the-review-pages-main-view-and-full-record)): **Blocked:** or **Failed:** is followed by the reason in plain words (for example "the judging failed", or "every reviewer failed, so nobody checked this change"), and a round judged before Intakt recorded its outcome reads "Checked, but the outcome was not recorded". While the latest round is still in review there is no card. If **Start round** is pressed for a project that has no reviewers set up, the page says "This project has no reviewers set up yet, so nothing was started." Above the card the main view shows the task the review checks (the task sentence of the latest round, or "Task not recorded." for a round started before Intakt recorded it); under its title the Full record shows one line of facts with small icons: the project, the change (in full, never cut), the number of rounds, the tokens (with a thousands separator, such as 2,800) and the cost of all of them, and when the latest round started (UTC). A few small labels say what kind of figure a number is, in the same words `intakt:review` prints: one in the summary line, `estimated` after the review's cost, and one in the column head of each table of the newest round, `counted` on the reviewer table's "Findings" and `estimated` on the token table's "Cost", so the page shows at most three labels however many rounds it lists. The tables of older rounds carry none. The figures under a head carry no label of their own, and the token counts, the number of rounds and a folded round's finding count carry none. Hovering over a label names where its figures come from (the rows of Intakt's ledger for a counted one, the configured price list for an estimated one); the labels are not keyboard stops, and the tip opens to the right of its label, or flips to the other side when the window has no room there. Each cost with a figure has the day of its prices after it (`prices of 2026-11-13`, or `price date unknown` when no `price_date` is set); an unknown cost has neither a date nor a label, and a round whose cost is unknown has no label on its "Cost" head. Tokens and cost are never added into one total: they stay in their own cells. Cost is the figure `intakt:review` prints for the round, at the prices in your settings; for a model with no price it says `unknown, no price for <model>`, and for a call whose provider reported no input tokens it says plain `unknown`, never 0 and never an estimate. A round judged before Intakt recorded the findings themselves says so and still lists the ids the judge marked `act` or `follow-up`, with `Severity not recorded` and `Text not recorded.` on their cards; it never claims the reviewers found nothing. A round started before Intakt recorded the change's name in the ledger is shown as a review of its own. A running reviewer in a round that is neither judged nor ended (a round ends too when its judging failed) has a **Stop this reviewer** button; pressed for a round that is judged or has ended, also from a page opened before, it stops nothing and gets `404`; pressed when no reviewer of the round runs any more, it stops nothing and returns to the page with the line "No reviewer runs in this round right now, so nothing was stopped." The button asks the reviewer to stop, and the reviewer ends at its next progress update with the verdict `blocked` (the finding `reviewer-stopped`) and the state `stopped`, without a reload on a page the live updates reach (after a reload otherwise); a stopped reviewer has no button. While the latest round is in review (not judged and not ended), a **Stop** button on the main view, at the top right, asks every reviewer of that round that is running at the press to stop, the same way; like **Stop this reviewer** it asks for a second click first ("Click again to stop the round"), and Escape takes the question back. A reviewer that has not started at the press is not asked, and starts as usual; the judge is not stopped either. Pressed while no reviewer is running (before the first one starts, or while the judge works), it stops nothing and returns to the page with the line "No reviewer runs in this round right now, so nothing was stopped." On a page the live updates reach, the button goes away without a reload once the judge decides. Pressed for a round that is judged or has already ended, also from a page opened before it ended, it stops nothing and gets `404`. The page of a round in review passes the UI check (see [Checking the pages with the UI check](#checking-the-pages-with-the-ui-check)) at all three widths in both themes. A round the judge never decided ends as `blocked`. `intakt:review` prints `blocked` for it in every case, and the MCP `start_review` tool returns `blocked` as the `decision` of its structured response, while the page tells the two causes apart: it shows **Failed** (with `Failed: the judging failed` under the heading) when its judging failed for good, or **Blocked** with `no outcome in time` (and the same advice to start a worker) once the round is older than the upper wait of its panel (one hour for each reviewer plus one for the judge) without being judged. Such a round no longer counts as running: it has no "Now" block, no live log and no Stop button, and its heading shows the outcome (**Blocked** or **Failed**) with the reason under it. An unknown round id gets `404 Not Found`.

  A finding about an unchanged line that the judge deferred or rejected is not among those open findings.

  On that page, the label before a dropped finding's reason reads `Dropped before the verdict step:`. A finding the declaration check refuted (it said a name, file or test is missing that the head holds) is listed with the dropped ones as "Refuted by the head's code", with that label and its reason and no **Quoted code** disclosure.
- `/tasks/<project>/<issue number>` shows where a task that [`intakt:build:task`](#building-one-task) worked on is, or where it stopped: the steps of its latest run, the run whose `task` step was recorded last (each step the command records names its run, so the steps of an earlier run are not shown, also when that run is still going and ends a step after the latest run did).

  Steps recorded by an older Intakt name no run: for those a run starts again at `task`, after a failed step and at a step that does not come later than the one before, so no step shows twice or after a failed one, but two runs of that time that overlapped can still mix on the page.

  Under the title "Task 42 in alpha", a meta line names the project, the issue number and when the latest step ended (UTC).

  A second line says `Stopped at mirror:` with the failure's reason when the latest step failed (`Stopped at push:` with the push's reason, for example the remote's refusal, when the push failed, and `Stopped at pull_request:` with GitHub's refusal when the pull request could not be opened) or `Every step passed.` when the `pull_request` step passed, or when an older run, recorded before that step existed, passed `push` as its last step (its timeline has no `Pull request` row).

  It says `Parked at build_job: the build asked a question.` when the build ended with a question that parked the task, and `Last recorded step: <step> passed.` otherwise.

  A parked task also shows a "Parked question" section with the question, its choices, `Recommended:` and the recommended choice, and when it was parked (UTC), each text shown as plain text with any credential replaced by `[redacted]`; the section is left out when the question is no longer stored, and a later run whose build job built removes the stored question.

  Under "Timeline", each recorded step (`Task`, `Mirror`, `Clone`, `Build job`, `Hand back check`, `Pre push check`, `Push`, `Pull request`, in the order the command runs them) has a **Passed**, **Failed** or (for the build job of a parked task) **Asked** label, the time it ended (UTC) and, for a failed step, its reason, with any credential in it replaced by `[redacted]`; each step after the latest one says **Not reached**.

  A step row the command does not write (an unknown step or outcome, a failed step without a reason, an `asked` step other than the build job) is left out. The page shows what the ledger held when it loaded; reload it to see a later step. Nothing links to it yet (the board has no build cards), so type its address. A project and issue number with no recorded step gets `404 Not Found`.

The pages answer only an address on the computer itself: `localhost`, `127.0.0.1` or `[::1]` with the dashboard's port, which is `DASHBOARD_PORT` (default 7780, set it to the port you publish on the host), plus the addresses you list in `DASHBOARD_HOSTS` for a reverse proxy ([Behind a reverse proxy](#behind-a-reverse-proxy)). Any other address in the request, or another port, gets `400 Bad Request` and no data, so a web page that points its own name at your computer cannot read them.

A change (a button or a form) whose `Origin` header names another address gets `403 Forbidden` and changes nothing.

These names stop other web pages, not other machines: a program that reaches the port can send an accepted name. What keeps the dashboard to your computer is publishing its port on the loopback address only, as `compose.yaml` does; publish it on another address and anyone who reaches it can use the dashboard ([Who can act](../design/05-architecture/13-dashboard.md#who-can-act)).

Every page comes in a light and a dark theme: it follows the browser's light or dark setting (`prefers-color-scheme`) unless a theme was chosen and stored in the browser (`localStorage`, key `intakt-theme`) with the theme button in the top bar of every page or the "Switch theme" button on `/components`.

The top bar also holds the project filter, a select of All projects and every project of `/projects` and every project a build has worked on, in name order: choosing a project hides the rows of every other project on `/projects` and `/reviews` and its failing-head cards, in the browser without reloading, and the browser stores the choice (key `intakt-project`) for every page; a stored project that is no longer listed counts as All projects.

A `/reviews?project=<name>` address with the exact name of a listed project (`1` is not `01`) overrides and replaces the stored choice. That address (what a project's row on `/projects` opens) and every review page keep Projects marked in the menu and start with a breadcrumb back: "Projects / <project>" on the list, "Projects / <project> / <change>" on a review page (the round id when no change is recorded), where Projects and the project are links.

Choosing another project or All projects there removes `project` from the address, so a reload keeps the new choice, and removes the list's breadcrumb and the Projects mark with it. An address naming a project the install does not list shows neither. When a project starts its first review round, a worker (see [Background work](#background-work)) sends the filter's list again over the live connection (below), so an open page's filter lists the new project without a reload.

A round of a project already listed sends nothing. The filter keeps the project you chose in that tab and the rows stay filtered by it, and shows All projects (with every row) only when the new list no longer names your project. The stored choice is never changed by a pushed list, and when the live connection is down the filter simply keeps working as before.

On a phone every page is laid out at the phone's own width (`<meta name="viewport" content="width=device-width, initial-scale=1">`), so the phone layout of the building blocks (larger controls, one-line banners) applies. Its fonts (Outfit, Atkinson Hyperlegible Next, Atkinson Hyperlegible and JetBrains Mono, each with its license under `assets/fonts/`), styles and scripts are served by Intakt itself, so a page asks no other host for anything.

The shared building blocks of the coming pages are built (buttons, chips, counts, cards, list and setting rows, inputs, bars, banners, sub-tabs, toasts with Undo, explained terms, loading, error and empty states).

A danger button asks you to click again before it acts and forgets that after 4 seconds or when you press Escape, a toast disappears after 5 seconds unless the pointer or focus is on it, and on a phone a banner shrinks to one line that opens when tapped.

The `/components` page shows them all, light and dark side by side, with the hover, focus and pressed look of buttons, cards, inputs and tabs held on show (no other page does that), and gives every field, select and switch on it a name a screen reader reads out. `/projects`, `/reviews` and the review page use them.

Each opens with its title and a short line under it (a review page and a project's list of reviews first show the breadcrumb described above). Projects are list rows, failed pull requests are cards, states are labels, tables have quiet headings and lines between rows (on a narrow screen a wide table scrolls sideways, and Tab stops on each table so the arrow keys scroll it).

An empty list shows an empty state, the start button is a primary button and "Stop this reviewer" a danger button, which asks "Click again to stop" first, also on a page without the live connection. The list pages are plain HTML, apart from their scripts. One in the page head picks the theme, one after the page runs the menu, the theme button, the search hint and the project filter.

Another in the page head makes a danger button ask first, opens or collapses a board column and a phone banner, and switches a review page between its timeline and live log on a phone (all answer clicks; the danger button also Escape, and the switch the arrow keys, Home and End, and Escape in an open round).

It also fades the board's side with hidden columns (on load, scrolling, clicks and resizing) and runs the search window (it asks `/search` only while you search). When the live-update hub can authorize a listener, a page also loads Turbo and Stimulus from the import map for the live connection (see below).

The list pages never refresh themselves: reload them to see newer rounds. Trends does: its figures, its charts and Up next change over the live connection. When a push leaves Trends with no review, as after the demo is removed, the page shows its empty state with a link to the setup wizard's last step. A reload shows the button **Start the first review** instead when the install can start one.

The review page of a round that is not judged yet and has not ended listens to the live-update hub and changes by itself (see below). On `/reviews`, two rounds of one change appear as two rows of the same project; both link to the same review page. On a review page, one action is offered at a time.

While a round is in review (until the Code reviewers' verdict step has called it or it has ended) the next round cannot be started and only "Stop" shows, also before the first reviewer starts and while the verdict step works. Otherwise the button "Start round N" (N is the number of the next round) starts the change's next round from the repository and base recorded when its latest round started.

It then returns to the page with a short notice floating at the bottom of the window, "Started round N.", that leaves the page where it was and goes away after five seconds on a page with live updates (or a line above the page with the reason it could not start; a failure Intakt has no reason for shows the error page instead, with a reference the log carries too).

The button asks for the number after the latest round the page knows, so pressing it twice, or pressing it on a page opened before another round started, starts nothing and says that another round took the number. The repository is recorded as an absolute path, so a round started with `--repository=.` restarts from the same repository. Rounds started before Intakt recorded the repository, base and task show a note instead of the button.

The round runs in the workers; the new round's page shows its progress live, and a reload always shows what the ledger holds. Its reviewers read a snapshot of the head in `var/data/kept-review-snapshots` (`intakt-kept-review-*`), on the data volume, so a restart, an update or a reboot leaves it for the round that is still open.

Intakt removes the snapshot once the round is judged, or once every Code reviewer of a round ended by a newer push is done. Any other round that is never judged keeps it, and `git worktree remove --force <path>` removes it.

The dashboard has no login: anyone who can reach the dashboard's address on the computer can press the button. Each reviewer that is still running in a round that is neither judged nor ended has a "Stop this reviewer" button in its row. Pressing it records a stop request in the ledger (`reviewer_stop_requested`, naming the round and the reviewer) and returns to the page with a line saying so.

A round that ended because a newer push replaced its head keeps that button on the Full record for a reviewer whose call is still running, because nobody will use its verdict.

A reviewer that has already answered, failed or been blocked, or a round that is judged or has ended in another way, has no button, and a post for it is refused with `404`. A post while no reviewer runs in a round that is in review, or that a newer push ended, returns to the page with the line "No reviewer runs in this round right now, so nothing was stopped.".

The worker running that reviewer looks for the request each time the reviewer reports progress (a call to the model, a tool call, a piece of streamed text) and stops it at the next one. A stop pressed while the reviewer waits to be tried again, or before its call to the model starts, still lands at its next progress update.

A model that reports nothing for a long time (one long answer that is not streamed) stops only once it reports progress or answers. The stopped reviewer's verdict is `blocked` with the reason `reviewer-stopped`, and the ledger records `reviewer_stopped` (round and reviewer); a stop request that was answered this way never stops a later run of that reviewer.

The page then shows the reviewer's state as `stopped` and no button, live while it is open and after a reload (a stopped reviewer still counts as `blocked`); a reviewer that the model reports as stopped without your request is never shown as `stopped`. Like the start button, it needs no login.

On a review page, "Start round N" and "Stop this reviewer" share one lock per review, whichever of the review's round pages you press them on, so two of these presses for one review never run at the same time. A press that arrives while another one for the same review is still being handled does nothing and returns with the line "Another press for this review is still running, so nothing was started." (or "... nothing was stopped."); press again. The round-wide **Stop** button does not take this lock.

The review page uses plain words, while the CLI, the MCP tools and these docs keep the technical terms: **Review pass** is a round (so "Now: round 2 in review" reads "Now: Review pass 2 in review"), **To fix** is the act list (the open findings), **Checked** means judged, and **Changes needed** is the outcome Changes requested. In the state block and the Full record, pointing at one of these words, or at its "?", shows the technical term, and Escape closes that tip while the focus stays on the word; the owl's card and the finding groups use the same words without a "?", and a finding row's tooltip names the finding's severity (P1, P2 or P3).

### The review page's main view and Full record

`/reviews/<round id>` is the review's main view, with one message. Under the title it shows the task sentence, then the owl's card once the latest round is judged or has ended: `Pass N · Checked` (just `Pass N` for a pass that ended without the Code reviewers' verdict step's call), then **Approved**, **Changes needed**, **Blocked:** or **Failed:** with the reason.

On a judged pass the card then shows the number to fix in large type (`0 to fix` on an Approved pass), an urgency bar with one segment per finding, urgent first, and the counts in words under it. Each count has its shape: a triangle for urgent, a dot for should fix, a ring for nice to have. A finding whose urgency was not recorded is counted on a line of its own.

On the card's right stands one meerkat per reviewer, labelled with its model's AI lab (the model's id when Intakt does not know its lab) and marked with a check (approved) or a cross (changes needed). A face without a verdict shows a dash and its status in words ("Failed", "Blocked", "Stopped" or "No verdict yet").

A review from before Intakt recorded the model labels each meerkat with the reviewer's tier, such as "Strong tier", and the face's tooltip says "strong tier, model not recorded".

Under the faces is one line saying whether the reviewers agree ("Both say changes needed", or "1 of 2 says changes needed" when the other reviewer failed or gave no verdict; a failed reviewer is never counted as agreeing). The line appears only when at least one reviewer gave a verdict. The card is amber when changes are needed and carries a **Replay** label when the latest round is a replay.

Under the card comes the path of the change: every earlier pass as done, each followed by a done Fix when it ended with changes requested, the step it is on now (bold, ringed, with the role whose turn it is standing on it: the meerkat while a pass is in review, the beaver when there is something to fix, the tortoise once it can be merged), then the steps still to come.

Pass 2 in review reads Pass 1, Fix, Pass 2, Merge with Pass 2 current. A pass that was blocked or failed shows no path, because there is no next step to name. Then come the start or stop button with a line saying what happens next, the state block while a round is in review, the findings to fix in their groups while none is, and one **Full record** link at the bottom.

The findings to fix of the last judged pass stand in three groups, **Urgent** (P1), **Should fix** (P2) and **Nice to have** (P3), each headed by its shape from the card's legend and its count. They stand side by side from 1024 px wide and stack, Urgent first, on narrower screens. A group with no finding keeps its place and says "None"; findings whose urgency was not recorded get a fourth group, **Urgency not recorded**, so none is hidden. Each finding is one row: its short title (the first sentence for a finding recorded without one) and its file and line, with the P number in the row's tooltip. A finding with a recorded kind starts with its kind symbol, named in text for a screen reader; one recorded without a kind has no symbol. There is no explanation text and nothing folds. The whole row opens the finding's own page. The state block lists the findings to fix while a round is in review, each by its kind symbol and short title, or by its whole text and no symbol when it was recorded without them, so the groups wait until no round is in review and the findings never show twice on one screen.

When The Code reviewers' verdict step's call arrives while the main view is open, it changes without a reload, as a reload would show it: the owl's card comes in, the path moves on to Fix or Merge, the state block goes and the finding groups take its place.

`/reviews/<round id>/record` is the **Full record**, reached by that link. It holds the Replay line, the line of facts, the Timeline with each round's tables, findings and the Code reviewers' verdict step's call, and the Live log, as described above. It has the same live updates and a **Back to the review** link.

The Full record opens the newest round once the verdict step has decided it, and also the round its address names. So a link to a finding's card, such as those of the state block, never lands inside a folded pass. An unknown round id gets `404 Not Found` on both views.

`/reviews/<round id>/findings/<finding id>` is a finding's own page: its urgency, how many reviewers reported it, its short title (the first sentence for an older finding) with the kind symbol when the kind is recorded, its file and line, a "Where it sits" map when the finding names a file or quotes code (the file name over a few placeholder rows with the finding's line marked and "Line N" under them, or five unmarked rows and "Line not recorded" when the line is not known, and beside it, under "Quoted by the reviewer", every code span of the finding's text as the reviewer wrote it; left out when there is neither), its whole text when that goes on, each reviewer who reported it with the model, the role and the severity they gave (also when they reported it under an id the judge merged into it; a reviewer who gave several severities shows each), and the judge's call with the merged ids and how many reports it kept once (one per reviewer and per id that reviewer reported; the number of ids instead when Intakt did not record who reported what). A pass judged before Intakt recorded who reported what says so. It answers `404 Not Found` for an unknown round, a pass that is not judged and an id that is not one of the pass's judged findings (a merged id has no page of its own). The code around the finding is not shown, because Intakt does not store it: the rows of the map stand for lines without their text. The page is as it was when opened; it takes no live updates of its own.

### The Trends page

`/trends` (the **Trends** sub-tab of **History** in the menu) shows how the reviews went, read from the ledger's review rounds of every project, whatever the project filter shows.

When the install's [bench page](../bench.md#review-bench) (`docs/bench.md`) has its review bench table, the page opens with the bench result in words, such as "The Code reviewers found 24 of 30 planted defects", then "N false alarms in all" (with the number of runs when the bench page states it once), a "measured" label and the date of the run.

Once a review has run, the octopus conducts beside it, or stands alone in that place when the bench page has no bench table (the only octopus on the page).

Under it come tiles, three per row on a phone, each giving one figure above a short label with a few words saying what it counts, and a small role character in its corner (the meerkat for the passes and the findings only one reviewer raised, the owl for the tiles of the to-fix count, the time to verdict and the cost per pass).

Point at a label or reach it with the Tab key and a tooltip says more, and Escape closes it while the focus stays on the label. A tile shows only when there is a figure for it, so a page with few reviews shows fewer tiles:

- **Passes** (caption "Reviews run so far"): every review round started.
- **To fix** ("Serious, kept by the Code reviewers' verdict step"): the findings of severity P1 or P2 the Code reviewers' verdict step put on a round's list of things to fix. A round with a finding on that list whose severity was not recorded (kept only as the verdict step's mark) is left out, because it may have been a P1.
- **One reviewer only** ("Findings no one else raised"): the share, as a whole percent, of the findings the Code reviewers' verdict step kept to fix (one per entry on a round's list of things to fix) that only one reviewer of the round reported. It counts the rounds with a full record of who reported what.

  An entry counts with every finding the verdict step joined into it. So an entry that joins two findings of one reviewer still counts as one reviewer's, and two reviewers that reported the same known finding again both count.

  When a round completes, Intakt writes down which reviewer reported which finding. Only rounds with that record for every reviewer that answered are counted, and the tile's tooltip says so. Rounds completed before Intakt wrote it, or with a record that cannot be read, are left out. While no judged round has that record (or its rounds have no entry to fix), the tile is left out.
- **Time to verdict** ("Median, start to verdict"): the median over the judged rounds, from the round's start to the Code reviewers' verdict step's call, such as `4 min 12 s`.
- **Cost per pass** ("Mean over priced passes"): the mean of the rounds that made a model call and whose cost is known, with the review page's "estimated" label; the label's tooltip names the price list's date.

Under the tiles, up to three charts, each with a short title and a chip saying whether its figures are counted or estimated, and, for a screen reader only, a table of the same numbers and a one-line takeaway; neither is shown on screen, and there is nothing to open. A chart with no data, or with only zeros, is left out, and so is one reviewer's small chart with only zeros:

- **Catches by reviewer:** one small chart per reviewer role (such as correctness and security), with a bar per severity (P1, P2, P3) counting the findings that role reported, all on one scale.

  A legend names the solid part of each bar, and the number in brackets above it ("3 (2 alone)"), as the findings only one reviewer reported (no other reviewer of the same round reported them).

  A finding the Code reviewers' verdict step joined into an entry counts with the entry's other findings. It counts under the severity its own reviewer gave it, even when the entry took a higher one from a finding it joined. A finding dropped before the verdict step (for example, for quoting code that is not there) still counts for its reviewer.

  The takeaway names the reviewer with the most P1 findings and how many of them only it found ("The security reviewer found the most P1 findings, 3, and 2 of them no other reviewer found."). With a tie it names every reviewer tied at the top with how many only each of them found. Without a P1 it says "No reviewer found a P1 finding.".

  Each reviewer counts under the severity it gave, so two reviewers that report the same finding at different severities each count their own. Only judged rounds with a full record of who reported what, and at which severity, count, as for the "One reviewer only" tile. Rounds from before Intakt wrote down those severities are left out.
- **Checked findings:** one bar per outcome over every judged round: **Kept to fix** (on the act list), **Merged** as a duplicate into another finding's entry, **Deferred** to a follow-up issue, **Rejected**. The takeaway reads like "The Code reviewers' verdict step kept 9 of 14 findings and rejected 2.".

  Three kinds of round are left out. Rounds judged before Intakt recorded the findings themselves (only the verdict step's marks are kept) are left out, because their rejected findings cannot be told apart.

  Rounds where the verdict step's answer could not be read are left out too. Intakt then puts every P1 and P2 on the act list and gives the P3 findings no call, so none of that is the verdict step's. So are rounds from before Intakt wrote down whether that happened.
- **Passes and cost per day:** two small charts on one row of days, **Passes** and **Cost (USD)**, one bar per day on which a round started (days are counted in UTC; days with no round are not drawn). It shows only once rounds started on 3 or more days; before that it is left out, never an empty grid. The cost chart and the table's cost column appear only when at least one day has a cost; with none, the one chart is titled **Passes per day**. Rounds and cost are two charts, not two lines on one, so one color serves both. Each has its own takeaway ("Reviews ran on 4 days; the busiest was Oct 27, with 5 rounds.", "The costliest day was Oct 26, at about 0.0125 USD."), and the cost is marked estimated, as the cost tile is. A day's cost counts the rounds that made a call and is known only when every one of them has a price; a day without that reads "No data" (no bar, in the tooltip and in the table), never 0, and a positive cost reads "less than 0.0001" when it would round to 0.0000 at four decimals (0.00007, for example, reads 0.0001). A day with a positive cost always draws a bar, however small, so it never looks like a free day or a day with no data. Once the days span more than one year, each day carries its year. With many days, the numbers and day names under and above the bars show on every second, third or later bar so they do not overlap; the tooltips and the table still give every day. The screen-reader table lists each day with its rounds and estimated cost. With the **Demo review** toggle off, the demo's days are left out too, so the count of days can fall below 3.

Each bar can be reached with the Tab key, and pointing at it or focusing it shows a tooltip with the count first; it stays while the pointer is over a bar or a bar has focus, and Escape hides it, wherever the focus is. On a phone the charts stack.

A figure with nothing to read it from has no tile, never a 0: no judged round, no judged round whose act-list severities are all recorded, no judged round that records who reported what, or no priced round. A chart without data is left out.

The recorded demo review fills the Catches by reviewer and Checked findings charts on its own, so a played demo run shows them without a key. The per-day chart is then left out, since the replay is one day.

A round counts in the Catches by reviewer and Checked findings charts only when every finding the Code reviewers' verdict step named is among the findings it recorded. The per-day chart counts every started round in the selected data.

When the ledger holds rounds played back into the replay project (`intakt:demo:replay`), a **Demo review** toggle sits next to the title. It is on (pressed, with a check mark) while those rounds are counted. Pressing it opens `/trends?demo=0`, which counts without them and shows the toggle off, and pressing it again counts them again.

Before any review has run the page shows the waiting octopus and one button, **Start the first review**. On the compose demo it starts the sample review exactly as the setup wizard's Ready step does. On an install without the sample change it opens the first review on that step (`/setup?step=5#step-first-review`), which says what is missing.

At the bottom of the page, **Up next** lists the review rounds the board shows in review now, from the same state the board reads, so it lists them also before the first round is judged and with the demo review left out of the figures. A round that ended without the Code reviewers' verdict step's call is the one exception: the board keeps it under In review, Up next does not list it.

Under **In progress** are the rounds where a reviewer has started, each with the roles of the reviewers that started (a round stays there after its reviewers answered, until the Code reviewers' verdict step decides it); under **Waiting to start** are the rounds no reviewer has started yet, then the rounds the watcher has queued for a pull request whose review has not opened yet ("Pull request 7", "Queued, not started yet").

Within each group the rounds come newest first, and in Waiting to start the queued-only rows come after the rounds whose review has opened. Each started round's row names the change ("Unnamed change" for a round started before Intakt recorded it), the project and, when one was recorded, the round number, and is a link to the round's review page that the Tab key reaches.

A queued round's row has no link, because its review page only exists once its review opens; from then on it is listed with its link. The watcher usually opens the review as it queues the round, so such a round is listed with its link at once, under Waiting to start until a reviewer starts. With no round in review or queued it reads "Nothing running or queued.".

While the page is open, a round that opens, a reviewer that starts, a round the Code reviewers' verdict step decides or a step of the demo's playback moves the list over the live connection (above), without a reload. When the live connection is down, the list stays as the page loaded it, and a reload shows newer rounds.

### Live updates (in progress)

While a review runs, Intakt sends each reviewer's tool calls, its text and each round's progress ("1 of 2 reviewers finished", "Checked."; sent when the round opens and on every change) to the live-update hub built into FrankenPHP. The round's state also counts how many reviewers started, from the same state as the finished count, and each update changes both together.

So a Full record you opened before the reviewers started says "2 of 2 reviewers started" under Reviewers and "2 of 2 reviewers finished" in the round once the Code reviewers' verdict step decides, without a reload (the main view's state block counts the same way until the verdict step decides, when it gives way to the owl's card and the finding groups).

A reviewer's text before a tool call (what it says it reads next) is sent in one piece when it calls that tool. Its answer is never sent as the text it wrote. Once Intakt has read it, the review hands the live updates the verdict and each finding's severity, file and line, kind and title, or, when the answer could not be read as a verdict at all, only a note that it could not be read.

The title is the reviewer's short title, or, for a finding written without one, the first line of the finding's text. The live log shows the kind as a small symbol before the title, and no symbol for a finding without a kind. It shows the title without its bold and italic marks and shortens what it shows to 160 characters, ending in `…`, when it is longer.

The hub gets that and never the reviewer's raw answer, and the review page adds it to the reviewer's live text as a verdict line and one line per finding, or as the single note.

The checks Intakt runs on a verdict it could read (a malformed tool call, a finding id reserved for failed reviews such as `reviewer-stopped`, an id never given for the change, an id marked both resolved and repeated) come after that, so an answer they refuse still shows its verdict line and findings in the live log.

The reviewer is then asked once more (the second try's text replaces it, as below) or, on a second refused answer, fails, and the refused verdict never counts.

The review page of a round that is not judged yet and has not ended (blocked with no outcome in time or because a newer push replaced its head, or failed because its judging failed) shows them without a reload: the round's "N of M reviewers finished" line and its "N of M reviewers started" line under Reviewers, and the same count in the current state block.

When a newer push ends the round while the page is open, the page shows that without a reload too. The main view gets the card "Blocked: a newer push replaced the head under review" and loses the current state block and the **Stop** button. The Full record shows the same reason under the round's heading; its live log stays until you reload.

A reviewer still running in that round keeps its "Stop this reviewer" button on the Full record until it ends. The page takes the outcome of every reviewer that has not finished, also of one still waiting to start, and also when you open the page after the round ended.

The block also goes once the Code reviewers' verdict step decides, and the round's head turns from muted "In progress" to its outcome, or to muted "Checked" when it has no recorded outcome.

Each finished reviewer's outcome shows with its icon ("Approved", "Changes requested", "Blocked" or "Failed"; muted "answered" when its outcome could not be read, muted "stopped" for a stopped one) in the reviewer table as a reload shows it, and in the current state block, with why a failed or blocked one ended. The finding count of a reviewer the table already listed appears after a reload.

The round's findings show with the verdict step's call on each once the Code reviewers' verdict step decides, and the live log beside the timeline shows each started reviewer's tool calls and text.

A reviewer that starts after you opened the page appears with its first live update of any kind (a tool call, streamed text, an answer or a retry notice), under its role and model, and gets a row in the current state block named the same way (`running`, or its outcome once it finishes, or `stopped`).

Once it finishes or is stopped, it also gets a row in the reviewer table with its role, model, outcome and number of findings, as a reload shows it, without a stop button.

When Intakt cannot read the reviewer's start from its ledger as it sends the update, the reviewer shows as "A reviewer (role not read)" in the live log and the current state block, and its table row says `role not read`, `model not read` and "shown after a reload", until you reload; such a row, and a reviewer the table already lists, then shows its state as a muted word ("answered", "failed", "blocked" or "stopped") instead of an outcome.

The reviewer table of a round that is not judged yet and has not ended is shown also while no reviewer has started; an ended round without a started reviewer has no reviewer table. The History page listens for its own rows as well: each change the ledger stores appears at the top of its table while it is open, filtered by the project, chip and text you chose, and a change it missed shows on reload.

Every dashboard page (the project list, the review list, the review page, History and the Waiting on you page) also opens one live connection that listens to the shell topic `dashboard/shell`. The Waiting on you page also listens to its own topic `dashboard/waiting`, and its items and panels change while it is open.

Every page gets the same permission, which covers the shell, Waiting on you and History topics, every round's updates and every project's, so opening a list does not stop a review page in another tab from updating.

Published on the shell topic are the project filter's list (when a project starts its first review round), the board, the project cards, the Health page's pieces and its broken count, the Trends page's figures and Up next, the setup wizard's first review and, in the demo, the demo's caption.

The board is sent each time a reviewer starts, each time a round's progress changes, after a verdict is published, and after a watcher pass that recorded a pull request's state (such as red CI), a new commit, or the owner's approval, its dismissal or a send-back: its headline line, its **Set up Intakt** button, its first-day octopus, Working now, its Waiting on you, In review and Done columns and its status line.

It changes those parts to the pushed ones while the page is open, so a review that starts shows as a card in In review and in Working now, and the status line counts its reviewers, without a reload. A watcher pass that measured a `check` job sends the board too, so the status line's check times follow without a reload.

A build sends no update of its own yet, so a build's Working now card and the build count in the status line change only with such a push or a reload (a card you reached with the keyboard, or an explained term on it, keeps the keyboard focus when its column changes, and the page does not scroll).

When the dashboard runs without live updates (for example without a hub key), the board shows these parts as they were when the page loaded, and reloading the page shows the current one. The filter gains the new project and keeps the project this browser tab chose, so the lists do not change by themselves, and the review list and the project list show only what the ledger holds, also when the hub is down.

The page needs a browser with JavaScript for this; without it, or when the hub is not running or `MERCURE_JWT_SECRET` is not set, the page shows the same state as the ledger on every reload and nothing else breaks.

When the page loses its connection to the hub, a line at the top of the page says "Reconnecting." with the time it was lost, and counts down to the next try, every 5 seconds (Try now tries at once; a try still waiting for the hub's answer is left to finish for about 15 seconds, then replaced by a fresh one); the top bar shows "Offline" (not on a phone).

When the hub address in `MERCURE_PUBLIC_URL` names another host or port than the page's address and the page never reached it, the line counts down once as above; when the one more try fails too, or gets no answer for about 15 seconds, it turns red and says "Live updates can't connect." with both addresses, and what to set `MERCURE_PUBLIC_URL` to.

It then no longer counts down or tries again, and Try now is gone: fix the setting, restart Intakt and reload the page.

When the hub's host name is on another domain than the page's (such as `localhost` and `intakt.lan`), the page cannot subscribe there at all: it shows these words from the start, with no countdown, its buttons keep working, and it does not update by itself.

After two minutes the line turns red and says "Can't reach Intakt." Both go away once the connection is back, and if the page had received an update before the drop, the updates sent in the meantime follow.

While the line shows, it adds that actions wait until the connection is back: the buttons that change something (Start round N, Stop, Stop this reviewer) are disabled, and enabled again once the connection is back; a button that was already disabled stays so. An elapsed time, such as "42 min", shows the time of the drop beside it ("42 min at 11:12") until then; no page but the components page shows one yet.

To run the hub, set `MERCURE_JWT_SECRET` (at least 32 characters) in `.env.local` and start FrankenPHP from the repository with `frankenphp run --config Caddyfile --envfile .env.local --envfile .env`. FrankenPHP does not read the `.env` files on its own, and the first file that sets a value wins, so `.env.local` comes first.

The same command also serves the dashboard in worker mode on port 7781 (`SERVER_PORT`), in the `dev` environment `.env` sets; because `.env` sets `DASHBOARD_PORT=7780`, its pages answer `400 Bad Request` there until `.env.local` sets `DASHBOARD_PORT=7781`. FrankenPHP's admin API answers on `localhost:2019` only, where `intakt:server:status` reads it. If the hub is not running, reviews are not affected: the update is dropped and a warning is logged.

Intakt also has a general way to send updates to the other dashboard pages, which the project filter, the board's headline and the Waiting on you page use (the Waiting on you count in the menu is planned to); it works the same way: when the hub is not running or refuses the update, the update is dropped, the warning "A live dashboard update was not published." is logged, and the page or work that sent it carries on.

A `docker build` or an install from the repository needs `php bin/console importmap:install` once, to download Turbo for the dashboard pages that listen for live updates.

### The status document

Intakt can describe what it is doing as one JSON document, the status, which the owner's own dashboard reads until Intakt's dashboard replaces it. Its fields are documented in [status.schema.json](../user/status.schema.json), a JSON Schema, and Intakt's tests check every document they build against that file.

Print it with `php bin/console intakt:status --format=json` (JSON is also the format when `--format` is left out, and any other format is refused with an error): the command writes the document as one line and exits with 0.

The dashboard serves the same document at `/status`, for example `http://localhost:7780/status` with the default `DASHBOARD_PORT`, as `application/json`; like every dashboard page it answers only when the address names `localhost`, `127.0.0.1` or `[::1]` with the dashboard's port, or an address in `DASHBOARD_HOSTS`, and answers `400 Bad Request` under any other name, so another site cannot read it through your browser.

It answers `GET` (and `HEAD`, which returns the headers and no body); any other method is refused with `405`. The status is read from Intakt's database only, so it still answers while no worker runs; a stopped worker then shows as messages waiting in a queue.

- `generated_at`: when the status was read (UTC).
- `holds`: the install-wide holds in effect (`drain`, `failure-back-off`, `pause`, `budget-back-off`), the one that wins first. Only the name is given, never when it ends.
- `queues`: each background queue with the number of messages waiting for a worker (`async`, `failed`), or `null` for a queue that cannot count them.
- `projects`: one entry per project the watcher watches or a section names, by name. Each has:
  - `mark`: `replay` for a project stored as a replay (a recording played back for the demo, whose verdicts never count), else `live`. Each entry of `lanes.review`, `waiting_for_owner` and `last_outcomes` carries the `mark` of the round it names, as that round was stored: `lanes.review` and `waiting_for_owner` that of the latest round, `last_outcomes` that of the last ended round. A round started before its project was marked stays `live`, and a replay round started after a live round of the same change is `replay` while the live round's outcome stays `live`.
  - `lanes.review`: the review rounds in progress, newest first, each with its change, round id and number, start, its number of reviewers and one step per reviewer a worker has started (role, tier and `running`, `verdict`, `failed`, `blocked` or `stopped`). The schema also accepts `interrupted` (a reviewer waiting for the network), but the status does not report it yet, because it does not read the ledger's `step_interrupted` rows yet. Fewer steps than reviewers means the others still wait for a worker.
  - `lanes.build`: each task `intakt:build:task` worked on, newest first, with the latest step of its latest run (`task`, `mirror`, `clone`, `build_job`, `hand_back_check`, `pre_push_check`, `push` or `pull_request`), whether that step `passed`, `failed` or `asked`, the failure's reason (or `null`), when the step ended and `question`.

    A task parked on a question shows its `build_job` step as `asked`, and `question` then holds the question it is parked with: its `text`, its `choices`, the `recommendation` and `parked_at`, each text with any credential replaced by `[redacted]`; `question` is `null` for every other step, and for an `asked` one whose question is no longer stored.

    A failed step is where the run stopped; a passed `pull_request` means every step of the command passed. A task built again shows its latest run.
  - `guard_decisions`: the pull requests the watcher holds back: `pending` (CI still runs, with when it reads again), `red` (CI failed), `waiting_for_head` (the clone could not fetch the head yet, or could not bring the base current from its origin, with when it tries again) or `failed` (the head could not be read, with the cause, the failures in a row and the next try).
  - `waiting_for_owner`: the changes on the board's Waiting on you column: the pull requests whose status is waiting on the owner (`status:waiting-on-you`, [The status label of a pull request](#the-status-label-of-a-pull-request)).
  - `needs_you`: the pull requests handed over after repeated failures, with the cause and the failures, and the tasks handed over to you, with the task number and the cause.
  - `last_outcomes`: the last ended round of each change, newest first by when it was judged or ended, at most ten.

    A judging parked in the failure transport without a ledger record still counts as failed when it is among the 500 parked messages Intakt reads there, with `end` `judging_failed`, and sorts by when its round started.

    `end` says how it ended: `judged`, `judging_failed` (the judging failed for good, after the worker's retries; the dashboard shows such a round as **Failed**), `no_outcome_in_time` (neither judged nor failed in its judging within its upper wait) or `head_replaced` (a newer push ended it).

    A judged round has its outcome (`approve`, `changes`, `blocked`, or `null` for a round started before Intakt recorded its quorum policy) and when it was judged; a round that ended without the judge has `null` for both and is placed by when it ended (when its failed judging was recorded, or when its upper wait ran out; for `head_replaced` by when it started).

    Such a round is no longer in `lanes.review`, and it stays the change's outcome while a next round of the change runs. A judging that failed for good is read from the ledger (event `judging_failed`), not from the `failed` queue, which no longer holds it.
  - `main_checks`: how long the `check` job of `.github/workflows/ci.yml` ran on the project's base branch, one entry per recorded attempt of a finished run (`push`, nightly `schedule` or manual `workflow_dispatch`; a rerun is another attempt of the same run, so `run` alone does not identify an entry), newest first by when the job completed, at most ten.
    - Each has `run` (GitHub's run id), `attempt`, `completed_at` and `seconds` (whole seconds from the job's start to its end, also for a job that failed or hit its time limit).
    - Each watcher tick lists the ten newest finished runs and records any attempt it has not recorded yet, in the ledger as `main_check_measured`.
    - A run whose `check` job was skipped (main reusing a pull request's pass) is left out, never shown as 0. The list is empty before the first recorded run, and for a project without a `github` repository.
    - When the watcher records a check over 17 minutes (17m 01s or more) from a run newer than the last such one, it files one issue in the project's repository titled "CI: the check on <branch> runs over 17 minutes", naming the run, attempt, duration and end time.
    - The issue also lists the run's slowest test files with their seconds (at most ten) and says whether the gates test pass ran, was skipped or runs in the `gate-tests` job beside `check`. That pass runs the tests of `bin/check`'s own gates; `bin/check` skips it when a change leaves the gates unchanged.
    - Both come from the log of the `check` job. When that log cannot be read or holds no result of the tests, for example because CI stopped the job first, the issue says that they are not known and stays that way until a newer slow run updates it.
    - A later slow run updates that same issue while it is open; once you close it, the next slow run files a new one. Close it while Intakt is updating it, and the next tick files a new one. It is found by its recorded number, or else among the open issues of your GitHub App, also without its label `intakt:slow-main-check`.
    - Give the GitHub App installation the `issues:write` permission for that issue. Without it GitHub may file the issue without its label, which the log then says once, or refuse it; a refused issue is tried again on each tick with a warning in the log.
    - A failed write is tried again on the next tick. The CI job's own time limit is unchanged.
  - `pull_request_checks`: the same durations for each open pull request (`change`, and `checks` with the same four fields), for the `pull_request` runs of `.github/workflows/ci.yml` at the pull request's head, newest first, at most five per pull request. The pull request whose check ended last comes first.
    - The watcher reads the finished runs of the head of every pull request the last listing recorded as open, and records any attempt it has not recorded yet, in the ledger as `pull_request_check_measured`. It reads each head at most once in ten minutes (a new head on the first tick after the listing that found it), and not while the GitHub App's hourly calls are below `github.reserve_percent`, so a check can show up to ten minutes late.
    - When the checks of two consecutive measured heads of one pull request take over 17 minutes, the watcher files the same issue main's slow check uses, or updates it while it is open. It is then titled "CI: the check on a pull request runs over 17 minutes" and names the pull request and both heads with their run, attempt, duration and end time.
    - The slowest test files and the gates test pass in that issue are those of the newer head's run.
    - Several attempts of one head count as one head, by the newest. A shorter check in between starts the count again; a head without a `check` job is passed over.
    - A closed pull request is left out (from its `head_forgotten` line), and shown again once it is reopened. A skipped `check` job (a fork's pull request) is left out, never shown as 0.
  - `overdue_green_heads`: open pull request heads whose CI the watcher read green at least 20 minutes ago and whose exact commit has no published verdict.
    - Each has `change`, `head`, `green_since` and a `reason`: `waiting_to_start`, `queued`, `in_review`, `not_published` or `ended_without_verdict`.
    - The project cards on `/projects` list the same heads, each with its reason in plain words: waiting to start, queued for review, in review, judged, verdict not published, or review ended without a verdict.
    - Only heads whose verdict Intakt publishes are listed: those of a project in [reviewer-for-loop mode](#reviewer-for-loop-mode), and in any mode those of a [pull request handed to Intakt](#pull-requests-handed-to-intakt).
    - A head leaves the list once its verdict is published, the pull request closes, it gets a new commit, or the watcher reads its CI no longer green.
    - A head whose review was already queued before this list existed appears only once the watcher reads it again.

The status carries no secret: a failure cause is redacted like a log line, so a configured key or a token in it shows as `[redacted]`, and holds and back-offs carry no end time.

### Checking the pages with the UI check

`bin/ui-check` opens the dashboard pages listed here in a headless browser, in the light and the dark theme, at 1440, 1920 and 390 pixels wide.

The pages are `/` (the board), `/components`, `/demo`, `/history`, `/projects`, `/reviews`, `/setup` (the setup wizard, every step: `?step=1` to `5`), `/projects/new` (Add a project, every step: `?step=1` to `5`), `/lanes` (the Status page), `/settings`, `/team`, `/trends`, `/waiting` (Waiting on you), the search window open on `/reviews` with "Team" typed, the page of the first round `/reviews` lists, and the page of the first project `/projects` lists.

The search window is checked once the answer to the whole word has arrived; a search that never settles, or answers without a shown link to `/team` in its Pages group, is a page error of that run. For each page it reports the accessibility violations axe finds, counted by impact (critical, serious, moderate, minor) with the first elements each one names.

At 390 wide it also reports every visible text under 15 px (the text typed into a field, or its placeholder, too) and every button, link, field, search result or other control under 44 px tall (a control counts its label's height; a link inside a sentence is not counted). It saves a full-page screenshot of each as `var/ui-check/<page>-<theme>-<width>.png`, replacing those of the last run.

It ends with exit code 0 when nothing serious or critical, no floor finding and no page error (a page that did not answer with success, a script error, or the wrong theme) was found, 1 otherwise, and 2 when it could not run (no browser, nothing answering at the address, no review round to open, or no project on `/projects` to open).

It needs Node.js 22 or later, Playwright and axe-core, and a running dashboard with at least one review round:

```sh
npm install --global playwright axe-core
npx playwright install chromium
NODE_PATH="$(npm root --global)" bin/ui-check http://localhost:7780
```

The address defaults to `http://localhost:7780`. `CHROME_PATH` names a Chrome or Chromium to use in place of Playwright's own browser.

### Walking user journeys with the journey check

`bin/journey-check <dashboard address>` walks user journeys in a headless browser against a running Intakt, each journey from a fresh page (its own cookies and storage), and prints one line per journey (a query string or fragment on the address is dropped): `passed <journey>`, or `failed <journey> at step "<step>": <what broke>`.

A failed journey also gets a screenshot where one can be saved, `var/journey-check/<run>/<position>-<journey>.png` (the run is named by its start in UTC and eight random hex digits, for example `2026-11-24T09-05-07-012Z-1a2b3c4d`, and the file by the journey's place in the run, two digits, and its name, for example `01-first-run-without-a-key.png`); when the folder cannot be created or the page cannot be captured, the line `no screenshot: <reason>` takes its place and the journey still counts as failed.

The last line counts the journeys, those that passed and those that failed.

It walks one journey, **First run without a key**, in five steps:

1. `open the last setup step and see the start`: the heading "See a real review" on the last step of the setup wizard (`/setup?step=5`), where a fresh dashboard sends its visitor.
2. `press the button "Play the demo run"`: the button on that step.
3. `reach /demo and see the demo run`: the press leads to `/demo` of the checked dashboard (not of another address) and the page there loads without an error. While the page is still on `/demo` it must show the heading "The demo run", and when it matched there, the page's latest status must still be a success, so a reload of `/demo` answered with an error fails.

   The demo page follows the run to its review page as soon as the run started, so a page that already moved on passes this step only when it went to a review page (`/reviews/<round>`) of the checked dashboard.

   A page that went anywhere else since it reached `/demo`, before or after a review page, also to a page below a review (such as its full record, however the address spells the slash), fails this step, and the report names where it went (address and path only).

   A failure that any address reported since the press fails this step, even when another address worked and the page goes on to a working review page. Only a later success at the same address clears it. The same rule applies in steps 4 and 5, until the end of the journey.
4. `wait for the verdict of the demo run`: the review page must first be shown with a success status (its own page load, or a render of its own answer since the page last arrived there); a page that leaves it before that fails at once.

   A fragment change or a reload at the same address is no new arrival, but after the match the page's latest status must still be a success, so a reload answered with an error fails.

   The step then waits for the first visible verdict heading on the review page itself ("Approved", "Changes needed", "Blocked: ...", "Failed: ..." or "Checked, but the outcome was not recorded"). That heading must be the recorded verdict, "Changes needed"; any other fails the step at once with `the verdict was "<verdict>", not "Changes needed"`, even when the page changes it later.

   A verdict heading with elements inside it fails the step too, even when its text matches: the report then reads `<text> (with elements inside its heading)`.

   From the arrival at `/demo` on, the page may only be on `/demo` or one review page of the checked dashboard; any other page, also the review page of another round, fails the step, and the report names it (address and path only).
5. `see the recorded finding on the review page`: like step 4, it looks only once the review page has reported a success status, then for the link of the recorded finding "The check changed from amount >= 100 to amount > 100.". The same address rule and the failure rule of step 3 hold until the end of the journey.

It needs an install that can play the demo run: the compose demo with its recording, a queue worker and live updates. The journey plays the run, so the next check fails at step 2 until `intakt:demo:remove` has removed it.

Before it opens a browser it asks the address for an answer and waits at most 10 seconds, the startup deadline. The same 10 seconds is the default timeout of each page action (a page load, a click, waiting for a text), except the wait for any verdict of the demo run, which has 180 seconds.

A whole step has no deadline of its own, except in steps 4 and 5: there the wait for the review page and the match share one deadline (180 seconds for the verdict, then 10 seconds for the finding).

It ends with exit code 0 when every journey passed, 1 when one failed, and 2 when it could not run: no address, an address that is not an http or https URL (its text is not printed back), nothing answering within that time, or no browser. Any output names the address without a user name or password.

It needs Node.js 22 or later and Playwright, like the UI check:

```sh
npm install --global playwright
npx playwright install chromium
NODE_PATH="$(npm root --global)" bin/journey-check http://localhost:7781
```

`CHROME_PATH` names a Chrome or Chromium to use in place of Playwright's own browser.

## Notices on your phone

Intakt pushes a notice to your phone through Home Assistant when only you can act. Today that is:

- a task handed over to you;
- a stalled blocker, or a filed advisory blocker ([The blocker label](#the-blocker-label));
- a [catch-up review](#substitutes) that failed three times or whose task could not be filed for an hour;
- a new build that needs you while [your three places are taken](#pull-requests-handed-to-intakt).

Set three variables (in `.env.local` for the container):

- `HOME_ASSISTANT_URL`: the address of Home Assistant, `http` or `https`, for example `http://localhost:8123`.
- `HOME_ASSISTANT_TOKEN`: a long-lived access token from your Home Assistant profile.
- `HOME_ASSISTANT_NOTIFY_SERVICE`: the notify service of your phone's companion app, for example `mobile_app_my_phone` (lowercase letters, digits and underscores).

Run `php bin/console intakt:notifier:test` to send a test notice. It prints `delivered through home_assistant`, or `not delivered through home_assistant:` and the reason (a missing or malformed setting, `Home Assistant was not reached (connection refused, timeout, TLS failure or an address the client refused).`, or the HTTP status it answered, a redirect included) and fails.

The reason never shows the token or the address: it names a malformed setting, not its value. An address with a user name or password (`user@` or `user:password@`) is refused as malformed; Home Assistant takes only the token.

Each notice is sent at most once per item and state: a hand-over run again, or a blocker still held by the same thing at the same commit, sends none once one was tried, delivered or not.

Every attempt is a `notice_sending` event, followed by `notice_delivered` or `notice_delivery_failed` (`php bin/console intakt:ledger:events`). When the ledger cannot record the attempt, nothing is sent. When it records the attempt but then refuses the result, the attempt counts as sent and the notice is not pushed again.

For each of the three, the Needs-you item appears on the Waiting on you page before the push. A failed push never stops the hand-over and is not tried again; the Needs-you item still shows the task, pull request or issue. With the variables empty, nothing is sent and each notice is recorded as not delivered.

## Running the container image

The `Dockerfile` builds an image with Intakt on FrankenPHP in worker mode, with the live-update hub built in. To check an image you built, run `docker/smoke-test.sh <image>`: it starts the image with throwaway secrets and checks that the dashboard answers, that MCP requests go to their own worker, that the server runs as an unprivileged user and that the admin port stays inside the container, then removes what it started. CI builds the image and runs this check on main and on every pull request that changes more than `docs/`, `tests/` or `upstream/` (the `image` job in `.github/workflows/ci.yml`). Every release also publishes a checked image, `ghcr.io/shinyredapples/intakt:<version>` and `:latest` (see [Releasing](../releasing.md#the-container-image)); use it instead of `docker build` when you run a release. Between two requests the worker clears the signed-in user, the database entities it loaded and the other per-request state of Intakt's own services, so one browser never sees another's flash messages or data. Each request also starts with the file permission mask (`umask`), locale and environment variables the worker started with, whatever the request before changed. The same reset runs between two messages of a consumer, so a reviewer's model, tools and conversation stay with its own review: the next one connects to the review tools again and sends only its own model, tools and messages (checked by `tests/Application/SymfonyAiResetTest.php`). A test in the repository (`tests/Application/WorkerModeTest.php`) checks the rest, both as the image runs and with `FRANKENPHP_RESET_KERNEL=1` (a fresh copy of Intakt's kernel for each request). The image does not set it.

```
docker build -t intakt .
# fails if the base image's PHP is below 8.5.12
docker run -d --name intakt -p 127.0.0.1:7781:7781 -v intakt-data:/app/var/data \
  --env-file intakt.env intakt
```

- The secrets are never in the image. `intakt.env` (yours, not in the repository, and left out of the build like `.env.local` and `.env.local.php`) must set `APP_SECRET` and `MERCURE_JWT_SECRET` (at least 32 bytes); the container refuses to start without them, and names the one that is missing. Nothing else is required: the image sets defaults for `MERCURE_JWT_ISSUER` (`http://localhost:7781`), `SERVER_PORT`, `DASHBOARD_PORT` and the other values in its `ENV` lines.

  When you serve the dashboard under another name, see [Behind a reverse proxy](#behind-a-reverse-proxy). Before it starts the web server, the container asks FrankenPHP to check the Caddyfile and prints the reason when it is rejected.
- Publish the port on `127.0.0.1` only (`-p 127.0.0.1:7781:7781`): the dashboard has no login (whoever reaches the port can act), and a plain `-p 7781:7781` opens it to every network the host is on, where a client can send `Host: localhost:7781` itself.

  The image listens on 7781 (`SERVER_PORT`). If you publish another host port (`-p 127.0.0.1:8080:7781`), set `DASHBOARD_PORT` to that host port (8080): the dashboard answers only `localhost`, `127.0.0.1` or `[::1]` with that port, and the addresses in `DASHBOARD_HOSTS` (see [the dashboard](#the-dashboard)), and the health check keeps calling the port inside the container.
- The database (SQLite) and the hub's history live in `/app/var/data`. Mount a volume there (`-v intakt-data:/app/var/data`): the image declares none, so without it they are lost with the container. The container runs as the user with id 10001, so a bind-mounted folder must belong to that user. It applies the migrations on every start, then serves `/projects`.
- Keep the project file on that volume and name it with `INTAKT_CONFIG` in `intakt.env` (for example `INTAKT_CONFIG=/app/var/data/intakt.yaml`). The image was built without your projects, so the container builds its cache again on every start, after the migrations and before the web server and the workers. A change to the project file, or its removal, therefore applies at the next start (`docker restart intakt`), with no `cache:clear`. A project file the cache cannot be built from stops the start with the reason in the log. A file at `/app/config/intakt.yaml` is read the same way when `INTAKT_CONFIG` is not set, but it is lost with the container unless you mount it.
- Two worker pools serve requests: `app` for the dashboard, and `mcp` for `/mcp/*` with its own thread limits (`MCP_WORKERS`, `MCP_MAX_THREADS`), so a streamed MCP answer cannot take the dashboard's threads. `APP_WORKERS` sets the dashboard's pool, `MAX_WAIT_TIME` how long a request waits for a free thread.
- FrankenPHP's admin API listens on `localhost:2019` inside the container and nothing publishes it; read it with `docker exec intakt php bin/console intakt:server:status`.
- The image ships `git`, `ssh-keygen`, `gitleaks` (the version `bin/check` pins) and the `claude` CLI (the Claude Code version a job image installs, from `docker/job/cli/package.json`). So it can scan and publish a review on GitHub, check a hand-back and judge a round on the `claude_code` provider without tools from the host. It has no `codex` CLI.

  Check them with `docker run --rm --entrypoint gitleaks intakt version` and `docker run --rm --entrypoint claude intakt --version`.
- A worker is replaced after `FRANKENPHP_LOOP_MAX` requests (default 500) and when it holds more than `WORKER_MEMORY_CEILING_MB` megabytes (default 256) after a request; it finishes sending the answer first, so no request fails. A crash is restarted by FrankenPHP itself.
- The queue workers and the scheduler (see [Background work](#background-work)) run in the same container, beside the web server: `MESSENGER_CONSUMERS` workers (default 3, so the reviewers of a panel of three run at once), one scheduler and one resume worker, which resumes reviewers a network outage interrupted.

  When one of them stops, for any reason, it is started again a second later and the container logs `intakt: async ended with status 137, starting it again` (`scheduler_watcher` for the scheduler, `scheduler_resume` for the resume worker).

  A worker also ends on purpose after an hour or once it holds more than `WORKER_MEMORY_CEILING_MB` megabytes, between two messages, and is started again the same way. `docker stop` lets each worker finish the message it is on for up to 8 seconds, then stops what still runs; a message cut off is handed out again later.

  A restart of the scheduler does not hold its timed tasks back: each one keeps its interval, for example the five minutes between two checks of a moved main. After a longer stop, a task runs once for all it missed.

  On an install with many reviews, one look at a project's pull requests can take longer than a minute. The other timed tasks then run between two looks, and the watched projects take turns.

  The image sets PHP's own `memory_limit` to 512M, above the ceiling, so a worker past the ceiling finishes its message before it ends. Keep the ceiling below that limit if you raise it; the smoke test fails when it is not.
- Start the container with `--restart unless-stopped`, so Docker starts it again after a crash or a reboot. When the web server itself stops, the container stops the workers and the scheduler and exits, so this restart brings all of them back.
- The image has a health check (`intakt-healthcheck`) that runs every 30 seconds: `php bin/console intakt:server:health` (see [Checking the server](#checking-the-server)), then a request for the dashboard that may take up to 10 seconds, so a slow board on a large history stays healthy. It asks under `localhost:<DASHBOARD_PORT>`, or the host and port of `MERCURE_PUBLIC_URL` ([Behind a reverse proxy](#behind-a-reverse-proxy)); in the demo it also waits for the seed. Read it with `docker inspect --format '{{.State.Health.Status}}' intakt` (`healthy` or `unhealthy`).

### Behind a reverse proxy

To open the dashboard from other machines on your own network under a name such as `http://intakt.lan`, put a reverse proxy in front of the container's port and set two values in `intakt.env` (or `.env.local`). The user guide walks through it with `docker compose` ([Running behind a reverse proxy](../user/10-running-behind-a-reverse-proxy.md)).

- `DASHBOARD_HOSTS=intakt.lan`: the addresses the dashboard answers besides `localhost`, comma-separated, each as you type it in the browser (`intakt.lan:8080` when the proxy listens on port 8080; `intakt.lan:80` works as well as `intakt.lan`). Empty by default.
- `MERCURE_PUBLIC_URL=http://intakt.lan/.well-known/mercure`: where the browser gets live updates. Leave `MERCURE_URL` and `MERCURE_JWT_ISSUER` as they are.

The container's health check then asks for the board under the host and port of `MERCURE_PUBLIC_URL` (`intakt.lan`), so it gets the page your visitors get, and the container turns unhealthy when that name is missing from `DASHBOARD_HOSTS`.

The proxy must forward every path to the container's port with the `Host` header it received, unchanged, and pass `/.well-known/mercure` through as a stream, without buffering or compressing it. A proxy that rewrites `Host` to `localhost:7781` gets pages without live updates. Plain http works: the live-updates cookie has no `Secure` flag on an `http` address.

Anyone who reaches that name can act, because the dashboard has no login, so keep it on a network you trust. A change sent from a page whose address is not the dashboard's (its `Origin`, scheme and port included) is refused with `403 Forbidden`. So a proxy that serves `https://` in front of the container's plain http is not supported yet: the dashboard sees http, and the buttons of a page opened over https are refused.

The dashboard still answers `http://localhost:7781` on the machine itself, but with `MERCURE_PUBLIC_URL` on the proxy's name, pages opened there get no live updates and say "Live updates can't connect." with both addresses. The same words show on the proxy's name when `MERCURE_PUBLIC_URL` was left on `localhost`, or names the page's host with another port (`intakt.lan:7781` for a page on `intakt.lan`), with the address to set.

### Running Intakt in Docker with job containers

With `INTAKT_CONTAINER_ENGINE=docker` and the host's Docker socket mounted, the container starts [job containers](#job-containers) (reviews on `claude_code`, boots of a head, the check before a push) on the host's Docker Engine. Intakt hands each job folders of its own as bind mounts, and the engine looks for a bind mount's source on the host, not inside Intakt's container.

Each start first removes what jobs of the last run left behind ([Job containers](#job-containers)), so the start stops with the reason when the socket is missing or the engine does not answer.

So every folder below must sit at the same path on the host as in the container, `/app/var/<folder>`, or a job fails with `bind source path does not exist`:

- `var/jobs`: every job's output folder
- `var/prompts`: a review's or a build's prompt, the copy of the subscription login a Codex review job reads, and the copy of the diff reader a Codex review job given a diff file runs
- `var/review-checkouts`: the checkout a review job reads
- `var/boot-inputs`: the head snapshot and the harness of a boot job
- `var/mirrors`: the project's mirror a check or regression job reads
- `var/hand-backs`: the bundle a check or regression job reads
- `var/dependency-snapshots`: the installed dependencies a check job reuses
- `var/dependency-installs`: the lock file and the result folder of a dependency install
- `var/gates-cache-runs`: the folder a check job's analysers keep their results in while it runs
- `var/gates-caches`: the saved results of main's checks that a check job starts from

A check job still runs without the last two. When the engine refuses to start it, one of them may be the cause, so Intakt logs a warning and runs it again without both. Its analysers then start from nothing, and a check of main saves no results.

When you upgrade an install that kept `var/gates-caches` on a volume of its own, replace that volume with the mount below, at the same path on the host. Until then every check starts its analysers from nothing.

Create the folders on the host, owned by user id 10001, and mount each one at the same path, beside the data volume:

```yaml
services:
    intakt:
        image: ghcr.io/shinyredapples/intakt:latest
        ports:
            - "127.0.0.1:7781:7781"
        group_add:
            - "999" # the group id of the docker group on the host (getent group docker)
        security_opt:
            - seccomp=./seccomp-probe.json
            - systempaths=unconfined
        environment:
            INTAKT_CONTAINER_ENGINE: docker
            INTAKT_CONFIG: /app/var/data/intakt.yaml
            APP_SECRET:
            MERCURE_JWT_SECRET:
        volumes:
            - intakt-data:/app/var/data
            - /var/run/docker.sock:/var/run/docker.sock
            - /app/var/jobs:/app/var/jobs
            - /app/var/prompts:/app/var/prompts
            - /app/var/review-checkouts:/app/var/review-checkouts
            - /app/var/boot-inputs:/app/var/boot-inputs
            - /app/var/mirrors:/app/var/mirrors
            - /app/var/hand-backs:/app/var/hand-backs
            - /app/var/dependency-snapshots:/app/var/dependency-snapshots
            - /app/var/dependency-installs:/app/var/dependency-installs
            - /app/var/gates-cache-runs:/app/var/gates-cache-runs
            - /app/var/gates-caches:/app/var/gates-caches
volumes:
    intakt-data:
```

Save `docker/seccomp-probe.json` from the release tag you run (in the repository at that tag) as `seccomp-probe.json` beside the compose file, and run `docker compose` from that folder. The two `security_opt` lines let the probe sandbox start inside this container; [Probes in Intakt's container](#probes-in-intakts-container) says why and what the host needs.

Set `APP_SECRET` and `MERCURE_JWT_SECRET` (at least 32 bytes each) in the shell that runs `docker compose`: the example passes them by name, without values. If one is left unset, the start makes it once and keeps it beside the project file that `INTAKT_CONFIG` names, on the data volume.

`JobMountSourcesTest` keeps this list in step with the folders the job-building classes take from their settings, and fails when another class starts building job folders. It reads those settings, not the mounts a job gets at run time. A folder you pass yourself, such as the mirror and bundle arguments of the check commands, must sit at the same path on the host too.

To see whether the engine finds every folder before a job needs one, run `docker compose exec intakt php bin/console intakt:doctor`: its [job mounts check](#checking-the-server) prints one `job mount <folder>` line per folder, and a `fail:` line names a folder the engine cannot see at the same path.

Keep `var/codex` (the Codex logins) and a project's own clone on a volume as well if they should survive a new container; jobs never mount them. The image ships the `claude` CLI, so the judge of a round on `claude_code` runs in Intakt's container without anything mounted from the host.

## Checking the server

When Intakt runs under FrankenPHP, `php bin/console intakt:server:status` reads FrankenPHP's admin API and prints how many worker threads are busy and idle, how many requests wait in the queue, how often workers were restarted, and whether the Mercure hub is healthy:

```
worker threads: 0 busy, 2 idle
queue depth: 0
worker restarts: 2
hub: healthy
```

Run it inside the container, because the admin API answers only there. It reads `FRANKENPHP_ADMIN_URL` (default `http://localhost:2019`), which must be plain `http` on `localhost`, `127.0.0.1` or `[::1]`; any other address is refused before anything is sent. A value that cannot be read shows `down` with the reason (the server did not answer, answered with an error status, or answered something Intakt cannot use), and the command then exits with a non-zero code. A thread that is starting or restarting counts as neither busy nor idle.

The board shows the same reading in a row under its columns, read once each time the board loads (it is not pushed by live updates): **Threads busy**, **Threads idle**, **Queue depth**, **Worker restarts**, **Hub** and **Forge**. A source that cannot be read shows one red `down` figure with the reason in place of its values (**Worker threads** for both thread counts, **Server metrics** for the queue depth and the restarts), and an unhealthy hub shows `unhealthy` in red; the other figures still show. A refused `FRANKENPHP_ADMIN_URL` shows all three server sources `down` with the reason instead of failing the board. **Forge** is the forge check of `intakt:doctor` below: `connected` when it passes, `not configured` when no GitHub App is set, `checking` while another board load runs the check, or red `down` with its problem. The board runs that check at most once a minute, in one load at a time, and shows the last result in between, so a fix can take up to a minute to show; the load that runs it can wait up to 15 seconds for GitHub. Any credential in a reason is blanked out.

`php bin/console intakt:server:health` reads the same and decides whether the server is healthy; the container's health check runs it. It prints `healthy` and exits with 0, or one `unhealthy:` line per problem and exits with a non-zero code: the hub reports unhealthy, no worker thread is ready (all of them starting or restarting; busy threads count as ready), or a source could not be read, with the reason. For example:

```
unhealthy: the hub reports unhealthy
```

`php bin/console intakt:doctor` runs the same checks for a person at the terminal (in the compose stack: `docker compose exec intakt php bin/console intakt:doctor`), and adds three the board cannot report: the `web server`, the background `workers` and the job mounts. It calls no model.

It changes only what the job mounts check needs: short-lived marker files and probe containers, which it removes again, and, when the engine lacks this release's [proxy image](#job-containers), that image, which the check builds and which stays on the engine.

It prints one line per check, `web server`, `worker threads`, `server metrics`, `Mercure hub`, `workers`, `forge`, then one `job mount <folder>` per job folder: `pass: <check>`, or `fail: <check>: <problem>; fix: <what to do>`, with any line break or other control character in the text turned into a space. It exits with 0 only when every check passes. A refused `FRANKENPHP_ADMIN_URL` fails the three server checks as `cannot run`, without a request; the other checks still run.

The job mounts check shows a [job folder](#running-intakt-in-docker-with-job-containers) the container engine cannot see at the same path, before a job fails on it. For each of the folders it writes a marker file, then starts one short container from the egress proxy image with only that folder mounted at its own path, a read-only root, no network and all capabilities dropped, which looks for the marker.

A folder it sees prints `pass: job mount <folder>`. Any other fails with the engine's error (such as `bind source path does not exist`), `marker not found` or `the folder does not exist`, and its fix says the engine must see the folder at the same path. Each folder is checked even when one before it failed.

When the proxy image cannot be built or the engine does not answer, no folder is checked: one line, `fail: job mounts:`, gives the reason.

Without a container engine (`INTAKT_CONTAINER_ENGINE` empty) jobs need no mounts, so the check is skipped with one line, `skip: job mounts: no container engine is configured (INTAKT_CONTAINER_ENGINE is empty), so jobs run in the app's own process and need no mounts`, which does not change the exit code. Any nonempty value other than `docker` fails as `job mounts: cannot run`.

The `web server` check asks the dashboard's `/status` page at `http://localhost:<SERVER_PORT>` (7781 when unset), named as `localhost:<DASHBOARD_PORT>`, and waits 4 seconds at most. It fails when nothing answers or the answer is not a 2xx status, and as `cannot run`, without a request, when `SERVER_PORT` or `DASHBOARD_PORT` is not a port number from 1 to 65535; the other checks still run.

The container's health check sends the same `Host` header, but asks `/` instead of `/status` and waits up to 10 seconds, so a slow board does not fail it. When `MERCURE_PUBLIC_URL` names a host, it names that host and port instead, as a reverse proxy does; for `localhost`, `127.0.0.1` or `[::1]` it keeps the name with `DASHBOARD_PORT`, the only port the dashboard answers it on.

Its fix says to set both where your install gets its environment: `.env.local`, or the env file or variables you give the container (`intakt.env` in the `docker run` example).

The `workers` check looks in the process list for PHP running this install's `bin/console messenger:consume` with at least one `async` consumer and the `scheduler_watcher` and `scheduler_resume` consumers the container starts (a `grep` for those words, another program's `console` script or another install's consumer does not count), and fails naming each one that is missing.

A worker of another user started with a relative `bin/console` may be yours, but the doctor cannot see which folder it runs in: the check then fails as `cannot run` and says to run the doctor as the user that runs the workers. A consumer that is restarting at that moment (each ends after an hour and starts again a second later) can show as missing, so run the doctor again.

Run it inside the container, because outside it the process list is the host's. When the process list cannot be read, or none of its command lines can, the check fails as `cannot run`.

The `forge` check reads the GitHub App installation back, read-only, and compares it with `GITHUB_APP_PERMISSIONS` and `GITHUB_APP_REPOSITORIES`; it stops after 15 seconds at most. With `GITHUB_APP_ID`, `GITHUB_APP_INSTALLATION_ID` and `GITHUB_APP_PRIVATE_KEY` all empty (no App) it passes without a request. It fails when `GITHUB_APP_ID` is empty while the installation ID or the private key is still set, when the App ID is not a number (spaces around the number are ignored), when the installation ID is empty, when the settings cannot be read, when the private key is not an RSA key that signs, when the installation does not match the settings, and as `cannot run` when GitHub refuses, does not answer in time or is rate limited, or while Intakt's own GitHub calls are paused for a rate limit (then it sends nothing). The board shows the same check as its **Forge** figure. For example:

```
pass: worker threads
pass: server metrics
fail: Mercure hub: the hub reports unhealthy; fix: check the FrankenPHP log for the Mercure hub's error, for example a transport file under MERCURE_BOLT_PATH it cannot write
pass: forge
```

The Caddyfile turns on Caddy's `metrics` option, because FrankenPHP reports its queue depth and worker restarts only then.

## Background work

Intakt has two internal message buses, one for commands and one for questions. Each bus accepts only its own kind of message: a question sent on the command bus, or a command sent on the question bus, is refused before any handler runs. This covers messages Intakt sends itself; a message a worker takes back from the queue is not checked again.

A review round sends one message per reviewer to a queue, and workers take them from it, so the reviewers of a round run at the same time. It also queues one message that has a worker send the dashboard's project filter again when the round is its project's first; a round that is undone before it is stored leaves none of these messages behind. The queue is a table in your database (`MESSENGER_TRANSPORT_DSN`, `doctrine://default` unless you change it in `.env.local`), created by `php bin/console doctrine:migrations:migrate` together with the other tables. Start as many workers as you want reviewers to run at once:

```
php bin/console messenger:consume async
```

The state of a round and of each reviewer is stored in the database, and so are the waiting messages. If a worker stops, start it again: the reviewers still waiting run, and a round whose last reviewer has finished is completed, unless a newer push ended one of its reviewers.

Each worker marks each message it handles with a lock file in `var/data/locks/async-deliveries`, beside the database, and a second file holding when it took the message or last kept it alive. That file is empty when taking the message or a keepalive took 10 seconds or more. The lock ends when the worker settles the message or its process ends. Intakt does not yet use these marks after a restart, so a stopped worker's message waits the ninety minutes below.

A reviewer that was in the middle of its review when its worker stopped keeps its place for one hour from its start, so a message that reaches another worker in that hour (the same message is handed out again after ninety minutes) waits until the hour is over; then the reviewer is started again once, unless a newer push replaced the head it reviews.

If its worker stops a second time, the reviewer is recorded as blocked (`reviewer_blocked` in the ledger, readable with `php bin/console intakt:ledger:events`) and the round goes on without it. A review that takes longer than that hour counts as failed too: an answer that arrives after the hour is dropped and the reviewer is recorded as failed, even when no other worker got the message.

A reviewer whose result could not be written to the ledger goes back to the queue and is reviewed again.

A reviewer whose call the provider limits (a rate limit or quota) goes back to the queue and its message comes back after the time the provider named, or, when it named none, after a wait that starts at about one second and doubles each time up to at most one minute; a failed attempt does not use up the one restart of a stopped worker.

The demo project (`sample`) is the exception: its reviewer does not wait. When every provider it could use rate-limited it, it fails at once with "The provider limited the demo reviewer's calls. Try the demo again in a few minutes."; when a provider failed for another reason (for example a 503), it is blocked with that outage.

That also covers a rate-limited primary whose substitute is disabled or whose key was rejected. After its waiting lines, `intakt:demo` then prints only "The AI provider is busy: it rate-limited the demo review. Try the demo again in a few minutes, or add a key for another provider." and exits 1, within seconds.

At most 3 calls run at the same time for one provider account (`intakt.vendor_account_parallel_calls` in `config/services.yaml`); a further reviewer waits in the queue the same way. While Messenger will still try a failed message again, its reviewer is left as it is and its next try can still give a verdict.

A message that Messenger gives up on, once its tries are used up (it lands in the `failed` queue, shown by `php bin/console messenger:failed:show`), makes its reviewer blocked in the same step, before the message is parked, which counts as finished, so the round still completes.

A reviewer that finished while another writer held the database (SQLite answers such a store with a lock timeout) stays running, and its message goes back to the queue with its result: the verdict, or the failure or block with its reason. After 1 second, then 2 seconds (the `async` transport's `retry_strategy`), that result is stored again without a new model call.

Earlier waits of the message (a held or rate-limited reviewer) do not use up these tries. While one is pending, the round keeps collecting and publishes no `error`. Once stored, a failure or block counts as it would have without the lock.

When the third store also meets a lock, the reviewer is blocked with the reason "the reviewer's result was not stored, because the database stayed locked through every retry", and the round completes as for any blocked reviewer.

A reviewer that meets such a lock before its model is asked goes back to the queue too: while Intakt takes the reviewer for its worker, gathers what it will be told or prepares the call. It is tried again after 1 second, then 2 seconds, and the round waits for it.

Earlier waits of its message do not use up these tries, also not the 30-second waits for the other reviewers before a substitute.

A lock once the model call has started does not repeat that call: the reviewer fails, or its result is stored again as above.

When the third try also meets a lock, and no other worker has started the reviewer again by then, the reviewer is blocked with the reason "the reviewer was not asked, because the database stayed locked through every retry before its model call". Its head then gets the status `error` if the round's quorum needs that reviewer. If the lock also stops Intakt from putting the reviewer back, it starts again once its hour is over.

A third lock met while Intakt takes the reviewer blocks it with the same reason, unless it already finished.

If the reviewer cannot be blocked for any reason (the ledger cannot store it, the reviewer is no longer in the database, the database fails), the worker logs an error naming the reviewer and keeps running.

A message that names no reviewer (one written by an older release) blocks no one either, and its error names no reviewer. In both cases the reviewer stays as it was and this step does not complete the round; the message still lands in the `failed` queue, and `php bin/console messenger:failed:retry` runs it again.

`php bin/console intakt:review` starts a round and waits for these workers (see [Reviewing a branch](#reviewing-a-branch)).

A reviewer whose call to the model fails is recorded as failed, with the kind of failure (for example a refused key), and the round goes on.

When the call ends without a result (also a cut stream, otherwise blocked with `incomplete-stream`) and no outside host answers right after, the reviewer waits for the network instead (`outage_began` and `step_interrupted` in the ledger): no failure is counted, no restart is used and its agent session is kept.

The resume worker checks the network every five seconds while such a reviewer waits, and on the first passing check it resumes the reviewer in the same session (`outage_ended` and `step_resumed` in the ledger); until then its round waits.

## Checking that an install boots

After `composer install`, `php bin/instance` starts Intakt on a local port with a scratch SQLite database, checks that it answers, stops it and removes everything it created. Without `TMPDIR` it keeps its scratch files in `var/`; a `var/` folder that the run created is removed again when it is empty, and one that existed before is left in place. If it cannot create its scratch folder, the reason names the cause, for example `cannot create the scratch directory: mkdir(): Permission denied`, or `unknown reason` when the system gave none. It needs no network. Descriptor 3 receives one line, `{"status":"ready"}` or `{"status":"failed","reason":"..."}`, for example:

```
php bin/instance 3>&1 >/dev/null
```

The exit code is 0 only when the status is `ready`. The server log goes to standard output.

A failed boot's reason says what went wrong (`the server exited:`, `HTTP <code>:` for an answer of 500 or more, or `no answer within 30 seconds:`) followed by the first line of the server log that mentions an error or exception. When no line does, it is the last line of the log that is not empty, so a server that the system stops, for example with a bare `Out of memory`, reads `the server exited: Out of memory`. The built-in server's own lines (its start line and the lines it writes for each request) are skipped there, since they only restate the status code; when nothing else is in the log, the reason reads, for example, `HTTP 500: the server log names no reason`. A server that exits without writing anything reads `the server exited: the server log is empty`.

When `frankenphp` is on your `PATH` (as in the container image), `bin/instance` serves the app with FrankenPHP in worker mode instead of PHP's built-in web server, and the line says so: `{"status":"ready","mode":"worker"}` or `{"status":"failed","mode":"worker","reason":"..."}`. A line without `mode` means the built-in server.

Descriptor 3 can be a pipe, a file or a memfd (an anonymous in-memory file, as a supervising program may pass). A memfd named exactly `opcache_lock` is not accepted, because PHP's OPcache uses that name for its own lock; any other name works. When descriptor 3 is not open, or is not accepted, no line is written and the exit code is 1.

Intakt can boot a commit of a project's local repository the same way: in a job container with a scratch copy of the commit it runs `composer install` (without the commit's Composer scripts) and then `bin/instance`, taken from main for a pull request's head, so a head that changes `bin/instance` cannot pass its own check. The job gets none of the install's environment, home, keys or database, and reaches only the package registries.

It runs in the project's review job image (the `review_job` image below, which `intakt:job:build-image --kind=review` builds with the project's PHP). A project without one boots in Intakt's boot image, which you build on the machine that runs Docker:

```
docker build -t intakt-boot docker/boot
```

This image belongs to the release, and Intakt does not build it. Run the command again, in a checkout of the new release, after every update that changes `docker/boot/`; until then projects boot in the image of the earlier release.

It holds PHP 8.5, Composer and the extensions `intl`, `zip`, `bcmath` and `pcntl`.

On this image, a project whose main needs another PHP version or an extension beyond `intl`, `zip`, `bcmath` and `pcntl` fails its install on main. It then gets a `main_boot_failed` alert and its heads are reviewed without the boot check; the fix is a review job image for the project. Intakt does not tell such an install failure apart from a real one, because that would also hide the real ones.

Until `intakt-boot` is built, such a project's heads are reviewed without the boot check, and the log says `The boot gate failed, so the review starts without it.` ([Boot step](../architecture/boot-step.md)).

Every project boots in the Docker Engine at `/var/run/docker.sock` whatever `INTAKT_CONTAINER_ENGINE` says, since that setting only moves reviews into jobs. After you change a project's image, or build it again under the same name, main is booted again in the new one.

The result is booted, failed or crashed. Failed carries the reason `bin/instance` or Composer gave, or Intakt's own reason naming the step and the limit when `composer install` passes its limit of 600 seconds or `bin/instance` its limit of 180 seconds, or the job itself runs past its limit or out of memory, because a head that hangs counts as a head that does not boot.

Crashed means the boot step itself could not run, for example because the commit is missing; a crash never stops the review, except on a retry (below). Main's result is kept per project, main commit and tool fingerprint, so main is booted again only when its commit or the tools change.

Three results of main are kept for 5 minutes only. Within them main is not booted again; the next time its result is needed after them, it is:

- a crash;
- an install that failed because a package registry or GitHub refused a download, cut it off or could not be reached;
- the first boot of a main commit and tool fingerprint that ended with exactly `no answer within 30 seconds: the server log is empty`.

When main then times out with an empty log a second time, that result is kept, also when a crash or a refused download came in between. A server that exited, or a timeout with log output, is kept at once. A refused download or a timeout that a release before these rules stored stays until main gets a new commit.

The ledger records `boot_result_computed` each time main's result is computed, and once more, marked `read_from: store`, when a kept booted or failed result is answered and differs from what the board shows for the project.

The watcher boots a pull request head before its review starts, whether its CI is green or the review lane picked it after 30 minutes of pending CI, but only when the pull request's author is trusted and the head is a branch of the project's own repository. A person is trusted with write access.

A GitHub App (Intakt's own and the maintainer's included) is trusted when GitHub's activity list for the branch shows two things: the App itself pushed the head or an earlier one to the branch, and the head was pushed by the App, by a person with write access or by another App.

Only the 100 newest entries count. A head that arrived by a merge does not, and neither does the App's push to an earlier branch of the same name that was deleted.

GitHub reports an App's collaborator permission as `none` even when its installation can write, so Intakt does not read it for Apps.

A head from a fork is never booted, also when a trusted author opened it and also when the fork was deleted, because the fork's owner can push new heads to it. Any other author's head (also when the trust check fails or cannot answer) is never booted either: its review still starts, and the ledger records `head_boot_skipped` with the cause `boot_skipped_untrusted_author` ([Boot step](../architecture/boot-step.md#in-the-watcher)).

For a trusted author's head, a head goes back, like red CI, only when it fails while main boots: no review starts, the ledger records `head_red` with the cause `boot_failed` and the reason, and a review already made on that same head is withdrawn (its status on the forge becomes `failure`, see below), so an approved head that does not boot keeps no approval.

Two failures of a head with green CI are tried again first, without a push and once a review slot is free:

- The reason is exactly `no answer within 30 seconds: the server log is empty`: the head boots once more, after about 60 seconds.
- `composer install` failed because a package registry or GitHub refused a download (HTTP 429 or 5xx), cut it off before the whole file arrived (curl error 18, for example) or could not be reached: the head boots up to three more times, after about 2, 10 and 30 minutes. A head gets at most three such retries in all, and one after an empty log counts too.

If a retry boots, the review starts. If it crashes, cannot run or fails for another reason, or no retry is left, the head goes to the Maintainer with the reason before the last retry and what that retry said. A download that keeps being refused is named there.

When main's own download was refused, or main timed out with an empty log for the first time, main is booted again after 5 minutes (above). A head that waits for a retry keeps it meanwhile and uses none up. Its retry runs once main boots. If main then crashes, times out with an empty log a second time or fails for another reason, the head goes to the Maintainer.

While a head waits only for main, the head does not count against the review cap, so new builds still start, and it keeps its place in the review line.

Any other head that fails to boot goes to the Maintainer at once, also when a review of it had already started (that review's approval is withdrawn at the same time): `php bin/console intakt:lanes:handed-over` lists it with its project, change, full head and the boot's reason, and says to push a fix, or to run `intakt:review:retry` when the change was not the cause.

In a `reviewer-for-loop` project, or on a pull request handed to Intakt, the pull request shows it too: the status `intakt/review` becomes `error` with `This head failed to boot; handed over to the Maintainer`, and one comment quotes the boot's reason. A reason that looks like it holds a secret is left out of the comment.

If the same head then gets red CI and later fails to boot for another reason, a new comment shows that reason, under the same rule.

A withdrawal the forge refuses is retried on later ticks, and the head is listed meanwhile; the line above the list says so.

A later passing `instance/boot` status, or the old review finishing, brings back no approval and does not take the head off the list. When the pull request was closed or got a newer head while the old one was booting, the old head is not listed.

The review lane leaves a listed head for a year; a push replaces it and its reason. When the change was not the cause, after a refused download for example, `php bin/console intakt:review:retry <change>` boots the same head again ([Retrying a review](#retrying-a-review)). Putting it back with `intakt:lanes:handed-over <project> <change>` is refused.

When main does not boot (also when the project has no `bin/instance`) or the step crashes, the review goes ahead without the boot check, and a check that breaks never stops a review, except on a retry (above). When main itself fails to boot with a result that is kept (above), the ledger records one `main_boot_failed` alert for that main commit and tool fingerprint, so a tool change can raise another alert for the same commit.

When the ledger cannot write the alert, or Intakt stops before it is written, it tries again the next time main's result is asked for, before a green head is reviewed. A main whose failure was already kept before the alert existed gets it the next time main's result is asked for after `doctrine:migrations:migrate`.

The board shows a banner `Main of <project> does not boot` until a new main commit, or main after a tool change, boots. A crash, a refused download or a first timeout with an empty log raises no alert and no banner, because main is booted again after it.

The banner follows the current main: when main or the tools go back to a commit and tool pair whose result is already kept, the banner shows again if that pair failed and clears if it booted, while the alert stays one per pair (a pair whose alert was recorded raises none again).

After a boot passes, Intakt checks the probe path with a small probe of its own (the probe canary). In another scratch copy of the commit's files, with no Git metadata, it runs `composer install` and main's `bin/probe`, which boots the app with the network cut and runs the probe against it.

Both run in a sandbox that hides your repository, its Git folder, Intakt's own folder and Intakt's home, so the commit's code cannot read Intakt's keys there or change your repository. When the time is up, every process of the probe is stopped. The probe must print `intakt probe canary: the instance answered`. The copy is removed afterwards, so nothing the probe writes reaches the branch.

The canary runs after main boots, but not when main's result was kept from an earlier boot (or another worker booted the same main at the same time), and after each trusted author's head boots. Each review has a probe budget of 10 runs and 300 seconds of probe time; a probe gets at most what is left (and never more than 240 seconds), and one that passes its limit ends as timed out.

When the head's canary fails, the ledger records `probes_unavailable` with the reason, and the head is still reviewed. When the probe path itself is broken, the ledger also records the alert `probe_path_broken`: main's own canary failed, or `composer install` failed with main's `composer.json` and `composer.lock` while main's canary result is kept (`main_canary_passed` when it passed). Without one, the head runs main's canary only by taking over a claim older than 20 minutes, else only main's run raises the alert.

A failure with the head's own manifest or lock file (one that differs from main's, or one only the head has) raises no alert ([Boot step](../architecture/boot-step.md#the-probe-canary)). A `composer.lock` missing at both commits counts as main's when `composer.json` is the same at both, so that install failure alerts.

### Probes in Intakt's container

The canary and a reviewer's probes run in Intakt's own service, so when Intakt runs in Docker, that container must let the sandbox create its namespaces. Docker's defaults refuse it, so the sandbox does not start and the ledger records `probes_unavailable` with the reason.

1. Save `docker/seccomp-probe.json` from the release beside your compose file.
2. Give the service `security_opt: [seccomp=./seccomp-probe.json, systempaths=unconfined]`, as the [job containers example](#running-intakt-in-docker-with-job-containers) does. Never use `seccomp=unconfined`, `privileged` or `cap_add`.
3. Make sure the host allows unprivileged user namespaces. On Ubuntu 23.10 and later, AppArmor blocks them until `kernel.apparmor_restrict_unprivileged_userns=0` is set. That setting holds for every program on the host, not only Intakt, so set it only on a host you accept that for.
4. Make sure no AppArmor profile blocks `mount` in Intakt's container. On a host with AppArmor (Ubuntu and Debian, for example), Docker gives every container its `docker-default` profile, which does, and the sysctl above does not change that. Intakt does not lift it (no `apparmor=unconfined`), so such a host is not supported for probes: the sandbox cannot mount its `/proc` and the ledger records `probes_unavailable`. A host without AppArmor (for example one with SELinux) meets this as it is.

The same two host needs apply to [self-hosted CI](self-hosted-ci.md).

A Claude Code or Codex reviewer in a review job (except the Technical writer's, which gets no probe tool) can run probes of its own the same way, within that budget. It hands each probe to Intakt, which runs it in the same sandbox and gives the output back; the job's network stays limited to its AI company. A finding it proves this way shows the probe and the output Intakt recorded as its evidence.

When the budget is spent, the review job has no time left, or probes are unavailable (the canary failed at the head, or Intakt has no repository for the round or does not trust the head's author), the reviewer is told so and gets no output.

A canary that the review job's time limit cut short does not count as failed: the reviewer is told so, and its next probe runs the canary again. Reviewers inside Intakt, on an install without a container engine, run no probes.

## Walking the user journeys

`bin/check --journeys` checks the product as a whole: for each journey in `tests/Journeys/` it boots a fresh instance with `bin/instance`, walks one path a user takes through the pages and the console, and checks what the user sees. The full list, with what each journey checks, is in [Journeys](../architecture/journeys.md); the main ones follow. First install and setup: the database is created, the board says "Nothing is running yet. Start the first review.", the projects page is empty, the sample project is seeded (a second seed keeps it), and the reviews page is empty. Live review progress on the dashboard: the watcher starts a review round on a recorded pull request of the sample project, the review page shows it in progress, every live update the round sends fits that page until the judge has ruled, the board headline sent once a reviewer started names the change and links to that round's review page, the page shows it judged, the page opened while the round ran, with those updates applied, shows the judge's call, the findings, the round's tokens and cost and the review's totals as that fresh load does, without any text asking for a reload, and the board then says "Nothing is running. Nothing needs you." (whether the browser subscribes to those updates is checked by a separate test). First run of the demo without a key: the demo starts without a key, `/` sends you to the setup wizard's Ready step, which opens on the recorded review with no start button yet, and step 3 offers the key form. First run of the demo with a key: the same start, then a placeholder Hugging Face token pasted on step 3 is kept, a restart gives the sample project its reviewers, **Start the first review** opens the live review page with "Started round 1.", and once the round has run that page shows it judged with its outcome. Second start from the dashboard: once the first review is judged, **Start round 2** on its review page shows "Started round 2.", and pressing the same start again shows "Round 2 was asked for, but the next round of this change is round 3." and starts no further round. They need no network and no real keys. Each journey has up to 240 seconds, and anything it leaves running is stopped with its instance.

One more journey follows a task: Intakt picks a recorded issue, a scripted build passes, and the task's page shows its branch pushed and its pull request opened. It stops there, before any review or merge.

The option runs alone (`--fast`, `--only`, `--skip`, `--base` and `--test-merge` are refused with exit code 2), and neither `bin/check` nor `bin/check --fast` runs the journeys. A passing run ends with `{"result":"pass","failed":[],"report":"var/check/report-<16 hex digits>.json"}` (see [Reading the whole report of `bin/check`](#reading-the-whole-report-of-bincheck)); a failing journey is one finding that names its file, the journey, the step that broke and the first line of the reason, for example `FirstInstallJourneyTest.php: journey "first install and setup" failed at step "open the reviews page": Failed asserting that ...`. The plain-words guide is [Checking the whole product](../guide/checking-the-whole-product.md).

`--reuse` is refused beside it too, because the journeys' pass is never reused.

`bin/journey-alarm [--run=<https link>] [<file>]` reads that output (from the file, or from stdin) and, when journeys failed, files one task on the repository named by `GITHUB_REPOSITORY` through `gh` (labels `priority:urgent` and `ready`, the failing journeys, their steps and the last 40 lines of the output, and the run link when given). A later red run replaces the body of that task, found by the hidden line `<!-- intakt:journey-alarm -->` in it, instead of filing another. Two runs at the same time on one computer take turns, and a run that finds an older task filed meanwhile closes its own as a duplicate. A green run files nothing and exits 0; output with neither a failing journey nor a pass, or a failed journeys gate whose findings name no journey, exits 1 with a message, as does a failing `gh` call or a missing token; a file it cannot read, an unknown option or a `--run` that is not an https link exits 2. Set the token in `GH_TOKEN` or `GITHUB_TOKEN`: without one the command stops before calling `gh`, so a stored `gh` login is never used.

`bin/journey-alarm --timed-out [--run=<https link>] [<file>]` is for a run stopped at its time limit.
It skips parsing the output, so a cut-off or empty output files or updates the same task instead of exiting 1.
That task is titled `fix(journeys): the journeys run timed out on main` and says the run timed out instead of listing journeys.
Without `--timed-out`, the command behaves as described above.

`bin/journey-alarm --install-check=<report.json> [--run=<https link>]` reads the `report.json` of `bin/install-check` instead of journeys output; `bin/install-check` runs it itself when `GITHUB_REPOSITORY` is set ([Trying the install the way a stranger does](../user/08-when-something-goes-wrong.md#trying-the-install-the-way-a-stranger-does)).
It takes no other file and no `--timed-out`: with either, or a report file it cannot read, it exits 2; a report that is not a list of named steps with `passed`, `failed` or `skipped` exits 1, as does a failing `gh` call.
Each failing step gets its own urgent task, titled `fix(install): install check step "<step>" fails`, with the step and the last 40 lines of its log; a later failure of the same step rewrites that task, and a run where the step passes closes it, while a skipped step changes nothing. The task of a `could not run` step is closed by a later report that holds an install step that ran (passed or failed) and no `could not run` step, even when an install step fails; a report with no install step that ran (none, or only skipped ones) leaves that task open, while a step of another kind that passes in it still closes its own task.
An install command is known by its place in the README's install block, so fixing a broken command closes its task.

The daily `install-check` workflow instead runs it from its separate `alarm` job, on the report in the run's artifact `install-check`, which holds the logs and screenshots.

Intakt's CI runs the journeys on every push to main whose commit did not already pass as the head of a pull request into main with exactly the same files, and on a pull request that changes more than `docs/`, `tests/` or `upstream/` or touches the journeys' test code (`tests/Journeys`, `tests/Support`, `tests/Core/Watcher/RecordedPullRequests.php`), as the `journeys` job of the `ci` workflow (`.github/workflows/ci.yml`). It also runs them on main every night and whenever someone starts the `journeys` workflow (`.github/workflows/journeys.yml`) by hand ("Run workflow", or `gh workflow run journeys.yml`). The two differ in what a failure does. When the `journeys` job of `ci.yml` fails, that pull request's or push's CI run fails, and no task is filed. Only a red nightly or hand-started `journeys.yml` run files one urgent task, or updates the one already open while the journeys stay red ([Running Intakt's CI on your own runner](self-hosted-ci.md)). The nightly run and its alarm stay for now; they are removed once the `journeys` job of `ci.yml` has been green on main for a week.

The `journeys` job of `ci.yml` also runs in its nightly and on-demand full runs on main (`gh workflow run ci.yml`). A failure in the nightly run opens or updates the issue "Nightly CI failed on main"; a run started by hand shows its result in Actions only.

## Regenerating the journey page

`bin/journey` rewrites the generated parts of `docs/journey.md` (the page that tells how Intakt was built) and leaves every other line of the page as it was:

- the "Where we are this week" line;
- the "At a glance" table;
- the charts.

It draws three charts as SVG files in `docs/journey/`, each with one point or bar group per week (Monday to Sunday, UTC):

- the pull requests merged;
- the tokens per merged pull request;
- the issues closed so far (done or dropped) beside those still open at the end of the week.

Each stands on the page with a table of the same numbers below it, folded away under the chart.

Every figure it writes is followed by its kind, like the review report:

- `measured`: the token figures (the providers' usage answers, the `tokens` field of `usage.jsonl`);
- `counted`: the merges and issues (from the GitHub API);
- `estimated`: the tokens reserved for steps that were killed before they reported usage (the `reserved` field of `usage.jsonl`).

Each chart names its kind in its title, in the picture's description and in the columns of its table. A line under each drawing and under the "At a glance" table says where its numbers come from.

Tokens per merged pull request counts only the merges on the days `usage.jsonl` covers and names those days. It shows the measured tokens and the counted merges beside it, each with its own kind, and the estimated reserved tokens apart from them when there are any.

The token chart and the token figures of the table hold only measured tokens: a reservation is never added to them. The page shows no cost. The generated token figures are for all accounts together and name no vendor or account.

It reads the milestones, issues and pull requests of the repository named by `GITHUB_REPOSITORY` (`<owner>/<name>`) through `gh`, and the token counts in `docs/journey/usage.jsonl`, where every line holds both `tokens` and `reserved`. Set the token in `GH_TOKEN` or `GITHUB_TOKEN`: without one the command stops before calling `gh`. `bin/journey --recorded=<folder>` reads `milestones.json`, `issues.json` and `pulls.json` from that folder instead, with no network and no token.

It prints `<file> regenerated` for each file it changed, or `docs/journey.md and its drawings are current` when nothing changed, and exits 0.

The chart of merged pull requests runs to the day of the run, while the token chart changes only when `usage.jsonl` does.

The merges on the days of `usage.jsonl` are counted when the file changes and kept on the page in a hidden comment below the tokens per merged pull request table, until the file changes again. If that comment was edited so that it no longer reads as counts (a count of zero, for example), the merges are counted again and the comment is written anew.

It exits 1 with a message and writes nothing on:

- a missing marker pair;
- a GitHub answer or usage line it does not accept (an unknown account, vendor or lane among them);
- a failing `gh` call or a missing token.

A file it cannot write exits 1 before the page is written; an unknown option exits 2. The technical description is [The journey page](../architecture/journey-page.md).

`bin/pages <folder> [--recorded=<folder>]` builds the whole GitHub Pages site into a folder. It runs `bin/highlights` and `bin/journey` (passing `--recorded` on); if either command fails, it exits 1 and writes nothing into the folder. Then it writes three pages, which share the look, top bar and theme button of the front page:

- `highlights/index.md`: the highlights page, with a link to the journey page.
- `journey/index.md`: the journey page, with its charts beside it. The chapter pictures are shown from the site's `assets/` folder.
- `upstream/index.md`: the bugs found in other projects, one card each, from the table in `upstream/README.md`.

When `issue-states.json` in the `--recorded` folder supplies usable states (at least one issue number with the state `open` or `closed`), the highlights page shows a feature row written `in progress` or `done` as `done` when every issue and pull request its Where cell names is closed, as `in progress` when one is open, and says so in one sentence under the journey link.

Rows written `planned`, rows naming no issue, a row naming a number the file lacks (unless another is open) and the Found in the beta table keep their written status. A missing, empty or invalid file keeps every status as written and omits that sentence.

It also copies the front page, `docs/pages/index.html`, and everything under `docs/pages/assets/` to the folder's root. It exits 1 and writes nothing to the folder when a source file cannot be read, naming the file: a page or asset under `docs/pages/` is read before the two commands run, so `docs/` stays as it was, while `docs/highlights.md` and `docs/journey.md` are read after the two commands have regenerated them.

It also refuses a folder that holds an `index.md` at its root, left from the old layout: the front page replaces it, so remove it or build into a fresh folder.

A rerun with the same inputs changes nothing and prints `site is current`. It never deletes a file: a drawing removed from `docs/journey/` stays in the folder's `journey/` when you build into the same folder again, so build into a fresh folder to leave it out. Apart from the folder, it changes only what the two commands regenerate under `docs/`.

It copies every other page beside the front page the same way, such as the team page `docs/pages/team.html`. The top bar of both pages keeps all its links on a phone: Team (or Home), Journey and GitHub move to a second row below the logo, beside the theme button.

The files under `assets/` arrive unchanged. In the copied pages, each stylesheet and script link to one of them, written as a quoted `assets/<file>`, gets a short hash of the file's content, such as `assets/site.css?v=1a2b3c4d`, so after a release a browser loads the new file instead of a copy it cached. A bare value, a leading `./`, a query or a fragment stays as written.

The pages in `docs/pages/` keep their plain links.

The command refuses to build into `docs/pages` or a folder inside it, also spelled `docs/Pages` on a case-insensitive file system, into `/`, into a stream URL such as `file://…`, into an empty folder name or one with a `.` or `..` part, or into a folder where the path of a file it writes is or passes through a symlink, dangling or not: the folder and every folder above it, and every folder and file below it.

It also refuses to build when a source it reads is a symlink or lies inside the folder, for example `docs/pages/index.html` linked to `site/index.html`, and, before running the two commands, when a file they write (`docs/highlights.md`, `docs/journey.md`, a drawing in `docs/journey/`) or that folder is a symlink, or when such a file has another hard link.

It writes each file under a new name beside it and renames it into place, so a hard link there, to a source or to another file of the site, is replaced and never written through. If a link cannot be read (a PCRE limit), it exits 1 before running the two commands and writes nothing to the folder.

`bin/journey-record <folder>` saves the milestones, issues and pull requests of the repository named by `GITHUB_REPOSITORY` through `gh` as `milestones.json`, `issues.json` and `pulls.json` in the folder, ready for `--recorded`. It is meant for a machine that has `gh` and the token, such as the CI runner. It writes the three files only once all three answers arrived: a failing `gh` or an empty `GITHUB_REPOSITORY` exits 1 and leaves no new file. Then it writes `issue-states.json`, the number and state of every recorded issue and pull request, with `jq`, for the highlights statuses of `bin/pages`; if `jq` fails it warns, leaves no `issue-states.json` and still exits 0, if a folder named `issue-states.json` is in the way it warns, leaves it as it is and still exits 0; and if an earlier `issue-states.json` file cannot be removed it exits 1, saying stale states would be published (the three other files are already written). It never prints the token.

## The log

Intakt writes its warnings and errors to the service output (the journal, or `docker logs`). `INTAKT_LOG_LEVEL` sets the lowest level written: `debug`, `info`, `notice`, `warning` (the default, set in `.env`), `error`, `critical`, `alert` or `emergency`, in lower case. Any other value, an empty one included, stops Intakt at start with "INTAKT_LOG_LEVEL is set to a value that is not a log level: use one of" and these levels; the message leaves the value out, so a key set there by mistake is not printed. The log is one JSON line per record, redacted as below at every level: `time`, `level`, `message` and `context`. The context names the item a failure belongs to (for example `reviewer`, `round`, `call`, `project` or `account`), and a failure carries the exception's `class`, `message`, the `at` line and the `trace` (the file, line and function of each call, never the values passed to it), with the earlier exception it wraps under `previous`. Before a line is written, the credentials Intakt holds, whether set in the environment or in Symfony secrets (`APP_SECRET`, `MERCURE_JWT_SECRET`, `MCP_OWNER_TOKEN`, `GITHUB_APP_PRIVATE_KEY`, `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, `OPENAI_COMPATIBLE_API_KEY`, `CLAUDE_CODE_OAUTH_TOKEN`, `HF_TOKEN`, and the same names with an account name appended, such as `ANTHROPIC_API_KEY_TEAM`), the userinfo of a URL (`https://user:pass@host` is written `https://[redacted]@host`), the values of authorization and cookie headers, and secret-shaped strings are replaced with `[redacted]`. A held credential is found with or without its leading and trailing spaces or newlines, so a value saved with a newline at its end is still replaced where a line quotes it without that newline. This applies to context names too; when two names end up the same, the later one gets a number (`[redacted] 2`), so no value is lost from the line.

When a reviewer in a container shows `failed with an unexpected error`, look for the line `The container engine failed the review job of <project>`: its `reason` says what Docker or the job's proxy did ([Job images](#job-images)).

## Finding the slowest tests

When the `tests` gate of `bin/check` runs, its line also lists the ten slowest test files under `slowest`, slowest first, each with its `file` and its `seconds` (the times of all its tests added up, over all test passes, including the run of the `serial` tests). For example:

```
{"gate":"tests","ok":true,"findings":[],"omitted":0,"slowest":[{"file":"tests/Application/InstanceTest.php","seconds":45.722},...]}
```

The `tests` gate hands whole test files to its parallel workers, so one file that runs much longer than the others decides how long the run takes: once the shorter files are done, the other workers sit idle until it ends. Splitting such a file lets those workers run its parts at the same time.

For that reason the cases of the `registration` gate are split across the files `tests/Gates/RegistrationGate*Test.php`. To time one file on its own, run it alone, for example `time vendor/bin/phpunit -c phpunit.gates.xml tests/Gates/RegistrationGateTest.php`; `--testsuite gates --filter 'Intakt\\Tests\\Gates\\RegistrationGate'` in place of the file runs all of them.

The time of every test file, not only the ten slowest, is kept in `tests/durations.json` in the gates cache: the folder `INTAKT_GATES_CACHE` names, or `intakt-gates` in the system temp folder when it is not set. Each run replaces the file. A test file outside the project folder is left out of both the file and the `slowest` list, so no path of your machine shows up in them. The times never change whether the gate passes; when the cache folder cannot be written, the file is simply not written. The gates cache also holds file selections: the `rector` gate's list of the files it checks, in `rector-paths/` (a relative `INTAKT_GATES_CACHE` is taken from the folder you run `bin/check` in); a run that cannot write that list fails the `rector` gate.

In CI, the `check` job restores the analyser caches (PHPStan, PHP CS Fixer and Rector) from the latest matching full run on main, so the analysers check only what changed since then. Only full runs on main save them: the nightly and manual runs and a push that runs in full. A pull request run uses them but never saves its own. A change to `composer.lock` or to anything under `config/gates/` starts from empty caches.

Each analyser keeps its cache in a folder named after its own code (Rector's also after `composer.lock`), so a cache built by other gate code is never reused. The caches hold analysis results, test durations and the lists of files a Rector run checked, no secret and no token.

## The PHP profile and the environment gate

The profile of the PHP that builds, reviews and CI use is in the repository: `config.platform.php` and the `ext-*` entries under `require` in `composer.json`, and the ini settings in `config/gates/php/check.ini` (for example `zend.assertions=1`). Load the settings by adding `config/gates/php` to `PHP_INI_SCAN_DIR`, after the directories PHP already scans. A leading `:` keeps PHP's own directory first, so from the project folder:

```
PHP_INI_SCAN_DIR=":$(pwd)/config/gates/php" bin/check
```

`bin/check` runs the `environment` gate first in every run, the full one and `--fast` (not `--journeys`, which keeps its own selection). The gate (the `EnvironmentGate` class) checks the running PHP against that profile. `bin/check` neither restarts PHP nor changes its ini scan path, so a run without the profile loaded fails the `environment` gate as soon as your PHP differs from it. Each finding names one difference: a PHP older than the platform version, a missing extension, a setting that differs from the check ini (for example `PHP setting zend.assertions is -1 but config/gates/php/check.ini says 1`), or a setting in the check ini that the gate does not allow. When a setting differs, the gate also says how to load the profile.

One exception: a `--reuse` run that reuses a pass skips this gate with the others, see [Running `bin/check` again on an unchanged tree](#running-bincheck-again-on-an-unchanged-tree).

## Running the tests in parallel

The `tests` gate runs the test files in several workers at once: one for each processor it may use, at most four, and no more than a CPU quota of its container allows (rounded up). Each worker takes the next file from one shared list, which starts with the files that have no recorded time yet (new ones), then the files that took longest in the last run (from `tests/durations.json` above). Set `INTAKT_TEST_WORKERS` to choose the number of workers yourself (from 1 to 127; any other value fails the gate); `INTAKT_TEST_WORKERS=1` runs each test pass in a single process, as before. A finding names the pass and the file it came from, for example `sqlite tests/Core/ReportTest.php: ReportTest::testRuns: ...`. A failing, skipped, risky or incomplete test, or a warning, notice or deprecation, fails the gate in any worker, as does a warning PHPUnit gives while it lists the test files (for example a test file without its class), and so does a file whose run crashes (`phpunit exited with code ...`) or takes longer than 600 seconds (`timed out after 600 seconds, last output: ...`). All files together get at most 3600 seconds: past that, the files still running are stopped and the ones not yet started never start, and each fails the gate with `timed out: the test pass reached its overall limit of 3600 seconds` (a stopped file also shows `, last output: ...` after it).

## Running the gates at the same time

`bin/check` runs the selected gates at the same time, as many at once as there are processors it may use (capped by a CPU quota of its container, rounded up), but fewer when its container has a memory limit (its own control group, each group above it and the top group it can see are all read).

Each test worker and each gate gets 2 GiB of it, the test workers first, because a gate such as `phpstan` may use that much (at least one gate runs).

The gates that run your change's code (`tests`, `container`, `journeys`, `routes`, `registration`, and `phpstan`, which starts your change's kernel to dump the test container) start only after every other gate has finished, because a test could otherwise change the files or tools another gate is still checking.

The other gates start first, in the usual gate order as earlier ones finish; then the `tests` gate starts first, so it never waits, and `phpstan`, `container`, `routes` and `registration` follow, in that order.

Because the test workers need processors too, the `tests` gate counts for as many gates as it runs workers, but always leaves room for one other gate beside it.

When the `tests` gate runs and more than one gate runs at once, the `phpstan`, `container`, `routes` and `registration` gates beside it run at the lowest processor priority, so they only use processor time the test workers leave idle; every other gate (and every gate with `--only=phpstan`, or `INTAKT_GATE_SLOTS=1`) keeps its usual priority.

Set `INTAKT_GATE_SLOTS` to choose how many gates run at once (from 1 to 999); `INTAKT_GATE_SLOTS=1` runs them one after another. Any other value stops `bin/check` with exit code 2 before any gate starts. The lines, the result line and the exit code are the same however many run at once; only the order of the gate lines can differ, because each gate's line is printed as soon as that gate ends.

Set `INTAKT_PHPSTAN_WORKERS` to cap how many analysis workers the `phpstan` gate lets PHPStan start (a whole number from 1 to 9999), for a run that must stay within a memory limit: each worker may use up to 2 GiB, and `INTAKT_GATE_SLOTS` does not limit them.

The number is a ceiling, not a count: PHPStan still starts fewer workers when the files or the processors call for fewer (it plans one worker per 40 files at most, and never more than the processors).

Unset, PHPStan chooses its workers itself, as before. Any other value fails the `phpstan` gate with a message that names the setting, and never falls back to automatic; the other gates are not affected. For example, `INTAKT_PHPSTAN_WORKERS=2 bin/check --only=phpstan`.

Set `INTAKT_CHECK_FAILURES_ONLY=1` to see only the gates that fail: a passing gate's line and its error output are left out. The result line, its `failed` list, the full report it names and the exit code stay the same. A build job sets it for the Developer, because everything a check prints stays in the build's context. Any other value shows every gate.

The `rector` gate starts at most 4 workers of its own, each allowed 300 s (`withParallel` in `config/gates/rector.php`), whatever the processor count. With Rector's defaults (a worker per core, 120 s), several `bin/check` runs at once on one machine starved each other's workers until they timed out, and the gate failed with `Child process timed out after 120 seconds` and no finding of its own.

The gate hands Rector its files in a list file named by `INTAKT_RECTOR_PATHS_FILE`. A list file that is missing or incomplete fails the gate; it never checks fewer files. To run Rector by hand, name the paths on its command line.

Since Rector 2.9 each worker receives the paths of Rector's configuration on its own command line, up to 128 KiB in all. The gate therefore runs Rector in batches, one after another, each small enough for that limit, and reports the findings of all batches together.

A file that disappears before its batch starts, a batch whose file list cannot be written, or a batch in which Rector cannot run (also a worker error that names no file) fails the gate with `tool failed`; those lines come first, and the findings of the other batches stay. Each batch leaves room for the other paths of the worker's command at their longest, all quotes, so it holds at most 44,736 bytes of escaped paths.

## Reading the whole report of `bin/check`

A gate's line shows at most its first ten findings, each cut to 300 characters. After the gate lines, `bin/check` writes everything into one report file and names it in its result line, so you never need to run the check again to see the rest:

```
{"result":"fail","failed":["dashes"],"report":"var/check/report-3f9c0a1b2d4e5f60.json"}
```

The file lies in the checked folder (`--root`, else the repository), under `var/check/`, with a new random name on every run, so an earlier report is never overwritten. It holds one JSON object: `gates` lists every gate's whole result in gate order (every finding, uncut). Each whole result is copied as the gate wrote it, with nothing decoded and written again. A gate whose whole result is not available is listed with its summary line instead; so is a gate that crashed, timed out or printed no valid line, so its line names why it stopped, even when it saved a result before that, and so is a gate whose saved result gives another verdict or other findings than its line, or is not written exactly as Intakt writes JSON (a key twice, extra spacing, an empty object `{}`, an object with numbered keys, a number too large to read), and `whole` is then `false` only if that line leaves something out (more than ten findings, or a finding cut or as long as the limit). Characters beyond ASCII are written as `\u` escapes. The file gets the permissions your umask gives. A `var/` or `var/check` that is a link is not followed: then there is no report. When no report can be written, the result line has no `report` key: when the system temp folder is missing or not writable (or lies inside the checked folder), so the gates cannot hand over their whole results, when `var/` or `var/check` is a link, the folder cannot be created or lies outside the checked folder, the file cannot be opened, or the write fails or stops short (the partly written file is removed). None of these prints a PHP warning between the JSON lines, and a scratch folder that cannot be removed afterwards is left in the system temp folder without changing the result. The report never changes the result, the `failed` list or the exit code. Intakt's own `.gitignore` leaves out `var/`. After writing its report, `bin/check` keeps only the 20 newest generated reports in `var/check/` (by modification time) and removes the older ones. The report it just wrote always stays, even when 19 others are dated in the future. Only files named exactly like the generated ones (`report-` plus 16 lowercase hex digits, `.json`, nothing more) are ever removed: a file you named yourself, such as `report-manual.json`, and links stay. When no report could be written, nothing is removed.

A run that reuses a pass writes a report for its `audit` gate only, or none.

## Running `bin/check` again on an unchanged tree

When every gate passed and the report was written, `bin/check` also notes that pass in `.git/intakt-passed-check.json` (a linked worktree has its own), never among the project's files. Run it again with the same options plus `--reuse` on a tree where nothing has changed, and it runs no gate except `audit`, which always runs again because a new advisory can hit an unchanged `composer.lock`. Without `audit` (for example with `--only=dashes` or `--skip=audit`), it prints only

```
{"result":"pass","failed":[],"reused":true}
```

and exits with 0, and it writes no report. With `audit`, it prints the `audit` line first, and the result line also names the report of that run, which holds only the `audit` gate. With `INTAKT_CHECK_FAILURES_ONLY=1`, a passing `audit` still runs and is in that report, but prints no line.

Every other gate, `environment` included, does not run in such a run. Without `--reuse`, `bin/check` never reads the note and runs every gate: CI and every step that gates a change run it that way, because the note is a file anyone working in the tree can write and proves nothing.

Anything that could change the result runs the gates again: a file in the folder that is added, deleted, edited or only rewritten, ignored files included (`vendor/`, `.env.*.local`, `phpunit.xml`), what is behind a link, an edit staged with `git add`, another commit or base branch, a shallow history made deeper or shallower, other options, another PHP version, extension or setting, or another environment variable (only `_`, `OLDPWD`, `SHLVL`, `INTAKT_CHECK_RESULT` and `INTAKT_CHECK_FAILURES_ONLY` are left out).

With `--root`, the folder of `bin/check` counts too: `bin/check`, `config/gates/`, `composer.lock`, `vendor/`, `ratchet/`, `src/`, `migrations/` and `tests/`.

Three things do not count, so after changing one, run without `--reuse`:

- an ignored file under what the check itself writes: `var/`, `.phpunit.cache/`, `config/reference.php` and `config/schema.json` (a file there that is committed, or that your `.gitignore` does not ignore, counts, and so does a `.gitignore` above it);
- another tool on your `PATH`, such as `zizmor`;
- the repository's git configuration.

Nothing is noted, and the next run notes its pass, when:

- a file or folder that counts, or a folder or link on the way of a committed link under what the check writes, changed while the gates ran, even when it was changed back (a change elsewhere that is undone before the run ends may go unseen, so after such work run without `--reuse`);
- the run starts in the same second as a file's last change, or first creates `var/`, `.phpunit.cache/` or `config/reference.php` (or `var/check`, when a file under `var/` is committed).

Nothing is ever noted in a folder that is not a git repository, has a file the check cannot read, has a `.gitignore` that leaves the check's reports in, has a git folder that cannot be written, is named with a newline, or is the checked folder or one in it besides `.git`, or is very large (more than 100,000 files and folders, or 16 MiB of their paths and details).

A failed run is never reused, only the latest pass is kept, and a pass counts only on the UTC day its run started, because a gate may judge a date against today. A `--journeys` run leaves the note alone.

## Listing the static gates and the gate order

`bin/check --static-gates`, with no other argument, runs no gate. It prints one JSON line with two lists and exits with 0:

- `static`: the gates that do not run your change's code, so they can check a copy of the change on their own (every gate except `phpstan`, `tests`, `container`, `routes` and `registration`);
- `order`: every gate of a run without `--journeys`, in gate order (the order of the gate list in `bin/check`).

For example:

```
{"static":["cs","rector",...,"ratchet","docs","workflows","left-undone","ignored","ai-pins","addresses"],"order":["cs","phpstan","rector",...,"container","ratchet","docs","workflows","left-undone","ignored","routes","registration","ai-pins","addresses"]}
```

With any other argument beside it, `bin/check` runs no gate: it prints an `error` line with its usage and exits with 2. A normal `bin/check` run is unchanged: it still starts the static gates before the gates that run your change's code.

## When `bin/check` reports a missing tool

Before it runs any gate, `bin/check` checks that the programs the selected gates call are installed. When one is missing, it runs no gate, prints one line naming every missing program, such as `gitleaks not found, see docs/architecture/requirements.md`, and exits with 2. A Composer older than 2.11 is reported the same way, naming the version found, because it would ignore a release cooldown set in `composer.json`. It also needs PHP's `pcntl` and `posix` extensions, so that a Ctrl-C reaches the gates' processes; a missing one is named the same way (`PHP extension pcntl not found, ...`). The same message appears when a PHP function they need is disabled (`disable_functions`), and PHP must be able to read the process table under `/proc` (not shut out by `open_basedir`), else each gate fails with `cannot run ...: the stop cannot read /proc/<pid>/stat`. Install the program or the extension (the [requirements](../architecture/requirements.md) name the version), point `INTAKT_GITLEAKS` at gitleaks if it is not on the path, or leave the gate that needs it out with `--skip=<gate>`. `bin/probe` reports a missing `unshare`, `sh` or `ip` the same way, with exit code 2, before it starts anything.

The `workflows` gate is the exception: it needs zizmor (the [requirements](../architecture/requirements.md) name the version), and without it only that gate fails, with `missing tool zizmor` in its own result line; `--skip=workflows` leaves it out.

`bin/check` looks for the programs on `PATH`. When `PATH` is not set at all, it looks where the system shell `/bin/sh` then looks, since the gates start their programs through that shell (on Debian and Ubuntu: `/usr/local/sbin`, `/usr/local/bin`, `/usr/sbin`, `/usr/bin`, `/sbin` and `/bin`); if the shell cannot run, it looks only in the project folder. A `PATH` that is set but empty (`PATH=`) is taken as it is: only the project folder is searched, so every other program is reported missing.

## When the `workflows` gate reports an ignore without a reason

A zizmor finding in a YAML file under `.github/` may only be silenced with a comment `# zizmor: ignore[<audit>]` followed by the reason on the same line, for example `# zizmor: ignore[artipacked] the job needs the token to push`. The `workflows` gate fails with `<file>:<line> zizmor ignore without a reason: # zizmor: ignore[...]` when the last ignore on a line has no words after it (blanks or punctuation do not count, and neither do words before it, for example in a quoted value that happens to contain such a comment), and with `<file> cannot be read for zizmor ignores` for a YAML file it cannot read. To resolve it, fix the finding the ignore silences, or write on the same line why the pattern is safe. A file with Windows (CR LF) or old Mac (CR) line endings is read line by line the same way.

## The release cooldown for dependencies

`composer.json` sets a release cooldown of 3 hours: `composer update` leaves out a package version published less than 3 hours ago and locks the newest older one. The `audit` gate of `bin/check` also fails when `composer.lock` holds a release inside that period. Wait until the release is 3 hours old; do not shorten the period to make the gate pass. This needs Composer 2.11 or later (see above).

The wait is short by the owner's decision, with one trade-off: a release that is pulled or found tampered with after 3 hours is no longer caught by it.

Only the owner can let a release in before it is 3 hours old, as a one-time decision. It is written in `config.policy.cooldown.ignore` in `composer.json` as a package pattern with a `constraint` and a `reason`, and a passing `audit` gate names it in its note (`cooldown exceptions in force: ...`). It is removed again once the release is older than 3 hours. None is in force now.

Dependabot has its own cooldown, which only decides when its pull requests open: 7 days for the GitHub Actions the workflows use, 3 days for images and Composer packages (7 for a Composer major). It also holds for the `FROM` images of `Dockerfile`, `.github/ci/Dockerfile` and `.github/ci/databases.Dockerfile` (the database images CI starts for the persistence tests), updated together in one pull request.

One exception: the images from GitHub's container registry, such as the gitleaks image. Dependabot cannot see there when a version was published, so an update of such an image can open with no wait.

The dashboard's JavaScript packages in `importmap.php` have a wait of their own, 3 days. `bin/console importmap:update` keeps a package at its pinned version while the newer one is less than 3 days old (the pin can also move to an older release that is old enough while the newest one is held back), and takes the newest version at least 3 days old once there is one. `bin/console importmap:outdated` lists a version it holds back in its "Withheld" column.

Each module in the dashboard's import map also carries a sha384 integrity hash of the file Intakt serves, so the browser refuses to run a module whose bytes changed after the import map was computed (on a deployed install, after `asset-map:compile`). Both are set in `config/packages/asset_mapper.yaml`; do not shorten the age or remove the hash to get a fresh package in sooner.

## When `bin/check` reports a gate process that ended without a result line

`bin/check` runs each selected gate in a process of its own, several at the same time, and prints each gate's line as soon as that gate ends, then, once all have ended, the result line, whose `failed` list keeps the usual gate order.

A run you stop or CI cancels still shows the line of every gate whose end `bin/check` had already seen and printed; a gate without a line had not started, was still running, or ended too close to the stop for `bin/check` to print it. With `INTAKT_CHECK_FAILURES_ONLY=1`, a gate without a line may also have passed before the stop.

A gate whose process crashes, runs longer than 3600 seconds, or prints anything but that gate's own result line fails with the finding `gate process ended with exit code <n> and no valid result line: ...`, followed by what the process wrote to its output and then to its error output.

When that does not fit the finding's 300 characters, only its end is kept, after `...` (for a timeout, it ends with `... timed out after 3600 seconds`; for a process killed by a signal, with `... was killed by signal <n>`). Exit code 124 means it timed out, 255 usually a PHP fatal error, 128 plus the signal number a kill by that signal (137 for signal 9).

When a gate's process ends or is stopped, or `bin/check` is interrupted (Ctrl-C), any program the gate started and left running is stopped with it. One exception: a program the gate started in a contained run of its own (such as a journey's instance) may keep running if the gate's process is killed outright (signal 9), because then it has no chance to stop it.

Warnings and notices a gate's process gives appear on `bin/check`'s error output, not in its lines, each line starting with the gate's name in brackets, such as `[tests] `. They come once every gate has ended, after the last gate's line and before the result line, so a run stopped or cancelled earlier shows none of them.

The one exception is a system temp directory inside the checked tree: there, once more than 1 MiB of them has piled up, they come out at once, between gate lines.

To resolve a failed gate process, read the quoted output, fix its cause, and run the gate alone with `bin/check --only=<gate>`.

When `INTAKT_CHECK_RESULT` names a file, `bin/check` also sets `INTAKT_GATE_TEST_IDS` for each gate's process, which must then print a second line after its result line, `{"tests":[...]}` with the ids of the failed tests. A gate whose process leaves out that line, or prints it without being asked, fails the same way.

## When `bin/check` reports a stateful service

Intakt keeps one process alive across many requests and messages, so a service that keeps a value in a property would carry it into the next request. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.statefulService` for every concrete class under `src/` with a property which is not `readonly`, including properties from a parent class or a trait under `src/`, and static ones, because the container registers every class under `src/` as a service. A property a vendor base class declares, such as those of Symfony's `Command` or `AbstractController`, is framework wiring rather than request state and is not reported. A virtual property, a hooked property without a backing store such as one with only a `get` hook that computes its value from other properties, keeps no value and is not reported either; a hooked property with a backing store is. The finding names the property. To resolve it, do one of:

- make the property, or the whole class, `readonly`;
- implement `Symfony\Contracts\Service\ResetInterface` and clear the property in `reset()`, which Symfony calls between requests and messages;
- if the value must last the whole process on purpose (a notice logged once per start, for example), mark the property with `#[Intakt\Core\Platform\Contract\KeptForTheProcess]`; the marker exempts only the property it sits on, so a reviewer sees each such property, and an attribute of the same short name from another namespace does not count;
- if the class is a value object or a data transfer object rather than a service (a console input object for `#[MapInput]` included), mark it with Symfony's `#[Exclude]` attribute so the container does not register it. An `#[Argument]` or `#[Option]` property alone does not exempt a class, because the container still registers it.

Doctrine entities, embeddables, mapped superclasses and column types, and exceptions are not services and are never reported. Neither is the kernel, which performs the reset, nor any class outside `src/` (tests, gate code, scripts), which the container never registers.

## When `bin/check` reports a deprecated reference

Deprecated code is not used. The `phpstan` gate of `bin/check` already reports a call, a `new` or a signature type that uses a deprecated symbol, and reports a finding `intakt.deprecatedReference` for every place that names a deprecated class, interface or trait: a `use` import (also inside a group import such as `use Acme\{Legacy, Modern}`), an `instanceof`, a `catch` type, a `::class`, an attribute, a `new`, a type, and a type in any docblock tag (`@var`, `@param`, `@return`, `@property`, `@method`, a `@template` bound and the others) on a class, trait (also a trait no class uses, reported once from its own file), function, method, property, statement or closure, also inside a union such as `object|Legacy` or a constant type such as `Legacy::*`. Some places get both findings. A class is deprecated when it carries a `@deprecated` tag, or when its file calls the global `trigger_deprecation()` (in any letter case, also through a `use function` alias; a function of that name in the file's own namespace is not the global one) outside any class, function or closure (also inside an `if`), as some Symfony classes do to warn when they load; a first-class callable `trigger_deprecation(...)` is no call and deprecates nothing. The finding names the class. To resolve it, switch to the replacement the class names (its `@deprecated` text or its deprecation message says which); do not silence the finding. The `tests` gate also fails when a test (a gate test under `tests/Gates/` too), a helper under `tests/` or a class under `src/` causes a deprecation, including one that only loads a deprecated vendor class; only a deprecation that one vendor package causes by calling another is ignored.

## When `bin/check` reports a flag parameter

A boolean parameter that switches what a function does hides two behaviors behind one name, so the `phpstan` gate of `bin/check` reports a finding `intakt.flagParameter` for every parameter typed `bool`, `true` or `false` (also nullable or in a union) of a function, method, closure or constructor, except in `tests/`. The finding names the parameter. A `readonly` service is reported like any other. To resolve it, do one of:

- replace the boolean with a backed enum whose cases name the modes;
- split the method in two, one per behavior;
- if the boolean is data of a value object, make the class `readonly`, mark it with Symfony's `#[Exclude]` attribute (Doctrine entities, embeddables and mapped superclasses count as excluded too) and keep the boolean as it is, as a promoted constructor property or assigned unchanged to a property in the constructor body. Only such a constructor parameter passes, and only when the constructor body does nothing but assign variables to properties the class itself declares (as a property, a promoted constructor parameter or a property of a trait the class uses, since PHP counts a trait's property as declared by the class that uses the trait), one plain `$this->name = $variable;` per statement. An assignment to any other property (one the class never names, or one a parent class declares) is reported, since PHP hands an undeclared property or a parent's private one to `__set()`, which could read the boolean. A promoted boolean must appear nowhere in the body, and a stored one exactly once, as the variable of one of those assignments. Any other statement in the body (a condition, a call, `new`, `eval`, `include`, a `parent::__construct()` call) could read the boolean, so every boolean of that constructor is reported then, even in a value object, while the class's other methods may read the stored property, and the exemption follows the attribute, not the folder, so an unmarked `readonly` class under `bin/` or `config/gates/src/` is reported too.

## When `bin/check` reports the order of methods

A class reads from the top: what it offers first, then how it does it. Two checks keep that order.

- The `cs` gate reports `ordered_class_elements` for a class whose parts are out of this order: trait uses, enum cases, constants, properties, the constructor, public methods, protected methods, private methods. Methods of one visibility may stay in any order among themselves. To resolve it, run `vendor/bin/php-cs-fixer fix --config=config/gates/php-cs-fixer.php` on the file; it moves the parts and keeps each method's comments with it.
- The `phpstan` gate reports `intakt.helperOrder` for a private helper, in a class, an enum, an anonymous class or a trait, that sits above the method that first calls it (the topmost method that calls it, through `$this`, `self::` or `static::`, also as `$this->helper(...)` or inside a closure), or above another helper that this caller calls before it. A helper called from several methods sits below the first of them. A method calling itself does not count as its own caller. A private method that no public or protected method and no private constructor leads to starts its own group: nothing places it, but its own helpers are still checked. Property hooks, `[$this, 'helper']` callables and `$this::helper()` calls are not recognized, so a helper reached only that way counts as unreached and is never reported. The finding names the helper and where to move it, for example `Private helper framed() sits above render(), its first caller: move it below render().` To resolve it, move the helper as the message says.

## When `bin/check` reports a generic catch

A catch that takes any failure also swallows the bugs nobody expected, so the `phpstan` gate of `bin/check` reports a finding `intakt.narrowCatch` for every catch in a file under `src/` that names `Exception`, `Error`, `RuntimeException`, `LogicException` or `InvalidArgumentException` (PHP's own classes, in any letter case, also inside a union such as `catch (Acme\Failed|RuntimeException $e)`), and for every catch of `Throwable` that is not a declared failure boundary. Files elsewhere (`tests/`, `bin/`, `config/gates/src/`) are not checked. A library's own exception class, such as Doctrine DBAL's `Exception` or a Symfony component's `RuntimeException`, is not PHP's own class and passes. To resolve a finding:

- name the failures the code expects: a library's own exception type, or a domain exception (a failure a user should read implements `Intakt\Core\Platform\Contract\ReportableFailure`);
- where the code really is a failure boundary, catch `Throwable`, put a one-line comment that starts with `// Boundary:` (or `#`) and says what the boundary protects on its own line directly above the `catch`, and rethrow the failure or record it: use the caught failure (pass it to a log or ledger call) or return an explicit failure outcome, such as `WorkOutcome::Failed`. A bare `// Boundary:` without a reason does not count. The gate only approximates "an explicit failure outcome": it accepts any `return` with a value other than `null`, so `return true;` from a catch whose method also returns `true` on success passes the gate even though it drops the failure; reviewers judge that case.

## When `bin/check` reports a class that is not final

A class is closed for extension unless it is built to be extended, so the `phpstan` gate of `bin/check` reports a finding `intakt.finalClass` for every class declared neither `final` nor `abstract` in a file the gate analyzes under `src/`, `tests/`, `bin/` or `config/gates/src/`: the `.php` files there plus `bin/check`, `bin/instance` and `bin/probe`, but not the gate test fixtures under `tests/Gates/Fixtures/` or other files without an extension, such as `bin/console`. Services, `readonly` value objects, Doctrine entities and test classes are all reported alike. An abstract class is not reported, and neither is an anonymous class (`new class { ... }`), an interface, an enum or a trait. The finding names the class. To resolve it, add `final` to the declaration and keep everything else as it is (`final readonly class` stays readonly, a mutable service that implements `ResetInterface` becomes `final class`), or declare it `abstract` when it is meant to be extended.

## When `bin/check` reports a static property

Intakt keeps one process alive across many requests and messages, and a test run shares one process between many tests, so a value kept in a static property outlives the request or the test that set it. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.noStaticProperty` for every static property declared in a class or a trait in a file the gate analyzes under `src/`, `tests/`, `bin/` or `config/gates/src/` (the same files as `intakt.finalClass` above), whatever its visibility, and one finding for each property when one declaration names several. Services, Doctrine entities and test classes are reported alike. Abstract classes and anonymous classes (`new class { ... }`) are exempt. Static methods, `static fn` closures, `static` variables inside a function and class constants are not static properties and are not reported. The finding names the class and the property. To resolve it, keep the value in an instance property, a service or a local variable; a test builds what it needs in `setUp()` and removes it in `tearDown()` instead of sharing it through `setUpBeforeClass()`.

## When `bin/check` reports a public setter

An object that can be changed after it is built can be seen half set up, and any caller can change it, so the `phpstan` gate of `bin/check` reports a finding `intakt.noPublicSetter` for every public method whose name is `set` or starts with `set` followed by an uppercase letter or an underscore (`setName()`, `set_name()`), in any letter case (`SetName()` too, since PHP matches method names case-insensitively), declared in a class, an interface, an enum or a trait in a file under `src/`, `tests/`, `bin/` or `config/gates/src/` (the same files as `intakt.finalClass` above). A trait's setter is reported once, in the trait. It is exempt only when at least one analyzed class uses the trait and the exemption below holds in every class that uses it (as `setUpBeforeClass()` of PHPUnit's `TestCase` in `tests/Gates/UsesSandboxes.php`); a trait no class uses has no exemption, and `#[Override]` makes no difference. This holds for an abstract trait setter too, which a vendor parent of the using class may implement. A class that renames a trait method to a public setter (`use Renames { rename as setName; }`), or makes a protected trait setter public (`use Titled { settitle as public; }`, judged by the name the class gets, `setTitle()`, whatever the letter case in the clause), is reported on that line, unless the class declares a method of the same name itself: PHP then uses the class's method, so that method is judged instead (a protected one passes, a public one is reported once). A trait that does so (`trait WrappedSetter { use Lookup { find as setLabel; } }`) is judged at the trait: the alias is reported once, under the trait's name, whether or not a class uses the trait, and without the exemption below; to override a vendor method through an alias, write the alias in the class that uses the trait, where the exemption applies. A `bin/check --fast` run skips the trait setters only when it analyzes fewer than all PHP files in scope, since the classes that use a trait may then be missing; a full `bin/check` and CI always judge them. Methods of an anonymous class declared inside a trait method are a known gap: the rule does not check them. Methods such as `settle()`, `setup()`, `settings()`, `Settings()` or `set2()` are not setters and are not reported, so a setter written all in lowercase (`setlabel()`) is not recognized either, and neither are private and protected setters. A setter that a vendor interface or parent class declares is exempt, since PHP does not let the class rename it: for example `setMarking()` of Symfony Workflow's `MarkingStoreInterface`, or an override of `setName()` of Symfony Console's `Command`. A setter that an interface or class of the repository itself declares is reported, both there and in every class that implements or extends it, so a subclass gets its own finding only when it redeclares the setter; a subclass that just inherits the method gets no extra finding. A parent or interface under `migrations/` grants no exemption either, so a class in the folders above that overrides its setter is reported, while the declaration under `migrations/` is outside the folders the rule checks and is not. The finding names the class and the method. To resolve it, pass the value to the constructor, or return a new instance from a `with*()` method (`clone()` with overrides).

## When `bin/check` reports a test method name

A test name that reads as a sentence says what behavior broke when it fails, so the `phpstan` gate of `bin/check` reports a finding `intakt.testMethodSentence` for every public method whose name starts with `test`, or that carries PHPUnit's `#[Test]` attribute, and that is not named `test` followed by at least three camel-case words, in a class under `tests/` that extends PHPUnit's `TestCase` (directly or through a parent, abstract classes included). `testFormIsSent()` passes; `testFormSent()`, `test_it_sends_mail()`, `testsendsmail()` and a `#[Test]` method named `works()` are reported. A run of capitals (`HTTP`) is one word, also when it starts with `A` or `I` (`testASCIIWorks()` and `testAURLWorks()` have two; write `testAUrlIsSent()`), and digits belong to the word before them (`testA96PxIconIsShown()` has five), so a name whose first word starts with a digit (`test2xxAnswersAreFine()`) is reported. Interfaces, anonymous classes and classes that do not extend `TestCase`, such as a double with `testConnection()`, are not judged. A data provider is exempt when a `#[DataProvider]` or `#[DataProviderExternal]` attribute names it on a test that a class PHPUnit runs (a concrete one) declares or inherits (an attribute on a method PHPUnit does not run as a test, such as a private helper, or on a parent's test that every concrete subclass overrides without it, does not count), so a subclass may implement `testCases()` for its abstract base, and a subclass's test may name a provider its parent class declares. A concrete class that runs the provider without naming it itself ends the exemption: its own tests must name it with `#[DataProvider]`, or a `#[DataProviderExternal]` must name exactly that class and the provider. PHPUnit also runs an exempt static provider whose name starts with `test` as a test; renaming it without that prefix avoids this. Only a static method without `#[Test]` that may return provider rows can be exempt: an instance method, a method that carries `#[Test]` and a static method returning `void` are judged as tests, since PHPUnit runs them as tests even when another method names them as a provider. When `bin/check` checks only the changed files, a static method that may return provider rows (one without `#[Test]` and not declared to return a type that cannot be iterated, such as `void`) is not reported, since the test that names it as a provider may not be among them; the full check judges it. A trait's method is judged in the test classes that use it and reported once, in the trait. A name that a test class, or a trait under `tests/` it uses, gives a trait method with an alias, such as `verify as testVerify;`, is judged as PHPUnit runs it and reported at the alias line, also when the trait lives under `src/`; an alias that a trait outside `tests/` gives a method of another trait outside `tests/` is not reported; for a trait under `src/`, the alias line also reports the method's own name when the class still runs it, and a trait under `tests/` reports its own name in the trait. When a trait outside `tests/` gives a test method of a trait under `tests/` an alias, the alias is reported at the test class that uses it. When `insteadof` picks one of two traits for a name, only the picked trait's method is judged under that name. A trait test that the class hides (`testItUsesRows as private;`) is not run, so its `#[DataProvider]` or `#[DataProviderExternal]` does not make the method it names a provider, while a public `test*` alias of it (`testItUsesRows as private; testItUsesRows as testTheRowsAreUsed;`) is run and does. To resolve a finding, rename the method to state the behavior, such as `testTheFormIsSent()`.

Declaring your own method under the name of an alias does not hide the trait's method: your method is judged where you declare it, and the trait's own name is still reported where it would be without it (at the alias line for a trait outside `tests/`, in the trait for a trait under `tests/`).

When one trait declares a method as abstract and another brings a concrete one of that name, PHP runs the concrete one, so that one is judged, with its own visibility. This also holds inside a wrapper trait. A changed-files run that leaves the wrapper's file out still judges the wrapper's aliases, and the names they keep beside them, at the same lines as a run with it.

A file that declares one trait name twice, such as in both branches of an `if`, is a finding of its own (`intakt.traitDeclaredOnce`), because static analysis cannot tell which one PHP loads. This checks the PHP files static analysis reads, so not those in excluded folders such as `tests/Gates/Fixtures/`. Declare the trait once, or under two names.

## When `bin/check` reports a route name

A route's name says where its controller lives, so the `routes` gate of `bin/check` reads the routes of the `prod` environment (`php bin/console debug:router --format=json --env=prod`, also with `--fast`) and checks every route whose controller class is in the `Intakt\` namespace (in any letter case). The route's name must be `<module>_<use_case>`: the module folder under `src/Core/` or `src/Plugin/` and the `UseCase/<Name>/` folder directly inside it, both in snake case. So `Intakt\Core\Dashboard\UseCase\ShowReviewRecord\ShowReviewRecordController` serves `dashboard_show_review_record`.

A controller named by its service ID, such as `dashboard.play_demo::__invoke` or a numeric ID such as `123::__invoke`, counts as the class of that service. The gate reads it with `php bin/console debug:container --format=json --env=prod`, once plain and once with `--show-hidden` so a hidden service (an ID starting with a dot) counts too.

The controller's class counts in the letter case the class itself declares, which the gate reads from a booted console of the tree, even when the service definition or the route spells it otherwise. A controller written as a plain name (no `::`) that names a PHP function the booted console declares counts as that function.

When a service or class of that name exists too, the route must also fit that class, because the web front controller may not declare the function and then serves the route from the service or class.

The gate drops at most one leading `\` from a name, because it requires the canonical spelling. Routes whose controller resolves to another vendor's class or function are skipped by the controller checks (not by the replacement check below), unless the route names that class through a PHP class alias under `Intakt\` or has a numeric name such as `123` or `0`. There are five findings:

- `Route "<name>" is served by <controller>, so it must be named "<expected>" (<module>_<use_case>)`: rename the route to the expected name, or move the controller into the `UseCase/<Name>/` folder the name says. A second action of one controller gets its own use case folder and invokable controller;
- `Route "<name>" has a numeric name`: a route whose name PHP keeps as an integer array key, such as `123`, `0` or `-1` (`0123` stays a string and is judged like any other name), is refused whatever serves it (or no controller at all), unless one of the other findings already names it. Unlike the others, this finding names only the route, not its controller. Give it a name with letters, `<module>_<use_case>` for an Intakt controller;
- `Route "<name>" is served by <controller>, which is not in a UseCase/<Name>/ folder directly inside its module`: move the controller into `src/Core/<Module>/UseCase/<Name>/` or `src/Plugin/<Module>/UseCase/<Name>/`; a folder nested deeper, such as `src/Core/Dashboard/Pages/UseCase/ShowDemo/`, does not count;
- `Route "<name>" is served by <controller>, an alias of the class <declared class>`: the controller, or the class of the service it names, is a PHP `class_alias` name that differs from the declared class in more than letter case. Name the declared class instead. Only when the declared class is in a use case folder and the route's name differs from the name that folder gives does the finding also give the expected route name;
- `Route "<name>" is served by <controller>, which names no service or class the booted console can load`: the controller names a class that does not exist, a service ID the container does not have, an existing service whose configured class cannot be loaded (for example a factory service whose configured class is an interface), or a name with two or more leading backslashes. A PHP function of the same name does not excuse a service or class the gate cannot load. Name an existing service ID or controller class, in its canonical spelling. The gate refuses such a route instead of skipping it, because it cannot tell whose controller it is.

The gate builds the kernel in a new temporary cache folder on each run, so a warmed `var/cache/prod` cannot hide a renamed route. A tree without `bin/console` fails the gate, and so does a console that cannot list its routes or its services (the finding names the exit code and the first error line) or lists them without JSON, also after a zero exit status (the finding names the first error line, when the console printed one), or a tree whose controller classes cannot be loaded in the booted console to read their declared names. Run `php bin/console debug:router --show-controllers` to see each route's controller.

## When `bin/check` reports a registration finding

The `registration` gate checks that application code is registered with Symfony's attributes, not in YAML or PHP config. It boots your tree's console in the `prod` environment, in a temporary cache, and reads what Symfony resolved, never the config files.

Command checks judge only classes in the `Intakt\` namespace. Controller verification judges those and every class with a parent class there, so a subclass of your controller outside `Intakt\` is checked like the controller. Neither refuses a vendor class set up in config. The replacement check below still refuses a route it serves, and such a route gets the replacement message only when no other rule already refused it.

Routes that only another environment registers (`when@dev`) are not checked, since the gate boots `prod` alone. A factory that returns a subclass of your controller fails even when the routed method comes from the parent's `#[Route]`: register the subclass itself with `#[Route]`.

A controller verification finding names the route and its controller class. Remove the route from config and declare `#[Route(name: '<name>')]` on the controller method. A controller named by service ID counts as its class.

A config route under an attribute route's name replaces it, and the finding says `replaces an attribute route of the same name`, whatever the route repeats or changes, a vendor controller, a function or no controller at all included. This finding names only the route and appears only when no other finding names it.

The name is the one the attribute route ends with after every `name_prefix` of its imports: under `name_prefix: p_`, a route named `p_probe_show` replaces it. A route at the bare name `probe_show` the attribute route was loaded under fails too.

When a loader of your own copies attribute routes into another collection, also beside the import it keeps, or moves them to other names, the gate cannot tell their final names.

A config route (or a copy) whose name ends with such a route's name fails with `may replace an attribute route whose final name the gate cannot tell`, and every config route does when the moved route is served under no name or when a loader copied any route of the import (`clone`, also by a localized `prefix`).

The same happens when a class is imported twice under the same route names, for example once by the kernel and once more in a route file: the second import's routes take the first one's names, so the first import's routes are served under no name. Import each controller class once.

The gate loads the routes twice, once following copies of attribute routes; route config that registers other routes in that load fails with `differ when the gate follows copies of attribute routes`. So does a route that holds a resource (such as `STDOUT`) among its values, since the gate cannot compare one.

A route a loader of your own (one outside Symfony) returns under an attribute route's name gets it too. Remove the route, or give it a name of its own.

Where the kernel loads its routes while it boots, the gate loads them once more and refuses the same replacements; only a route that the boot's first load alone registers and that repeats the attribute route exactly, its priority too, still passes.

Both loads must hold the same routes, with the same path, defaults, requirements, options, host, schemes, methods and condition. Otherwise the gate fails with `cannot judge a collection that changes between loads`, naming the routes that differ. This also holds when a loader returns the same route object or collection again and changes it.

In such a kernel the console has already loaded the routes once before the gate boots the kernel again, so a PHP route file that declares a function or class unguarded fails, and the finding ends with PHP's error, such as `Cannot redeclare function probe_path()` or `Cannot redeclare class ProbePaths`.

For a function, guard it with `function_exists`, use a closure inside the returned configurator, or move the code into a class that Composer autoloads. For a class declared in the route file, guard it with `class_exists`, or move it to its own file that Composer autoloads.

A config route that first load serves under a name that ends with an attribute route's name, such as one under a `name_prefix` only that load applies, fails with `may replace an attribute route whose final name the gate cannot tell`, also when the later load registers the same route again. A class only that first load imports fails with `were loaded past the attribute loaders the gate watches`.

A class whose attribute routes a loader of your own loaded (also your own `AttributeClassLoader` subclass) fails with `were loaded past the attribute loaders the gate watches`: import it with `type: attribute` through Symfony's own loaders. An attribute import with `prefix` or `name_prefix` is refused, because the path and name it produces differ from the attribute's own.

A command finding names the service and its class. Either the class has no `#[AsCommand]`, or config tags it `console.command` with a command that is neither the attribute's name nor one of its aliases. Remove the tag from config and declare `#[AsCommand(name: '<name>')]` on the class; Symfony tags it itself.

A tag without a `command`, or with `command: null`, takes the attribute's name. Any other `command` must be a string: an integer or a float is refused, even when the attribute declares the same name as a string alias, so write the name in `#[AsCommand]` or as a string that matches it. A list or a boolean `command` makes the listing unreadable, so the gate fails.

Commands of hidden services (an ID starting with a dot) are judged too. The gate fails when the console does not boot, prints no JSON, or lists a command without its class and tags.

A failure names the exit code when the console exited with a nonzero one; no text the console printed is repeated, since it may hold a configuration value, except PHP's error for a function or class declared twice. Run `php bin/console debug:container --tag=console.command --show-hidden --env=prod` (and once without `--show-hidden`) to see the commands.

## When `bin/check` reports an event subscriber

Listeners are declared with Symfony's attributes, so the `architecture` gate refuses a class in `src/` that implements `EventSubscriberInterface`, and an interface in `src/` that extends it, with the finding `... should not implement Symfony\Component\EventDispatcher\EventSubscriberInterface because listeners use Symfony's attributes: declare each listener method with #[AsEventListener] instead of implementing EventSubscriberInterface`. Remove the interface and `getSubscribedEvents()`, and put `#[AsEventListener(event: ..., method: ..., priority: ...)]` on the class or the method, keeping the event and priority it subscribed with. Run `php bin/console debug:event-dispatcher <event>` to see the order afterwards. The rule judges named classes and interfaces in `src/`; an anonymous class (`new class implements EventSubscriberInterface`) is a known gap the rule does not check.

## When `bin/check` reports a machine address

The `addresses` gate of `bin/check` (also with `--fast`) reads every tracked file and every untracked file that `.gitignore` does not exclude, skipping binary files and reading a symlink's target, not following it. It refuses a private network address (the RFC 1918 IPv4 ranges) and an absolute path into a Linux host's home, service, add-on software or root-user directory. Each finding names the file, the line and the address, then says how to comply.

Replace the address with `localhost`, loopback, a documentation address (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24` or `2001:db8::/32`), or a relative path.

Markdown emphasis does not hide a path. An `_` that opens it, as in `_/tmp/x_`, counts as no path character. A run of `_` right after a refused root closes emphasis wherever it opened, also at the end of an italic phrase, while `/srv_cache` names another directory.

A path starts anywhere except inside a longer path or URL. A letter, a digit, `_`, `.`, `-`, `~` or `/` right before a root means it does not start a path, with two exceptions: the `-` of a shell default value (`${NAME:-` or `${NAME-`) starts one, and so does an earlier absolute path on the line that leads to it and that Linux resolves to `/` (such as `//`, `/./`, `/tmp/../` or `"/tmp/a b/../../`).

So `root` in `mysql://root@db/app` is no path, but a `file://` or `file://localhost` path is (also with an extra `/`), and so is a path with `//` or `/tmp/../` before its root.

An address passes inside a word (after or before a letter or digit), but not between the `_` of Markdown emphasis. Only in a `.php` file's code is a quoted string right after the `.` operator no path (not in a comment, heredoc or backtick command).

The gate allows the exact container paths of the project's CI image only as a whole shell word (followed by the line end, whitespace, one of `,;)]}>`, or, in `--tmpfs <path>:<options>`, `:` and CI mount options separated by single commas). It exempts its own two test files.

A symlink target passes that allowlist only when the whole target is such a path; any other target, such as an ordinary relative link, passes when it holds no refused address or path. An absolute target is also checked with `.`, `..` and repeated `/` resolved, as Linux reads it.

## When `bin/check` reports a Symfony AI version that is not pinned

The `ai-pins` gate of `bin/check` (also with `--fast`) wants every `symfony/ai-*` package in `require` and `require-dev` of `composer.json` at one exact version, such as `1.2.3` or `1.0.0-BETA1`. A finding reads `composer.json: require "symfony/ai-agent" is "^1.0", not an exact version; require one release, ...`: replace the constraint with the release `composer.lock` holds (`composer show --locked symfony/ai-agent`). The gate asks Composer's own version parser, so every way of writing one release passes (`1.0`, `v1.0.0`, `=1.0.0`, `1.0.0@beta`), while `^`, `~`, `*`, `!=`, ranges, `dev-` branches, `-dev` versions and inline aliases (`1.0.0 as 1.1.0`) are refused; other packages are not judged. A `require` or `require-dev` that is a list or `null` instead of an object fails the gate.

## When `bin/check` reports a magic method

PHP calls a magic method implicitly, so what it does (a property or method that exists only at run time, a copy, a serialization) is invisible to static analysis, the IDE and readers. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.noMagicMethod` for every method whose name starts with `__` (PHP reserves those names for magic methods), such as `__get()`, `__set()`, `__call()`, `__clone()`, `__destruct()` or `__serialize()`, whatever its visibility and in any letter case (PHP matches method names case-insensitively), declared in a class, an interface, an enum or a trait in the same files as `intakt.finalClass` above. A trait's magic method is reported once, in the trait, whether or not a class uses it, and a class that renames a trait method to a magic method (`use Lookups { find as __call; }`) is reported on that line. A trait that does so (`trait WrappedLookup { use Lookup { find as __get; } }`) is judged at the trait: the alias is reported once, under the trait's name, whether or not a class uses the trait. Methods of an anonymous class declared inside a trait method are a known gap: the rule does not check them. `__construct()` and `__invoke()` are allowed, and so is `__toString()`, which implements PHP's own `Stringable` interface. The finding names the class and the method. To resolve it, declare the property or the method, or give the class a named method for the lookup.

## When `bin/check` reports a service locator

A class that pulls its services out of a container at run time hides what it depends on from its constructor, from static analysis and from the container's own checks. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.noServiceLocator`, in a PHP file under `src/`, for every constructor parameter typed `Psr\Container\ContainerInterface`, Symfony's `ContainerInterface` or `ServiceLocator` (also nullable, in a union or an intersection, or under an import alias), including the constructor of an anonymous class or a trait and a trait method a class takes as its constructor (`use SomeTrait { initialize as __construct; }`), and for every `#[AutowireLocator]` attribute. Tests, scripts and gate code may use the container and are not judged. Reading a container constant, such as `ContainerInterface::IGNORE_ON_INVALID_REFERENCE` in an attribute, is fine. The finding names the class, the parameter and the type. To resolve it, inject each service the class needs through its constructor, or a tagged set of services as an `iterable` with `#[AutowireIterator]`.

## When `bin/check` reports a `#[Required]` attribute

A service whose dependencies are set after it is built can be used half wired, and its constructor no longer shows what it depends on, so Intakt uses constructor injection only. The `phpstan` gate of `bin/check` reports a finding `intakt.constructorInjectionOnly` for every Symfony `#[Required]` attribute (`Symfony\Contracts\Service\Attribute\Required`, also under an import alias), on a method or a property, in the same files as `intakt.finalClass` above. An attribute of another class that is also named `Required` is not reported. To resolve it, take the dependency as a constructor parameter.

## When `bin/check` reports an array in a contract

Another module sees only a module's `Contract/`, so an array there hides what each value means and can change without notice. The `phpstan` gate of `bin/check` reports a finding `intakt.contractArrayType` for a public method or a promoted public property of a class, interface or enum under `src/Core/<Module>/Contract/` or `src/Plugin/<Kind>/Contract/` that takes or returns an array shape (`array{...}`), an untyped `array`, an array of scalars, or an array of objects keyed by anything but strings and not a list.

A trait declared under such a `Contract/` folder is judged too, on its own declaration, whichever class uses it. A contract class that uses it is checked as well, with every member as it resolves there, also a new public alias (`read as public exposed;`). So one array can be reported at the trait and at the class, and one fix clears both.

It reads the PHPDoc types and checks each part of a nullable or union type, and also what a by-reference parameter is written as (`@param-out`). It checks the parts after PHPStan has merged the union: a shape that an allowed collection already covers, as in `array{}|list<Foo>`, is not reported, and two allowed forms that merge into one array, as in `array<string, Foo>|list<Foo>`, are reported.

It also checks the public methods and promoted public properties a class gets from a trait under `src/` or from a parent class under `src/` outside `Contract/`, the public methods, promoted public properties and constructor `@param` of a generic parent under `Contract/` with the types the class passes to it, and a public constructor's `@param` for a promoted property that keeps another type.

Methods a PHP or vendor parent class declares, such as those of `RuntimeException`, are not checked. Neither are public methods, constructors and promoted properties a class takes from a trait declared outside `src/`, unless the class declares the member itself.

A `list<T>` or `array<string, T>` whose `T` is an object or enum passes, and so do private and protected methods and a method whose signature a built-in PHP interface fixes, such as `JsonSerializable::jsonSerialize()`. To resolve it, pass a readonly value object, or a `list<Object>` or `array<string, Object>` of objects or enums.

## When `bin/check` reports a re-spelled name

A container service id, a parameter name or a provider name is written once, so that renaming it cannot leave a second spelling behind. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.reSpelledName` for a string literal in a PHP file under `src/` or `config/` (but not `config/gates/`) that starts with `intakt.`, `%intakt.` (a parameter reference) or `@intakt.` (a service reference) outside a module's ids class (a class, not a trait, interface or enum, ending in `Services` in a `Contract` namespace, such as `AiServices`), and for a literal equal to a provider's value (`codex`, `anthropic` and the others) outside the `Provider` enum. Only a whole literal counts: a message that mentions `codex` is not reported. A double-quoted string with a variable in it, such as `"intakt.ai.platform.{$name}"`, is reported when it starts with one of these. Code in a trait is checked too, also when no class uses the trait, and so is code in an anonymous class (`new class { ... }`), which counts as part of the class it is written in. Tests, the gates' own code and the YAML of `config/intakt.yaml` are not checked. To resolve it, use the constant of the ids class (add one there for a new name), or derive the name from the case (`Provider::Codex->value`, or a `Provider` method such as `platformId()`).

## When `bin/check` reports a provider literal

A model id or a provider's host is written in one place, so that a retired model or a moved endpoint is one edit. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.providerLiteral` for a string in a PHP file under `src/` that holds one of these:

- a model id, such as `claude-sonnet-5-6`, `gpt-6.1-terra`, `o4-mini`, `text-embedding-3-small`, `deepseek-chat` or `gemini-2.5-pro`, also inside a longer string such as a router id;
- a provider host: `anthropic.com`, `claude.ai`, `claude.com`, `openai.com`, `chatgpt.com`, `huggingface.co` or a subdomain of one, also inside a URL.

The message reads `'claude-sonnet-5-6' names a model: name it in a provider descriptor of the catalog or in the demo data file, not in code.`

Provider names and values such as `Anthropic`, `claude_code` or `codex` pass, and so does prose such as `o2 sensor`. A bare `o3` counts only where an id stands:

- as the whole string;
- in a router id such as `openai/o3`, `openai:o1` or `openai/o3:online`, also with text after it, as in `Use openai/o3 for this request.`;
- after `=` as in `--model=o3 --format=json`, or in quotes as in `{"model":"o3"}`.

A class that implements `ProviderDescriptor` (the catalog in `src/Plugin/SymfonyAiVendor/Infrastructure/`) is not reported, and tests, `config/` and the demo data file `config/sample-project.yaml` are not checked.

To resolve it, take the model from the project's tiers or the demo data file, or the host from the provider's descriptor. A few hosts of the Claude Code and Codex adapters are still listed in `ratchet/provider-literals.neon` until they move; that list may only get shorter (see [When `bin/check` reports a ratchet finding](#when-bincheck-reports-a-ratchet-finding)).

## When `bin/check` reports a bare serializer format

The JSON format of Symfony's serializer is named by its constant, so code never spells the format a second way. The `phpstan` gate of `bin/check` therefore reports a finding `intakt.bareSerializerFormat`, with the message `'json' as a serializer format is a magic string: pass JsonEncoder::FORMAT instead.`, when a PHP file passes the plain string `'json'` as the format to a serializer, normalizer, denormalizer, encoder or decoder of Symfony's Serializer component (`serialize()`, `deserialize()`, `normalize()`, `denormalize()`, `encode()`, `decode()`, their `supports...()` checks and `getSupportedTypes()`), also as a named argument (`format: 'json'`, or the name a class of your own gives that parameter), inside an unpacked array (`...[$data, 'json']`, read the way PHP passes it, so an entry a later key overwrites does not count) and in a call to the parent class (`parent::serialize($data, 'json')`). Only the format argument counts: stored JSON, a `'json'` array key or a method of another class with the same name pass. To resolve it, pass `JsonEncoder::FORMAT` (from `Symfony\Component\Serializer\Encoder\JsonEncoder`).

## When `bin/check` reports a highlights finding

`docs/highlights.md` lists the Symfony and Symfony AI features Intakt uses, and the `highlights` gate of `bin/check` checks its tables. The page is not in git and not edited by hand: `bin/highlights` builds it from `docs/highlights.d/` (run it to read the page locally), where `layout.md` holds the intro, the headings and the table headers, and each change adds one fragment named after its issue, such as `docs/highlights.d/1045-highlight-fragments.md`.

A fragment holds only rows, each under the `## <section>` heading of its section in `layout.md`: table rows starting with `|`, or list items starting with `- ` in "PHP 8.5 in use".

To change a row, add a fragment with the whole new row; it replaces the earlier row with the same first cell (or, for a list item, the same text before its closing status parenthesis such as `(done, T6)`, so an item can change its status) at its place.

Fragments apply in the order they were merged, whatever their issue numbers: the order git added them to the branch, a fragment you have not committed yet last. Only the branch's own line of commits counts, and inside a merge the line of the branch it merged: a merge of main keeps main's order of the fragments it brought in, and a fragment the merge itself writes comes after them.

Fragments that one plain commit or a merge of several branches added together, several that a merge itself writes, several uncommitted ones, and fragments read outside git have no order between them. A fragment that a merge writes again, one that neither branch still had but one of them had added before, has no order to any fragment up to that merge.

A fragment that a merge brings back from the merged branch after your branch deleted it keeps the place it had before the deletion, so main's page stays the same when your branch lands. If the commit that added it is not on your branch's own line of commits, the gate fails and names the fragment: delete it, or move its rows into a new fragment.

Fragments with no order between them assemble side by side when they set different rows; when two of them set the same row, the gate fails, since nothing says which is newer, unless a fragment added later sets that row too.

The gate checks the page as `bin/highlights` would build it, so two changes never touch the same file, and a copy on disk that differs from that build fails. The order needs the full git history: in a shallow clone the gate fails until you run `git fetch --unshallow`.

Only findings about a fragment's lines or a table of the built page give a line number: a fragment finding names the fragment file and line, a table finding the line of the built page. A misnamed fragment file, a missing `layout.md`, a history finding (shallow or unreadable) and a finding about fragments with no order between them have none; the last names the fragment files, the section and the row key they all set.

The row key of a table row is its first cell, trimmed, such as `Clock` for `| Clock | done | #10 |`. The row key of a list item is its line without the closing status parenthesis, such as `- The pipe operator in bin/check` for `- The pipe operator in bin/check (done, T6).`; an item without a status is keyed by its whole line. To resolve it:

- **docs/highlights.md is committed:** the page was added to git (for example after a hand edit); run `git rm --cached docs/highlights.md` and put the change in a fragment;
- **docs/highlights.md is not the assembly of docs/highlights.d/:** your local copy was edited by hand or is older than the fragments; put any change in a fragment and run `bin/highlights`;
- **the history of docs/highlights.d/ is shallow:** run `git fetch --unshallow`;
- **set row ..., and their relative order is unknown:** two or more fragments with no order between them (see above) set the same row; remove the superseded row (the one the newer row replaces) from its fragment, and delete the fragment only if nothing is left in it. A clone with the full history helps only when the page was built outside git, where every fragment shares one place;
- **cannot write docs/highlights.md** (from `bin/highlights`, which then exits with status 1): something else is in the way, such as a folder of that name or a read-only file; remove it or make it writable and run `bin/highlights` again;
- **a fragment is named `<issue>-<slug>.md`:** rename the file to its issue number, a hyphen and a slug in lowercase letters, digits and hyphens;
- **section is not a section of `layout.md`, or the line is outside a section:** put the rows under a `## ` heading spelled exactly as in `layout.md`; a new section is added to `layout.md` first;
- **section holds table rows (or list items), or the table header is in `layout.md`:** write only the rows of the section's kind; the header and its `---` line stay in `layout.md`;
- **row appears twice in this fragment:** keep one row per first cell (one list item per text before its status) in a fragment;
- **status is not one of planned, in progress, done:** write exactly one of those three words in the Status column, and move any remark (such as "optional") to another column;
- **Where cites a pull request:** name the task and its issue instead (`T9 (#14)`); a pull request number counts in every form (`PR #12`, `PR: #12`, `PR (#12)`, `PR12`, `pull request 12`, `pull/12`), while text inside backticks, such as a path `upstream/pr1-repro/`, does not (a span opened with two backticks ends only at the next two, so it may hold a single backtick, and a backtick written with a backslash before it, `` \` ``, is plain text that starts no span);
- **Where names a path which does not exist on the branch:** fix the path, add the file to git, or remove the backticks when the text is no path. Anything in backticks with a `/`, or ending in an extension like `.php` or `.md`, counts as a path and must be tracked by git; package names and commands with a `/` therefore go without backticks. A `|` in a path is written `\|` inside the table, and the gate checks it as `|`;
- **row is planned, but every path its Where names exists:** the change that built the row's feature left its status behind; set the Status to `in progress` (an open pull request) or `done` (on main). A planned row that names no path, or a path not built yet, gets no such finding;
- **Where cannot be checked, shorten the cell:** the cell is too long for the gate to read (usually a stray backtick before a very long text); close or remove the backtick, or split the text.

Tables inside a fenced code block (three or more backticks or tildes, indented at most three spaces) are examples and are skipped. The block ends at a line holding only a fence of the same character, at least as long as the opening one; a fence line with text after it stays inside the block. A block that is never closed runs to the end of the file.

A fragment may hold `{{` or `{%`, in a code span for example: the published page shows them as written.

## When `bin/check` reports a reproductions finding

Every folder directly under `upstream/` is a reproduction of a likely library bug, and the `reproductions` gate of `bin/check` checks that each one is listed. A finding such as `upstream/messenger-lost-message/ has no row in "Found in the beta" of docs/highlights.md` names the folder. To resolve it, add a row to the "Found in the beta" table of `docs/highlights.md` (through a fragment under `## Found in the beta` in `docs/highlights.d/`; the gate reads the page built from the fragments, see the highlights finding above) that names the folder in its text, for example `` `upstream/messenger-lost-message/` `` in the Where column. Only a row of a table in that section counts (a table needs its header and its `---` line, not indented four or more spaces, and it ends at the first line that is blank, has no `|`, or starts a heading, a list item, a blockquote or an HTML comment, even when that line holds a `|`; only the cells under the header's columns count). A line without a `|` ends the table even where GitHub would still show it as a row: this is stricter than GitHub and can only make the gate fail, never pass wrongly. A mention in its prose, on a line that merely starts with `|`, under a heading or in a list right after the table, in another section or inside a fenced code block does not, and neither does a longer path such as `docs/upstream/messenger-lost-message/`. A file directly under `upstream/` (such as its `README.md`) needs no row. The gate reads the folders git tracks or would add (ignored files do not count), and the working tree when there is no git repository.

The same gate checks the reports. A finding such as `upstream/a-bug/REPORT.md is ready to file but has no "Checked" line` or `... is older than 14 days` means the last `Decision` or `Status` line of `## Upstream status` says `ready to file` without a dated `Checked` line. The gate reads such a line however it is written: with any list marker or none, with or without backticks, in any case, and with more text after the phrase. Check the report against upstream again, add or update `- **Checked:** YYYY-MM-DD ...` (commits or tags, duplicate search, preferred form and target branch; see `upstream/README.md`), or change the status. A finding `... has no "Pull requests and commits" line` means the section does not say which upstream pull requests and commits the check found: add `- **Pull requests and commits:** ...` naming them (a `#` number, a URL or a commit hash), or `none found` with the date of the search as `YYYY-MM-DD`. A line that starts with `none`, `nothing` or `no` always needs that date, even when it names the searched pull requests or a search URL. A line that names none of these and holds no date, such as `none`, `-` or `No pull requests or commits found.`, gets `... names no pull request (#n), URL or commit hash and no date of the check as YYYY-MM-DD`. A finding `... has no "## Upstream status" section` means a `ready to file` line stands in a report whose status heading is not written exactly that way: fix the heading. A report has only one such section (`... has more than one Upstream status section`), and its status is a list item at the top level of that section: a line that says `ready to file` in another section, in a quote or indented four or more spaces gets `... write the status as a list item in the Upstream status section`.

## When `bin/check` reports a container finding

The `container` gate of `bin/check` runs `bin/console lint:container` for the `dev`, `test` and `prod` environments, also with `--fast`. It catches a wrongly wired service before the first request does: a service argument of the wrong type, or a reference to a service or parameter that does not exist. A finding names the environment and Symfony's message, for example `prod: Invalid definition for service "App\Mailer": argument 1 of "App\Mailer::__construct()" accepts "App\Transport", "App\Clock" passed.` To resolve it, fix the service definition or the constructor type it names, then run `php bin/console lint:container --env=<environment>` to see it pass. Environment variables are not resolved, so a missing API key does not fail the gate.

The `phpstan` gate of `bin/check` knows the service container too: before it analyzes the code it builds the `test` environment's container of the checked tree in that tree's own `var/cache/` folder, whatever `APP_CACHE_DIR` or `APP_BUILD_DIR` says (`php bin/console cache:warmup --env=test`, so a tree without `bin/console` fails the gate) and reads the service ids and parameter types from it. A `get()` with a service id the container does not define fails the gate, for example `src/Lookup.php:17 symfonyContainer.serviceNotFound Service "kernal" is not registered in the container.`, also when the id is picked from several fixed strings and only one is wrong, and so does a `get()` of a private service outside the test container, also when it is one of several fixed strings. A `has()` with such an id fails the same way (`intakt.containerUnknownHasId`), even when the id is picked from several fixed strings and only one is wrong, and so does a `getParameter()` with a parameter name the container does not define, for example `src/Settings.php:17 intakt.containerUnknownParameter Parameter "kernal.debug" is not defined in the container.` To resolve it, fix the id or name, or use the ids class constant that names it. A service locator's own keys and the parameter names asked of a container bag are not checked, as long as the locator is typed as `ServiceProviderInterface`: a locator typed as `Psr\Container\ContainerInterface` looks like the container itself, so its keys are checked as service ids. With `--fast`, a change to `config/`, `src/Kernel.php` or a `services.yaml` under `tests/` checks every PHP file, so removing a service in configuration alone still finds its callers. A test that sets a service during the test declares it `synthetic` in `tests/Support/services.yaml`; a test that boots a kernel with other settings reads that kernel's services through `tests/Support/RebuiltContainer`.

## When the `left-undone` gate reports a TODO comment, a skipped test or a not-implemented throw

The `left-undone` gate of `bin/check` (also with `--fast`) also fails when your change adds, under `tests/`, a `markTestSkipped()` or `markTestIncomplete()` call (in any letter case) without a message, a first-class callable of one such as `$this->markTestIncomplete(...)` (its later message cannot be checked, so call the method directly with its message), or a `#[Skip...]` or `#[Incomplete...]` attribute without one (also `#[\Vendor\SkipIf]`) (`tests/OrderTest.php:5: markTestSkipped call without a reason; ...`), or, under `src/`, a `throw new LogicException('Not implemented')`, a `throw new NotImplementedException()` or similar, also with the message as `message:` or built with `sprintf()` (`src/Order.php:5: not-implemented throw left in the change; ...`). To resolve it, give the skip a message naming the missing tool or outside condition on the same line as the call (`markTestSkipped('python3 is not on the PATH')`, also as `message: '...'` or `"needs $tool on the PATH"`), make the test run, or implement the code. A message of only escapes or nothing, such as `"\t"`, `'\n'` or `b''`, is no message. A not-implemented throw passes only with a comment on the same line that starts with `//` or `#`, then `TODO`, `FIXME` or `XXX` (any case), then `(#<issue>):` and a reason: `// TODO(#123): <reason>`, `# fixme(#123): <reason>` or `// XXX(#123): <reason>`. Reviewers judge whether the message names a real condition. The rest of this section describes the comment rule.

The gate fails when your change adds a PHP, Twig, JavaScript, shell or YAML comment that starts with `TODO`, `FIXME` or `XXX`, for example `src/Order.php:5: TODO comment left in the change; finish the work, or open an issue and write TODO(#<issue>): <reason>` or `templates/order.html.twig:3: TODO comment left in the change; ...` for `{# TODO: show the total #}`. In a JavaScript file (`.js`, `.mjs` or `.cjs`), a `// TODO` line comment and a `/* FIXME */` block comment fail (`assets/app.js:3: TODO comment left in the change; ...`), also after code on the same line and also when a no-break space or another Unicode space follows the `//` or `/*`, while the same text in a string, a template literal such as `` `// TODO` `` or a regular expression such as `/TODO/` passes. Telling a regular expression from a division is a guess with [known limits](../architecture/quality-gates.md#quality-gates) (see the `left-undone` row). In a shell script (`.sh`), a `# TODO` comment fails (`docker/fetch.sh:3: TODO comment left in the change; ...`), also after a command on the same line, while the same text in a quoted string such as `echo '# TODO'` passes, and so does a `#` that does not start a word, such as in `${#list}` or `${path#prefix}`. A `# TODO` line inside a here-document body (`cat <<EOF` up to `EOF`) is text and passes, while a comment after the body fails, and so does a comment inside a `$( )` substitution or after a function such as `f() { (( x <<= 1 )); }`, whose `<<` shifts. The shell scanner has [known limits](../architecture/quality-gates.md#quality-gates) too: backquotes and a few rare forms, such as a `case` right after `time -p`, are not fully read yet. In a YAML file (`.yml` or `.yaml`), a `# TODO` comment fails (`config/packages/shop.yaml:3: TODO comment left in the change; ...`), also after a value on the same line and on the header line of a block scalar (`run: | # TODO`), while the same text in a quoted value such as `title: '# TODO'`, a `#` joined to the text before it such as `url: a#TODO`, and a line in the body of a block scalar (the lines indented under `run: |`) pass. The YAML scanner has [known limits](../architecture/quality-gates.md#quality-gates) as well, such as a block scalar right after `---`. In a template, a Twig comment is `{# ... #}` (also `{#- ... -#}` and over several lines), a documentation comment that opens with `{##` and closes with `##}` or `#}` (`{## TODO explain the total #}` fails), or a `#` or `##` comment inside a `{{ }}` or `{% %}` tag (`{{ total ## TODO round it` fails too); plain template text, an HTML comment `<!-- TODO -->`, a string such as `{{ 'TODO' }}` and a `{% verbatim %}` block are not Twig comments and pass. An HTML comment does not hide a Twig comment inside it: `<!-- {# TODO finish this #} -->` fails. A marker behind nested comment syntax counts too: `// // TODO later`, `# # FIXME the total` and `/* // XXX breaks on empty orders */` all fail, while `// // TODO(#12): drop once the forge sends the total` passes like the form below. In a Twig comment, PHP or shell comment syntax is text, not Twig syntax, so `{# // TODO is the PHP syntax #}` passes, and so does `{# # TODO is shell syntax #}`: a hash after `{# ` and a space is text, not the `{##` opener; only a `*` followed by whitespace at the start of any Twig comment line is skipped, so a line ` * FIXME the total` inside a star-framed multi-line `{# ... #}` fails, and so do a one-line `{# * TODO show the total #}` and an inline `{{ total # * TODO round it` (a `#` comment runs to the end of its line, so the closing `}}` goes on the next line); a star right before the word is Markdown emphasis, so `{# *TODO* is shown in italics #}` passes. It reports only the lines your change adds against the target branch (committed or not, and every line of a new file git does not track yet); it reads each changed PHP, Twig, JavaScript, shell or YAML file whole, to tell a comment from a string, but only an added line can fail. So a comment that was already there, or that only moved with a renamed file, is not reported. The same text inside a string is not a comment and passes. Markdown, files other than PHP, Twig, JavaScript, shell (`.sh`) and YAML (`.yml`, `.yaml`), `tests/Fixtures/`, `fixtures/`, `tests/Gates/Fixtures/`, `upstream/`, `vendor/`, `var/` and `node_modules/` are not read. To resolve it, finish the work, or open an issue and name it with a reason on the same line: `// TODO(#123): drop once the forge sends the total` passes this gate (it checks the form, not that the issue is open), and so does `{# TODO(#123): show the total once the forge sends it #}` in a template. The `comments` gate accepts the same form when the comment also gives a reason, with a word such as *because* or *needs*: `// TODO(#123): drop once the forge sends the total, because it is computed twice` gets a change through `bin/check`. Without a target branch the gate fails with `no base branch found, pass --base=<ref>`; a folder without git history skips it.

## When the `ignored` gate reports a tracked file that `.gitignore` excludes

The `ignored` gate of `bin/check` (also with `--fast`) fails when git tracks a file that a `.gitignore` file excludes, anywhere in the repository, not only in your change. Each finding names one path, for example `var/debug.log: tracked, but .gitignore excludes it`. Your own `.git/info/exclude` and `core.excludesFile` do not count.

The gate judges the `.gitignore` rules that will be committed, as CI does. A tracked `.gitignore` that you changed or deleted without staging it fails with `<path>: working-tree .gitignore differs from the index; stage or revert it so the gate judges the rules that will be committed`, also when the edit kept the file's size and time.

What your checkout itself wrote does not count. A `.gitignore` passes when the checkout wrote it with CRLF (for example through `eol=crlf` in `.gitattributes`), with an expanded `$Id$` (the staged `ident` attribute), or in the charset its staged `working-tree-encoding` attribute names. A `$Id: ... $` you write into a `.gitignore` without the `ident` attribute is a rule edit.

Some checkouts cannot be computed exactly, so these files count as differing even when you changed nothing:

- under `ident`, a file that holds `$Id` and any other `$` sign, such as `$Id: ... $` or `$$Id$`;
- a `working-tree-encoding` that is the attribute alone, `-working-tree-encoding`, the text `set`, `unset` or `unspecified`, or a value holding any character other than ASCII letters, digits, `-`, `_`, `.` and `:`, such as `ASCII//IGNORE`;
- a character that a stateful charset writes with a shift, such as Japanese text under `ISO-2022-JP`;
- a non-empty file in a charset that starts with a byte order mark, such as plain `UTF-16` (an empty file passes, since checkout writes zero bytes, and `UTF-16LE-BOM` passes);
- a non-empty file in a charset `iconv` does not know, or with a character its charset cannot write;
- an encoded file whose last line has no line end;
- a file in a charset that writes line ends as other bytes than CR and LF, such as IBM037, under `eol=crlf` with `text=auto` (or with `crlf=auto`, when `text` leaves the line ends to `crlf`), or when your own git settings (`core.eol=crlf` or `core.autocrlf=true`) wrote it with CRLF.

Git reports the attribute `ident` and the text `ident=set` alike, and `-text` and `text=unset` alike. So the gate looks for such a text anywhere in the staged `.gitattributes`, outside a `#` comment line: `ident=set`, `text=set`, `text=unset`, `crlf=set`, `crlf=unset` or `working-tree-encoding=unspecified`. When it finds one, these files count as differing too:

- a file holding `$Id` under that `ident` value;
- a file under that `text` value with `eol=crlf`, in a charset such as IBM037;
- a file under that `crlf` value with `eol=crlf`, in such a charset, when `text` leaves the line ends to `crlf` (it is unspecified, or a text other than `auto` and `input`);
- for `working-tree-encoding=unspecified`, every `.gitignore` without another value of that attribute.

Stage the change with `git --literal-pathspecs add -- '<path>'`, or revert it with `git --literal-pathspecs restore -- '<path>'`: as with `rm` below, `--literal-pathspecs` keeps `git restore -- 'build[1]/.gitignore'` from also discarding your edit of `build1/.gitignore`. Git refuses to stage a new, untracked `.gitignore` that excludes itself (`The following paths are ignored`), so remove that exclusion first, or stage it with `git add -f`.

A `.gitignore` that is a symbolic link is not read by git, so an untracked one does not count. Neither does a tracked symbolic link or submodule at a `.gitignore` path, unless you put a regular file in its place: git reads that file, so the gate reports it as differing.

To fix a tracked file that `.gitignore` excludes, either:

1. untrack the file and keep it on disk: `git --literal-pathspecs rm --cached -- '<path>'`, then commit, for example `git --literal-pathspecs rm --cached -- 'build[1].tmp'`. Both guards are needed for a name such as `build[1].tmp`: the single quotes stop the shell from turning it into `build1.tmp` before git runs, and `--literal-pathspecs` stops git from reading it as a pattern that also untracks `build1.tmp`. Inside single quotes, write each `'` of the name as `'\''`: for `it's.tmp` type `git --literal-pathspecs rm --cached -- 'it'\''s.tmp'` (a bare `'` would end the quotes, so `a''b.tmp` typed as `'a''b.tmp'` untracks `ab.tmp` instead); or
2. keep it tracked with a negated rule `!<path>` in `.gitignore`. This works only when no parent folder is excluded: under a folder rule such as `/.evidence/`, change the rule to `/.evidence/*` and add `!/.evidence/<file>`. A negated rule is a pattern too: `*`, `?` and `[` still match other names, so `!build[1].tmp` keeps `build1.tmp` and leaves `build[1].tmp` ignored. Put a backslash before each of them to match the name as it is, and a leading `/` for a file at the root: `!/build\[1\].tmp`.

A path with a line break (also a trailing one), another control character, a Unicode line or paragraph separator, an invisible format character such as the right-to-left override, bytes that are not valid UTF-8, or a leading `"` is shown quoted as git quotes it, for example `"report-\377.tmp"`. The quoted text is not the file's name, so it does not work pasted into a command as it is. In bash, type what is between the double quotes inside `$'` and `'` (write a `'` in the name as `\'`), so the escapes become the bytes again: `git --literal-pathspecs rm --cached -- $'report-\377.tmp'`.

## When the `phpstan` gate reports a prompt message finding

Every message Intakt sends to a model is built by one class, `Intakt\Core\Review\Contract\PromptAssembly`, so no text from outside reaches a model unfenced. The `phpstan` gate of `bin/check` (also with `--fast`) fails when code under `src/`, `bin/` or `config/` builds a model message anywhere else: a call of `Message::ofUser()`, `Message::forSystem()` or `Message::ofAssistant()`, or `new UserMessage(...)` or `new SystemMessage(...)`. It also catches the less direct forms: a first-class callable such as `Message::ofUser(...)`, a call through an object or a class-name string (`$message::ofUser()`, `new $class(...)` with `$class` typed `class-string<SystemMessage>`) and a method name given as a known string (`Message::{'ofUser'}()`). It also refuses a literal callable of a factory: an array with exactly the keys `0` and `1` in any written order, `Message` at `0` and at `1` either a factory name or a method name known only at run time that may be a string (`[Message::class, 'ofUser']`, `[1 => 'ofUser', 0 => Message::class]`, `[Message::class, $method]` with `$method` typed `string` or `?string`; a known name that is not a factory passes), and a callable string such as `'Symfony\AI\Platform\Message\Message::ofUser'`; an array with other keys, such as `['class' => Message::class, 'method' => 'ofUser']`, passes. Code in a trait is judged by the file the trait is written in, so a trait under `src/` is judged even when only a class under `tests/` uses it. The finding names the call, for example `src/Sample/Report.php:13 intakt.rawPromptMessage Message::ofUser() builds a model message outside PromptAssembly: build it through Intakt\Core\Review\Contract\PromptAssembly, with Intakt's own text as a literal and untrusted text as a FencedText from Fence.` To resolve it, call a method of `PromptAssembly` instead: write Intakt's own instructions as literal strings, and wrap any text from a model, a forge or a user with `Fence::wrap()` (or `PromptCut::fenced()`) and pass the resulting `FencedText`. Code under `tests/` is not checked.

A second finding, `intakt.unprovenRolePrompt`, appears only in `ReviewWithReviewerHandler` and `SymfonyAiVendor`. In the handler it means a `new ReviewerConversation(...)` takes a role prompt that is not `$reviewer->rolePrompt()` of the round's `RoundReviewer`. To resolve it, pass that call as the role prompt (first argument, or the argument named `rolePrompt`), not a string, and unpack no argument in that call (not even after the role prompt), because the role prompt is the one text that enters the system message verbatim. In the vendor, whose retries start a new conversation, it means the role prompt is not copied from the stopped conversation: pass `$stopped->rolePrompt` of an existing `ReviewerConversation`.

Two more findings limit where the objects that carry a role prompt are built, because a role prompt must come from the owner's panel configuration or from the fixed roles of the sample project. `intakt.reviewerRole` means a `new ReviewerRole(...)` outside `ConfiguredPanels` and `SampleProject`, or a `new RoundReviewer(...)` outside `ReviewRound`. `intakt.reviewerConversation` means a `new ReviewerConversation(...)` outside `ReviewWithReviewerHandler` and `SymfonyAiVendor`. They also catch an aliased import, a class-name string and another letter case, and a class name that may stand for two classes is checked for both. A class string typed with an interface or parent class of one of these objects, such as `class-string<HasPlace>`, counts as naming that object; one typed with several (`class-string<HasPlace&Countable>`) counts only when the object has every one of them. Code in a trait counts as outside, also when an allowed class uses it or no class uses it. A trait that a class uses may build an object whose class sits in a variable only when the check can tell every class the variable may hold and none of them is one of these three (for example `$wrapped ? ArrayObject::class : stdClass::class`); a plain string is refused. A trait no class uses may build an object only of a class it names in the code, or an anonymous class (`new class () {}`, accepted in any trait); `new self`, `new static` and a class in a variable are refused there, except `new self`, `new static` or `new parent` (also written as `new (self::class)()`, `new (static::class)()` or `new (parent::class)()`) inside such an anonymous class, which builds that anonymous class (or the parent it names) and passes. To resolve one, do not build the object there: take the role from the panel configuration, let `ReviewRound` add the reviewer, or pass the existing conversation along. The finding names the classes that may build the object. Code under `tests/` is not checked.

## When `bin/check` reports a ratchet finding

A new PHPStan rule can be switched on before the code is clean: the violations it finds that day go into a ratchet list, one file per rule outside `config/gates/`, included from `config/gates/phpstan.neon`. The `ratchet` gate of `bin/check` (also with `--fast`) makes sure such a list only gets shorter. It compares each list with the list on the target branch and fails when an entry was added, a `count` went up, or an entry's identifier, message pattern or path changed, for example `ratchet/loose-conditions.neon: count rose from 2 to 3: [...]`. To resolve it, fix the new violation in the code instead of listing it; deleting entries and lowering counts always pass. A list also needs a line `# Cleanup issue: #<number>` in its header, may hold nothing but `parameters:` with `ignoreErrors:` (`ignoreErrors: []` once its last entry is gone), and arrives only in the change that adds its include. A violation that is not on the list, or a list entry that no longer matches anything (for example after a fix or after moving the file), fails the `phpstan` gate: delete the entry in the same change as the fix. A tree without any list passes with the note `no ratchet lists`. The gate reads the includes of `config/gates/phpstan.neon` only as plain `- path` lines under an unindented `includes:` key (the lines may be indented or not); any other form, such as `includes: [...]` or a configuration file that is indented as a whole, fails with `cannot read the includes` rather than overlooking a list.

## When `bin/check` reports a docs finding

The `docs` gate keeps the documentation readable. A paragraph in `README.md` or under `docs/` may hold at most 80 words, and a page under `docs/user/` or `docs/guide/` at most 1500 words. A finding names the file, the line for a paragraph, and the limit, and says how to fix it: split the paragraph or page, or cut words.

Paragraphs and pages that were already too long are listed under `ratchet/docs/`, a list apart from the PHPStan ratchet lists above: one JSON file per listed page, at the page's path plus `.json`, and `ratchet/docs/cleanup.json`, which names the cleanup issue, such as `{"cleanup": "#4053"}`.

The list may only shrink: a new entry, a new file (other than the moved file of a renamed page, below), a higher count or another cleanup issue fails, and a page with no entries left has its file deleted. Two changes that shorten different pages touch different files and do not conflict. Deleting the list fails; a list of only `cleanup.json` is valid.

The former single file `ratchet/docs.json` is no longer read in your tree. It is read only from a target branch that has not split the list yet, so the change that splits it must keep the same entries.

When you rename a listed page, move its file with it, for example `git mv ratchet/docs/docs/guide/old.md.json ratchet/docs/docs/guide/new.md.json`. The moved file passes when the old page (under `docs/` or the `README.md`) is gone, the new page is not on the target branch, each of its keys is in the old file and its paragraph is on the old page there, and none of its counts is higher than there.

A file that lists a page count passes only when at least half of the words the new page counts (paragraphs, headings and table rows; a piece repeated on the page counts as often as the old page held it) were on the old page, the old page had a page limit and the count is no higher than the old page's words, so a new page cannot take a deleted page's count.

A page renamed onto the name of another listed page that moves on in the same change is not recognized: rename them in two changes.

A paragraph is listed by a hash of its text after each run of whitespace is collapsed to one space. Rewrapping its lines or changing its spacing keeps its allowance. Changing its words makes it new, so it must then meet the limit, and so does a second copy of a listed paragraph on the same page.

Cutting words from a listed paragraph changes its hash too: remove its old entry, which the gate then reports as no longer needed, and the shortened paragraph must meet the limit.

When a listed entry is no longer needed, the gate asks you to remove it. A listed paragraph or page that got shorter than its listed count must have that count lowered to its current number of words. A page that got shorter but is still over the limit keeps its entry with the lower count.

## GitHub's test merge and the `commits` gate

On a pull request, GitHub checks out a merge of the branch into the base branch, with a subject such as `Merge <sha> into <sha>`, which is not a Conventional Commit. CI names that merge and the pull request's head with `--test-merge=<merge>:<head>`, and the `commits` gate skips it when its second parent is the pull request's head and its first parent is on the base branch, also when the base branch moved after the pull request's last update. Every other commit, merges included, still needs a conforming subject.

## References to other projects in commit messages

GitHub turns a plain `owner/repo#123`, `owner/repo@<sha>` or `github.com/<owner>/<repo>/issues/<number>`, `/pull/<number>` or `/commit/<sha>` address into a link and puts an entry on that project's timeline. The `commits` gate fails a commit of your branch whose subject or body holds one for another repository, and names the commit, the line and the reference: the repository and the number or hash only, never the rest of an address.

A reference that follows an address without white space between them (after a link's closing parenthesis, in the next table cell, or inside a query string, also one with backticks in it) is reported without its text, as `a reference right after an address`, since it may be part of a query string: put the address in backticks.

A reference after a `?`, `=` or `&` in its run, such as in `[docs](/help?token=...)`, is reported without its text too. References to this repository stay as they are.

A subject finding names the commit and the rule it breaks, not the subject text. A line the gate cannot read for references also fails, without its text: shorten or simplify it.

To fix it before you push, write the reference in backticks (`` `symfony/symfony#68358` ``, also across a line break within one paragraph), in a fenced block, quoted or in a list item too, or in an HTML comment, none of which GitHub links. A comment that opens a line may span blank lines.

Then reword that commit (`git commit --amend`, or an interactive rebase for an older one); a new commit on top does not help, since the gate reads every commit of the branch.

An escaped backtick (`` \` ``) or a backtick without its closing run does not count, nor does an indented code block, a pair of backticks inside an HTML block such as `<div>` (up to its next blank line) or one in another cell or row of a table (a `|` outside a table splits nothing), and a backtick inside an autolink such as `<https://example.com/>` or inline HTML such as `<span title="...">`, `<?...?>` or `<!DOCTYPE ...>` is text that pairs with no other.

Only where a real link absolutely makes sense, add `<!-- upstream-link: <reason> -->` on the same line; reviewers judge the reason. Commits already on the base branch are not checked.

### References to other projects in pull request text

The workflow `.github/workflows/pull-request-text.yml` applies the same rule to a pull request's title and description, and runs again when you edit either. Each finding names `title` or `description`, the line and the repository and number or hash.

Fix it as for a commit: put the reference in backticks, or add `<!-- upstream-link: <reason> -->` on its line where a real link absolutely makes sense. An entry GitHub already put on the other project's timeline stays. Pull requests from forks and from Dependabot are not checked.

### References to other projects in what Intakt posts

Intakt repairs its own text instead of refusing it. In every pull request description, review, comment and issue body it writes to GitHub, a plain reference to another repository's issue, pull request or commit is put in backticks before posting (inside an HTML block, in a `<code>` tag), so GitHub does not link it and the other project gets no entry on its timeline. A Markdown link to one becomes its text followed by the address in backticks.

- **To keep a real link:** put `<!-- upstream-link: <reason> -->` on the same line. That line is posted as it is.
- **Left as it is:** references to the repository the text is written to, such as `#12`, titles, and text people wrote on GitHub, also around the open findings Intakt adds to a description.
- **Not undone:** Intakt does not go back over text posted before; an entry already on the other project's timeline stays even when the reference is edited.

A text Intakt cannot read for references is not posted: the write fails with `The text could not be read for references to other projects, so it is not posted`.

## Running a probe against an install

`php bin/probe tests/Probe/NAME.php` boots the same scratch instance and runs one small PHPUnit test (a name ending in `Test.php`) or PHP script against it, with the network cut, so anything that reaches for the network fails. The script or test finds the instance's address in the environment variable `INTAKT_INSTANCE_URL`. Its output is printed, followed by a line `exit code: N`, and the command exits with that code. A probe still running after 60 seconds is stopped with exit code 124. The instance, its files and anything the probe started are removed afterwards. It needs Linux with `unshare` and `ip`, which cut the network for the run.

The instance and the probe do not inherit your whole environment, so a token you have set in your shell is not visible to them. They get only `PATH`, `HOME`, `LANG`, `LC_ALL`, `LC_CTYPE`, `TZ` and `TMPDIR` (when you set them), the application variables `bin/instance` sets itself (`APP_*` and `DATABASE_URL`) and `INTAKT_INSTANCE_URL`; the server also gets `FRANKENPHP_ADMIN_URL`, never your value: in worker mode its own admin address, with the built-in server `http://admin-api.invalid`, which the board refuses to contact, so the board never asks an admin API on `localhost:2019`; in worker mode also `INTAKT_INSTANCE_ADMIN_URL` (FrankenPHP's admin API) for the probe, and `XDG_DATA_HOME` and `XDG_CONFIG_HOME` (inside the scratch folder) for FrankenPHP. `PWD` is also present: the `sh -c` wrapper in `bin/instance` sets it, it is not taken from your environment. `APP_ENV` and `APP_SECRET` keep your value when it is set and not empty or `0`.

A caller that already runs `bin/probe` without network access and in its own process namespace (as the build loop's sandbox does) sets the environment variable `PROBE_ISOLATED=1`. `bin/probe` then starts the instance directly and needs neither `unshare` nor `ip`, but first checks that the run really is offline: when `/proc/net/dev` cannot be read or lists something unexpected, when it shows a network interface other than `lo`, or when `lo` is down, it prints the reason and exits with code 2 before anything starts. The caller is responsible for ending whatever the probe leaves running. Any other value, or no value, keeps the `unshare` way.

## Configuring providers and API keys

Intakt knows five providers: `anthropic`, `openai`, `openai_compatible` (any endpoint that speaks the OpenAI API), `claude_code` (a reviewer, the Code reviewers' verdict step or a build on a Claude subscription, see below) and `codex` (a Codex subscription, which uses a login file instead of a variable, see [A Codex subscription login](#a-codex-subscription-login); the image does not ship `codex`, and a tier on it with a caller in Intakt's own process stops the start, see [Capability tiers per project](#capability-tiers-per-project)).

Each of the first four reads its key from Symfony secrets (`php bin/console secrets:set ANTHROPIC_API_KEY`) or from the environment (`.env.local` or the real environment), never from a plain committed file; a non-empty environment value wins over the secret:

| Provider | Variables it needs |
|---|---|
| `anthropic` | `ANTHROPIC_API_KEY` |
| `openai` | `OPENAI_API_KEY` |
| `openai_compatible` | `OPENAI_COMPATIBLE_BASE_URL` and `OPENAI_COMPATIBLE_API_KEY` (for Hugging Face, see [Running the demo on a Hugging Face token](#running-the-demo-on-a-hugging-face-token)) |
| `claude_code` | `CLAUDE_CODE_OAUTH_TOKEN` |

A provider whose variables are not all set (empty counts as not set, and so does a secret Intakt cannot decrypt when the container is built), neither in the environment nor in the secrets, is switched off, and Intakt still starts. A provider with several accounts (see below) stays on as long as one of its accounts is fully set. `php bin/console intakt:ai:tiers` and `php bin/console intakt:vendor:probe` print a line on standard error for every switched-off provider, and the demo's first start prints them once in its log, not again on a restart with the same volume (when printing them fails, the start goes on with a one-line note and the next start tries again; other commands print none), for example `Provider "openai" is disabled: set OPENAI_API_KEY to enable it.` The same text is in the container parameter `intakt.ai.disabled_providers`. `php bin/console debug:config ai` lists the providers that are on, except `claude_code`, which is not part of the AI Bundle's configuration: `php bin/console debug:container intakt.ai.platform.claude_code` finds that service only when it is on. Whether a key is set is decided when the container is built, so after you add or remove a key, run `php bin/console cache:clear`. Without an enabled OpenAI account, project memory has no embedding model: reviews go on without memory, and the log says so once per start at `info` level, without a stack trace (the default log level, `warning`, hides it; `INTAKT_LOG_LEVEL=info` shows it). Resolved findings are then not remembered either: each review round that resolves findings logs the same `info` line once, and nothing is retried or kept as a failed message.

The same holds for a finding the Code reviewers' verdict step or an escalation review rejected: without an enabled OpenAI account it is not kept as settled, and each one logs that `info` line once.

### More than one account of a provider

A provider can have several accounts, for example a personal and a team API key. List them under `accounts:` in `config/intakt.yaml`, in your order of preference (see `config/intakt.example.yaml`):

```yaml
accounts:
    anthropic: [default, team]
```

Before each model call Intakt ranks the provider's accounts by measured room. A build job ranks your `claude_code` accounts the same way before it starts. An account that a reading from the last 30 minutes shows at its five-hour or weekly ceiling (or that is cooling down) is left out.

The others rank by the window that resets soonest. An account whose last reading is older than 30 minutes or missing (even one that showed a ceiling) comes after every account with a recent reading, and a paid account (an API key) after every subscription account; your order breaks a tie.

When every account is left out, no call is sent and the reviewer waits until the first account can start again (at most one day). For each account that is the reset of its ceiling or the end of its cooldown; when both apply, it is the first moment at or after the cooldown's end at which the ceiling lets the call start, and for an account at both its five-hour and weekly ceilings the later of the two resets.

A build does not wait: with every account left out, no build job starts and the build ends as failed at its build job step.

A five-hour window below its configured ceiling and held only by the weekly pace is free at the first second its start would be admitted: a reset of its own or of another account's week, the expiry of another account's override of its weekly ceiling (which changes the pool's pace), a reading leaving its 30 minutes, or the moment the rising pace lifts its ceiling above its use. The wait is the earliest of these moments across the accounts.

A reviewer tier with substitutes moves to its first substitute with room instead of waiting for the account, once the round's other reviewers have answered or need a substitute too (see [Substitutes](#substitutes)). A call refused after it started still moves on to the next ranked account.

With an [override](#overriding-a-ceiling) of yours in force, its ceiling takes the configured one's place in this ranking, and the expiry of an override that lowered a ceiling is also a moment the account can start again.

**The recorded pick.** Each model call writes its pick to the ledger as an `account_picked` event about each provider it reaches: the account the work starts on (`picked`, `null` when no account could start) and each account left out (`left_out`), with its cause (`short-window-ceiling`, `weekly-ceiling` or `cooling-down`) and when it ends (`resets_at`).

`resets_at` is the first moment the account can start again: a window's reset or the expiry of an override that lowered its ceiling. For a window at its ceiling whose reading names no reset, its reset is the reading's time plus the window's length. It is `null` only when no reading gives an end.

A build start writes one such row, also when every account is left out and no job starts. A build that [reaches a limit](#a-build-at-a-limit) writes another for each account it tries next, with the limited one in `left_out` and its reset. When Intakt could not save that account's pause, or the pause is already over, the row does not name it, unless it is at a ceiling; with no other account there is then no row.

A review that makes several model calls writes several rows. A call refused because every account of the provider is left out is recorded too, also when the reviewer then moves to a substitute, whose provider then gets a row of its own. A provider whose every key is rejected, or that is switched off, writes no row. `php bin/console intakt:ledger:events` lists these events.

The account `default` reads the variables in the table above. Any other account reads the same variables with its name in capitals appended: `team` reads `ANTHROPIC_API_KEY_TEAM` (for `openai_compatible`, `OPENAI_COMPATIBLE_BASE_URL_TEAM` and `OPENAI_COMPATIBLE_API_KEY_TEAM`; for `claude_code`, `CLAUDE_CODE_OAUTH_TOKEN_TEAM`, with its own folder `var/claude-code-team/`). A name starts with a lowercase letter and holds only lowercase letters, digits and underscores, and is listed once; anything else stops Intakt from starting. A provider you do not list has its `default` account only. An account whose variables are not all set is switched off with a line such as `Account "team" of provider "anthropic" is disabled: set ANTHROPIC_API_KEY_TEAM to enable it.`; the provider is switched off only when none of its accounts is set.

Planned, not built yet: overage. Your answer at setup is your intent. Where the vendor reports overage state with its usage, Intakt uses the vendor's latest reading, and only that decides whether the account ranks as paid usage. If the vendor rejects overage (for example `org_level_disabled`), the account's card shows `overage on in setup, off at the vendor: <reason>`. A credit or billing error on overage marks only the overage out; the subscription part stays in use.

Intakt can tell the kind of a key from its form: `sk-ant-` is an Anthropic key, any other `sk-` an OpenAI key and `hf_` a Hugging Face token; any other form, including an Anthropic key cut off too short, is refused without echoing it, and a key that is shown as configured shows at most its last four characters. Intakt can also check a key with one small call to its provider (a one-word question with an answer of at most a few words: one token, or 16 for OpenAI, the least it accepts): a key the provider turns down is refused, and a key whose provider could not be reached is not kept as checked. The call and its refusals never print the key. Typing a key in the browser and keeping it are planned and not built yet: keep using the variables above.

When a provider limits a call (a rate limit or quota) or fails it with a temporary error, the account that made the call **cools down** until the reset time the provider sent, at most one day and at least one second (a reset of zero or already past waits one second). When the provider sent none, the account cools down for one minute.

A rate limit from the router provider a model names (`owner/model:provider`) pauses only that router provider on the account, not the account (unless that pause cannot be saved), also when it arrives while the answer or a stream is read, and the ledger records no event for it (see [Running the demo on a Hugging Face token](#running-the-demo-on-a-hugging-face-token)).

The one exception is a subscription account (`claude_code` or `codex`) whose plan limit came without a reset time, as with a Codex plan whose usage limit is reached. It cools down, at most one day:

1. until the latest reset of a usage window Intakt last measured as used up (100 percent or more) for that account;
2. without such a reset still ahead, and in a review job only, until the date the tool's own message names;
3. without a date Intakt can read that is still ahead, for one minute.

The tools can name a time without its day. Intakt then takes the day from when the review job started, so a time written just before midnight never pauses the account for the next day. When a time Claude Code names passed while the job ran, it can also mean tomorrow. Intakt then pauses the account for ten minutes and tries again.

Claude Code's 5-hour limit is the exception to both: it always resets within five hours, so Intakt looks for the time in the five hours ahead only.

Today nothing outside the demo's replay records the readings of step 1. So on a real install the message's date decides in a review job, and a call in Intakt's own process cools the account down for one minute. Every reviewer on that account waits out the same cooldown, also in other workers on this computer.

A limit that arrives before the first chunk of the answer sends the same call at once to the next ranked free account of the same provider, never to another provider, without waiting for the first account's reset: it stays the same reviewer, so no catch-up review is owed, and the ledger gets an `account_handed_off` event that names the account left, the cause `limit` and the account that answered.

Only when no account of the provider can serve the model right now (each one either cooling down from its own limit or with the router provider the model names paused on it) does the reviewer wait, until the first account is free again; this holds for a temporary error too, so such a reviewer is not marked failed.

A temporary error or a limit that arrives after a reviewer's streamed answer has started (its first text, thinking or tool call, not only the token counts a provider sends first) is different: the answer cannot be resumed and the account is cooling down, so the reviewer is not asked again and ends `blocked` with the finding `incomplete-stream` and the reason `The provider failed after the answer had started streaming.`, and the tokens the call spent are counted once.

Every `incomplete-stream` finding carries evidence for finding out why: the provider and model of the call, what cut it (`platform` when the provider's stream ended early, `provider-failure-mid-stream` for such an error, `unfinished-answer` when the stream ended normally without a whole verdict), how many pieces the stream had sent and the last five of them (the first 80 characters of each piece of text).

That failed answer still cools its account down, like any other account error: a limit, a rejected key or a temporary error that arrives while the answer is being read, before or after it has started, keeps the next review off that account (a rejected key cools it for a minute and counts as a rejection).

A failed account is logged (`Account claude_code.default failed.`) with its name and the kind of error, never with the provider's error text, which can repeat a key. Only a limit, a rejected key or login, or a temporary error of the provider counts as an account error.

An answer Intakt could not read (for example a reviewer's answer without one readable verdict) is not one: the account answered, so it is not logged as failed, does not cool down and takes the next call. Any other failure that stops a call from being sent is logged as `Account claude_code.default could not send the call.`, with the same redaction, and does not cool the account down.

Each cooldown is recorded in the ledger as an `account_cooled_down` event with the account (`anthropic.team`) and its end, and each usage row names the account the call ran on.

A rejected key or login is an account error only you can fix, so it is also reported to you once, as an `account_error_reported` event in the ledger with the account and the moment: the same error is not reported again while it lasts, however often the account is tried after its cooldown.

Once the account answers a call sent after that report, its next error is reported again; an answer to a call sent before the report does not count, and neither does one given inside a build or review job. Cooldowns and these reports are kept in Symfony's cache, so `php bin/console cache:clear` ends them (an account error that lasts is then reported once more).

A key the provider rejects (revoked or wrong) puts its account into cooldown for a minute like a limit, so the call moves on to the next account of the provider; the reviewer ends `failed` when every account of the provider rejected its key (now or in a cooldown still running, also for a review that starts during that cooldown, without sending a call), and waits when another account is only cooling down from a limit.

<a id="substitutes"></a>**Substitutes.** A tier can list `substitutes` (a provider and a model each, see the commented line in `config/intakt.example.yaml`). Only when the tier's provider cannot answer (every account is cooling down or has paused the router provider the model names, every key was rejected, or the provider is disabled because its settings are not set) does a review go to the first substitute that can, in the order you listed.

For Codex, only accounts with a login file Intakt can read count. When every one of those is cooling down, the substitute reviews, even if you listed another account without a login. When no account has a login, the provider counts as disabled. Intakt looks at the files at each choice, so a login you copy in counts at the next one.

A substitute is asked only after the round's other reviewers have answered or need a substitute too. When one of them already asked for changes that send the head back whatever a substitute would answer, none is asked: the reviewer ends `blocked` with `its own model could not be served, and no substitute was asked because another reviewer already asked for changes`, and owes no catch-up review.

A request for changes that may still come to nothing does not skip the substitute: one with only P3s, claims that something is missing, or findings that quote only code outside the change ([Sorting findings](#sorting-findings-in-the-code-reviewers-verdict-step)), or one the round's other votes may still outweigh.

A substitute on the tier's own provider is a fallback for its model only when it is the same model on another router provider (`moonshotai/Kimi-K3.1-Pro:together` after `moonshotai/Kimi-K3.1-Pro:deepinfra`): it reviews as soon as the first router provider is paused, before any other provider (also one listed earlier), owes no catch-up review and is not recorded as a substitute.

When such a fallback answered, the reviewer's `verdict_received` event in the ledger names it: `fallback_model` is the model that answered (`moonshotai/Kimi-K3.1-Pro:together`) and `fallback_for` the configured model it stood in for (`moonshotai/Kimi-K3.1-Pro:deepinfra`). A verdict from the configured model, a substitute, the same model without a router provider or with a routing policy, and a review that ended blocked because no answer arrived, has neither key.

On `openai_compatible`, a name of the shape `owner/model:tag` is read as a pinned router provider, so two that differ only after the colon (`team/llama3:8b`, `team/llama3:70b`) count as one model; a name without an owner (`llama3:8b`) is not affected.

The same model without a router provider (`moonshotai/Kimi-K3.1-Pro`) or with a routing policy (`moonshotai/Kimi-K3.1-Pro:fastest`) keeps its place in your list, because the router may send it to the paused router provider; when it answers, it owes no catch-up review either. Another model on the own provider is a substitute like the others, and substitutes are tried in the order you listed them except for that rule.

When every router provider of the model is paused, the stop names the shortest wait. On any other provider only the first model you list counts: a second one on a provider listed before is skipped. A tier without `substitutes` never leaves its provider: its reviewers wait as described above, and a tier on a disabled provider is refused.

When the provider and every substitute are out, the review stops with a reason that names each provider and why it is out (disabled, keys rejected, or the wait in seconds). A call that failed (a refused request) never goes to a substitute. A review that went to a substitute stays on it to the end, counts against that provider's limit on parallel calls, and its approval counts only when that provider can read the project's checkout.

A reviewer whose provider is not listed under `accounts:` (so it has its default account only) ends `failed` when that key is rejected and the tier has no substitutes. Because a substitute reviewed (another provider, or another model on the own provider), the ledger gets a `catch_up_owed` event with the reviewer's role, tier, the substitute's provider and the model that answered, and the reviewer's row keeps the substitute.

The dashboard then names the reviewer by the substitute's model when the event names one, also in a row an open review page already shows, so the model and the substitute name the same provider (an event without a model leaves the model the reviewer started on). A move to another account of the same provider owes nothing.

The substitute's verdict counts in the round's decision in the reviewer's place: its approval can complete the panel, and its request for changes counts against the head. An owed catch-up review does not hold the head back, so an approved head can be handed to landing at once.

When Intakt [lands such a head](#landing-approved-heads), the ledger gets one `catch_up_due` event for each reviewer a substitute replaced in the head's newest decided round. It names the reviewer, the reviewed head, main before and after the landing, and whether the change touches one of the project's `sensitive_paths`. When Intakt cannot tell, it says yes.

A head that is still open makes no catch-up due, and neither does one its own reviewer reviewed again before it landed.

Intakt then runs the due catch-up reviews by itself. Every minute it looks for one whose reviewer's own model has a free account. Changes to sensitive paths go first, then the oldest landing. It runs one at a time on the whole install, and none while a pull request waits for a reviewer on the same model.

The reviewer gets the task and the change as it merged, not the substitute's review. The ledger gets one `catch_up_ended` event for each run, at most three for one catch-up. It holds the decision, the findings and the follow-ups, or the reason there is no verdict. The merge stands whatever it says.

The dashboard's **Reviews** page (`/reviews`) lists them under **Catch-up reviews**. Those still to run come first, in the order they run, then the others with the newest merge first. Each row names the project, the merged pull request and the reviewer, when it merged, its state and how often it was tried.

The states are:

- waiting to run
- failed, waiting for its retry
- failed, waiting for the Maintainer
- failed, one more run asked for
- failed, given up
- approved
- changes asked, task not filed yet
- changes asked, task filed (with its number)
- closed, its result cannot be read

A row also gives the reason of a failed try, or why a task was not filed, and an approval's follow-ups, which have no issue. A run in progress still shows the state before it.

When the review asks for changes, or approves but still lists a P1, Intakt files one task in the repository the change landed in. It names the merged pull request and holds the whole review, marked as outside text. It has no label, so nothing is built from it until a person with write access adds one. The ledger gets a `catch_up_task_settled` event with the issue's number.

When GitHub cannot take the task, or the project's `github` key names another repository by then, the worker's log gives the reason and Intakt tries again every minute for the first hour after the review, then once an hour. The review does not run again for it. Restart the workers after you change the key back.

Each failed try after the first hour is a `catch_up_task_unfiled` event with the reason. With Home Assistant set up, the first one also sends you one [notice on your phone](#notices-on-your-phone) that names the merged pull request and the reason, for example a missing permission. Once you fixed it, Intakt files the task within about an hour and sends no second notice.

If GitHub never said whether it stored the task and Intakt finds none, it files no second one. You get the same notice after an hour, and the warning in the log repeats once an hour. Look for the task in the repository then; the findings are in the `catch_up_ended` event.

Intakt removes credentials it recognizes and then scans the text for secrets. A very long review is shortened to fit one issue, and the scan reads the parts left out too. When the scan still finds a secret, nothing is filed. The `catch_up_task_settled` event then holds the `refusal` instead of a number, and the run counts as failed.

An approval closes the catch-up, and its follow-ups stay in the `catch_up_ended` event. A failed run, one that ends `blocked`, without a verdict or with such a refusal, is tried once more, on another account of the same provider; that event's `account` names the one it used. The retry waits until such an account is free, so with a single account it waits until you add another.

While no Codex account has a login file Intakt can read, a catch-up review on Codex waits too. It starts once you copy a login in, and the wait uses up no try.

A run that failed before it asked any account, for example because its review job never started, names no `account`. Neither does one whose container engine failed while the job ran. Its retry may use any account, also your only one.

The retry also waits while the reviewer's tier is mapped to another provider than the one that failed, until you map it back. After a second failure Intakt starts no further try by itself: the catch-up waits for the Maintainer, who can [ask for one more run](#running-a-failed-catch-up-review-again).

After three failed runs the catch-up is given up. With Home Assistant set up, you get one [notice on your phone](#notices-on-your-phone) that names the merged pull request. The merge stands.

A catch-up review keeps one queue worker busy while it runs, and uses the reviewer's accounts like any review. On an install from a clone, keep `php bin/console messenger:consume scheduler_catch_up` and `php bin/console messenger:consume async` running; the container image does it for you.

When every provider of the tier is out, the substitutes too, the reviewer ends `blocked` with the reason (`Every provider of the tier is out: anthropic disabled, openai keys rejected, openai_compatible for 60 s.`: a wait in seconds, or why no wait helps), shown in the `reviewer_blocked` event, and the round completes without waiting.

**Output limit.** Each tier has a `max_output` (a whole number of at least 1, the most tokens one answer may have), so a long verdict is not cut off by a model's or a provider's own default. When you leave it out, `strong` gets 16000, `standard` 8000 and `light` 4000; a substitute of a tier uses the tier's limit.

Intakt sends it with every call of a reviewer or the Code reviewers' verdict step on that tier, to Anthropic, OpenAI and OpenAI-compatible providers. The Claude Code and Codex subscription logins take no such limit, so none is sent there.

When a provider stops a reviewer's answer at the limit, Intakt runs that reviewer once more with twice the limit (twice the default above when the tier sets none). When the answer is stopped again, the reviewer ends `failed`, and its `reviewer_failed` event names `MaxOutputTokensException`. Each of the two calls has its own usage row. The verdict step is not run again.

**Listing the team.** `php bin/console intakt:team` prints each account once, one line each: its key (`provider.account`), its state (`ready`, `cooling-down`, `rejected` or `no-key`) and the roles it serves, or `no role`.

An account serves **Developer** when a project's build routing can pick its provider: for the default tier, for the strong tier that a sensitive path, a confirmed escalation or a setback routes to, and for each tier a `model:` label can name. A tier the project maps no model to adds no role, and the project's other tiers keep theirs.

It serves **Reviewer: <role>** for each reviewer of a project's panel (with every rule's reviewers counted) on its provider. Every account of a provider serves that provider's roles.

A Developer provider other than `claude_code` or `codex` is marked `(the build runtime cannot run it)`, because a build runs on the CLI of one of these two. A project with no routing or panel adds no role. The account lines show no reset time and no ceiling; the dashboard's `/team` page shows the same accounts.

After them, for each provider with a listed account and a recorded pick, one line shows the newest pick, with times in UTC: `Last pick for claude_code at 2026-11-28 07:09 UTC: picked claude_code.team; left out: claude_code.default (weekly-ceiling until 2026-11-30 07:09 UTC)`, or `left out: none`. When no account could start, it reads `no account could start, earliest reset <time>` instead of `picked <account>`, with `unknown` when no left-out account names its end.

After a build reached a limit, this line lists the limited account as `cooling-down`, or at its ceiling when that ends later, so its reset counts for the earliest one. When a build moved to the other company, the line stands under the provider it moved to. The limited account can be missing here only when Intakt could not save its pause, or the pause was already over.

After the picks, for each provider with a listed account and a recorded hand-off, one line shows the newest call or build that moved off one of its accounts: `Last hand-off from claude_code at 2026-11-28 07:12 UTC: claude_code.default (limit) to claude_code.team`, with the cause `limit`, `key-rejected` or `temporary-failure`.

The ledger keeps each hand-off as an `account_handed_off` event. Today a model call that moves off its picked account because of a limit records one, and so does a [build](#a-build-at-a-limit), so the cause shown is `limit`. It prints the providers its routing or panel picks, and nothing from a provider key.

### A reviewer on a Claude subscription

Map a tier to `provider: claude_code` and a Claude Code model name (`opus`, `sonnet` or `haiku`) to run that reviewer through the `claude` command-line tool, which must be installed where Intakt runs. Create the login token with `claude setup-token` and store it as `CLAUDE_CODE_OAUTH_TOKEN`. The tool gets only that token, your `PATH` and its own folder `var/claude-code/` (where it runs and keeps its state); every other variable of Intakt's environment reaches it empty, so neither an API key nor any other secret does, and the subscription is used. It is given none of its own tools, only the read-only reading tools of the review's own server (file, directory and search), reached with a credential made for that one review; it can read the files of the head under review through those tools, and nothing of the checkout or of Intakt's files otherwise. Its `approve` counts like any other reviewer's when the tool's own report of that call shows the review's server connected and at least one read through it (one of its reading tools, on that server) that the server answered without an error. A call whose report does not show that server connected, or that read nothing through it (no tool call, only calls the server refused or never answered, or calls to another server) or that was started without the server (a review without a round) counts as not having read the change: when it answers `approve`, or `changes` with only P3 findings (which can count as approval, see [Reviewing a branch](#reviewing-a-branch)), its verdict becomes `blocked` with the reason that it approved a change it could not read. When no credential can be made for the server (an empty `APP_SECRET`), the tool is not started and the reviewer is `blocked` for want of tools. Any other `changes` verdict from it stays `changes`. Intakt gives the tool the verdict's JSON schema, so the tool holds its answer to it, and reads the answer the tool returns held to that schema as the verdict (one that is not a verdict is refused like any unreadable answer, below). When the tool returns no such answer, Intakt reads its text instead: a few sentences and then one fenced `json` block holding the verdict; Intakt reads that block as the verdict when it is the only `json` fence opening anywhere in the answer (three or more backticks or tildes, then `json`; one that is indented, quoted, in a list or only mentioned in the prose counts too), it opens at the start of a line with exactly three backticks and `json`, it closes on a line of exactly three backticks, and it does not sit inside another fenced block. A block stays open until a fence line with the same prefix closes it (up to three spaces of indentation count as none): a quoted, listed or deeper indented fence line inside a block is content and closes nothing. A closed block of another language beside it, such as `php`, is fine. A bare JSON answer works too. An ambiguous answer is refused rather than guessed: one with no `json` block, with two or more openings, with the one block in another form or nested in another block, or with a block that is not a verdict is refused, asked for once more, and when the second answer cannot be read either, the reviewer fails because its answer could not be read as a verdict. Intakt reads the environment again for every call, so a variable added while Intakt runs also reaches the tool empty. Its usage is recorded in the ledger like any other call. If its output ends before the final result (the tool stopped, was killed or ran past its 300-second limit), the reviewer's verdict is `blocked` with that reason, and its usage is recorded once as unsettled.

The same holds for a `changes` whose findings are each a P3 or a claim that a name, file or test is missing, since a refuted claim can let it count as approval too.

The Code reviewers' verdict step can run on the subscription too: map the `light` tier to `provider: claude_code` (for example `model: haiku`). Its call goes through the same tool with the same limits: no tools of its own, and no review server, since the verdict step reads no files.

Intakt gives the tool the JSON schema of the verdict step's marks and reads the marks from the answer the tool returns held to it. When the tool returns no answer held to the schema, the text of its answer is read instead: marks given there as plain JSON text are read and checked the same way.

An answer that holds no such marks, or that does not mark each finding exactly once, is not used. Every P1 and P2 finding then stays on the act list and no P3 finding is added, as for any verdict step whose answer cannot be read. Its usage is recorded in the ledger like any other call.

Which plans may be used this way is the vendor's decision, not Intakt's. Anthropic's [Claude Code legal and compliance page](https://code.claude.com/docs/en/legal-and-compliance) says that Free, Pro and Max plans fall under the Consumer Terms of Service and that Team and Enterprise plans fall under the Commercial Terms of Service, that the subscription login is meant for ordinary use of Claude Code by the plan's own purchaser, and that routing requests through Free, Pro or Max credentials on behalf of other users is not permitted. Use your own plan for your own reviews, read those terms for your case, and use an API key (`anthropic`) when in doubt. Intakt does not check your plan.

To decrypt the secrets, Intakt reads `SYMFONY_DECRYPTION_SECRET` the way Symfony does: a base64 value, in the standard or the URL-safe alphabet (`-` and `_`). When it is not set, or decodes to nothing, the vault's own private key file in `config/secrets/<environment>/` is used. A secret that cannot be decrypted (a wrong key, or no key at all) counts as not set, so its provider is switched off and named on standard error as above. A key kept from the browser stands in for such a secret only when decrypting it fails quietly, not when the decryption key is of the wrong length or there is no key at all (see the kept key below, under the review bench). When the vault fails while Intakt builds its configuration (for example a decryption key of the wrong length), standard error shows `Another env loader failed, so its variable counts as set and the kept key does not stand in for it.`: the vault's variables count as set, so a kept key does not replace them. Repair the vault or its decryption key, then restart the app or clear its cache.

### A Codex subscription login

Codex has no long-lived token, so Intakt keeps each account's login file itself. Log in with the `codex` command-line tool, then copy its `auth.json` (in `~/.codex/`, or in `CODEX_HOME` when you set it) to `var/codex/logins/<account>/auth.json`, for example `var/codex/logins/default/auth.json`; the account name follows the same rule as above. Keep that file readable by Intakt's user only (`chmod 600`). Pin the model and the reasoning effort every call uses in `config/intakt.yaml`, both required once the section is there:

```yaml
codex: { model: gpt-6.3-astra, effort: high }
```

The effort is one of `minimal`, `low`, `medium`, `high` and `xhigh`; anything else stops Intakt from starting. Before each call Intakt refreshes the login when it was last refreshed seven days ago or more (the `codex` tool would do so itself after eight), writes the new login back to the same file, and then gives the call a read-only copy in the account's own folder `var/codex/homes/<account>/`, which is also the tool's home and working folder. Whatever the call writes there never reaches the kept login, and the next call gets a fresh copy. Like the Claude tool, it gets your `PATH`, its home folder (as `HOME` and `CODEX_HOME`) and, in a review with a round, the review server's credential (`INTAKT_REVIEW_SERVER_BEARER`); every other variable of Intakt's environment reaches it empty. A login that cannot be read or refreshed stops the call with a message saying so.

The service can expire a login well before those seven days. In a review job, a `codex` reviewer whose access token the service calls expired (`token_expired`), or whose own refresh the job's network refused (`job_egress_refused` for `CONNECT` to the refresh host on port 443), gets the login refreshed at once, whatever its age, and runs once more; a second expiry counts as a lost login. The job's network still never reaches the refresh host: only Intakt refreshes.

Every call runs the tool with its shell, web search, browsers, computer use, apps, plugins, other agents, image tools and hooks switched off, in its read-only sandbox, without a saved session and without reading a settings or rules file from its folder. These limits are fixed: neither a project nor a reviewer can lift them. The tool refuses a feature name it does not know, so a `codex` release that renames one makes every call fail with that message instead of leaving the feature on.

A review round's reviewer is the one exception to the saved session: it saves one, so it can go on in the same conversation after a network outage.

`php bin/console intakt:codex:probe <account>` (the account defaults to `default`) makes one such call and prints the account, the pinned model and effort, and the answer; it needs the `codex` tool where Intakt runs.

### A reviewer on a Codex subscription

Once the `codex` section is there, map a tier to `provider: codex` and the model you pinned to run that reviewer through the `codex` tool; a tier or substitute on `codex` that names another model, or one without the `codex` section, stops Intakt from starting, because every Codex call runs on the pinned model.

List the accounts under `accounts:` as for the other providers (`codex: [default, team]`); each needs its login file. Without the `codex` section Codex is simply left out, with no "disabled" line.

An account without a login file Intakt can read is skipped as long as another one has it, and it never keeps a [substitute](#substitutes) out. When no account has one, a tier with substitutes goes to a substitute, and a call of a tier without them fails; only a [catch-up review](#substitutes) waits for a login. For a call in Intakt's own process, the log then names each missing file.

Like the reviewer on a Claude subscription, it reads the change through the review's own server: for that call only, the tool is started with that server as its one MCP server (its own settings, which could name others, are still not read), allowed just its read-only reading tools (file, directory and search) and given a credential made for that one review, which reaches it in its environment, never on its command line.

The tool is told to read the files it needs through those tools before it gives a verdict; it reads nothing of the checkout or of Intakt's files otherwise. When the server cannot be started, the call fails instead of going on without it.

Its `approve` counts like any other reviewer's when the tool's own report of that call shows at least one completed read through the review's server (one of its reading tools, on that server).

A call that read nothing through it (no tool call, only failed ones or ones the server refused, or calls to another server) or that was started without the server (a review without a round) counts as not having read the change.

When it answers `approve`, or `changes` with only P3 findings (which can count as approval, see [Reviewing a branch](#reviewing-a-branch)), its verdict becomes `blocked` with the reason that it approved a change it could not read. Any other `changes` stays `changes`.

The same holds for a `changes` whose findings are each a P3 or a claim that a name, file or test is missing, since a refuted claim can let it count as approval too.

When no credential can be made for the server (an empty `APP_SECRET`), the tool is not started and the reviewer is `blocked` for want of tools.

Its answer is read as for the Claude subscription: bare JSON, or prose around exactly one fenced `json` block.

Its answer must be a complete run of the tool: an answer that is not a valid verdict, including text that only says a limit was reached, is asked for once more and then fails the reviewer ("the reviewer's answer could not be read as a verdict"), never counts as a limit, and the account is not paused. A run that ends before the tool reported the turn complete is `blocked` (`incomplete-stream`).

When the tool itself reports that the plan's usage limit is reached, the account is paused like any limited account, and the review waits or moves to another account. In Intakt's own process that pause is one minute, because the date in the tool's message is read only in a review job (below).

When it reports that the plan does not include the model or that the login is lost (it could not be refreshed, or the service refused it), the account is taken out like one whose key was rejected; so is a login whose refresh the sign-in service refuses as unauthorized, before the tool runs.

None of these is a failed review or `changes`, and only these reports of the tool count, never the reviewer's own text. Each of these account errors is reported to you once, as described for a rejected key under [Cooldowns, pauses and outage notices](#cooldowns-pauses-and-outage-notices); a usage limit is not reported.

Any other run the tool reports as failed fails the reviewer, and so does a run it reports complete without an answer.

The use the tool reports (input, cached input and output tokens) is recorded once per review in the ledger, in a usage row that names the account it ran on (`codex.team`), also when a run without an answer fails the reviewer and when the tool reported the turn complete and then exited with an error. A failed run that never reported its turn complete records no use.

A run cut before the turn completed is not `blocked` when no outside host answers right after: the reviewer then waits for the network instead (see [Background work](#background-work)).

**In a review job**, a spent Codex or Claude Code plan does not fail the reviewer either. The account is paused until the time the tool says the plan resets, at most one day, or for one minute when it names no time Intakt can read that is still ahead. When Claude Code names a time without a day that passed while the job ran, the pause is ten minutes ([Cooldowns, pauses and outage notices](#cooldowns-pauses-and-outage-notices)).

The review starts again in the same round on another free account of the provider or the tier's substitute, which owes a catch-up review. With neither, the reviewer waits until an account is free, and the head gets no `error` status for it.

For Codex, a lost login, a model outside the plan, or a refused login refresh after the job's token expired is handled there like a rejected key: the review goes to a substitute or another free account, waits when another account is only paused, and otherwise ends `failed`. When Intakt cannot store the account's pause, the reviewer ends `failed` with the job's own reason, such as `the reviewer's CLI in the review job failed`.

Any other error of the `claude` tool in a review job, a lost login too, still ends its reviewer `failed`.

### Capability tiers per project

Each project maps three capability tiers (`strong`, `standard`, `light`) to a provider and a model. Copy `config/intakt.example.yaml` to `config/intakt.yaml` (or point `INTAKT_CONFIG` at another file), edit it, and run `php bin/console cache:clear`. Project names are kept exactly as written, dashes included, and a model must be a text value that is valid UTF-8 and not blank (a value made only of whitespace, including Unicode spaces such as a no-break space, counts as blank).

A project can also carry a `watch` section (see `config/intakt.example.yaml`). Its `repository`, `base` and `task` are all required text that is not blank. Its `github`, the project's `owner/name` on GitHub, is required for the watch to read pull requests from GitHub.

The optional `eligibility_label` is the issue label that will let Intakt build a task from an issue, `intakt` when you leave it out, so an issue that carries only the label of another loop is not Intakt's. A blank value, also one made only of Unicode whitespace such as a no-break space, stops Intakt from starting.

The work source that chooses the next task reads the label, and `intakt:queue:show` prints the order it picks in, see [Showing the queue of tasks](#showing-the-queue-of-tasks).

With a `watch` section, Intakt reads its open pull requests every minute (run `php bin/console messenger:consume scheduler_watcher` to keep the schedule going) and starts a review round for the head of a pull request once the review lane picks that head: its CI finished green, or has been pending for 30 minutes. The round reviews exactly that commit, read from the local repository named by `repository`.

When the commit is not there yet, Intakt fetches the pull request's head (`refs/pull/<n>/head`, kept as `refs/intakt/pull/<n>`) from that clone's `origin` remote in the same try, so the clone needs no fetch job outside Intakt.

Intakt fetches only from an `origin` that is an `https` address, a `file://` URL or an absolute local path. Any other `origin`, such as SSH (`git@github.com:...`) or a relative path, is never fetched, so such a clone still needs a fetch job outside Intakt. The fetch does not read your user git configuration, so for a private repository the clone's own configuration must give git its credentials.

A head still missing after the fetch (the fetch failed, or the commit is no longer on GitHub) is waiting for its head, not failing: the ledger records `head_pending` with the cause `head_not_fetched` and the next try, `intakt:status` lists it under `guard_decisions` as `waiting_for_head`, it gets no failure card and no failure in a row, and it is tried again a minute later.

The board shows it as a quiet banner, "waits for its head", with the time it started waiting. Each try is logged as info, with the fetch error when the fetch failed. Once the head has waited more than 30 minutes since its first wait, each further try is logged as a warning, so a wait that never ends stands out.

A head whose newest state line is `head_pending` for its CI, due, with its stored retry (the `watcher_pending_head` row) gone, is read again on the next tick, also when GitHub's listing is unchanged (304). Its finished CI then queues a round (`round_queued`) or records `head_red`.

Intakt logs a warning, "A head waited for its CI without a pending row, so it is read again.", with `cause` `pending_row_missing`, the change, the head and whether the listing was `unchanged` or `changed`. A head waiting for its commit (`head_not_fetched`) is not restored this way, and neither is a head whose review round already started.

Before each round reads a pull request's diff, Intakt also fetches the watch's `base` branch from `origin` into `refs/remotes/origin/<base>` and diffs the head against that, so the diff holds only the pull request's own commits however far the clone's local base branch has fallen behind. The local branch itself is never moved, so a clone with it checked out or with your own commits on it is safe.

For an SSH `origin`, Intakt diffs against `refs/remotes/origin/<base>` as your own fetch job left it, or against the local base branch when the clone has no such ref. When the base fetch fails, no round starts: the head waits as described above, with no failure counted.

A head whose CI cannot be read or whose start failed backs off alone, without holding back the other pull requests: the log gets an error with the cause, the ledger records `head_failed` (the cause, the failures in a row and the next try), and the head is tried again a minute later, then after twice as long each time, but never more than 30 minutes later.

A head whose CI Intakt could not read because GitHub's hourly allowance is used up (see [Intakt's GitHub App](#intakts-github-app)) is not failing: it is read again at the reset time GitHub named, with no `head_failed` line, no card and no count toward the hand-over.

Only when Intakt cannot save that reset time (a database error) does the head count as failing and back off as described above; when even that back-off cannot be saved, the error is logged, nothing about the head changes, and the next tick tries it again, while the other pull requests go on either way.

After four failures in a row the ledger records `head_handed_over` once (the Maintainer that takes it over is planned); the head is still tried at those waits, so it starts its round once the cause is gone, without a new push. A step held by the [disk floors](#disk-floors) is no failure: the head is read again a minute later and its failures in a row stay as they were.

The latest failure of each head is shown as a card at the top of `/reviews`. Such a failure holds every account (a [failure back-off](#cooldowns-pauses-and-outage-notices)) only when no single pull request causes it: GitHub refuses Intakt's credentials, the disk is full, a second pull request fails with the same error within an hour, or the hand-over itself cannot be recorded. One pull request that keeps failing never starts it.

A head whose CI is still running starts nothing and is read again a minute later. A head whose CI failed or was cancelled starts nothing either, and is recorded once per cause as `head_red` (cause `ci_cancelled` when cancelled; a change between failed and cancelled is a new line). A cancelled head of a `reviewer-for-loop` project, or of a pull request handed to Intakt, also gets a `failure` status `intakt/review` saying so ([A cancelled head](#a-cancelled-head)).

It is still read again every minute while it is the pull request's head, because rerunning a failed workflow can turn the same commit green, and its review then starts once the review lane lets it in, at the next read or a later one.

A head that failed Intakt's start-up check is not read again until the pull request changes, unless it waits for its only retry ([Checking that an install boots](#checking-that-an-install-boots)). A closed pull request is no longer read, and the ledger records `head_forgotten` for it (its queued head, or the head last listed), which also takes a failed head's card off `/reviews`.

A head gets one round, however often it is seen, also when two ticks run at once, except that a head that returns after its round was reported stale (the pull request moved to another head and back) gets a fresh round, because the old verdicts no longer count. The ledger records `round_queued` for each round; when the ledger cannot take that line, the round still starts, the tick reports the failure, and a later tick writes the line once.

When a pull request gets a new head while an earlier round's verdicts exist, the ledger records `verdicts_stale` for that round once, also when a round was still starting as the head moved, unless the change cannot affect them (for example documentation only); when the ledger cannot take that line, a later tick checks the round again and records it.

A Code reviewer of such a round that has not started yet, or whose worker stopped, then makes no model call. It ends as blocked with the reason `a newer push replaced the head under review`, and the round publishes no comment and no status. A call already running goes on. A round whose reviewers had all finished before the push is still judged and published.

The dashboard shows a round that ended this way as **Blocked** with that reason, on the board and on its review page, and no longer as in progress. A reviewer whose call is still running keeps its "Stop this reviewer" button on the Full record. `intakt:status` lists it under `last_outcomes` with `end` `head_replaced`, until a later round of the change ends.

That check also reads the new head from the local repository and fetches it as described above when it is missing: a head with running or failed CI is still recorded as such, and while the fetch cannot bring its commit in, the head waits for it a minute at a time, with no failure counted.

A round the watcher starts gets the pull request's title and description as GitHub shows them at the start, each followed by a blank line, then the `task` text; an empty description, or one of only spaces and line breaks (including non-breaking and other Unicode spaces), leaves the title, a blank line and the `task` text.

The title and description count only when the pull request's author is trusted and its head is a branch of the project's own repository, by the same check that decides whether the head is booted ([above](#checking-that-an-install-boots)); otherwise the round gets the `task` text alone.

So a pull request a GitHub App opened and pushed to keeps them when a person with write access or another App pushes a later head.

Intakt asks GitHub for a person's write access on each check, so the title and description are left out at a head pushed by a person who has no write access, or has lost it since.

An App's push keeps counting: when an App loses its write access, the heads it already pushed stay trusted, and so do later heads that a person with write access or another App pushes to a branch the author App pushed to before. The App itself can push no new head then.

A head from a fork supplies neither title nor description, for people and Apps alike, even when its author has write access.

A round that left them out for want of this trust shows this sentence on its board card, while it is the latest round, and on its pass in the Full record: `The pull request title and description were left out, because the author or the account that pushed the head is not trusted, or the check could not answer.`

The `task` text is not changed by it. A next round that reuses that task (started from the dashboard, or a re-review) shows the sentence too. Rounds started before Intakt recorded the reason show none.

When the description would make the task longer than 100000 bytes, the `task` text moves up so the reviewers still get it whole, as long as the title and the `task` text together fit within 100000 bytes (a title long enough to push the `task` text past that limit gets it cut like any long task): they get the title, the beginning of the description, the `task` text and a note from Intakt saying how much was left out.

Like any cut task, such a review cannot end in an approval: an approving reviewer is overruled and the review is marked `blocked`.

To get an approval, shorten the description: the next watcher pass withdraws the existing round's review and reviews the head again with the shorter text (see below). When the title, a blank line and the `task` text already exceed 100000 bytes together, shortening the description cannot help: shorten the title or the `task` text instead.

Reviewers read it all as untrusted text, like any task. When the title and description cannot be read, no round starts and the head is tried again later.

An edited title or description counts as a new task, so the verdicts of the earlier round no longer count, once the pull request gets a new head and also on the same head. On the same head, the section Intakt writes itself is no such edit (see below).

On the same head, the next watcher pass withdraws the round's review (`Intakt withdrew its review: the pull request text changed after this head was reviewed, so the head is reviewed again.`), and the head is reviewed again with the new text. An edit from one empty or whitespace-only description to another is the exception: such a description is left out of the task either way, so the task stays the same.

The "Open P2 findings" section that Intakt itself writes into the description ([reviewer-for-loop mode](#reviewer-for-loop-mode)) does not cause a new review of the same head: the approval stays. This holds while the description is exactly as Intakt left it. If you edit the title, the text around the section or the text between its markers, the approval is withdrawn as above. Taking the whole section out again, so that the text is the one the reviewers read, withdraws nothing.

The same holds for a section that an earlier review of the same head writes. This happens when a pull request goes back to a commit Intakt reviewed before, the new review of it fails, and the earlier approval then asks you: it puts its own section back, the new review is not withdrawn, and the status goes on saying that the head waits for you.

Only a section Intakt writes after the watcher read the text for the newest review counts. If you paste back a section from before that, even unchanged, it is an edit and the approval is withdrawn.

When the watcher finds such a section while Intakt is still publishing the review that wrote it, it decides nothing yet and looks again about a minute later.

Several projects can map the tiers differently; a tier you leave out is reported as not mapped. A model name the provider's built-in list does not know is added to it, so newer models work too. An invalid file stops Intakt from starting and names the bad key. `php bin/console intakt:ai:tiers` lists every project with the provider and model of each tier; a tier whose provider is switched off (see above) shows the reason instead of a model.

The last column, `CLI calls`, lists for a tier on `claude_code` or `codex` each reviewer, the judge (`light` tier), sizing (`standard`) and the escalation review (`strong`), each with where its call runs: `review job` for a reviewer when `INTAKT_CONTAINER_ENGINE` names an engine, `in process` otherwise and always for the judge, sizing and the escalation review. A tier on another provider shows `-`.

Every container start checks that CLI: for each project and each tier with an `in process` call on `claude_code` or `codex`, it runs `claude --version` or `codex --version` in Intakt's container. The check gets an empty home folder of its own that is removed afterwards and no environment variable but `PATH` and `HOME`, so it never sees Intakt's secrets or provider keys.

When one cannot run (not on `PATH` or not executable, a failing exit code, ended by a signal, or no answer within 30 seconds), nothing starts, and the log names the project, the tier key and the CLI:

```
[ERROR] Project "alpha", tier "light": the claude CLI cannot run in Intakt's container (not found on PATH, or not executable); its callers in Intakt's own process: judge. Install claude in the container, or map the tier to another provider.
intakt: a tier names a CLI that cannot run where its callers run (this container or the review image), or one whose check failed, so nothing is started; the project, tier and CLI are named above
```

The image ships `claude` but not `codex`. Since the judge, sizing and the escalation review each use one of the three tiers, a project that maps any tier to `codex` needs `codex` in Intakt's container.

A tier whose only calls run in a review job is checked against the review image instead, not against Intakt's container: its CLI must be one of the commands the packages in `docker/job/cli/package.json` install into every review image (today `claude` and `codex`, as `docker/job/cli/package-lock.json` records them). When it is not, nothing starts either:

```
[ERROR] Project "alpha", tier "standard": the codex CLI is not in the build manifest of the review image (no package the review image installs provides it); its callers in review jobs: reviewer docs. Add a package that provides codex to the review image's CLIs (docker/job/cli/package.json) and regenerate its package-lock.json, or map the tier to another provider.
```

A manifest or lock that cannot be read stops boot too, but then whether the CLI is there is unknown: the message says so, names the file and the reason, and asks you to repair `docker/job/cli/package.json` and its `package-lock.json` instead of adding a package. `php bin/console intakt:ai:check-startup-clis` runs the same checks by hand.

A GitHub pause caught while the network is offline leaves the head due as it was, with no reset time stored.

A tier you leave out has no model. Before a review round starts, Intakt checks that the project maps a model to every tier the round needs: each reviewer's tier and the `light` tier of the Code reviewers' verdict step.

When one is missing, the round is refused before any reviewer starts, with `Project "<name>" maps no model to the "<tier>" tier, which this round needs: map a model to it in the project's tiers and review again.` (`intakt:review` prints it and ends with exit code `1`). So map every tier the project's reviewers and the verdict step use.

The check looks only at the mapping, so a tier whose provider is switched off still counts as mapped, even when no other provider stands in for it. Such a round starts, and its call fails when it asks the provider.

A project can also carry a `review:` section that sets its Code reviewers (see `config/intakt.example.yaml`): `quorum` is `all`, `majority` or `one-strong-plus-one`, and `reviewers` lists one or more reviewers, each with a `role`, a `tier` (`strong`, `standard`, `light`), a `provider` (`anthropic`, `openai`, `openai_compatible`, `claude_code`, `codex`), a `prompt` and a `budget` (a whole number of at least 1). Every field is required, and the panel comes from the file alone. A reviewer's `provider` must be the provider the project maps that `tier` to under `tiers:`. A panel of any size works, at least one reviewer (an empty list is refused), as long as its policy can be met when every reviewer approves: `one-strong-plus-one` needs at least two reviewers, one of them on the `strong` tier. An unknown policy, tier or provider, a missing, empty or blank field, a budget below 1, an empty reviewer list, reviewers written as a map instead of a list, a provider that differs from the tier's, or a policy the panel can never meet stops Intakt from starting and names the problem. A `projects:` value that is not a map of projects stops Intakt too. A project without a `review:` section has no panel yet.

A `review:` section can also hold `rules`, a list of extra reviewers for bigger or sensitive changes. Each rule has `min_lines` (a whole number of at least 1), `paths` (a list of path patterns) or both, and `reviewers` written like the core ones (the provider again must be the tier's). A rule without `min_lines` and `paths`, rules or paths written as a map instead of a list, or a path pattern that is not text (a number, `true`) or not valid UTF-8 stops Intakt from starting. The quorum policy must be reachable both by the core panel alone and with every rule added, otherwise Intakt does not start either. A rule applies when the change has at least `min_lines` changed lines or touches a path matching one of its patterns; in a pattern `*` stays inside one folder (`src/*` does not match `src/a/b.php`) and `**` crosses folders (`src/**`), any characters included; `/**/` also matches no folder (`src/**/Security/**` matches `src/Security/Door.php`), and a leading `**/` matches the top folder too (`**/Security/**` matches `Security/Door.php`); quote a pattern that starts with `*` (`'**/Security/**'`), since YAML reads a bare leading `*` as a reference. The reviewers of every matching rule join the core panel, which is never reduced, and the project's quorum policy stays. The label `review:full` applies every rule, and a label `model:<tier>` sets the tier of every reviewer of the panel (the last one applied wins; a value that names no tier changes nothing; under the `one-strong-plus-one` quorum a reviewer configured as strong stays strong; a reviewer keeps its configured tier when the project's `tiers` map the labeled tier to another provider than the reviewer's, or to no model). On GitHub, the watcher passes a pull request's labels to the round only when an account with write access applied them and they are still on it; if the labels cannot be read, none counts. Of two values in one family (`priority:`, `class:`, `model:` or `plan:`), Intakt removes the one applied earlier with a comment; it never removes a `review:` label or a label of your own such as `area:docs`. A round keeps the labels it started with. Without labels the panel comes from the configuration alone.

A `review:` section can also hold `technical_writer`, which turns on the Technical writer: `tier`, `provider` (again the tier's), `prompt` and `budget` as for a reviewer, and an optional `paths` list (default `docs/user/**`, `docs/guide/**` and `README.md`).

It joins after the panel and its rules only when the change touches a Markdown page under `docs/` or `README.md`. It then joins when any changed path matches `paths`, when a changed page's "In short" section differs between the base and the head (`intakt:review` reads both sides; an added or deleted page with that section counts), or when the change carries the label `review:technical_writer`.

A reviewer of the panel or a rule named `technical_writer` stops Intakt from starting, because that name is kept for this section.

The Technical writer is given only the changed Markdown pages under `docs/` and `README.md` of the diff, its own instructions and no project memory notes. It judges whether a reader can follow them, never whether they match the code. Its vote does not count for the quorum: the change is approved only when the quorum is met by the other reviewers and the Technical writer approves too.

A finding of it whose requirement starts with `Proposal:` (the user guide's structure, the docs gate's limits) is always stored as a P3 that only you can fix. The Code reviewers' verdict step can only make it a follow-up or reject it, so it never sends a change back.

A repeat of a proposal, open or closed, is accepted with or without the `Proposal:` marker and keeps its owner routing (P3, only you can fix it), whatever any reviewer writes. A repeat that names a proposal for any other finding is refused as unreadable.

### Reviewer-for-loop mode

A project with `mode: reviewer-for-loop` is one whose pull requests a build loop builds and merges, where Intakt's panel takes the place of the loop's own reviewers.

With a `watch` section, Intakt reviews every new head of the project's open pull requests once the review lane picks it, with the whole panel and the Code reviewers' verdict step, as for a live project. Its verdicts are recorded in the ledger with `"mode":"reviewer-for-loop"` and count like a live project's; the dashboard shows them without a mark.

Once a round is judged, or its verdict step has failed for good (after the worker's retries, for example because the verdict step's tier has no model), Intakt publishes its verdict on that exact head under its GitHub App. This is the whole contract with the loop:

- a commit status named `intakt/review` on the head: `success` when the panel approves, `failure` when it asks for changes with a finding to act on, when Intakt withdrew its review (see below) or when the head's CI run was [cancelled](#a-cancelled-head), `error` when Intakt could not review the head (no quorum and no reviewer asking for changes with an act-list finding, for example because reviewers failed or every finding was dropped, or the Code reviewers' verdict step failed for good);

  When no reviewer gave a verdict at all (every reviewer failed or was blocked), the `error` comes after one comment that says why: the heading `**Review by Intakt** (head <first 12 characters of the head>)`, the line `No reviewer could give a verdict on this head, so Intakt could not review it.`, and one line per reviewer with a reason, such as `- correctness reviewer blocked, <reason>`, in the words `intakt:review` prints.

  When the round has no verdict because every finding was [dropped](#sorting-findings-in-the-code-reviewers-verdict-step), the comment says that instead, also when another reviewer approved but the quorum was missed. Under the same heading it lists each dropped finding with its severity, place and text, and its reason below it:

  ```text
  Intakt dropped every finding the reviewers reported on this head, so this round has no verdict. The dropped findings, each with its reason:

  - [P1] src/Thing.php:3: `missingProbeSymbol` runs without a guard.
    - Dropped: none of its 1 quoted code fragments is in the change
  ```

  When a reviewer also failed, its reason follows under `Reviewers without a verdict:`.

  Neither comment has a `json` block, so the loop reads no verdict from it, and a retry finds it and posts no second comment.

  A verdict that was judged but not taken by GitHub (a refused comment or status, a worker that stopped, a restart) is posted again by itself. The round stores the time of its next attempt from the moment it opens, and every pass over an open pull request queues one retry once that time has come.

  The pauses are 5 minutes after the judging, then 15, 45 and 60 minutes, and hourly from then on, each counted from the moment the previous attempt was queued (not from when it failed, so a worker that picks an attempt up late leaves less of the pause before the next one). A retry reuses the round's own comment and writes only the status that is missing, so no second comment appears.

  Retrying stops when the verdict is recorded as published, or when the pull request is listed at another head or is no longer open; a retry already queued for the old head then writes nothing. It never starts in a replay project, and in `live` mode only for a pull request [handed to Intakt](#pull-requests-handed-to-intakt). A round judged by an earlier release has no stored time and is retried on the next pass.

  A round that a restart stranded before it was judged is taken up the same way, on the same pauses: a reviewer whose message was lost is asked again, a round whose reviewers are all in is completed, and a lost judging is queued again. A judging that failed for good, or one still waiting in the queue, is not queued again, and a round of an older head, or an older round of the same head, is left alone.

  The withdrawal of a round that ended without a verdict (its judging failed for good, or it ran out of time) is posted again too, on the same pauses, when GitHub refused it. So an earlier approval's `pending` does not go on saying that you will be asked. It stops once the withdrawal is recorded, a later round of the head is judged, or a new head is listed.

  The withdrawal of a round that can still get a verdict is not posted again before that: the round then publishes its withdrawal instead of its verdict.

  A reviewer is not asked again while its message still waits in the queue (for example behind a paused or full review start), while a worker holds it, or while it waits for the network.

  Intakt reviews each head once on its own, so a head stays at `error` after you fixed the cause (a broken review job image, for example). Run `php bin/console intakt:review:retry <change> [<head>]` to have that head reviewed again (see [Retrying a review](#retrying-a-review)), or push a new commit.

  A head the review lane hands over because its change used its review cycles also gets `error`, with the description `Review cycles used up (4 of 4); handed over to the Maintainer` and one comment, `**Review by Intakt** (head <first 12 characters of the head>) ` followed by the same text and the invisible marker. Both numbers are the limit in force when the head was handed over, even if `intakt.lanes.review_cycle_limit` changed since.

  When you put the head back and it is handed over again under another limit, it gets one new comment naming that limit before its status changes, so the comment and the status always agree; a hand-over at a limit an earlier comment already names reuses that comment.

  A new commit runs out of cycles too: the change goes to the Maintainer.

  Only the newest hand-over of the head is published: if a newer one is recorded before the answer goes out, the answer shows its limit, a newer one for the head's size (below) or for its failed boot shows that instead, and a newer hand-over for a CI that never started publishes nothing.

  A hand-over recorded before Intakt kept its limit cannot be published until you confirm that limit: its delivery writes nothing, the log warns with the ledger event id and the hand-over time, and you add `<event id>: <limit>` under `intakt.review.verified_cycle_limits` in `config/services.yaml`, the limit as a whole number of at least 1 without quotes (a quoted or lower value is skipped with a warning).

  Intakt looks for a missing answer on every pass over an open pull request, so a limit you confirm is published on the next pass.

  The same pass publishes the answer for a head handed over before answers were published, once and without a new push; it skips a head the pull request has moved from, a closed pull request and a head with a later verdict, and writes nothing when the comment and the status are already shown. A hand-over for a CI that never started keeps its own behavior.

  A retry of this hand-over posts only what the head does not show yet: no second comment, and no second status when an `intakt/review` status with the same state and description is already there. A status list GitHub answers in a shape Intakt cannot read fails the try without writing anything, and it is tried again.

  A head handed over because its change is past the [review size limit](#the-review-size-limit) gets `error` and one comment of the same form, with the text `Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer`: the measured size and the limit it was compared with. A change too large to read says `Change over the review size limit (too large to read); handed over to the Maintainer`.

  A retry of it posts nothing twice either. Put back and reviewed, the head gets its verdict as usual, and the verdict's status replaces the `error`.

  The pass over the open pull requests looks for a missing size answer too. A head handed over for its size before you upgraded to this release gets its status and comment once, without a new push, while it is still the current head of an open pull request and has no later verdict.

- for a review decision (`success`, or `failure` when the panel asks for changes), first one pull request comment; a withdrawal publishes its `failure` without a comment. The comment is in the shape of the loop's own reviewer comments: the heading `**Review by Intakt** (head <first 12 characters of the head>)`, one line `[P1] file:line: text` (or `[P2]`, `[P3]`) per finding on the act list, and a fenced `json` block `{"verdict":"approve"|"changes","head":"<the full head>","summary":"..."}`, followed only by an invisible marker `<!-- intakt-verdict: <round id> -->`, after the `json` block. An owner ask on a protected head of a pull request [handed to Intakt](#pull-requests-handed-to-intakt) is not part of this comment: each of its parts is a comment of its own. A finding without a line shows only its file, one without a file shows `(no file)`, and line breaks in a finding become spaces. A `<!--` in a finding is written as `&lt;!--`, so it opens no hidden HTML comment that would hide the rest of the comment.

  The `json` block also holds `findings`, one entry per finding line in the same order (`[]` when there are none), for example `"findings":[{"id":"F1","severity":"P1","fixable_by":"owner"}]`. `id` is the finding's id on the act list, `severity` is `P1`, `P2` or `P3`, and `fixable_by` is `developer` when a rework can fix it or `owner` when only the owner settles it (for example an approval the dependency policy asks for).

  It also holds `reviewers`, one entry per reviewer of the round in the round's order, for example `"reviewers":[{"lane":"code","tier":"standard","verdict":"changes","highest":"P2"}]`. `lane` is `code` or `docs` and `tier` is the reviewer's tier.

  `verdict` is the reviewer's own vote as Intakt counted it (`approve`, `changes`, or `blocked` for a reviewer that gave no verdict), and `highest` is the most severe of that reviewer's own findings (`P1`, `P2` or `P3`, `null` when it listed none), even when the findings list above merged or left out that finding. No provider, model or finding text is in an entry. The panel `verdict` keeps its meaning, so a loop can apply its own rule per reviewer.

  A finding line can stand for several findings at one place; it is `owner` only when no P1 or P2 among them is a developer's, so a mixed line never reads as owner-only. The verdict does not change for an owner finding: an open P1 still makes it `changes`, and it is up to the loop to tell whether the owner's approval of the head settles it.

  Once the forge takes a `success`, `failure` or `pending` status, Intakt records with it whether the finding lines leave an owner finding open: a line marked `owner` at P1 or P2, also under an approval on a split vote. An owner P3 alone records none. A withdrawal records none once the forge takes it; until then the record stays as published, also after the head failed to boot. The label and the board do not read this record yet.

  A review published by a release before this record existed has none stored. After upgrading, run `php bin/console intakt:review:recover-owner-findings` once: it works the record out from the findings each such review published, by the same rule, stores it, and prints how many reviews it filled.

  It also records, for each review an earlier release published with an owner finding open, the entry that makes the pull request wait for your `approve <sha>`, unless a later review of the same version was published, and prints how many it recorded. If a verdict of the same pull request is being published at that moment, it stops with `Another verdict of <pull request> is being published.`; run it again, and it fills the rest.

  You decide about one exact version of a pull request, at any time, also before its CI and reviews end. Intakt reads your newest decision there in the watcher pass and records it once in the ledger. Only your account (`GITHUB_OWNER_LOGIN`) counts:

  - **Approve:** an approving review of that version, or a comment whose whole text is `approve <full commit id of the head>`, written after the push and never edited. Recorded as `owner_approved_head`.
  - **Send back:** a review requesting changes on that version, or a comment that starts with `changes <full commit id of the head>`, with your note after it, and was never edited. Recorded as `owner_sent_back_head` with the note, secrets removed.

  The later of the two wins, and in the same second the send-back does. An approval stands for every later review of the same version, so you give it once; a new push needs a new one, unless it only merges main in without conflicts and you gave no newer answer there. On a fork Intakt cannot read, approve with a review.

  An edited comment decides nothing, also when you edited it yourself: anyone with write access can edit your comment, and it still shows you as its author. To correct a note, write a new `changes` comment. A decision Intakt already recorded stays as it was before the edit, except an approval of [an earlier head](#pull-requests-handed-to-intakt).

  If one of your reviews of that version is dismissed, every approval you gave there up to that review no longer counts, also one Intakt already recorded, and the pull request waits on you again if it did before. Approve again. Recorded as `owner_approvals_voided`. A recorded send-back stays until you approve.

  The label and the board stop waiting on you in the pass that records your decision. A send-back of a pull request Intakt built lets [`intakt:build:rework`](#reworking-a-sent-back-pull-request) build again with your note, also when CI is green and every review approved. Nothing starts that command on its own yet. For a pull request the Maintainer's App opened, [`intakt:maintainer:sent-back`](#printing-the-pull-requests-sent-back-to-the-maintainer) prints your note. On any pull request, [landing](#landing-approved-heads) refuses a head you sent back.

  Intakt never writes that approval for you. It refuses to post a GitHub comment or review that starts with `approve <full commit id>` or `changes <full commit id>`, and any GitHub review that approves or requests changes. It can still show you the words to write.

  A review whose record the recovery command filled before this release is not asked about until a later publication changes its owner findings: publishing the same open findings again does not make it count.

  A filled record stays open the same way until the forge takes the withdrawal. One exception: if that older release already posted the withdrawal itself, its record cannot show it, so the findings are stored as open. A review published before Intakt kept the status, and a record an older release overwrote after a rollback, stay unknown.

  The `id` is kept on one line, has secrets redacted and has `<!--` written as `&lt;!--`, as the finding lines do.
- for an approval on a split vote (see [Reading a verdict](#reading-a-verdict)), a section of the pull request text, before the status: the heading `**Open P2 findings** (head <first 12 characters>)`, one sentence, and one line `- [P2] file:line: text` per open P2, written like the comment's finding lines, between the hidden markers `<!-- intakt-open-findings -->` and `<!-- /intakt-open-findings -->`.

  Intakt writes the section only while the pull request is still at the approved head, and keeps the rest of the text as it is. A plain approval, or a split approval whose dissent held only P3s, leaves an earlier section in place, since that section names its own head; only a later split approval with open P2s, or a retry, replaces it. A retry that finds the verdict comment already posted can still write the section.

  Intakt finds the section only by its start and end markers, each on a line of its own and outside a fenced code block, with the end marker after the last start marker before it; a marker quoted inside other text or shown in a code example is ignored. When your text ends inside a code block you never closed, Intakt closes it with the same fence, indented as the opening fence is, before adding the section.

  If the text holds two complete sections, for example one a person copied below, the last one is replaced and the other stays.

  GitHub cannot update the text conditionally, so an edit made in the moment between Intakt's read of the text and its write can be lost. Right after the write Intakt reads the pull request again: after a push it leaves the text alone, and when the text on the same head no longer holds the section, the publication fails and is tried again later, which writes the section again.

Without a GitHub App, that is with `GITHUB_APP_ID` empty as in the demo, Intakt publishes nothing to GitHub and does not try again; the review page and the MCP tools show the verdict, and Intakt notes this once per start at info level, below the warnings and errors the service output shows by default (see [The log](#the-log)).

A pull request that was merged or closed gets no verdict. Intakt reads the pull request's state from GitHub twice: when a round is about to start, before it fetches the head or reads the diff, and again right before it writes the verdict.

If the first read finds the pull request merged or closed, the round does not start: nothing is stored, the head is not counted as failed, and the log says at info level `The pull request <address> of <project> is merged, so its review at <head> stops before its diff is read.` (or `closed-unmerged`).

If the pull request was open at the start but is merged or closed by the time the verdict is ready, Intakt writes no comment, no `intakt/review` status and no open P2 section, records no publication and logs `The pull request <address> is merged, so the verdict on <head> is not published.` The same goes for an `error` status, for a withdrawal and for the status of a cancelled head.

When GitHub cannot be read at that moment, the publication fails and is tried again later, as with any other refused write.

An open pull request whose diff is empty (for example an empty commit) is a fault of the review input, not a finding against the change. `LocalChangeReview::startAt()` refuses it before a panel is chosen: the start fails with `The review input is empty: the diff of <address> at <head> has no changes to review.`, the watcher records that cause in `head_failed`, with no round or forge write. A binary or mode-only change is not empty.

The status and the comment always tell the same verdict, as the loop reads it. The loop counts an open P1 or P2 as changes, so an approval whose act list still holds a P1 (for example from the reviewer who was outvoted) is published as changes, with `failure` and `"verdict":"changes"`.

An approval with only P2 or P3 findings lists them under a `Follow-ups:` line, which the loop reads as an approval with follow-ups. A reviewer that asked for changes only with P3 findings the Code reviewers' verdict step deferred or rejected counts as approving here too, so it is among the approvals the comment counts (`2 of 2 Code reviewers approve`).

Each finding line is redacted like a review, as a whole and on its own, so a redaction that runs to the end of its text (an unclosed credential header, for example, even one that starts in the file and ends in the text) ends at that line; the heading and the `json` block hold no reviewer text and are not redacted, so a posted comment always ends with its `json` block and the hidden marker after it.

Then the comment is scanned with `gitleaks`; if the scan still finds a secret, no comment is posted and the status is `error` with the description "Intakt could not publish its review of this head."

A review stored as a replay (see [Recording a review for the demo](#recording-a-review-for-the-demo)) gets no comment and the status `error` with the description "Intakt does not count a replay as a review of this head.", whatever its reviewers decided, also when it is marked stale (see below), because a replay was never published as a review. A round of a local branch (not a GitHub pull request address) publishes nothing and logs a warning.

When GitHub refuses or cannot be reached, the worker tries the publication again later. Before posting the comment it reads the pull request's comments, and when one posted by Intakt's own GitHub App already ends with the round's marker (an earlier attempt posted it; a marker quoted inside a finding of another round's comment does not count) it posts only the status; a comment by anyone else that holds the marker does not count.

Only one worker publishes a round at a time: a second one finds the round busy and tries again later. So each round leaves one comment.

The App needs write access to commit statuses and to pull requests (`statuses:write` and `pull_requests:write` in `GITHUB_APP_PERMISSIONS` when you check the installation). In this mode Intakt writes the verdict status and comment, the open P2 section (below) and the [`status:` label](#the-status-label-of-a-pull-request) with its restoration comment. On a protected head of a pull request [handed to Intakt](#pull-requests-handed-to-intakt) it also asks you.

It never merges, pushes or approves a protected head, sets no other label and posts no forge review. The loop keeps building, merging and asking you as before.

To roll back, switch the loop back to its own reviewers and set the project to `live` (which publishes nothing on the loop's own pull requests; a pull request [handed to Intakt](#pull-requests-handed-to-intakt) still gets its verdict published in a `live` project).

The watch reads the open pull requests and their CI from GitHub through the App identity, so it needs the GitHub App settings and a `github` repository in the `watch` section; without it the tick fails for that project with a clear message.

Since #4609, the open P2 section, when there is one, is scanned with the comment, and a secret found posts no section either. The section is one more write Intakt makes to the pull request, next to the comment and the status (see the list above).

A round can be marked stale after it started, when its head is refused later because it no longer boots or its CI turns red. The watcher boots a green head only when its pull request author is trusted (a person with write access, or a GitHub App that pushed to the branch itself while it, a person with write access or another App pushed the head) and the head is a branch of the project's own repository.

A new green head that waits for a free review slot is not booted while it waits: its boot result arrives when the review lane admits it. A head you asked to [retry](#retrying-a-review) waits the same way.

Any other head that already had a round is still booted on every tick that looks at it, so an approved head that stops booting loses its approval at once.

It boots that head again each time the listing names its pull request, and marks the round of a head that now fails to boot while main boots. The boot runs the head's `composer install` and `bin/instance` in a job container, in the project's review job image or Intakt's boot image, away from your install's files, keys and database (see above).

Another author's head, a head from a fork (also a deleted fork, whoever opened it), or one whose trust check fails, is never booted, so its round is never marked stale this way: it is reviewed unbooted, and the ledger records `head_boot_skipped` with the cause `boot_skipped_untrusted_author`.

The watcher keeps reading the CI of a head the review lane admitted by age (pending for 30 minutes) after its round starts. When it reads red CI there, it marks that round stale, which withdraws its approvals.

When a round is marked stale, its verdicts stop counting, also while the pull request is still at that head, and Intakt publishes the round again.

That head's status becomes `failure` with the description "Intakt withdrew its review: this head failed a check after its round started (boot or CI).", or "Intakt withdrew its review: the CI run was cancelled and no newer run replaced it." when its CI run was cancelled, and no comment (a round stored as a replay keeps its replay `error` instead).

This replaces an approval already published, also when the mark lands while it is being posted.

When the withdrawal cannot be recorded at once, the watcher keeps it owed and tries it again on the pull request's next check, also when the head boots by then, and starts no new round for that head before it succeeded.

Meanwhile the head backs off as a failing head does, and the cause on its `head_failed` card (and on `head_handed_over` after four failures in a row) says that Review refused to withdraw the verdicts of the head's round, followed by Review's own reason.

Intakt publishes the verdicts of one pull request one at a time (a publication that finds another one under way is tried again within a minute), so the last status on a commit is always the one of its latest round, withdrawn when that round was marked stale.

A publication of a round is dropped when a later round of the same pull request that reviewed the same commit is already judged, because the later round's status is the one that commit stands at. A later round of another commit does not stop it: when a pull request moves from head A to head B and back to A, and A then fails to boot, A's old approval is still withdrawn.

#### A cancelled head

A head whose CI run was cancelled and no newer run of the same workflow, event and pull request replaced it gets no review (see [Capability tiers per project](#capability-tiers-per-project)). So that the loop does not wait for a verdict that never comes, the watcher publishes the commit status `intakt/review` on that exact head itself.

It is `failure` with the description "The CI run was cancelled and no newer run replaced it.", the reason its `head_red` line carries too, and no comment, label or review.

It does so in a `reviewer-for-loop` project and for a pull request [handed to Intakt](#pull-requests-handed-to-intakt), as for a verdict, until GitHub takes it, and then posts it no more for that cancellation. If the same head's CI later fails and is then cancelled again, the new cancellation gets the status once more.

The status is sent right after the `head_red` line is written, before Intakt checks the head against older reviews, so a head whose repository cannot be read yet still gets it.

When GitHub refuses the status, the head's `head_red` line is already written, so the head is red in the ledger meanwhile, and its review lane place is still freed in the same tick.

The refusal goes to the log as a warning and does not count as a watcher failure: the head gets no `head_failed` card, does not back off and is not handed over for it, and it does not count toward the install-wide back-off. The next watcher tick reads the head again (once a minute) and sends the status again, until GitHub takes it.

A head that a push moved on before Intakt read the pull request again waits for the next listing and gets no status. A head Intakt already started a review of, whose CI is rerun and then cancelled, gets its review withdrawn instead, with the cancelled description (see above).

#### Retrying a review

`php bin/console intakt:review:retry <change> [<head>]` asks for a fresh review round on the current head of an open watched pull request. The build loop and the operator call it. `<change>` is the pull request's address as the forge lists it (`https://github.com/<owner>/<repo>/pull/<n>` on GitHub). `<head>`, the full commit hash, is optional; when given, it must be the current head.

The head may be retried only while it has no published verdict, or while its newest published verdict is the status `error`. A head whose newest publication is `success`, `failure` or `pending`, or a publication from before Intakt kept its status, is refused with that reason and exit code 1.

It also refuses, with exit code 1, a change no watched project lists as open, one two projects list, a head that is not the current one, and a moment when that project's listing runs (try again).

It refuses a head the watcher has not started a round on yet (the watcher starts that one once the head is due) and a head whose round is still running (retry once it has ended).

A head handed to the Maintainer because it failed to boot is accepted too, also when it never had a round, or when the failed boot withdrew its review. The command boots that head again, and the round starts only if it boots. While the watcher is working on the head, the command refuses: try again in a moment.

A head that still waits for a boot retry, because you asked before or because Intakt promised one itself, is accepted as well, also without a round. The command asks for nothing new and the retry keeps its time. It only runs the watcher's tick.

A review you asked for outlives a refused download. The failed boot shows a `failure` on the pull request, because it withdraws the old round, but your request stays: when the promised boot passes, one fresh round starts. You need not ask again.

Another review may publish its own verdict on that head meanwhile. While that verdict stands, no round starts, and the command says so with exit code 1, also when you run it again after the promised boot. The status `error` stops nothing, and neither does a verdict a failed boot has withdrawn.

The command then runs one watcher tick of the project. The fresh round passes every check a new head passes: CI, the boot check, the budget, the review lane (a handed-over head stays with the Maintainer), the review cycles and a free review slot. It is no approval. When the tick starts the round, the command prints `Started review round <id> on head <head> of <change> (project <project>).`

When the tick finds the pull request closed or on another head, the command fails with exit code 1 and the same message as before the tick.

When the head does not pass its boot, no round starts and the command fails with exit code 1. The head is with the Maintainer, and `php bin/console intakt:lanes:handed-over` shows the reason. You can run the command again. A refused download may first get the automatic retries it has left; then the command prints the line below.

When a check holds the head back, it prints `Asked for a fresh round on head ...` and exits 0; a later tick starts it once the checks pass. While the review lane does not admit the head, for example because it conflicts with main, the request is kept and the head is not booted.

A verdict on the head published after the command's own read keeps its round: the start reads the verdict again while the change's publications are held, starts nothing, and the command fails with `A verdict on head <head> of <change> was published before the fresh round could start, so none started.`

### The status label of a pull request

Intakt keeps one status label on each open pull request that has a round. `status:waiting-on-you` means you have to decide something on it now: Intakt approved a head that touches protected paths and the forge took its ask for your approval (a `pending` status), or the latest published review of the version the pull request is listed at now left a P1 or P2 finding open that only you can settle (`fixable_by: owner`), whatever verdict it published.

It also means a rework run of the version the pull request is listed at now parked a question for you, whatever round state or CI the pull request has.

A Code reviewer reports an Evidence item the task leaves to you (`(owner)` or `(owner provides)`) with a requirement that starts with `Needs the owner:`, asked for as a P2. Intakt stores such a finding as yours (`fixable_by: owner`) whatever the reviewer wrote, keeps its severity, and keeps that routing on a repeat that drops the marker. A P1 or P2 of this kind puts the pull request in Waiting on you; it is no send-back.

Only removing that question (a later run of the issue whose build job passes) or a newer run's question that names no head or another head ends the wait, and the next watcher pass moves the label and the card on, on the same version. A newer rework of the same version that asks again keeps it waiting. Answering on the issue is planned.

A protected head waits on you until your decision on it is read: the watcher pass that reads your approval moves the label and the card on, on the same version, to `status:in-review` and Done, and a send-back moves the card to In review. A newer version listed ends the wait too.

Until Intakt asks, because CI, a running review or a conflict with main still holds the protected head, the label stays `status:in-review` and the card is not in Waiting on you. After [a request a review raised](#a-request-a-review-raises), the same holds until a review round of that head is judged and approves it.

A later review of a version you were asked about moves it back to `status:in-review` only while that review can still give a verdict. Once it failed for good or ran out of time, the version waits on you again, or shows the answer you gave. This holds only while neither the review you were asked about nor the later one has been withdrawn (the version failed to start or CI failed, for example): then the label stays `status:in-review`.

Such a finding waits on you only while the pull request's newest listing is at the reviewed version. Your approval of that version, given before or after the review, settles it: the watcher pass that reads it records it before it writes the label, so the label and the card move on in that pass, on the same version. A newer version listed ends the wait; a listing back at the reviewed version brings it back.

While a pull request lands, the merge of main Intakt pushes to it is no newer version: the label and the card stay as they were.

Every other pull request keeps `status:in-review`: while the round is running or its verdict is not yet published, once the forge took a request for changes (it waits for its builder), and once the forge took an approval (it waits for CI or the merge).

Red CI on the pull request's head also keeps `status:in-review` and puts the card in In review, whatever the verdict, also an approval or an ask for your approval: the builder has to fix it first. Once CI runs again on a new or the same head, the published verdict counts again.

An `error` status does not count as published. A round published before Intakt kept the status the forge took, or published again by an older release after a rollback, has no stored status: it keeps `status:in-review` until its next publication.

The board places the pull request's card from the same status ([The dashboard](#the-dashboard)). The label comes from the round Intakt stores, never from the labels that are on the pull request.

The label is reconciled when a worker takes up a round's queued start message (after the round is stored, so a round that was never stored gets no label), right after a verdict is published, and on every watcher pass over the project's open pull requests. Every watcher pass tries the label, but a label someone changed is repaired only by the first pass that writes it successfully (a pass that reaches GitHub without writing does not repair it).

That pass posts one comment saying so when a person's change was undone. The comment is attempted right after the first label write of that pass; if posting it fails it is not retried (so it is never doubled), and any remaining label write of that pass waits for a later pass, which posts no comment.

A step that finds another writer holding the change's lock writes nothing and leaves the label to that writer and the next pass; a failed label write never fails the round or its publication.

A watcher pass that starts while the network is offline reconciles no labels and leaves the pending heads as they were.

### The blocker label

A pull request that fixes a gate failing on main's own head is a blocker (see [Merge](../design/05-architecture/08-merge.md#blockers)). Intakt marks such a pair with the label `blocker`: the issue first, then its pull request, keeping their other labels. If GitHub refuses the second write, the issue keeps its label and marking the same pair again completes it.

Labeling the issue needs the GitHub App installation's `issues:write` permission; labeling the pull request needs only `pull_requests:write` (see [Forge contract](../architecture/forge-contract.md#marking-a-blocker-pair)). Grant `issues:write` before relying on the marks: without it, the issue's write fails, nothing is marked and Intakt logs a warning. If the repository has no `blocker` label yet, GitHub creates it on the first mark, with its default color and no description. To give it a color or description, create the label beforehand; no other label set-up is needed.

Intakt marks a pair on its own when a pull request's head turns green for the first time while main's own CI fails the dependency audit (`audit`), and that head's own gate step passed after main's audit failed (a pass from before the failure does not count).

When main's own CI shows no audit failure, Intakt also marks such a head that changes the audit's inputs (`composer.json`, `composer.lock`, `bin/check`, `config/gates/` or `.github/`) when the audit fails on at least two other open pull requests whose heads leave those inputs as main has them, in runs of `.github/workflows/ci.yml` against main whose base commit holds them as main does too, and the head's own pass started after the latest of those failures.

A run GitHub also lists for a pull request into another base does not count, because it cannot show which merge it tested, and two pull requests on one commit count once.

Only pull requests a build of this install opened are marked, because Intakt's record of that build names the issue.

Once both labels are written, the review lane admits that head first, ahead of urgent work. The mark only sets the order: the head still needs finished CI (or 30 minutes pending), a free review slot and review cycles left, and a head at its cycle limit is handed over as any other.

When several heads wait to land, the marked one also takes the project's [landing slot](#landing-approved-heads) first, before urgent and older ones. It waits for a head that is already landing, and no check is skipped: a blocker that fails one is not merged, and the next head goes.

For both orders Intakt reads its own record of the mark, not the label, so a `blocker` label added by hand changes no order, and a new push of the pull request goes first only once it is marked again.

While another open pull request of the project carries the `blocker` label, a head whose CI fails only the dependency audit is not sent back to its builder: it stays queued, takes no review place and is checked again on every watcher pass. A head with any other failure beside it (another check, another workflow, a cancel) goes back as usual. A label you add by hand holds nothing.

Once no open pull request carries the label, the next pass reads the pull request that held the head.

If it merged, run [`intakt:build:rework`](#reworking-a-sent-back-pull-request) for a head Intakt pushed to a pull request it opened. It merges main once so CI tests the fix, and counts no run. Any other pull request gets one comment asking its author to merge main.

If the fix closed unmerged, or more than the audit fails (also after the merge or comment), red CI goes back as usual. If the merge fails to push the fix, the task goes to the Maintainer once.

Intakt also runs its own `composer audit` of main's current `composer.json` and `composer.lock`, at most every ten minutes, in every install that watches the project's `github` repository. It does so when main's own CI fails the audit, or when at least two open pull requests fail it whose heads and tested bases leave the audit's inputs as main has them.

So a new advisory is found while main's last CI is still green and before anyone opened a fix. One such pull request alone, or one that changes an input, starts nothing. While the GitHub App's hourly calls are below `github.reserve_percent`, Intakt starts no look at the pull requests for this and tries again later.

It records in the ledger (`main_audited`) which advisories hit which packages, never what a CI log says. Advisories main's `composer.json` ignores (`config.audit` or `config.policy`) are recorded too.

If that audit cannot run, for example because the package repository does not answer, the record says `unknown` with the cause, never "no advisories", and Intakt logs a warning, tries again and files no issue.

When it finds advisories, Intakt files one issue, labelled `blocker` and named for the packages to update. The same advisories found again file nothing more while that issue is open; a different set gets its own issue. This also works in an install that only reviews. It needs the App's `issues:write`; without it, Intakt logs a warning and tries again.

Filing starts no build: add the project's eligibility label to make the issue a task. Your fix is not marked through a `Closes` line in its text, because only pull requests a build of this install opened are marked.

The filed issue is a card on the [Waiting on you page](#the-dashboard) until Intakt finds it closed. With Home Assistant set up, it also pushes one notice to your phone with its link. So a person can start the repair without a free build slot. Both also work at the limit of open pull requests and in an install that only reviews.

Roles: the Security engineer owns an advisory blocker from the audit finding to the merge, so its card shows that role. The Maintainer owns the stall check of every blocker.

The stall check runs every minute. When a blocker is still open 30 minutes after its CI turned green and no review, build or CI run works on it, the [Waiting on you page](#the-dashboard) shows a card naming what holds it, with the pull request's link. A blocker that merges before that raises nothing. The card names the first of these that applies:

- a red check: CI on its current commit has failed since, or was cancelled and not run again;
- an open finding, the most severe one;
- a missing approval: no published review has approved its current commit, or the commit touches protected paths and waits for your approval.

An approved blocker with green CI raises no card, also when it is not merged yet.

A CI run that Intakt read as still running counts until Intakt reads another result, so a failed read, a GitHub rate limit or a network outage raises no card for it.

The check reads Intakt's own record of the mark, so a `blocker` label added by hand is never checked, and neither is a blocker marked before this check was installed. On an install from a clone, keep `php bin/console messenger:consume scheduler_blocker_stalls` running; the container image does it for you.

Planned: marking for other gates, and the Security engineer's work on a blocker.

### Project mode

A project can carry `mode: live`, the same as leaving the key out, or `mode: reviewer-for-loop` (see [above](#reviewer-for-loop-mode)). Any other value stops Intakt from starting and names the key; that includes `mode: shadow`, which is no longer a mode, so set such a project to `live` or `reviewer-for-loop`.

Every reviewer's verdict is recorded in the ledger with the project's mode at that moment (`"mode":"reviewer-for-loop"` or `"mode":"live"`); a verdict recorded earlier with `"mode":"shadow"` stays in the ledger as it was written. The mark is a record only: it never stops a verdict from counting, and a round reviewed before a switch to `reviewer-for-loop` is published like any other.

Intakt can post a review to GitHub, but in a live project only a pull request [handed to Intakt](#pull-requests-handed-to-intakt) gets its verdict published; the loop's own pull requests get nothing. Intakt merges only heads you [hand to its landing queue](#landing-approved-heads).

`budget.shadow_ceilings` is no longer a setting either; a configuration that still has it stops Intakt from starting and names the key, so remove it.

To see which panel a change gets, without calling any model, run `php bin/console intakt:review:panel <project> --lines=300 --path=src/Foo.php --label=review:full` (`--path` and `--label` can be repeated; all options are optional, and `--lines` must be zero or more). It prints the quorum and one line per reviewer with its tier, provider and budget. Intakt reads the configuration when it starts, so a changed file shows after the cache is cleared. An unknown project fails with a message. A path pattern Intakt cannot evaluate against a path (for example, one too complex for the pattern matcher) fails the same way, with a message that names the pattern. `intakt:review` takes the paths and the pages whose "In short" section changed from the branch, and no labels.

### Which tier a build starts on

A project can carry a `build:` section that sets the rules for the tier a build starts on. `tier` (`strong`, `standard` or `light`; default `standard`) is the tier for an ordinary build, `escalate_on` lists the setbacks that raise the next build to the strong tier (`failed-attempt`, `blocking-finding`, `stall`; all three by default, a shorter list turns triggers off, and an empty list or `escalate_on: ~` turns every escalation off), and `sensitive_paths` is a list of path patterns (same patterns as a review rule's `paths`) for the files that need the strong tier:

```yaml
projects:
    alpha:
        build:
            tier: standard
            sensitive_paths: [config/**, src/**/Security/**]
            escalate_on: [failed-attempt, blocking-finding, stall]
            split_lines: 700
```

The same section holds `split_lines`, the split tier of [Sizing a new task](#sizing-a-new-task): a ready task estimated at that many changed lines or more is split before it is built. It is 700 by default, and must be a positive whole number: `0`, a negative number, a fraction or text such as `abc` or `'700'` stops Intakt from starting and names the key.

A build that touches a sensitive path starts on the strong tier, whatever its label says. Otherwise, after an escalation review confirmed a recurring P1 on the change's latest head, the next build of that change runs on the strong tier; a rejected escalation changes nothing. Otherwise, after a listed setback (an earlier failed attempt, a blocking P1 finding or a stall) the build is raised to the strong tier; a rework after a round without a P1 stays on the cheaper tier. Otherwise a `model:<tier>` label (for example `model:strong`) sets the tier, and without either the build starts on `tier`. A `model:` value that names no tier, such as a model name, is ignored. The rules look only at the labels, the touched paths, the setback and the change's escalation outcome the loop passes, so a job can never choose its own model. A bad tier, an unknown setback, or sensitive paths or setbacks that are not a list, stop Intakt from starting and name the key.

A rejection leaves the build tier unchanged and can start one automatic re-review of the same commit ([A P1 that comes back on the next head](#a-p1-that-comes-back-on-the-next-head)).

To see the tier the rules choose, without calling any model, run `php bin/console intakt:build:tier <project> --label=model:strong --path=src/Foo.php --setback=stall` (`--label` and `--path` can be repeated; all options are optional). It prints the tier and why (`default`, `label`, `setback`, `confirmed-escalation` or `sensitive-path`); an unknown project fails with a message.

A first build that `intakt:build:task` starts runs on the tier the rules choose from the task's labels alone (a first build has no paths, setback or escalation yet); a rework that `intakt:build:rework` starts asks the rules the same way and supplies no escalation outcome, so a setback or an escalation does not raise its tier yet.

With `--change=<change>` (a branch, or a pull-request address such as `https://github.com/<owner>/<repo>/pull/<n>` in any letter case), both `intakt:build:tier` and `intakt:build:model` also read the escalation outcome of that change's latest head from the ledger. While its escalation review is still queued, they fail with "the escalation review of the change is still pending" and choose no tier. No build lane passes `--change` yet.

After a P1 came back a third time, both commands fail with "the task is handed over to the Maintainer and no build starts". A review only started on a newer head does not lift it; a finished review without that P1 on a head first seen after the handed-over round, does ([A P1 that comes back on the next head](#a-p1-that-comes-back-on-the-next-head)).

To choose the model of a build and record it, run `php bin/console intakt:build:model <project> <task> <attempt> [--label=...] [--path=...] [--setback=...]` (the attempt starts at 1). It applies the same rules, prints the tier, the reason, the provider and the model the project maps that tier to, and writes one `model_chosen` event to the ledger (`php bin/console intakt:ledger:events` shows it). It calls no model.

An empty project or task, a project or task that is not valid UTF-8 and an attempt below 1 fail with a message and record nothing. A build runs the CLI of `claude_code` or `codex`, so if the project maps the chosen tier to any other provider, the command fails and records nothing. If the ledger cannot record the event, the command fails and the choice does not count.

A build never picks its own model: only the rules, your labels, the paths, the earlier round's setback and the change's escalation outcome decide.

### Showing the queue of tasks

To see the order in which Intakt would pick a project's tasks from its GitHub issues, run `php bin/console intakt:queue:show <project>`. It reads the open issues once and builds nothing. It prints the pick order first, one numbered line per task (`#<issue> <title>`, with `(rework of #<pull request>)` when the task has an open pull request), then the held tasks, each with its reason (for example `waits for #43`).

The order that runs today puts the work on open pull requests first (a task an open pull request closes, for example with `Closes #<issue>`, or one whose pull request is on its branch, such as `feat/<issue>-<words>`), then the other tasks; inside each group it goes by priority (`urgent`, `high`, normal, `low`). So an `urgent` task not started yet comes after the work on an open pull request.

Within one priority, the work on open pull requests goes by kind: first a pull request that was sent back (a failed check or a review asking for changes on its latest version), then one that conflicts with main and needs main merged, then the rest. Within one kind, the one more open tasks wait on (counted through the whole chain of `Waits for` lines) goes first, then the lowest issue number, whatever the milestones.

The other tasks go by the earliest milestone due date within one priority.

When GitHub cannot say for one of these pull requests whether it was sent back or whether it merges with main (GitHub works the second out only after it is first asked, so this can happen right after main moved), no order is printed, and the command fails as for a short listing; the next run usually has the answer.

A task with an open pull request gets the `(rework of #<pull request>)` suffix. This is not yet the order the [design](../design/05-architecture/03-choosing-work.md) plans. An issue that is not eligible (without the project's eligibility label, or with `idea`) appears in neither list.

Filling the build slots is one of the callers that read work intake: for each free slot it asks every project with a [weekly share](#the-weekly-share) above 0 for its next task. A project whose next task is `urgent` goes first (several such projects in the order of their weekly share); then the other projects follow in that order, and the first project with a task it can start takes the slot ([Running a build](#running-a-build)).

When the list of open issues comes back incomplete, or the project has no `watch` section, the command prints no order and exits with an error; the log holds the reason as a warning.

### Showing the flow report

Run `php bin/console intakt:maintainer:flow-report <project>` to print the plain-code figures of the Maintainer's weekly flow review, with no model. It reads the open issues like `intakt:queue:show`, then the comments of each umbrella (a task a split left open) and the project's open milestones from GitHub, and asks GitHub again whether each author of a counted line still has write access. It prints three lists under the heading `Flow report of project <project>:`.

1. `Hand-overs by what they hold`: every open task that waits on a session (`parked on a question for a session`: a build of it asked a question Intakt stores) or on a person (`its review waits on you`: the stored review round of an open pull request that closes it has published its verdict). Labels are not read for this, so a `status:` label alone makes no hand-over. Each line gives the number of open tasks behind the task, counted through the whole chain of `Waits for` lines in task bodies and in umbrella comments; a line counts only when its author (and, for a body, its last editor) has write access now, or is Intakt's own App. A comment another App posted with a writer's account does not count. A wait on an open pull request counts for every task it is a pull request of, found as `intakt:queue:show` finds them (by closing keyword or by the task's branch, its author and last editor with write access now), also when a lower pull request closes the same task or the later read found the pull request open after the issues were listed (it may have opened or reopened since). A wait on a pull request of the waiting task itself, one that closes it by a closing keyword, counts for no task, also when that pull request closes other tasks too, as `intakt:queue:show` ignores that wait. A pull request that only sits on the waiting task's branch is not its own: a wait on it counts for the other tasks it closes, as `intakt:queue:show` holds that wait. Most-held first, then the lower number.
2. `Overdue milestones with open work`: each milestone past its due date (UTC) with its title, number, due date and open tasks; two milestones due the same day are two lines. A past-due milestone with no open item (an open issue or an open pull request) ends in `no open item, one to close (the owner decides)`; closing it is yours.
3. `Priority mix of the open tasks`: the count and share per priority. When the urgent share is above the `maintainer.urgent_share` setting (more than a third when left out, see [The Maintainer's urgent share](#the-maintainers-urgent-share)), a line names that share and says it is a finding for the session. No label is changed.

When the list of open issues comes back incomplete, or a read of comments, milestones, pull requests or write access fails, no report is printed (also when GitHub counts open items in a milestone and then lists none, so a milestone is never offered to close on a read that contradicts itself): the command writes an error to standard error and exits with a failure; the log holds the reason as a warning.

### Printing the pull requests sent back to the Maintainer

Run `php bin/console intakt:maintainer:sent-back <project>` to print the Maintainer's input for its own open pull requests you [sent back](#reviewer-for-loop-mode): each one's address, head and your note, fenced. `<project>` is its name in the configuration. It starts no session and nothing runs it on its own yet.

A pull request is the Maintainer's when the App named in `GITHUB_MAINTAINER_APP_SLUG` opened it, so while that is empty none is printed. A send-back counts from the watcher pass that records it.

Standard output holds the input only, with a note's control characters, other than line breaks and tabs, written as `\x1B` or `\u{9B}`. With nothing to print, `No open pull request of the Maintainer is sent back.` goes to standard error and the command succeeds. For a project that is not configured, or when a GitHub read fails or is rate limited, it prints the reason to standard error, no input, and fails.

### Running a failed catch-up review again

Run `php bin/console intakt:maintainer:catch-ups` to list the [catch-up reviews](#substitutes) that failed twice, on every project: the merged pull request, the reviewer, the id of the failed run and the reason. With none, it prints `No catch-up review is handed over.`

To ask for one more run, add the failed run's id: `php bin/console intakt:maintainer:catch-ups <run>`. A queue worker starts it once the reviewer has room, on any of its accounts. Each failed run can be answered once; an id that is not in the list is refused, and the command fails.

### Closing finished umbrellas

The task a split leaves open as the umbrella of its parts ([Sizing a new task](#sizing-a-new-task)) closes once every part is closed. A worker does this when it picks a task for a free build slot ([Running a build](#running-a-build)). To do it yourself, run `php bin/console intakt:umbrellas:close <project>`.

The command reads the open issues once, like `intakt:queue:show`, and closes each umbrella of a finished split that is still open while none of its parts is: first one comment `All parts are closed (#a, #b), so this umbrella is closed.`, then the close as completed (the installation's `issues:write` permission). It prints `Closed umbrella #<issue>: all parts are closed (#a, #b).` for each, or `No umbrella has every part closed.`

The parts are the ones the split recorded in the project's current repository, never issues the umbrella's text or comments name. A split that stopped before its end closes nothing. Before it closes an umbrella, the command asks GitHub for each part on its own: a part that is still open, or was moved to another repository, keeps the umbrella open. When the list of open issues comes back incomplete, nothing is closed and the command exits with an error. A part GitHub cannot read or a close GitHub refuses is named with its reason, the command exits with an error, and the next run tries again without a second comment. When two runs close the same umbrella at once, one of them leaves it to the other. An umbrella you reopen after Intakt's closing comment is left open. One you had reopened before that comment is closed like any other.

## Looking inside the development install with Mate

On a development install (`composer install` with the dev packages), `vendor/bin/mate` answers questions about the running app from its own container and environment files instead of from reading the code. It is not part of a production install: `composer install --no-dev` leaves it out.

- `vendor/bin/mate tools:list` lists the tools.
- `vendor/bin/mate tools:inspect TOOL` shows a tool's parameters.
- `vendor/bin/mate tools:call TOOL --PARAM=VALUE` runs one; add `--format=json` for machine-readable output.

The useful tools today are `symfony-services` and `symfony-service-detail` (which services the container holds and how one is wired), `symfony-dotenv-check` (which `.env*` file declares a variable and whether it resolves, with the value masked) and `server-info` (PHP version, system and extensions). The profiler tools `symfony-profiler-list` and `symfony-profiler-get` list and read the profiles Symfony's profiler saves.

The development install (`APP_ENV=dev`) saves a profile of every request, by default under `var/cache/dev/profiler/`, and names it in the response's `X-Debug-Token` header. In `test`, a request saves a profile only when its test calls `enableProfiler()` on the test client; two tests use it to pin what a request does: the number of database queries of the reviews page with three rounds, and the messages a press of the dashboard's start button dispatches. A production install has no profiler. A profile holds only what measures the request: the database queries, the messages dispatched, the time and the memory. Of the request itself it keeps the method (such as `GET`) and the URL without the part from the `?` or `#` on: the query string is cut off before the profile is saved, and a URL it cannot read (for example one with a raw space or a non-ASCII character in its path) is not saved at all. It keeps no headers, cookies, session, body or client IP address, and none of the environment variables, so no secret ends up in it. This holds also when the development install runs with `APP_DEBUG=0`. There is no profiler toolbar or `/_profiler` page; read profiles with the Mate tools above.

To read one request: start the install with `APP_ENV=dev`, send it a request at the address it listens on (with `php bin/instance`, the usual way to start one, that address is in `$INTAKT_INSTANCE_URL`, so the request is `curl -si "$INTAKT_INSTANCE_URL/"`), copy the `X-Debug-Token` header and run `vendor/bin/mate tools:call symfony-profiler-get --token=TOKEN --format=json`. The answer names the request and lists its collectors (`time`, `memory`, `db`, `messenger`). `symfony-profiler-list` lists the latest profiles when you have no token. With `bin/instance`, the profiles live in its scratch folder only while it runs, so run Mate as its command: `APP_ENV=dev php bin/instance -- sh -c 'curl -si "$INTAKT_INSTANCE_URL/"; vendor/bin/mate tools:call symfony-profiler-list --format=json'` (Mate looks where `APP_CACHE_DIR` points when it is set, as `bin/instance` sets it for its command). None of this is in the container image. No Mate extension is published for the other bundles Intakt uses (Doctrine, Messenger), so these six are all the tools there are. For the read-only console commands to use beside them, see "Tools for looking inside the app" in `AGENTS.md`.

If Mate stops with a PHP version mismatch, it was started with a PHP other than 8.5 (the version `mate/config.php` pins); run it with the PHP 8.5 the app uses. If a container tool reports "No compiled container found", run `bin/console cache:warmup` first so the dev container exists. If `tools:list` says "No tools found", check whether `vendor/` is a symlink: Mate then looks for its settings next to the folder the symlink points to and finds none, so it needs a real `vendor/` folder in the project. The other cause is missing package information: Mate finds its packages through `vendor/composer/installed.json`, so if that file is missing or does not list `symfony/ai-mate`, run `composer install` again with the dev packages (without `--no-dev`).

`vendor/bin/mate discover` writes files for coding agents: skill copies in `.agents/skills/` and `.claude/skills/`, and a `CLAUDE.md` in the project root; Git ignores all three. It also rewrites the committed `mate/extensions.php` and `mate/AGENT_INSTRUCTIONS.md`; do not commit those changes, and restore the files with `git checkout -- mate/extensions.php mate/AGENT_INSTRUCTIONS.md`.

## Project memory

Intakt can keep short notes about a project, each tied to the files it explains, and look up the notes for the files a change touches within a size limit (in bytes). When a review round completes, every finding a reviewer marked resolved (and that stays resolved) is written as a note, with its cause and the file it concerns.

A round that finishes after a newer round of the same change writes none, since its verdicts are left out of the list (see [Finding ids across review rounds](#finding-ids-across-review-rounds)).

This needs an OpenAI account for the embeddings (`OPENAI_API_KEY`); without one the note is not written: the worker logs that at `info` level and the message is done, not retried. Create the notes table once with `php bin/console ai:store:setup`. Notes belong to the project whose review wrote them: a review is only ever shown its own project's notes, even when another project on the same install has notes on a file with the same path.

Each reviewer's briefing carries the notes for the files in the change's diff (for a renamed file, its old and new path), most relevant first, marked as untrusted text; the whole briefing is at most 4000 bytes.

Less relevant notes that do not fit are left out; when the most relevant note alone is too long, it is cut to fit and ends with `[note shortened]`. It comes after the diff as a message of its own, and the reviewer is told the notes may be wrong and must be checked against the code.

A finding the judge rejects (a P3, or a P1 or P2 [about an unchanged line](#findings-about-an-unchanged-line); any other P1 or P2 stays on the act list) or an escalation review rejects is kept as a settled finding, with its reason and a fingerprint of its file as the review saw it.

Each later reviewer of a change touching that file gets it first, in a message of its own under "already settled, do not raise again unless this code changed", while the file is the same in the head under review; once the file changes, it is no longer given.

A reviewer may raise it again only to show its reason no longer holds, citing the entry. The settled findings and the notes together stay within the 4000 bytes, the settled findings first; a settled finding's own text is cut at 1500 bytes and may be cut further to fit, but its reason is always given whole: a settled finding whose reason alone does not fit is left out.

A finding settled again after its file changed is kept as a separate entry, so a late or repeated settlement never replaces the reason given for the current code. When the notes cannot be read (no OpenAI account, or the table was not created) the review goes on without them and a warning is logged. Reviewers can only read the notes, never change them.

## The ledger

Intakt has a ledger that can store review events (review started, reviewer started, verdict received, judge done, usage recorded) in one SQLite table, `ledger_event`, and read them back in the order they were stored, even if the system clock is set back in between. Each event gets an id that carries the time it was stored (a UUID version 7) and keeps the moment it was stored in UTC, and reads it back the same whatever time zone PHP is set to. A reviewer started event names the model the reviewer's tier pointed to when it started (none when the tier could not be resolved, and none in events stored before Intakt recorded it, which still read). So far the model calls of the vendor write to it (their token usage), and so do job containers (how each job ended, and containers removed after a crash; see below). Create the table with:

```
php bin/console doctrine:migrations:migrate
```

The same command also creates the tables where Intakt will keep what it read from a project's GitHub issues: the open issues and pull requests of the last full listing, a marker (the listing's entity tag) that lets Intakt reuse the stored listing when GitHub confirms it unchanged, while a changed listing is read again in full, and the reason a task failed for good. The reason stays stored after its issue is closed, so tasks that wait for it stay held. Intakt does not take work from GitHub issues by itself yet: the code that fills these tables from one full listing of the open issues exists, but nothing runs it so far, and the automatic intake is still planned. When it runs, a listing that GitHub answers only in part, or an issue that changes while Intakt reads who wrote and labeled it, changes nothing: no task is picked from it and no wait counts as finished, and the reason goes to the log as a warning. Right before it picks a task, Intakt reads the issue once more. If the issue changed since the listing in a way that steers the queue, nothing is picked that round, and the next round reads the issue and who labeled it again from scratch: a change of its labels or of who applied each label last (for priority labels, also the order they were applied in, because the one applied last counts), or of the issues its text says it waits for or closes. A label put back by someone without write access counts as such a change. A change to the wording alone, or two other labels applied again in the other order, does not stop the pick. When two workers read the same project's listing at the same time, the first to save its listing wins: the other never overwrites it with an older one, and picks from the saved listing instead, after checking those issues against its own configured eligibility label. A worker whose saved listing was replaced again while it checked it picks nothing that round and logs a warning. A worker that finds the other one still saving picks nothing that round, logs a warning, and reads the saved listing on the next one.

### Choosing the database

Intakt uses SQLite unless you set `DATABASE_URL` (in `.env.local` or the real environment) to another database; MySQL, MariaDB and PostgreSQL are tested too, for example `DATABASE_URL="postgresql://intakt@localhost:5432/intakt"`. Intakt finds out the MySQL or MariaDB server version itself on the first connection. For PostgreSQL it does not ask the server and always uses its support for PostgreSQL 12 and later, the newest it has.

An SQLite database keeps the journal mode it has: Intakt does not convert it.

Opening a review round, starting a reviewer (also starting one over after its agent session was lost), recording a round's verdicts, or the watcher's look at the open pull requests, waits for another worker's write to finish instead of failing with `database is locked` at once. The wait is bounded by the connection's busy timeout (60 seconds by default), so a write that lasts longer than that still fails with `database is locked`.

A reviewer's start that fails so is tried again twice ([Background work](#background-work)).

The test environment appends `_test` to the database name, so tests against `intakt` use the database `intakt_test`. In CI, a pull request runs the tests on MySQL, MariaDB and PostgreSQL only when it touches persistence (the ledger, migrations, Doctrine's configuration, the Composer files or the CI definition under `.github/workflows/` and `.github/ci/`, or adds a line naming Doctrine in `src/`).

When that check fails, the CI run fails rather than skipping them, and a full push run on main runs them. A push whose commit already passed as the head of a pull request into main skips them, and the nightly full run on main (or the next direct push or release commit) catches what the filter misses. SQLite runs on every change.

Each engine's log, in its own `persistence (<engine>, <part>)` job (each engine's tests are split over two), has one line after the PHPUnit summary, such as `Schema rebuild time in EmptyDatabase::rowsIn(): 83.214 s over 412 rebuilds.`: the time that job's tests spent dropping and creating the schema in `EmptyDatabase::rowsIn()`, measured with a monotonic timer. It does not include the schema resets that migration tests run themselves. SQLite runs print no such line.

Stored events cannot be changed or removed. Intakt refuses to update or delete one with a `LedgerEventsAreAppendOnly` error, and on SQLite the same migration adds database triggers that abort any `UPDATE` or `DELETE` on the table, and any insert that would replace a stored event (for example `INSERT OR REPLACE` with the position or id of an existing event), even from another tool. On other database engines only the refusal inside Intakt applies.

Read the events back, oldest first, with:

```
php bin/console intakt:ledger:events
```

It prints one line per event (the moment in UTC, the id, the kind and the payload) and ends with a count, for example `2 events`. The payload is printed exactly as stored, console color tags included. The ledger has no notion of a run yet, so the command lists every stored event of a known kind; rows of a removed kind stay stored but are not shown and are not counted.

### Pull requests handed to Intakt

While Intakt runs beside the earlier loop, the pull requests Intakt opens itself (as its GitHub App) are handed over to it: the loop leaves them. Each minute's look at a project's pull requests notes every open one that Intakt created with a `change_handed_to_intakt` event (the project, the pull request's address and its head), once per pull request, also when the pull request did not change since the last look. Intakt decides this from its own record of creating the pull request (the `change_opened` event of the push, with `opening` `created`) or from the author GitHub reports, never from the title, labels or branch GitHub shows, so a pull request someone else opened, the loop's included, is never noted, even with the same branch name or title, and even when an earlier version of Intakt's push updated its text (such a record says `updated`). Intakt now leaves such a pull request alone: a push for a branch that has an open pull request someone else opened stops with an error before anything is pushed (see [Pushing an accepted build](#pushing-an-accepted-build)). Letter case in the repository name does not matter. For an open pull request Intakt has no record of opening, Intakt asks GitHub who created it, on each look only until GitHub gives a definite answer, which is then recorded, and notes it when that is Intakt's own App, so a push that stopped after GitHub created the pull request but before Intakt recorded it is still noted without another push, also when the branch moved since. A pull request someone else created, the loop's included, is not noted as handed over: it gets a `change_not_handed_to_intakt` event instead (the same fields), because the author GitHub sets never changes. So the author GitHub sets decides when no record of opening does, and a recorded answer, either way, means GitHub is not asked again about that pull request. A later push also finds Intakt's own pull request open with Intakt's own App as its author, records it as `created`, and goes on. When GitHub shows that open pull request without its author (or with an empty one), the push stops with an error and changes nothing, so it can be tried again. A pull request Intakt opened before this version has a `change_opened` event without `opening`; for such an open pull request, Intakt asks GitHub who created it, only until GitHub gives a definite answer, which is then recorded, and notes it when that is Intakt's own App. An answer without the author's name (or with an empty one) is no definite answer: nothing is recorded and the next look asks again. A pull request someone else created gets the `change_not_handed_to_intakt` event and GitHub is not asked again; while it is open, a push of its branch stops before anything is pushed (see [Pushing an accepted build](#pushing-an-accepted-build)), so no push records it as `created`. A push of the same commits and text whose only record has no `opening` also asks GitHub again and records it. When GitHub cannot answer who created a pull request, nothing is recorded and that pull request alone waits for the next look (Intakt logs a warning), and the other pull requests are noted and looked at as usual; after a rate limit, no further author is asked on that look. The weekly report keeps covering the loop's own pull requests and is not changed by it. See [Pull requests handed to Intakt](../architecture/handed-to-intakt.md).

Intakt's review of a pull request handed to it counts, in any project mode (also `live`): once its round is judged, Intakt publishes the verdict on that head exactly as in [reviewer-for-loop mode](#reviewer-for-loop-mode), the comment ending with the round's marker `<!-- intakt-verdict: <round id> -->` (the round's one-time token, so a retry posts the comment once) and the commit status `intakt/review`. In a `live` project the loop's own pull requests still get nothing on the forge. When Intakt approves a handed-over head that touches a protected path of the project (`protected_paths`, see [Protected paths](../architecture/protected-paths.md)), or whose protected paths cannot be read (Intakt's copy of the repository does not hold that head, for example), Intakt asks you instead of approving on its own:

- after the review comment, Intakt posts a second comment with `**Waiting for the owner** (head <full head>)`, the line "This head touches protected paths, so it merges only once the owner has approved this head.", and either "Protected paths:" with one `- <code>path</code>` line for every path (a line break, a backtick, HTML or markdown in a file name is shown escaped) or, when the paths cannot be read, "Intakt could not read which paths this head changes, so it counts as protected." without the reason; when the list is too long for one GitHub comment, it goes on in further comments headed `**Waiting for the owner** (head <full head>), continued`;
- the status is `pending` with the description "Intakt approves this head; it touches protected paths and waits for the owner.", never `success`;
- for this request, the ledger gets one `owner_asked` event per head (project, pull request, head, round, the paths and the unreadable reason), also when the publication is tried again or a later round reviews the same head, and only once the ask is on the pull request: without a GitHub App nothing is posted and nothing is recorded.

For a change to protected paths, or a dependency change the policy sends to you, Intakt asks on the first pushed head that shows it, while CI and the reviews still run. The comment says what was found. Answer on that head, also after a later push, or on a later head that keeps the change, with an approving review or an `approve <full commit id>` comment.

Each early question gets its own `owner_asked` event, with the change it asks about and without a round. Your answer carries to later heads that keep that change as it is. A head that changes it is asked about again.

A push that only merges main in without conflicts keeps your approval, also when main changed the same file. Intakt asks again when that merge brings a change of the head to a protected file, or a finding about a package, that you were not asked about, for example because main renamed the file. It also asks again when a name in such a change reads `[redacted]` and main changed that part too, because another file could read the same.

Your newest answer still decides. When you send such a merged version back, or dismiss your approval there, the approval from before the merge no longer counts either, also when main is merged in again, a later version shows the whole change once more, or the branch moves back to the version you approved. Intakt asks you about the merged version, unless a question you can still answer is open.

Files you list as a [hard floor](#hard-floors) get a question of their own, which names the floor of each file. Your approval carries to a rework that touches the same listed files and leaves each one as you approved it, whatever else it changes. A file changed, added, renamed or deleted there asks you again.

A reviewer's `loosens` never carries to a later head. Neither does your approval to push a held CI change: a revised commit needs a new one, and the merge is a question of its own.

To take back an approval you gave on an earlier head, dismiss your review there, or delete or edit your `approve` comment. The next look records it as `owner_approvals_voided`, and the newer head waits for you again without a second question. A deleted or edited comment on the head the pull request shows now is noticed only after the next push, or when a head with a dependency change you decide is about to land.

When you sent an earlier head back and a rework keeps the change, you are asked once more, at the latest when the rework has green CI, approving reviews and no conflict with main. A dependency bot's pull request is never asked early.

A send-back counts over an approval you gave before it, also when the branch moves back to the approved head. A newer approval of that change ends the wait, except on the head you sent back: approve that one itself.

The request below, at the end, is for what no early question covers. It names the protected paths and the dependency change, or says that Intakt could not read that change. A head with [a request a review raised](#a-request-a-review-raises) does not get it.

Intakt asks it only when nothing but your approval is missing: CI is green on that head, no review of it is still running, and it merges cleanly with main. Until then the status is `pending` with "Intakt approves this head; the owner is asked once CI is green, no review is running and it merges with main.", and Intakt looks again every five minutes.

At most three pull requests, over all projects, wait for this approval at once. A further one that is ready is queued: no comment, no `status:waiting-on-you` label, and the status "Intakt approves this head; the owner is asked about it once fewer heads wait for an answer." When you approve one or send it back, the queued one with the highest task priority is asked about at its next look, the oldest first among equals.

An early question and a request a review raised are asked at any time. An early question never counts toward the three; a request a review raised counts once its head has green CI and approving reviews. To allow more or fewer, set `intakt.review.owner_wait_cap` in `config/services.yaml` (at least 1).

A [risky CI change held for your approval](#holding-a-risky-ci-change-for-your-approval) takes one of the three places too, until you approve its push or send it back and Intakt looks at it again. It is asked about at any time, even when all three are taken.

To give such a change up, close its issue: its place is free the next time a pull request asks for one, or a build that needs you checks for one. Taking the label off the open issue does not free it.

While the three places are taken, a new build of a task that Intakt knows needs you waits. You get one notice for each commit that showed the need, however long it waits. Other tasks still start, and the rework of an open pull request is not held back.

The build starts once a place is left. Pull requests already in the queue get a freed place first.

A later review of the head that failed for good, or ran out of time, no longer counts as running. When it fails after you were asked, the status goes on saying that the head waits for you.

The status is `error` with "Intakt could not review this head." instead when a reviewer of the failed review asked for changes, or when the head's latest approval, or a review after it, was withdrawn. That also counts while GitHub has not accepted the withdrawal yet; the label and the card then still say that the head waits for you. A withdrawal GitHub accepts only after that `error` replaces it with `failure`.

A later review that was withdrawn, for example because the head did not start, ends the wait: Intakt asks you only after a new review of the head approves it. When GitHub refuses that withdrawal and the later review ended without a verdict, Intakt [posts it again](#reviewer-for-loop-mode), so the status stops saying that you will be asked.

The project's quorum must be met, and no reviewer may ask for changes. When the quorum approves but one reviewer asks for changes, also in a later review that failed or ran out of time, you are not asked, and the status says "Intakt approves this head, but a reviewer asks for changes, so the owner is not asked about it." Push a fix, or approve the head yourself.

A reviewer that gave no verdict, for example because its AI vendor rejected your key, approves nothing. When the quorum is met without it, you are asked and the head waits for you, however long that takes. When it is not met and no reviewer asks for changes, you are not asked at the end, and the status is `error` with "Intakt could not review this head."

When a review approves the head on a split vote, possible from the second reviewed head on (see [Reading a verdict](#reading-a-verdict)), the reviewer that asked for changes counts as approving, so it does not hold the request and you are asked, even while its P2 findings are still open.

The request at the end is made once per head. A later review of the same head does not repeat it, and neither does an approval you withdraw: the head waits for you again. A head you approved or sent back before the request is not asked about; the status then says that you have already answered. The wait holds no build slot, and nothing approves on a timer.

A publication that is tried again posts only the comments that are not on the pull request yet; when it finds other protected paths than the earlier try, it does not ask again, and the `owner_asked` event records the paths it found. Your approval covers the whole head, whatever the list names.

A protected file name that would show a secret is never posted. An early question, a request a review raises and every `owner_asked` event show a credential this install holds, or text shaped like a key or token, as `[redacted]`.

Any other secret Intakt notices when it is about to ask you at the end: it then posts no request, and the status becomes `error` with "Intakt could not publish its review of this head.". When the head was ready at once, its review comment is not posted either. When the head had to wait first, its review comment is already on the pull request and stays.

A pull request that is noted as handed over after the head it was noted at was already judged gets that head's review published then, shortly after the look that noted it; so does one noted as handed over by an earlier version of Intakt, once, on the first look after the upgrade.

When several rounds judged the same head, the verdict published is the one of the round with the highest number of the pull request, not the one judged last by the clock, so a clock that went back does not pick an older round.

The one exception is a pull request whose only judged round of that head was kept under another letter case of its address by an older version of Intakt: when no round of the pull request's one numbering judged that head, that round's verdict is published.

A head Intakt asks changes for, or could not review, gets no request at the end; an early question, or a request a review raised, may have been asked about it before. Intakt reads your approval, but does not merge a protected head yet.

The `owner_asked` event also records the cause: `protected_paths`, `dependency_change`, or `dependency_bot` for a dependency bot's head without protected paths.

#### A request a review raises

On a pull request handed to Intakt, one code reviewer's verdict can ask you by itself. It does so when the head touches protected paths and the reviewer classes the protected part as `loosens`, or gives no valid class, which counts the same. Intakt asks when that verdict arrives, while CI and other reviews may still run, also when the reviewer asks for changes.

- The comment names the head, the reviewer, what it found, its reason and the protected paths. The reason is redacted. One too long to quote, or refused by the secret scan, is left out.
- A head gets one such request, however many reviewers agree, and then none at the end. An early question about the same head stays beside it.
- No review request is made for a head you already approved or sent back, one that already has a request, or one replaced meanwhile. An approval carried from an earlier head does not count, because a class never carries to a later head.
- Each reviewer classes the whole change again on every head. A rework that keeps the protected change and is classed `neutral` asks nothing new.
- When a reviewer was not shown the whole protected part, a `neutral` or `tightens` class counts as none, so its verdict asks you.
- An approval of a change shown cut is refused instead. That refusal asks you only when the class is `loosens`, and raises nothing for any other class or none.
- Any other failed review that Intakt writes itself raises nothing. A dependency bot's pull request gets only the request at the end.
- The request itself posts no commit status. Once a review round of the head is judged and approves it, the status is `pending` and waits for you. A status already published for that approval, such as "who has already answered", is corrected on the next watcher pass.
- Each watcher pass posts a request a stored verdict calls for that no event records, for example after the forge refused it.
- After an upgrade, a verdict stored without a class counts as having none. The first pass then asks once about each such open protected head, unless you already decided on it or have a request.

Its `owner_asked` event holds the head, the round, the paths, the cause `protected_paths`, the `reviewer` and the `need` (`loosening_class`, `missing_class` or `security_disagreement`).

A security review that does not agree that the change keeps or tightens the rules raises such a request too, about the head it judged. No security review session runs yet, so no install sends one today.

Its comment names no reviewer: it says that the security review does not agree, with that review's reason. Its event has the `need` `security_disagreement` and `reviewer` null, not the class and role of a code reviewer. No stored verdict holds it, so a watcher pass cannot post one that was lost.

## Job containers

Intakt runs a build job and the check before a push ([below](#the-check-before-a-push)) in a container of its own; so do the `claude_code` reviews of an install that sets `INTAKT_CONTAINER_ENGINE` (see [Job images](#job-images)).

Each job gets a fresh container that is thrown away afterwards: its system files cannot be changed, it works in a scratch area that is gone when it ends (its home folder and caches live there too, so every job starts clean), the inputs it is given are read-only, and the only thing it can hand back is what it leaves in its own output folder, which no other job can see.

It gets none of Intakt's keys or tokens, except that a Codex review job gets a read-only copy of the login of the account it runs on ([Job images](#job-images)). It has its own memory and CPU limit, so a job that runs out of memory is stopped alone.

What a job hands back is bounded too: at most 1000 files and 16 MiB in total, so a job that writes more fails instead of exhausting Intakt's memory. One file is an exception: a build's record of what its session said is left out when the rest fits only without it ([Running a build](#a-conversation-left-out)). An image that declares volumes is refused, because a job could write into them.

The ledger records how each job ended (`job_ended`): `exited` with its exit code, `oom` when its memory limit stopped it, or `timed_out` when it ran past its time and was stopped (a job that runs out of memory just before it is stopped still counts as `oom`).

A container that keeps running even after it was stopped fails the job: no end is recorded, and the container is removed.

A probe job has no network at all. A job that needs to download (the check before a push names the package registries; a build names the AI company's address and the package registries; a review job names the AI company's address alone) gets a short list of host names it may reach, and nothing else: it sits on a network of its own whose only way out is a proxy of its own, and the proxy lets through only `CONNECT` tunnels to port 443 of the hosts on the list; it does not check that what runs inside a tunnel is encrypted. Everything else is refused: another host, an address, plain HTTP or another port. The job cannot reach other services on the Docker machine either, except one published on port 443 at an address a listed host name resolves to; for the dashboard this is an accepted risk of the [threat model](../design/05-architecture/14-threat-model.md). The job starts only once its proxy is ready; a proxy that stops, reports itself unhealthy or is not ready within 30 seconds fails the run before the job starts. Each refused request is written to the ledger as `job_egress_refused` with the method and what was asked for (for example `CONNECT outside.example:443`), each one once and at most 20 per job. Host names on the list are exact and lowercase, without wildcards; a list with an address, a wildcard or a port is refused before the job starts.

What a build or a check asks of its own container (`localhost`, `127.0.0.1` or `::1`) does not go to the proxy, so a test there reaches a server it started itself.

When what a build or review job asked for holds the login it signed in with, the ledger shows `[redacted]` in its place.

Before its own command, every job checks that what it was told it can do works: it writes a small file into its output folder and its scratch area and reads it back, checks that each input it was given can be read, and, for a job with a host list, that each host on the list answers through its proxy (this needs `curl` in the job's image). Each check is written to the job's log with a mark that is new for every run, for example `intakt-start-check 3f9c…: input: /input/memory is not readable`. When a check fails, the job still runs, but in a reduced mode: its log says `reduced mode:` with the failed checks, the job itself finds them in `INTAKT_REDUCED_MODE`, and the ledger gets one `job_start_check_failed` event per failure with the check (`output`, `work`, `input`, `egress`, or `log` when the check's lines in the job's log are missing or damaged) and the reason, at most 20 per job. Intakt reads the result from the job's log before the job's container is removed, and only the lines with that run's mark up to the `full mode` or `reduced mode` line count. The job's command never sees the mark, so nothing the job writes or prints can turn a failed check into a passed one; if the check's own lines are lost (say Docker's log settings rotate them away while the job floods its log), the check counts as failed. A job whose output folder cannot be written is recorded as an `output` failure. The job image needs `/bin/sh`; its own entrypoint is not used.

The proxy comes from its own image, which belongs to the release. Intakt builds it on the machine that runs Docker when the first job needs it, and again after an update that changes it ([how](../architecture/job-containers.md#the-proxy-image)). That job starts a few minutes later. You build nothing.

The build downloads from Docker Hub and Debian's mirrors. When it fails, a build or check job fails with the reason and the exact `docker build` command to run by hand, and the next job tries again.

Reviews that run in a container wait instead. While the image is missing, no round with such a reviewer starts: `intakt:review`, the MCP tool and the dashboard's button say so and name the command, a watched pull request stays due, and such a queued reviewer is asked again after a minute. A round whose reviewers all run without a container starts as usual. A background worker builds the image meanwhile. Start a refused review again yourself.

While the image is missing and a configured reviewer can need it, the board shows **Reviews in containers wait** with the same command and a button that copies it, also before a review asked to start. Run it in a checkout of this release on the machine that runs Docker; the log says why Intakt's own build failed.

The banner is gone at the next load once the image is there. When Docker does not answer, the banner gives that reason and no command ([what to do](../user/08-when-something-goes-wrong.md#the-board-says-reviews-in-containers-wait)).

Every image is named `intakt-egress-proxy:<digest>`. Images of earlier releases, and one you built by hand before as `intakt-egress-proxy`, stay on the engine unused; remove them with `docker rmi`.

An automated build and a Claude Code review job sign in through this proxy. No real login has been tried there yet: do [the owner's check](../architecture/job-containers.md#the-owners-check) before the first build or Claude Code review job. Intakt does not wait for it.

Use Docker Engine 25.0.5 or later: older engines answer DNS lookups for outside names even on a network without a way out.

Intakt needs the Docker Engine's socket at `/var/run/docker.sock` for this. Without it a job fails with `The Docker Engine is not reachable: there is no socket at /var/run/docker.sock.`

Containers are removed when their job ends, with the job's proxy and network. If Intakt itself crashed while jobs ran, their containers and networks are removed before the next job starts (`job_container_removed` and `job_network_removed` in the ledger).

The Docker image also runs the sweep below at every start with `INTAKT_CONTAINER_ENGINE=docker` (in the environment or `.env.local`), before its workers start, so jobs a restart, an update or a host reboot cut off leave nothing behind. A job another running Intakt process holds is left alone. When the engine cannot be reached, the start prints the reason and stops, and the restart policy tries again. With the variable empty, as on the demo, no sweep runs.

Each job's container, proxy and network carry this install's id, made at its first start and kept in `var/data/install-id`, so two installs of this version on one Docker Engine never remove each other's jobs.

Jobs from before the id existed carry no id, so no automatic cleanup touches them: during an update another install on the same engine may still be running such a job. Once every install on the engine runs this version, remove them once with `php bin/console intakt:job:sweep --legacy`, which takes them as well, still only while no running job holds them.

An older install, from before the id existed, does not know about it: its cleanup removes every job container, proxy and network on the engine whose job its own process does not hold, so it can remove a running job of an updated install.

On a shared Docker Engine, stop the workers of every older install (or let them finish their jobs and stop) before an updated install starts jobs there.

Keep those older installs stopped, with no restart and no manual sweep, while updated jobs run: an older install that starts again sweeps at start even with no workers.

The same holds when you roll back to a version without the id: stop the workers of every install of this version on that engine (or let them finish and stop) before the older version starts, since it cleans up as it starts.

When two installs run a job of the same name at once, Docker refuses the second one. Keep the file: when it is damaged, the sweep at start and every job stop with a message naming it.

To clean up at once, run:

```
php bin/console intakt:job:sweep
```

It prints one line per container it removed and a count, for example `1 orphaned job containers removed.`, and leaves the containers of jobs that are still running alone. When the engine cannot be reached it prints the reason and exits with 1.

### Job images

The image a project's jobs will run in comes from the project's last commit (files you have not committed do not count), from the first of these it has:

1. `.devcontainer/devcontainer.json`: its `image`, or the Dockerfile its `build` names (comments and trailing commas are fine; a compose setup is not supported yet).
2. A `Dockerfile` at the top of the repository, used as it is.
3. Only `composer.json`: Intakt writes the Dockerfile itself, with the PHP from `config.platform.php` (a three-number version exactly; a two-number one such as `8.4` is a minor, and `require.php` then picks the patch by the rule below) or else the newest of PHP 8.5, 8.4, 8.3 and 8.2 that `require.php` allows (its latest patch only when `require.php` allows every patch from the newest one Intakt knows was released, such as 8.4.25, to the end of that version, otherwise the highest allowed patch up to that known release, or the lowest allowed one above it, so `8.4.1` gives 8.4.1 and `>=8.4.1 <8.4.20` gives 8.4.19; the same applies to a minor from `config.platform.php`, and for a minor with no known released patch it is the latest patch when the last allowed range runs to the end of that version, otherwise the highest allowed patch), Composer, every `ext-*` extension under `require` and `require-dev`, and fixed versions of the Claude Code and Codex command-line tools.

A job never gets another PHP: when `composer.json` names no PHP version at all, no image is built, whatever else the project has. The build itself is not network-free: steps that come from the project (its Dockerfile, or the base image a devcontainer names) run on the engine's host with the engine's default network, without Intakt's egress controls (see the [threat model](../design/05-architecture/14-threat-model.md#job-image-build-inputs)). After the build, when the project has a PHP profile, Intakt starts the image once without network and asks its PHP for its version and extensions; an image whose PHP does not match `composer.json`, or that lacks an extension, is refused with the version or the extension's name. An extension that cannot be installed fails the build with `missing PHP extension: <name>`.

An image whose check job failed its start check (for example `work`, when the job could not write its work area) is refused too, because that check job's answer cannot be trusted. The error names the failed checks, also when the check job then failed. When the check's lines in the job's log are missing or damaged (`log`), the error says the result could not be verified instead.

```
php bin/console intakt:job:build-image path/to/checkout intakt-job/my-project:main
```

It prints where the image comes from, the build's output, and for example `Image intakt-job/my-project:main (sha256:...) built: PHP 8.5.12 with every required extension.`, with the id of the image this build made: the check ran in that image, even if another build has since given the tag to its own. To see where the image would come from and the Dockerfile Intakt would write, without building, run `php bin/console intakt:job:plan-image path/to/checkout`. On any failure both print the reason and exit with 1. What goes to the engine depends on where the image comes from. With your own Dockerfile (the one at the top of the repository, or the one a devcontainer's `build` names), the committed files go to the engine as an archive streamed from a temporary file, so a large repository needs disk space in the system temporary folder for the time of the upload, not memory. With a Dockerfile Intakt writes (the generated image, or a devcontainer that names an `image`), only that Dockerfile is sent, and the size of the repository does not matter. In both cases the temporary file is deleted as soon as the engine has received it, and also when the build fails. It needs the Docker Engine's socket like the jobs do, and the Docker machine must reach Docker Hub, Debian's package mirrors and the npm registry for a generated image. Nothing builds images on its own yet, and images are not rebuilt when the project changes.

A review job will run a reviewer's command-line tool, which your own Dockerfile or devcontainer image may not have. Add `--kind=review` to either command to get a review job's image: your Dockerfile (or the devcontainer's `image`) followed by Intakt's steps that install `curl`, `git`, Node.js and the Claude Code and Codex command-line tools with `apt-get` and `npm`, so the image's last stage must be Debian or Ubuntu based. A generated image has them already and stays as it is. A Dockerfile that sets `# escape=` to a backtick in its parser directives at the top (also after another directive such as `# check=skip=all; error=true`; an ordinary comment such as `# maintainer=Example Team` ends the directives, so a backtick line after it is a comment), or whose last line ends with a backslash that continues it (an escaped backslash, `\\`, does not), is refused with the reason.

The review image's steps end by removing file capabilities from every program in the absolute folders on its `PATH`. A job runs without capabilities, and a program that carries one, such as FrankenPHP's `frankenphp`, could not start there. The build fails if a program keeps one.

If the boot gate says main does not boot and its log shows `exec: /usr/local/bin/frankenphp: Operation not permitted` (or another program), there are two causes. Either the review image was built before that step, or a program on its `PATH` carries a file capability the build did not remove. Build it again with the same `--kind=review` command.

If that build stops with `file capabilities left on: <files>`, `setcap failed on <file>` or `getcap failed on <file>`, the image's `setcap` or `getcap` did not work on that file: fix it in your Dockerfile and build again.

Give each project the image its review jobs run in (the build lane's builds run in it too), in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names), and run `php bin/console cache:clear`:

```yaml
projects:
    alpha:
        review_job: { image: intakt-job/alpha:review }
```

A `review_job` section without an `image` stops Intakt from starting. The same image is the one a pull request head of the project boots in (see [Checking that an install boots](#checking-that-an-install-boots)); Intakt adds Composer to it when your own Dockerfile has none. A review job runs one reviewer on Claude Code (it may reach `api.anthropic.com` only) or Codex (`chatgpt.com` only), with 4 GiB of memory, 2 CPUs and at most 30 minutes.

A job gets less when the reviewer's hour has less left, minus 5 minutes to set the job up, and no second job starts once only those 5 minutes are left. Intakt starts review jobs for Claude Code and Codex reviewers; a reviewer on an API key reviews inside Intakt.

A Codex reviewer in a review job reads no file of the checkout: it is given the diff of the change in its prompt (and, when that diff is cut, the diff reader below) and answers with a `cited` list of the lines it read, each as a file, a line number and a side: `added` (the number in the changed file) or `removed` (the number in the old file).

Its `approve` (or `changes` with only P3 findings or claims that a name, file or test is missing) counts only when one cited line is a line the diff adds or removes on the side it names, or the file and line of one of its findings is a line the diff adds. An unchanged line never counts. Otherwise its verdict becomes `blocked` with the reason that it cited no line the change adds or removes.

The job signs in with the login of the account it runs on, and of no other account. For Claude Code that is its token (`CLAUDE_CODE_OAUTH_TOKEN`, or the account's own variable), which stays in the job's [proxy](#running-intakt-in-docker-with-job-containers): nothing the reviewer runs can read it. A Codex job gets a read-only copy of its login file, and its reviewer gets no tool that shows it. Intakt removes that login from what the job hands back.

Reviews use review jobs only when you set `INTAKT_CONTAINER_ENGINE=docker` (in `.env.local`, for the Docker Engine at `/var/run/docker.sock`). Each Claude Code or Codex reviewer then gets a fresh clone of exactly the commit under review, holding no other commit, mounted read-only into its job. The job's answer is read and checked like any reviewer's answer, and the clone is deleted when the job ends.

With a container engine set, a Claude Code or Codex reviewer of a project without an image, or whose job fails, is recorded as failed.

When Docker itself failed the job, for example because the job's proxy did not get ready within 30 seconds, the review says only `failed with an unexpected error`. The cause is in two places, with the job's login replaced by `[redacted]`:

- [The log](#the-log) has a warning, `The container engine failed the review job of <project>: <reason>`, which also names the reviewer.
- `php bin/console intakt:ledger:events` shows the same `reason` beside the `failure` in the reviewer's `reviewer_failed` event and in the `usage_recorded` event that ends its call.

For example: `The egress proxy intakt-egress-review-<id> did not get ready, because it was still starting after 30 seconds; the job was not started.` When Docker then refused to remove a container too, the reason goes on with ` Then: ` and that refusal. When the network was out right after, the reviewer waits instead of failing, so there is no `reviewer_failed` event; the other two still hold the reason.

A job that runs out of time or memory, or whose tool exits with an error, fails its reviewer at once with a short fixed reason, also while the network is out, and is not tried again. A rate limit or a quota that ends a job counts the same, because waiting for a cooled-down account applies only to reviewers inside Intakt for now.

A job whose tool exits cleanly without an answer Intakt can read is tried once more in a new job while time is left.

With `INTAKT_CONTAINER_ENGINE` left empty, as on the `docker compose` demo, reviews run inside Intakt as before, with the read-only review tools and without probes, and the review's output says so on its `probes:` line ([Reading a verdict](#reading-a-verdict)). Any other value is refused when a review starts, and the reviewer is recorded as failed.

The script a review job runs is `docker/job/review.sh`. Before it starts the reviewer's tool (Claude Code with file reads only, or Codex with its shell and other tools switched off), it checks that the reviewer gets exactly the commit under review and cannot change it:

- the checkout must be a real folder, not a link;
- every file and folder of it must be read-only;
- the checkout must be at that exact commit, with no changed, deleted or extra file (files your `.gitignore` ignores, such as `vendor/`, are fine, and so is the one diff file described below);
- and with no repository setting or local attributes file beyond what a fresh clone writes.

A folder the commit holds as a submodule must be empty, as a fresh clone leaves it, so nothing can hide there or run from there; a submodule whose path has a control character, a double quote or a backslash is refused.

Files are compared byte for byte, so a project whose `.gitattributes` makes git rewrite files on checkout (`ident`, `eol=crlf`, `working-tree-encoding`, or a `filter` such as a Git LFS smudge filter) is refused even when nothing changed.

No hook in the checkout's `.git/hooks` runs during the checks, and no attributes file outside the repository (in your home folder or the system's) is read. It also checks that the job has its proxy and host list and passed its start check, and makes sure nothing bypasses the proxy.

The checks need git 2.40 or later in the review image: Debian 12 and Ubuntu 22.04 install an older git, so with one of them as your image's last stage every review is refused (`refused: the checkout checks need git 2.40 or later, found: git version 2.39.5`, say); Debian 13 and Ubuntu 24.04 are fine.

If any check fails, the reviewer never starts, and the job's `review.log` says why, for example `refused: the checkout differs from the head`. Only when `review.log` itself cannot be opened does the job end with exit 1 and no reason.

When the diff of a Claude Code or Codex reviewer's lane is over 100000 bytes, its prompt shows the first 100000 bytes and Intakt writes the whole diff, inside the same untrusted-text markers as the prompt, into a file at the root of the clone, named `intakt-diff-` plus 32 hex digits plus `.diff`. The cut notice after the diff names that file.

Intakt gives no such file to a review whose task alone is cut.

The script allows that one regular file, with exactly that name, for Claude Code, which reads it with its own `Read` tool, and for Codex when it is also given the diff reader.

It refuses another name (`the diff file name is not one Intakt gives`), a missing file, a link or an empty folder (`the diff file is not a regular file`), a path the commit holds (`the diff file is a path the head holds`) and any other extra file, as before.

Codex has its file tools off, so a Codex job given a diff file gets the diff reader instead: `docker/job/read-review-diff.mjs`, which Intakt mounts read-only into that job alone and Codex starts with the review image's `node`, beside the probe tool when the review has probes. Its one tool, `read_diff`, takes no argument and returns that one file whole; another tool or any argument, such as a path, is refused.

The Codex prompt names the file and tells the reviewer to read the part left out with `read_diff`; it still answers with its `cited` list.

The job is refused before Codex starts when the reader is missing (`a diff file for codex needs the diff reader`), unreadable (`the diff reader cannot be read`) or the image has no `node` (`the image has no node`).

An `approve` of a review whose diff was cut counts only when the job's own record (never the model's text) shows one whole, uncut read of that file, and partial reads never add up:

- for Claude Code, the CLI's result for the `Read` call must show the file from its first line through its last;
- for Codex, the CLI's event for a completed `read_diff` call of the `intakt_diff` server, without an error, must hold one text that is byte for byte the file Intakt wrote, and come before the answer. A started or failed call, a result marked as an error, cut short or split into several parts, a call after the answer, and lines the answer cites do not count.

The job raises Codex's limit on a tool result in the model's context (`tool_output_token_limit`) so that a result the log holds whole reached the model whole; a diff over 1 MiB is logged cut and stays refused.

Without that read, or when the task was cut too, it stays `blocked` with `cut-approval`. A Codex approval that passes this check still needs a cited changed line, as above.

A `codex` reviewer in Intakt's own process gets no diff file. When only its diff was cut, its approval counts once its CLI's own events show a successful `read_file` call through the round's review server for every file the diff changes that the head still holds, under the path the diff names.

Its prompt lists those files, in several lists when one would pass 100,000 bytes, so none is cut off. Intakt raises that CLI's limit on a tool result in the model's context (`tool_output_token_limit`) too, so a file read whole reached the model whole.

A skipped file, a refused or failed read, a read on another server, a changed text file over 100,000 bytes (the server answers it only in part) or a cut task leaves it `blocked` with `cut-approval`.

### The review size limit

The largest change the review lane takes, as a number of characters. A pushed head whose whole change measures more is neither reviewed nor sent back: it goes to the Maintainer for a split ([how it is measured](../architecture/lanes.md#size-screening-of-a-pushed-head)).

Every new head is measured again, always as the whole change against the base branch. So a rework can take a pull request past the limit, and a later push that makes it smaller gets its review. A merge of main that [landing](#landing-approved-heads) pushed is measured only when it does not land.

`php bin/console intakt:lanes:handed-over` lists such a head, and the ledger records `head_split_requested` with its size and the limit. No build or review starts for it and it is not held. In [reviewer-for-loop mode](#reviewer-for-loop-mode), the pull request shows the size and the limit too. Split the pull request, or raise the limit and put the head back with `php bin/console intakt:lanes:handed-over <project> <change>`.

Each project can set its own limit in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names). Run `php bin/console cache:clear` after a change:

```yaml
projects:
    alpha:
        review_size_limit: 350000
```

A project without `review_size_limit` has the limit of 200000 characters. The value must be a positive whole number: `0`, a negative number, a fraction or text such as `abc` stops Intakt from starting, with `The review size limit of this project (review_size_limit) must be a positive whole number of characters of diff, for example 200000.` A project named with digits only, such as `2024`, keeps its own limit like any other.

### The weekly share

Each project can set its share of the build lane's week as `weekly_share`, a whole number from 0 to 100, in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names). Run `php bin/console cache:clear` after a change:

```yaml
projects:
    alpha:
        weekly_share: 60
    beta:
        weekly_share: 40
```

A project without `weekly_share` has 100. Shares are weights: 60 and 40 give alpha three builds for every two of beta's: a free build slot goes to an urgent task (label `priority:urgent`) first, otherwise to the project furthest behind its share, counted in builds started since Monday 00:00 UTC; an urgent start counts toward the share too. A share of 0 keeps the project out of the build slots. Reviews do not read the share yet.

Any other value stops Intakt from starting, with `The weekly share of this project (weekly_share) must be a whole number from 0 to 100, for example 40; 0 starts no build for it.`

The share is read and checked at start. A project named with digits only (for example `0`) is read by that name, also when it is the only project.

### The in-flight limit

Each project can cap its open pull requests with `heads_in_flight`, a whole number of 0 or more, in the same file. Run `php bin/console cache:clear` after a change:

```yaml
projects:
    alpha:
        heads_in_flight: 4
```

A project without `heads_in_flight` has the number of build slots (`intakt.build.slots`) as its limit; 0 turns the limit off. While the project's open pull requests reach the limit, a free build slot starts no new task of it and goes to another project; a rework and a merge of main still start.

At the limit, a new task may still start while the pool's expiring room is above one typical build for each new task started past the limit and still running, plus one. Such a start is recorded in the ledger as `started_on_expiring_room`, together with the start, and logged; when the ledger refuses the record, the task does not start until a later fill can record it.

Intakt measures that room from your accounts' [weekly use](#measured-use-of-subscription-windows). While it is unknown, the limit holds. Nothing reads the weekly use from Claude yet, so today it is always unknown.

The count takes every open pull request of the project, whoever opened it and whatever its branch is named. Drafts are not counted, so turn a pull request into a draft to park it. When the count cannot be read, or cannot be recorded while no older count is on record, no new task of the project starts, unless the limit is 0.

A free build slot takes a first count of every project after asking for work, also of one with no task ready or a weekly share of 0. A project that count let through may be counted again before one of its new tasks starts. Counts are read only while at least one project has a weekly share above 0, because otherwise no slot asks for work.

Only a count that could be read is recorded in the ledger as `heads_in_flight_counted`, also with the limit at 0, and the project page shows the newest one against the limit, for example `3 of 4 open pull requests`, or `3 open pull requests, no limit`. To go back to the earlier default, set the limit to twice the review cap.

While the count holds new tasks, the line also says `expiring room let a new task start past the limit` if a build that started on expiring room still runs. It goes when that build ends or a newer count is below the limit, and a later walk that starts nothing past the limit does not remove it. While the room is unknown, as it is today, no task starts that way.

Any other value stops Intakt from starting, with `The limit on open pull requests of this project (heads_in_flight) must be a whole number of 0 or more, for example 4; 0 turns the limit off, and leaving it out sets it to the build slots.`

### The check before a push

Intakt never trusts a Developer's own run of the checks. Before anything is pushed, it checks the bundle a build returned (as `intakt:hand-back:check` does, secret scan included, see [Hand-back checks](../architecture/hand-back.md); it takes no `--credential-env`, so it redacts no mounted credential, and no pull request text, so it neither scans one nor records a send-back or hand-over) and then runs the project's check on it in a job container:

```
php bin/console intakt:check:run var/mirrors/my-project.git my-task-branch build.bundle intakt-job/my-project:main
```

The arguments are the project's mirror, the task's branch, the bundle and the project's job image ([Job images](#job-images)). The command uses the mirror as it is, so run `intakt:mirror:update` first to check against the latest main.

The job clones the mirror afresh and applies the bundle on the task's branch. The mirror need not belong to the job's user: the job trusts that one repository for its clone only, and passes that exception on git's command line only, never in a configuration file.

When main (the commit the mirror's `HEAD` points to) has commits the branch lacks, the job then merges the branch into main inside its clone, as GitHub's CI merges a pull request, and checks that merge; the bundle stays as it is. That merge reads no git settings of the job image or the job's environment (merge options, signing, hooks, attributes outside the repository), as GitHub's merge reads none of yours; the repository's own `.gitattributes` still counts.

Two kinds of failed merge end the check before any step runs:

- A branch that conflicts with main (git reports a conflict) fails with `the branch conflicts with current main, so the check ran no step`.
- A merge that fails without a reported conflict fails with `git refused to merge the branch with current main without a conflict, so the check ran no step`. Git can refuse it (for example for a branch with no history in common with main), its commit can fail, or it can leave no merge commit.

Then the job runs `composer install` and then `bin/check --fast --skip=tests` in that clone: every gate of the fast check but the tests, which are left to CI on the pushed head. Nothing from the build's own folder or downloads is reused. It may reach Packagist and GitHub's archives only. The job may start with a saved copy of the libraries installed for the same lock files, checked against its PHP version first; otherwise it installs them itself.

The analysers start from a copy of what an earlier check of main found out ([The check of main's head](#the-check-of-mains-head)). The check's output names main's commit and the copy's age in minutes, or says that none was found.

While a check runs, that copy sits in a folder of its own under `var/gates-cache-runs` and goes when the check ends. When Intakt is killed in the middle of a check, the folder stays until the next check of another commit removes it. The folder of a check that still runs is never touched, so there is nothing to clean up by hand.

`--check-command="make check"` runs your own command instead. It has to install what it needs itself, and it gets no such copy.

The result comes back only through the job's output folder; a job that leaves no clear result there, runs out of memory or runs out of time fails the check.

Checks of heads with the same `composer.json`, `composer.lock` and PHP version share one saved dependency install. A branch that lacks commits of main shares one only when main has the same two files; otherwise its check installs itself. Intakt keeps them in `var/dependency-snapshots`, which only Intakt itself writes (no build gets it, and each check mounts only its own saved install, read-only, and copies it into its own checkout as writable files). It keeps the 10 installs used most recently (`intakt.hand_back.dependency_snapshot_count` in `config/services.yaml`, at least 1) and never removes one a check is using, so it can hold more while checks run and until the next time it saves or hands out an install after they end. If Intakt is stopped while it removes an install, no check ever gets the half-removed copy, and Intakt clears it, with any other leftover of that removal, the next time it saves an install or looks for one (even when it finds none). The rule for which projects may share one is in place too: a project may share an install only when its lock file pins every package's contents. A project is not allowed to share (it then installs for each check, and the check does not fail for this) when its lock holds a package from a local folder (a `path` package, in any letter case), an archive without a checksum (unless its `https` address ends in its own locked commit id), a source locked to anything but a full commit id, a malformed checksum, mirrors, a local or unknown address, a Composer plugin or installer other than `symfony/runtime`, or when your `composer.json` defines a `pre-package-install`, `post-package-install`, `pre-package-update` or `post-package-update` script or is not valid JSON, or when, after Composer ran, a package that was cloned from source is not at the commit the lock names or cannot be checked (a different commit, a `.git` that is missing, a link or a file, a `.git/commondir` file, a source that is not git, or a folder Composer recorded outside the vendor folder). Intakt looks for each clone where Composer recorded installing it, so a package name with capitals or a `target-dir` is checked too. The reason is one line naming the package, file or script; it never shows the refused address, since an address can hold a password.

Before the job starts, Intakt compares each file the change touches with the version the branch started from. A file that keeps less than a fifth of its size and loses more than 50 lines (a removed file counts too) stops the check at once, with the file named, unless the task's plan names it as removed or rewritten: pass each such path with `--rewritten=<path>`. A file the change replaced with a submodule counts as emptied. A file that is only moved, or one that main shrank, is fine; a file moved to a new path and then rewritten is covered by naming its new path. A named path covers one file only: the file that was at that path when the branch started, or, for a path the change created, the file that is there at the end and the path it came from. Moving another file onto a named path does not cover it, and a file that passed through a named path on its way to another path is still checked under that path. A file moved onto a named path that the change then removed and created anew is not covered either, because the new file there is another file.

It prints any lost files (`lost docs/guide.md: 120 lines to 1`), the last 40 lines of the check's output, and `passed` (exit 0) or `failed:` with the reason and, for a failed command, its exit code (exit 1). A refused bundle prints `refused:` and the reason. A mirror that holds an `info/attributes` file (git reads it on top of every other attributes source, so remove it) is reported as one error line with exit 1, and so is a job event the ledger could not record. Without Docker it fails with `The Docker Engine is not reachable: there is no socket at /var/run/docker.sock.` Nothing runs this check on its own yet: the push and the build lane will.

A build's pull request text has its own check: it must name every Evidence item of the task, and its body must stay at or under 4000 characters, so reviewers can read it quickly. The first line is the title and is left out: a reference there does not count, and the cap counts only the body below it.

```
php bin/console intakt:check:pull-request-text task.md pull-request.md
```

The first file is the task's text, the second the `pull-request.md` the build wrote (the title on the first line, then the body). Run like this, the check only reports and records nothing. The Evidence items are the top-level list items under the task's first Evidence heading (`## Evidence`, a heading with more words such as `## Evidence (for this part)`, or `Evidence:`), counted in order as E1, E2, and so on; an introduction line under the heading is fine, and lines indented below an item belong to it and are not items of their own. The list runs to the next heading; a heading indented below an item, in line with the item's text, belongs to that item and does not end the list, and an Evidence heading inside an item (an example in the task) does not start it. Under a plain `Evidence:` label the list also ends at a new label (such as `Acceptance:`) or at an unindented paragraph after a blank line. An item whose bullet line is empty, with its text on the next line, counts too. A tab after the bullet works like spaces up to the next tab stop of four, also when a code block opens right after it: indent that block's lines with a tab or four spaces. A code block opened after a marker such as `10. `, or on a later line of that item, may open and close at the indent of the item's text. A list inside a code block or an HTML comment is not counted, and a code block opened below an item ends with that item even when its closing line is missing. The body must name each one, such as `E2`; `E10` does not count as `E1`, and a mention in the title, only inside an HTML comment, or on a code block's opening line (after its backticks or tildes, such as ```` ```E1 ````) does not count, because none of these is shown. Comment markers inside inline code (`` `<!-- E1 -->` ``) are shown as text, so that mention counts; a backtick written as `` \` `` opens no inline code, and inline code never runs past its paragraph: it ends at a blank line, a heading (also one underlined with `===` or `---`), a horizontal rule, a code block line, the next list item or a line that starts an HTML comment. A body over 4000 characters is refused for its length alone, before its mentions are read. An item the owner proves still needs its line. It prints `passed:` with the number of items and the body's length (exit 0), or `failed:` with the reason, the missing items (`missing: E2, E3`) and the body's length (exit 1). `fixtures/sample-repository/pull-request-text/` has a sample task with a complete and an incomplete text to try it on.

`intakt:build:task` runs this check on its own after a passed check job, as a round that counts the task's misses on the project's mirror and the task's branch. A first miss stops the build at its `pre_push_check` step with `the pull request text is sent back to the Developer:`, the reason and the missing items; nothing is pushed and the build's commits are kept.

When the task's previous text was sent back too, the miss goes on to the push and the Code reviewers instead of back again. A pass, or a hand-off to the Code reviewers, starts the count again. This count is separate from the hand-back check's.

Each outcome is recorded in the ledger (`pull_request_text_passed`, `pull_request_text_sent_back` or `pull_request_text_to_reviewers`, with the repository, the branch, the reason, the missing items and the body's length, never the text; see `intakt:ledger:events`).

To run that round by hand, add the repository and the branch: `php bin/console intakt:check:pull-request-text task.md pull-request.md mirror.git task-branch`. It then prints `failed, sent back to the Developer:` or `failed, handed to the Code reviewers:` and records the outcome, so it counts toward the task's one go-back just like a build's check: a manual miss followed by the build's own miss sends the build's miss to the Code reviewers.

A ledger that does not take the line or cannot be read, a lock that cannot be taken, a repository that does not exist, and a repository given without a branch are errors and exit with 1.

### The check of main's head

Checks start faster when they can reuse what the analysers found out on main. This command runs the analysers on main's head in a job container and keeps their results:

```
php bin/console intakt:mirror:update my-project https://git.example.com/my-project.git
php bin/console intakt:check:main var/mirrors/my-project.git intakt-job/my-project:main
```

The arguments are the project's mirror and its job image ([Job images](#job-images)). The command checks the commit the mirror's `HEAD` points to and uses the mirror as it is, so the first line fetches the latest main. That commit stays the one checked, also when main moves while the job starts.

The job runs `composer install` and then `bin/check --only=cs,phpstan,rector`, which reads every file and runs no tests. It has the limits, network and saved dependency installs of [the check before a push](#the-check-before-a-push). It needs no branch and no bundle, and it merges nothing.

So `passed` means that these three gates passed, not the whole check. To learn whether main passes everything, name the whole check yourself. Such a run keeps no analyser results:

```
php bin/console intakt:check:main var/mirrors/my-project.git intakt-job/my-project:main --check-command="composer install --no-interaction --no-progress && bin/check"
```

Without `--check-command`, Intakt keeps what the analysers found out in `var/gates-caches`, also when one of them fails. When one did not finish, it keeps nothing. It keeps the newest 3 of each project, and longer any that a running check uses. Later checks start from a copy of them, and only a check of main ever saves one. When Intakt itself runs in a container, mount `/app/var/gates-caches` at the same path ([the folders](#running-intakt-in-docker-with-job-containers)).

It prints the last 40 lines of the check's output, then `passed` (exit 0) or `failed:` with the reason (exit 1). A path that is no folder, or a repository without a commit on main, is one error line with exit 1, before any job starts.

Intakt also runs this check on its own. Every five minutes it looks whether main moved, and checks its new head when the saved results are older, one project at a time. The check keeps one queue worker busy while it runs. This needs a `review_job` image and a GitHub repository for the project. A main with a failing gate is checked too, once per head.

On an install from a clone, keep `php bin/console messenger:consume scheduler_main_check` and `php bin/console messenger:consume async` running.

## Measured use of subscription windows

Intakt can keep, for each AI account, the latest use of its five-hour and weekly windows as the AI company measured it, with the time the window resets and how old the reading is. A reading belongs to its account only: another account, of the same company or another one, never sees it. A reading whose reset time has already passed, or lies further ahead than the window is long, is not kept, and the previous reading stays. The table is created with `php bin/console doctrine:migrations:migrate`.

For the weekly window Intakt also keeps the week's first reading. A reset more than an hour away from the earlier reading's starts a new week, and the earlier week's readings are dropped.

The one-hour comparison is against the earlier reading that would become the week's first. A new reading without a reset time, or an earlier reading whose reset has already passed, also leaves no week's first reading.

From the week's first and latest readings Intakt forecasts how much of an account's week will still be unused at its reset, at the rate the account used it so far. The forecast is unknown when the latest reading is more than 30 minutes old, its reset has come, or there is no earlier reading of the same week, or use fell.

A reading of another reset that arrives late can leave it unknown until the next reading of the week.

Intakt can also keep how much of its account's week each build used: the weekly use read before the job started, subtracted from the newer one read while it ran. The middle value of an account's builds is its typical build. An account without a kept share has none, and never takes another account's.

A build keeps no share, rather than a zero, when one of the two readings is missing or more than 30 minutes old, or when the week reset in between. The share counts everything the account did between the two readings, also work beside the build.

The forecast and the typical build together give the pool's expiring room, which can lift [the in-flight limit](#the-in-flight-limit). Codex accounts do not count, because their room takes no build of a Claude Code tier. For each enabled Claude Code account, Intakt divides the forecast by the account's own typical build, then adds the results up: 65% of a week left at 10% a build is room for 6.5 builds.

An account without a forecast, without a kept share, or whose typical build used nothing adds nothing. When no account adds anything, the room is unknown, not zero.

Nothing reads the windows from Claude or Codex yet, so today no share is kept and the room stays unknown.

From these readings Intakt can decide whether one more call may start on an account:

- No call starts while a window is at or above its ceiling. An old reading still counts until its window resets, since use only grows until then; once the reset time has passed, the reading no longer counts. A reading without a reset time is treated as resetting one window length (five hours or a week) after it was taken: it stops counting then.
- The ceiling of a window is your override in force for that account ([Overriding a ceiling](#overriding-a-ceiling)), else the configured one.
- The start decision itself is only a status; the release moment is reported by the account ranking (the wait when every account is left out, and the recorded pick).
- The release is the first whole second the start decision admits a call with none running: a window's reset (that same inferred reset for a reading without one), the expiry of an override that lowered a ceiling, or the moment the rising pace lifts the short ceiling. One second before it the account is still held, and a reset or expiry within a second counts from the next whole second.
- An account is left out only on a reading of the last 30 minutes, but once one holds it, every reading still short of its reset counts for the release, older ones included, because the start decision refuses on them too.
- A reset in the same second as a raised override's expiry is no release while the configured ceiling of the other window still holds the account.
- A window held only by the weekly pace is released at the first second the start decision admits: its own reset, its weekly reset, another account's weekly reset, the expiry of another account's override of its weekly ceiling (which changes the pool's pace), a reading leaving its 30 minutes, or the moment the rising pace lifts its ceiling, whichever first lets the call start.
- The weekly window is paced: an account's pace is its weekly ceiling times the share of its own week that has passed, counting the current five hours as passed.
- The pace is read over all your enabled accounts, of every provider, with a weekly reading from the last 30 minutes, the decided account's own included. While their summed weekly use is ahead of their summed pace at all, the five-hour ceiling shrinks in the same proportion (for example, a use of twice the pace halves it).
- A weekly reading taken after the moment of the decision (for example one stored for a later time than a replay step) is left out of the pace, so a decision sees only readings that existed at its moment.
- An account behind its pace offsets one ahead only by the size of its gap, so the accounts together can still be ahead. The five-hour ceiling stays unchanged only when the accounts behind fully offset those ahead.
- With no weekly reading from the last 30 minutes on any account, the decided account is paced alone on its own last reading until it resets, since an old reading can show it ahead but never behind.
- With no call running, one call starts below the ceilings, even with no reading or an old one.
- A second call at the same time needs a reading of both windows taken within the last 5 minutes, and both windows more than 10 points below their ceilings (at a ceiling of 90%, a use of 80% is not enough). Without a reading of both windows from the last 30 minutes, only one call runs at a time.
- A reading's 30 and 5 minutes count in whole seconds from when it was taken, so one exactly 30 minutes old still counts.
- Only the account's own readings hold it at a ceiling; other accounts' weekly readings count only towards the pace. Intakt's estimate of what a call will cost plays no part.

Set the ceilings, in percent from 1 to 100, in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names) and run `php bin/console cache:clear`:

```yaml
budget:
    ceilings:
        five-hour: 90
        weekly: 90
```

Both default to 90; a window you leave out keeps it. A value outside 1 to 100 (`.NaN` included), a window name other than `five-hour` and `weekly`, or another key under `budget` than `ceilings` and `prices` (such as the former `shadow_ceilings`, see [Project mode](#project-mode)) stops Intakt from starting and names the key.

The ceilings apply to every account, except where an override of yours is in force. Before each model call and build job the account ranking applies them to the account's readings ([More than one account of a provider](#more-than-one-account-of-a-provider)). Only `intakt:budget:replay` records readings so far; reading the windows from Claude and Codex comes in a later change.

### Cooldowns, pauses and outage notices

Besides the ceilings, Intakt can hold work back in these ways (the tables are created by the same `doctrine:migrations:migrate`):

- **Cooldown of one account:** when the AI company answers that an account's usage limit is reached, that account gets no new call until the reset time the answer gave, even if that is days away. Other accounts, of the same company or another, keep working. An answer whose reset time has already passed, or lies more than a week ahead, cools nothing down.
- **Budget back-off:** no new call starts on any account, but pull requests that are already approved still merge, since merging calls no model.
- **Pause:** the same as a budget back-off: nothing new starts, approved pull requests still merge. A free build slot takes no task ([Running a build](#running-a-build)), and unlike a back-off it also keeps new review rounds and queued reviewers waiting. You place it with `intakt:pause` and lift it with `intakt:resume` ([Pausing and resuming](#pausing-and-resuming)).
- **Failure back-off:** nothing merges, and no new call starts on any account (once calls ask for holds, see below). Intakt starts it by itself for 15 minutes, and only for a fault no single item causes.

  Today these come from the pull requests Intakt watches: GitHub refuses Intakt's credentials (an answer of 401; a rate limit does not count), the disk is full, the lock store fails while a pull request is being locked or unlocked, two different pull requests fail with the same error within an hour, or handing a pull request over to the Maintainer itself fails. The log gets an error naming the reason.
- **Drain:** nothing new starts and nothing merges, so work in progress can finish before an update. A free build slot takes no task, while a running build finishes and the review lane goes on queuing pushed work. You place it with `intakt:drain` and lift it with `intakt:undrain` ([Draining and undraining](#draining-and-undraining)). A drain in effect for more than two hours shows on the Waiting on you page ([The dashboard](#the-dashboard)).
- **Watchdog halt:** while any card of the watchdog stands, the decision answers `halted` for every start and every merge, of every project ([Halting the project](#halting-the-project-and-clearing-your-card)). It does not end by itself: only you clear it.

When several are in effect, the strictest wins: a watchdog halt, then drain, then failure back-off, then pause, then budget back-off, then an account's cooldown, then the ceilings. Each one except the watchdog halt and a [deploy's drain](#draining-and-undraining) ends by itself at the time it was given (your pause also when you resume, a budget back-off also by an [override](#overriding-a-ceiling)).

A free build slot is the one exception to that order: a pause wins over a drain there, so its log line names `pause` when both are in effect.

When no usage reading of an account has arrived for 3 hours, Intakt writes one warning to its log, for example `No usage of account claude_code.main has been read since 2026-11-02T08:00:00+00:00, so only one call at a time runs on it.` It writes it once for that outage, also with several workers; if writing the warning fails, Intakt tries again at the next decision; after a new reading, a later outage gets its own warning.

Intakt also records the outage as a notice, and the dashboard's Waiting on you page lists it until a newer reading of the account arrives (see [The dashboard](#the-dashboard)). Intakt keeps the time of that reading as the end of the outage, so the outage stays off the page even if the reading is removed later.

The reading and the end are saved together: if saving the end fails, the reading is not kept either, the outage stays on the page, and the next reading ends it. Only an outage that ended before Intakt kept these ends can show up again when its reading is removed. These outage notices are not sent to your phone yet; only the kinds listed in [Notices on your phone](#notices-on-your-phone) are.

Only you place a pause or a drain, with `intakt:pause` or `intakt:drain` (below).

Nothing places a cooldown or a budget back-off yet: the AI company answers that place them come in later changes.

A landing checks the holds that stop merges, when its job starts and again right before the push to main: a watchdog halt, a drain and a failure back-off keep the approved head waiting ([Landing approved heads](#landing-approved-heads)). A pause and a budget back-off let it go on.

Before a call to an AI company, nothing checks a hold yet, the failure back-off and a watchdog halt included: only `intakt:budget:replay` (below) reads them for that. The replay reads the cards that stand on your install now, not the ones the scripted day had, so while a card stands every start and merge of the replay answers `halted`.

Two lanes read holds before they start work, though: the build lane reads a pause or a drain to keep free slots free, and the review lane reads a pause. During a pause, no new review round opens and a queued reviewer waits, asking again every minute.

Every review round start (the watcher's, a re-review after a rejected escalation, and the dashboard's button) also reads a deploy's mark: once a deploy finds the install idle, no new round opens until that deploy or `intakt:undrain` lifts its drain. The watcher and a re-review try again later; the button says why nothing started.

To see what Intakt would decide over a day, write a script and replay it:

```
# one step per line: a UTC moment, then the step
2026-11-02T08:00 read claude_code.main five-hour 20 2026-11-02T13:00
2026-11-02T08:00 read claude_code.main weekly 10 2026-11-08T08:00
2026-11-02T08:00 start claude_code.main 0
2026-11-02T09:00 limit claude_code.main 2026-11-02T13:00
2026-11-02T09:00 start claude_code.main 0
2026-11-02T10:00 hold budget-back-off 2026-11-02T10:30
2026-11-02T10:00 merge
```

```bash
php bin/console intakt:budget:replay my-day.txt
```

It prints each line with its outcome (`recorded`, `cooling-down`, `start` and so on), and the outage warnings where they happen. The steps are `read <account> <window> <percent> <reset>`, `limit <account> <reset>`, `hold <drain|failure-back-off|pause|budget-back-off> <until>`, `start <account> <calls running>`, `merge` and `rank <account> ...` (one account or more), which prints the accounts in the order a model call would try them and each left-out account with its cause and when it ends (`tests/Core/Budget/UseCase/ReplayDay/ranked-day.txt` is an example); the replay leaves out a model's pinned-provider cooldowns, so a real call can still wait where the replay ranks an account; an account is written as company and name, such as `claude_code.main`. The replay runs on your database and your ceilings with its own clock, starting at the first line, and undoes everything when it ends, so your install keeps nothing of it. A line it does not understand stops it with the reason. `tests/Core/Budget/UseCase/ReplayDay/scripted-day.txt` is a whole example day.

### Pausing and resuming

Pause the whole install until a time you choose:

```bash
php bin/console intakt:pause "+2 hours"
php bin/console intakt:pause 2026-12-09T08:00
```

The end is required: a time in UTC (`Z`, `+00:00` and `UTC` are accepted, any other zone or offset is refused), or a span from now such as `+2 hours` or `tomorrow 08:00`. An end Intakt cannot read, one that is not ahead of now, or one after 9999-12-31 23:59:59 UTC is refused and nothing is paused. Pausing again sets the new end, also when it is sooner.

While the pause holds, a free build slot takes no task, a slot that already holds one keeps it until its build ends, no new review round opens and a queued reviewer waits, while approved pull requests still merge. The start decision (above) answers `paused` for every account, but nothing else asks it before a call yet, so the other model calls are not held back. The pause ends by itself at its end, or when you lift it:

```bash
php bin/console intakt:resume
```

It says whether a pause was lifted; with none in effect it changes nothing and still succeeds. Resume lifts only your pause, never a drain or a back-off. The pause is stored in the database, so it survives a restart and holds for every worker. It also shows in `intakt:budget:replay` at every step before its end.

### Draining and undraining

Drain the whole install until a time you choose, for example before you stop it for an update:

```bash
php bin/console intakt:drain "+2 hours"
php bin/console intakt:drain 2026-12-09T08:00
```

The end follows the same rules as a pause's end: an end Intakt cannot read, one that is not ahead of now, one in another zone, or one after 9999-12-31 23:59:59 UTC is refused and nothing is drained. Draining again sets the new end, also when it is sooner.

While the drain holds, a free build slot takes no task, a slot holding one keeps it until its build ends, then stays free too, and the review lane goes on. The start decision (above) answers `draining` for every account too, but nothing asks it before a call yet, so calls are not held back.

No approved head merges either. The head in the [landing slot](#landing-approved-heads) waits, gives the slot up after 20 minutes as usual, and has to be handed over again after that.

The drain ends by itself at its end, or when you lift it:

```bash
php bin/console intakt:undrain
```

It says whether a drain was lifted; with none in effect it changes nothing and still succeeds. Undrain lifts only your drain: a pause you placed stays, and so does a back-off Intakt placed itself. Resume likewise leaves your drain in place. The drain is stored in the database like the pause.

A running deploy keeps its drain. Before it lifts anything, undrain takes the deploy lock, `deploy/intakt-deploy.lock` in the install's share directory (`APP_SHARE_DIR`, `var/share` by default, then the environment, so `var/share/prod/deploy/` in production). While another process of the install holds that lock, undrain fails at once with `The deploy lock is busy` and exit code 1, and the drain stays.

A drain takes the same lock before it writes its end, so a drain during a deploy is refused the same way: `intakt:drain` fails at once with `The deploy lock is busy` and exit code 1, and the deploy's drain keeps its end. Run it again once that deploy has ended.

A deploy takes the same lock before it drains and waits up to two seconds for it: one that starts during an undrain drains after the lift, and one that finds another deploy holding the lock fails with `Another deploy is running`.

You run a deploy with the command after `--`; without `--`, nothing is drained and the exit code is 1:

```bash
php bin/console intakt:drain --wait -- <command>
```

It drains the install, waits until no build runs, runs the command, then lifts its drain. An earlier drain of yours, or of a deploy killed while it still waited, is replaced and ends with it. The exit code is 0 only when the command succeeded and the drain was lifted.

Run the deploy where the watcher and the workers run, with the same `var/locks` folder of the install. Sharing the database and the share directory is not enough, because `APP_SHARE_DIR` does not move `var/locks`. The deploy could then take the install for idle while a build runs, and a review or a queued build could start during its final check. See [Where the lock lives](../architecture/lanes.md#a-deploy-closes-review-admission-at-its-final-idle-check).

Once drained, a deploy waits only for builds that run: a slot kept for parked work, such as a rework waiting for its turn, does not hold it up. A build that already has its slot but still waits in the queue does not hold it up either: once the deploy finds the install idle, that build waits, keeps its slot, and starts by itself after the drain is lifted.

After 4 hours, or when you press Ctrl-C, stop it (`SIGTERM`) or close its terminal while it waits, the deploy lifts the drain and exits 1 without starting the command. `nohup` does not change this: to let a deploy outlast its terminal, start it with `setsid` or in a terminal multiplexer.

The command has no time limit, and its drain never ends by itself: no build starts and nothing merges however long the command runs. The command's process group and every process that keeps the deploy's mark end before the drain ends; a process the command detaches with a cleared environment is not tracked.

The command may restart the database server: Intakt opens a new connection to lift the drain. When that lift fails, when Intakt cannot confirm that the processes ended, or when the deploy itself is stopped while the command runs or killed at any time, the drain stays: check what still runs, then run `intakt:undrain`. A drain that stays for more than two hours shows on [Waiting on you](#the-dashboard).

Until you run `intakt:undrain`, or replace that drain with one of your own, another deploy is refused with exit code 1, `An earlier deploy ended without lifting its drain, so its command may still run`, and nothing changes. A deploy killed while it still waited started no command, so the next deploy simply takes over from it.

Your own drain lets reviews go on. A deploy's drain differs once the deploy finds the install idle: from then on no new review round starts until the deploy has ended and that drain is lifted; the head waits in the review queue and starts on a later tick. A time limit or a stop reached during that last look wins, and reviews go on.

While a deploy holds reviews back, a review you ask for yourself (`intakt:review`, the MCP tool, the bench or the dashboard's button) is refused with a message saying so, and a re-review after a rejected escalation starts later.

That hold lives in `deploy/review-admission-closed` beside the deploy lock and names the deploy's exact drain. While the deploy still runs, it holds reviews back whatever happens to that drain (a drain of your own is refused then, as above).

A deploy that lifts its own drain removes that file and reopens reviews; when a deploy ended without that lift, such as a killed one, `intakt:undrain` does. Once the deploy has ended, a drain you placed or place later lets them go on.

If something else stands at that path (a symbolic link, a folder, a file Intakt did not write), or Intakt cannot read it, reviews stay held back, and `intakt:drain` and `intakt:undrain` fail and say why without changing the drain; remove what stands there yourself, as Intakt never deletes or writes through it.

Once that deploy has ended, or you stopped it (also with `kill -9`), the operating system gives the lock up, and drain and undrain work again. A command the deploy started does not keep the lock, even while it runs. When the lock cannot be checked (its folder is a file or cannot be made, or the file cannot be opened), both fail with `cannot be checked` and the reason, and nothing changes: fix the folder and run it again.

### Overriding a ceiling

Record a ceiling for one window of one account until a time you choose. Replace `<until>` with a future UTC time, such as `2030-01-31T18:00:00Z`:

```bash
php bin/console intakt:budget:override claude_code.main five-hour 95 <until>
```

The account is written as company and name, the window is `five-hour` or `weekly`, and the ceiling is a percent from 1 to 100 written in digits with at most two decimals (`95`, `92.5` or `92.25`). A value with more decimals, such as `92.123` or `0.99999999999999999999`, is refused rather than rounded.

The expiry is required and must be a UTC time written exactly as `YYYY-MM-DDTHH:MM:SSZ`, ahead of now. Anything else, an impossible date such as February 30 included, is refused and nothing is recorded. So is an account name longer than 255 characters.

On success the command prints what it recorded and until when, whether it ended the budget back-off, the 5-minute rule (below), and that a crash back-off can still hold the account. Each override is stored in the database (the table comes with `doctrine:migrations:migrate`); a newer one for the same window counts first, and an older one still before its expiry counts again once the newer one expires.

From the second it is recorded until its expiry, the override replaces the configured ceiling of that window for that account, in the start decision, the account ranking and `intakt:budget:replay` (a replay step before that second does not see it); a weekly override also sets the weekly pace.

From the expiry second an older override of that window still before its own expiry applies, or else the configured ceiling. A lowered override's expiry can free the account, and a raised one's expiry can hold it back again.

In the start decision a hold in effect still wins until it ends, because holds are checked before the ceilings ([Cooldowns, pauses and outage notices](#cooldowns-pauses-and-outage-notices)).

The one hold an override can end is the budget back-off: the command ends the one in effect when the override frees the account. That is, at the moment it is recorded, a ceiling held the account and, with the override, no ceiling does. The override must also run for at least 5 minutes from that moment (an expiry exactly 5 minutes later counts). A shorter override, or one that frees nothing, is recorded and ends no back-off.

The back-off ends at the override's placement and the override is stored in one step, so a failed write ends no back-off and stores no override, with one exception (next paragraph).

The exception: when the override has already expired by the time that step is about to finish (only a write stalled for more than 5 minutes can get there), the step is undone and the override is then stored on its own, ending no back-off. A crash back-off (`failure-back-off`), a pause, a drain, and a budget back-off placed after the command looked are never ended, so a crash back-off still holds every start until it ends.

## Summarizing a branch

`php bin/console intakt:change:summarize <branch> [--repository=.] [--base=main]` prints the change summary of a branch of a local repository against its base branch: the short base and head commits, the number of changed files with the added and removed lines, and one line per file (`added`, `modified` or `deleted`). A control character in a file name is shown in a visible form such as `\x1b`, and a backslash as `\\`. A `--repository` that is not a directory, an empty branch or `--base`, a branch the repository does not have, a repository git cannot read, or a repository whose `.git/info/attributes` file exists, prints an error and exits with 1. The summary is what the branch has gained since it was cut from the base branch, not what the base branch gained afterwards.

## Checking whether a verdict still counts

A reviewer's verdict counts only for what it reviewed: the branch's latest commit, the commit it was compared with, the task, the check command and the project's panel configuration, including its quorum policy. `php bin/console intakt:verdict:identity <project> <branch> <task> <check-command> [--repository=.] [--base=main]` prints that identity as one line, `identity` followed by five parts separated by dots (the two commits, then fingerprints of the task text, the check command and the panel). The task text and the command are not shown, only their fingerprints.

Pass a printed identity back with `--reviewed=<identity>` to see whether a verdict given on it still counts:

- `current`: nothing changed.
- `stale: head changed` (or any other changed parts): the verdict no longer counts. A new task text, check command or panel always makes it stale, and so does a new commit, unless one of the two cases below applies.
- `kept-for-untouched-parts: ...`: the verdict still counts for everything the change left alone, and each `review again <path>` line names a file to review again. This happens when the base branch was merged into the branch and git merged it by itself (no conflict to resolve, no other edit in the merge commit), or when the new commits touch only files in the repository's `docs/` folder and the base did not move.

A project without Code reviewers, a `--repository` that is not a directory, a branch the repository does not have, or an identity that is not in the printed form prints an error and exits with 1. Every review round remembers the identity it was started on, and reading its verdicts applies the same rules: a stale round's verdicts no longer count. Nothing reads stored rounds that way yet. `intakt:review` does not read an older round: its own round reviews a snapshot of the branch's head instead (see [Reviewing a branch](#reviewing-a-branch)).

## Checking a new Symfony AI release against the known bugs

`php bin/console intakt:upstream:run` runs every reproduction in `upstream/` and prints the installed Symfony AI versions, then `passes` (the bug seems fixed) or `still fails` for each reproduction, and a count. Add `-v` to see why a reproduction fails. The exit code is 1 while any reproduction still fails. A reproduction counts as `passes` only when its PHPUnit tests ran and asserted something, or when its `reproduce.php` script exits with 0 and prints `REPRODUCTION PASSES` as its last line. One without tests or script, with a skipped or incomplete test, or that runs longer than 5 minutes is reported as `still fails`, and the other reproductions still run. A folder that does not exist, cannot be read or cannot be opened (no execute permission) is an error (exit code 2).

For a bug in Symfony AI, a reproduction folder can also hold a prepared fix for the owner to approve: `fix.patch` (one commit for `symfony/ai`) and `PR.md` (the pull request text as it will be posted), or `COMMENT.md` (a comment for an upstream pull request that already fixes the bug, or for an upstream issue that already covers it). A bug that needs a new upstream issue, in Symfony AI, Symfony or Doctrine, holds `ISSUE.md`: the issue text as it will be filed. The folder's `REPORT.md` says in `## Upstream status` whether a fix pull request is ready or only an issue is right, and why, and ends with a `Status` line after the owner's review (`not filed`, with the reason, for a report that is not sent). Intakt posts nothing upstream: the owner approves each one first. `intakt:upstream:run` ignores these files.

Before a new folder is made, the bug is checked against upstream (the order is in `upstream/README.md`, under "Before a new folder"): the folders already here, upstream's pull requests, the recent commits on upstream's development branch and the next release's changelog, then upstream's issues. Upstream often fixes a bug in a pull request or a commit with no issue. A bug upstream has already fixed gets no folder: the fixing pull request or commit and the first release that contains it are noted instead. The expected form of a report's `## Upstream status` names the pull requests and commits this check found, or "none found" with the date.

Some folders in `upstream/` are probes that pass: they check that Symfony AI and the MCP SDK behave where Intakt relies on them (two models and two MCP sessions in one worker without mixing, structured output cut mid-array, three parallel tool calls on one session). They stay as guards, so a later release that breaks one shows up as `still fails`.

Two probes check how Symfony AI behaves when a provider fails, and both still fail: a rate limit that the provider reports only when the answer is read does not move the call to the next account of a failover, and an agent whose streamed answer is cut off after a tool call reports no token usage for the run. Intakt does not depend on either: it moves to another account through its own cooldowns and reads the usage of each model call itself, so an interrupted call keeps the tokens it spent.

## Asking a model for a verdict

Inside Intakt, the vendor asks the model of a project's capability tier to review a change and gets back a verdict: an approve or changes decision with findings. The reviewer is asked for `approve` or `changes` only; a problem that must stop the change is a finding of severity P1, not a verdict of its own.

A reviewer that still answers `blocked` and names at least one finding is recorded as `changes` with those findings (see [Reviewing a branch](#reviewing-a-branch)); `blocked` stays for the cases where Intakt itself holds a review back.

The model is a reviewer agent: it gets a role prompt, the task, the diff of the change (what it adds, edits and deletes) and the rules of how code reads, and it may read the files of the head under review with the tools described below before it answers. Each finding names the rule it breaks.

The task text, the diff and everything the tools return are marked as untrusted data in the prompt, so text in a task or in the code under review cannot give the reviewer orders. A fence ends only at a closing marker that repeats its own boundary, so a fake closing marker in a file stays data.

A reviewer gave an answer Intakt cannot read as a verdict when it does one of these:

- It keeps asking for tools without answering (30 rounds of requests, however many files one round asks for).
- It makes a malformed tool request (a missing argument, a path that is not text, or a tool that does not exist).
- It answers with something that is not a verdict. That includes a verdict that names finding ids never given for the change, marks one id both fixed and repeated, or gives a finding one of the ids Intakt keeps for its own failed reviews, such as `no-tools` or `reviewer-stopped`.

Intakt asks it once more, in a new conversation with twice the output room, as it does for a call stopped by its output limit. When the second answer cannot be read either, the reviewer fails with the reason "the reviewer's answer could not be read as a verdict", then a colon and what was wrong.

Intakt names the exact problem when it can do so in its own words (a malformed tool request, the limit of tool rounds, finding ids that look like Intakt's ids but were never given, finding ids kept for failed reviews, a blank field or a line number below 1). For an id never given, it says: "the reviewer's answer could not be read as a verdict: the verdict names ids that were not open: F9."

Text from the model's answer is never shown, because it could hold a key. When the exact problem would repeat that text, one of these fixed texts follows the colon instead:

- "the answer's verdict JSON did not parse": the model wrote prose, broken JSON or nothing;
- "the answer was not a single text": the answer came in several pieces of text, or held none;
- "a verdict field had the wrong type or an unknown value", for example a decision Intakt does not know;
- "the verdict had an unknown field" or "the verdict left out a required field";
- "the answer's JSON could not be mapped to a verdict": any other mismatch between the JSON and a verdict;
- "a field failed validation (path withheld)": a value broke a rule, and naming the field would repeat the model's text;
- "the verdict named ids that are not ledger ids": it named finding ids that do not look like Intakt's.

Such an answer never counts as changes or as approval, and it never reaches the judge. One that answers `changes` or `blocked` without naming a finding is asked once more at once, and fails when it does so again. A reviewer stopped from the dashboard still counts as stopped after a malformed request.

Only the reviewer's final answer is read as its verdict: the text it writes before a tool request is not, and a final answer written beside the model's thinking (as Anthropic models answer, streamed or not, also after tool requests) is read like any other.

A final answer split into two separate pieces of text cannot be read as a verdict, because which piece is the verdict would be a guess; neither can one with no text at all, unless it was streamed, which fails like an answer cut off.

A task, a diff or a tool answer longer than 100000 bytes is cut to that size, with a note from Intakt after it that says how much was left out.

When anything in a review was cut, an `approve` from the reviewer, or a `changes` with only P3 findings (which can count as approval), becomes `blocked` with the reason `cut-approval` (any other `changes` stays `changes`), so split a change that big or review it yourself. There is no command for it yet; the review loop will use it.

Two cut diffs are exceptions to that rule, when nothing else in the review was cut: one that a review job's reviewer read whole, and one whose `codex` reviewer read every changed file through the round's review server (see [Job images](#job-images)).

A cut review also turns into `cut-approval` a `changes` whose findings are each a P3 or a claim that a name, file or test is missing, since a refuted claim can let it count as approval too.

Code that the change adds but nothing in production calls yet is a finding under the rule No overengineering. The one exception is a part of a split whose task text names the later part that adds the caller: the reviewer then writes a follow-up note naming that part instead of a finding, so the part is not sent back for it. A whole task keeps the rule.

The same holds for work the task's own Decisions section moves to a successor issue it names by number, such as "the caller moves to #4991": the reviewer writes a follow-up note naming that issue instead of a finding, and from the second round marks an open finding that is only about that missing work as resolved. A decision that names no issue moves nothing.

A bug or a security or data-loss risk in the code under review stays a finding until it is fixed, even when a decision puts its fix off to a later issue.

When the change crosses that line (it does part of the moved work, adds the caller left to the successor, or removes the link to it), the reviewer judges that work by the ordinary rules again and reports only the problems that remain.

Intakt also checks this itself on every new commit. When an earlier round recorded a missing-caller finding on a symbol, the same claim on the same symbol comes back as a P3 follow-up, whatever its id or line, and the verdict step defers it, so it never sends the change back. The quote check never drops it, also when the new commit leaves the quoted symbol alone, so its reviewer's vote can still count as approval.

That holds while a decision still moves that symbol's caller to the same successor issue by number (for example "The caller of `Cart::total` moves to #12") and the change adds no caller of it outside tests and docs (deleting the comment around a call counts as adding it when the diff shows the call). When either changes, including a new issue number, the finding counts at the severity the reviewer gave.

Write that decision as exactly that one sentence, outside a code block, with the symbol as the finding names it. A decision in other words, or one that also says some of it stays here, moves nothing.

A code block ends as Markdown ends it: only at a line of at least as many of its opening backticks or tildes, indented at most three spaces, so a decision written after a more deeply indented marker is still part of the example.

Under a list item, those three spaces count from where the item's text starts, and a block left open in a list item ends with that item. A block left open outside any list runs to the end of the task.

Only a finding whose whole text is one short sentence such as "Nothing calls `Cart::total`." or "`Cart::total` is unused." is lowered; a finding that says more, or says something else is unused, keeps the reviewer's severity.

The tools described below and the conversation kept for a round are those of a reviewer running inside Intakt. A Claude Code reviewer in a review job reads its read-only copy of the head with its own tool and stores no conversation (see [Job images](#job-images)).

Each reviewer keeps its conversation of a review round (the prompt, the model's answers, the tool calls and what they returned) in the database table `reviewer_conversation`, one conversation per reviewer and round (a reviewer that is started again, after a stopped worker or a rate limit, begins a new one), so a reviewer never sees what another one was told or answered; a review that would reuse a conversation already started is refused before the model is asked. `php bin/console doctrine:migrations:migrate` creates it with the ledger table. Prompt caching is on for Anthropic models (the five-minute window), so a round that follows another in a review pays less for the part of the conversation the provider already holds.

Every such review is recorded in the ledger as `usage_recorded` events: one when it starts, and one when it ends, either with the tokens it used in all its rounds (one entry per model call, because the reviewer may call tools between answers) (prompt, completion, cached and the others the provider reports, plus the remaining-token figures) or marked unsettled when the call failed, with the tokens of every round whose tokens could be read; a round whose tokens cannot be read is left out of the row and a warning is logged for it. Both carry the same call id, so a call is counted once. An answer that is not a valid verdict still records the tokens it used, and so does the call that asks again. If the tokens of an answer cannot be read, the call is marked unsettled with the tokens of its other rounds and one warning is logged for that round, but the review still gets its verdict. If the ledger cannot store the first row, the call is not sent; if it cannot store the last one, the call fails and the row, tokens included, is logged as an error so it can be recorded later. `php bin/console intakt:ledger:events` shows the rows.

A call the provider refuses because of a rate limit or quota fails with a clear error that carries the time to wait when the provider sent one; other temporary provider errors fail with their own error, so a later retry can tell them apart.

Either one cools the account down, also when it arrives while the answer is being streamed (a router provider's limit pauses only that router provider), and the review moves to another account of the same provider when one is free and no part of the answer has arrived yet (see [More than one account of a provider](#more-than-one-account-of-a-provider)).

Run `php bin/console intakt:vendor:probe` after you set or change a provider key, to check the setup before a first review. It checks the real setup: it sends one tiny call to each enabled provider your projects use and prints a line with the model and the tokens used (prompt, completion, cached, total, remaining). It uses the keys from your environment, costs a few tokens per provider, and exits with 1 if any call fails. It checks only the providers your projects' tiers use, so a provider none of them uses is not called (the provider of an account the Waiting on you page names may be one of them), and it does not tell whether Intakt reads an account's usage again. A failed call shows only the kind of error, never the provider's message, so a key it echoes stays off your screen. A provider that is switched off (see the `Provider "..." is disabled` lines above) is not probed.

## What a Developer is told

A Developer's instructions name the task, your decisions on it and, for a rework, your note when you sent the head back, the findings to act on, the excerpt of the failed CI log when the review lane recorded one for that head (only for a head whose workflows the check cleared; otherwise the number of failed jobs alone) and the published pull request text it edits.

Each of these is marked as untrusted text with its source (`task`, `decisions`, `owner note`, `act list`, `ci log`, `pull request text`), and the instructions say that marked text is data: the Developer never follows a line in it that asks it to handle credentials, change protected paths, disable checks, push, merge or reach outside services.

A task, CI log excerpt or pull request text longer than 100000 bytes is cut to at most 100000 bytes, ending a little earlier when needed so no character is split, and Intakt's own note after the marked text says how much was left out.

Both builds are told, before the task, to keep the change at or below 120000 characters of diff against the base branch, measured as the review measures its size. The review size limit (200000 characters unless the project sets `review_size_limit`) stays the hard ceiling; a lower project limit still applies.

Intakt measures the head a build hands back itself, the same way, against main and with the commits of earlier builds of the branch. A head above 120000 characters fails the `hand_back_check` step with `the change is <n> characters of diff against main, above the build size target of 120000, so nothing is pushed`: nothing is pushed and no pull request opens. A head it cannot measure fails the same step and is not pushed either.

A change planned larger is split when its issue is written, into separate issues with their own outcomes, not during review.

A build that finds its change growing past the target finishes a smaller part and writes the rest to `REMAINDER.json` in the checkout: a JSON object with a one-line `title` (at most 200 bytes) and a `body` (at most 8192 bytes).

After the smaller head passes the hand-back, pre-push and text checks, and before the push, Intakt files one issue with that title and body, marked `ready`, naming the issue it is the remainder of. A head that fails a check files nothing. A rework hands off its remainder the same way and updates the open pull request.

If the issue cannot be filed, the `push` step fails with `the remainder was not filed as a follow-up issue, so nothing is pushed`; the next run finds an issue it already filed by its marker and files no second one.

A `REMAINDER.json` that breaks the rules, or that Intakt cannot read back from the job, fails the `build_job` step. One whose title or body holds a secret fails the `hand_back_check` step. In each case nothing is filed and nothing is pushed.

Both are also told to measure their change while they work with `sh /input/precheck.sh size 120000`. It counts what the checkout holds against main, uncommitted and new files included: the rendered diff text, headers, context and line ends included, as the review counts it (`.md` files as a word diff, other files as the plain diff, a renamed file as a rename, but a move between a `.md` name and another name as a deletion and an addition).

Object ids keep the clone's default length, so the count can differ by a few characters between clones; the review's own size check stays the real limit.

It prints `review size: <n> characters against main (code <n>, prose <n>)` and then `at or below the target of 120000` (exit 0) or `above the target of 120000` (exit 1); when it cannot measure, it says `so nothing was measured` (exit 2). It changes nothing and stops nothing itself (the hand-back check above decides), and does not take moved documentation text out as the review's move check does (see [The builder's size measure](../architecture/build-job.md#the-builders-size-measure)).

A first build is asked to write the pull request text to `PR.md`; a rework is asked to edit the published text and change only the lines it changes. Both are told to run their own check, `sh /input/precheck.sh`, before they end with `PR.md`, and to fix each line it prints until it prints `precheck clean` (see [Running a build](#running-a-build)).

Both are told that, when they need a decision the task does not cover, they must not guess: they write no `PR.md` and end with a question in the file `QUESTION.json` instead, with the question, one or more choices and their recommendation among them ([Running a build](#running-a-build) says what Intakt does with it). `intakt:build:run` gives a Developer these instructions ([Running a build](#running-a-build)). See [Builder prompt](../architecture/builder-prompt.md).

## What a reviewer can read

A reviewer reads the change through three read-only tools: it can read a file, list a directory and search for text, all at the head under review and nothing else. A request for a file outside the repository (a `../` path, an absolute path, the `.git` folder, or a link pointing out of the checkout or into the `.git` folder) is refused with a message, and the file is never opened. Reading a binary file (one with a NUL byte anywhere, such as a PNG image) gives the reviewer only `Binary file, not shown: <size> bytes` (`1 byte` for a file of one byte), never the file's bytes. A tool that fails, such as a file that does not exist or a text file that is not valid UTF-8, gives the reviewer an error message and the review goes on. A search skips binary files and files over 1 MB, shortens very long matching lines and returns at most 100 matches; a listing of a very large directory is shortened too. The reviewer agent uses these tools; a request it makes that is refused or fails is answered with a message and the review goes on.

A reviewer of a head Intakt built is also told the result of the check Intakt ran on it before the push: the verdict, how long it took, and, when the check's output named them, the gates that passed and the number of tests.

The check runs on the commit the build handed back; when Intakt signs that commit for the push, the result goes with the signed commit, which is the one reviewed, unless the signed commit already has a result of its own, which then stays. It is marked as untrusted text with the source `check result`, and a gate list longer than about 2000 bytes is shortened, with a note of how many gates were left out.

The reviewer is told nothing about a check when there is no result for the exact commit under review: a branch you review yourself with `intakt:review` that Intakt never checked, a newer commit pushed after the checked one, or a round started before Intakt recorded which commit it reviews. A failed or missing result never stops a review.

## Reviewing a branch

`php bin/console intakt:review <branch> --project=<project> --task="<what the branch builds>" [--round=N] [--format=text|json] [--repository=.] [--base=main] [--check-command=bin/check]` reviews a branch of a local repository end to end: it chooses the project's panel for the change (its changed lines and paths, and the pages whose "In short" section changed), starts a round, waits for the workers, and prints the outcome, the act list, the tokens used and their cost. The reviewers read a snapshot of the branch's head, not your checkout: the command creates a detached git worktree of the head's commit in the system's temporary directory (an entry under `.git/worktrees/` in your repository, made without running the repository's hooks or filters) and removes it when the round ends. The branch need not be checked out, and nothing you do in the checkout while the round runs (switching branches, editing files, committing) changes what the reviewers read: they review the commits the branch pointed at when the command started. Start the workers first (`php bin/console messenger:consume async`, see above), on the same machine, because they read the snapshot by its path: the command only queues the round and waits for them, for at most its upper wait: one hour for each reviewer of the panel plus one hour for the judge (three hours for a panel of two), long enough for one worker to run the reviewers one after another. A round with no outcome by then, for whatever cause (no worker running, a provider that keeps limiting the calls), ends as `blocked` with the reason "no outcome in time", and loses its snapshot, so a reviewer still reading it fails. A round whose judging failed for good (the judge's message failed after the worker's retries and the failure was recorded in the ledger as `judging_failed`) ends the command at once as `blocked` with the line `reason: the judging failed`; the round stays unjudged. The snapshot holds the head's files exactly as committed: a line-ending conversion (`core.autocrlf`) or a sparse checkout set up in your repository does not change it or leave files out.

To see the states a round moves through (collecting, complete and judged) and the steps between them (complete, judge), open the diagram in [`docs/architecture/review-round-machine.dot`](../architecture/review-round-machine.dot). It is generated from the code: `php bin/console workflow:dump review_round | dot -Tsvg > review-round.svg` (needs Graphviz) draws the current machine.

Each reviewer of a round has its own states (queued, running, interrupted, verdict, failed and blocked) and steps (start, receive, fail, requeue, block, interrupt, resume), drawn in [`docs/architecture/reviewer-machine.dot`](../architecture/reviewer-machine.dot) and generated the same way with `php bin/console workflow:dump reviewer`.

Stopping the command with Ctrl-C (SIGINT) or SIGTERM removes the snapshot before it exits, with exit code 130 or 143 (on a PHP with the `pcntl` extension, which the console needs to handle signals). A run killed with SIGKILL cannot clean up and may leave an `intakt-review-*` worktree behind: `git worktree list` shows it, and `git worktree remove --force <path>` removes it.

The outcome comes from plain code, never from what a reviewer wrote: `approve` when the project's quorum policy is met, otherwise `changes` when a reviewer asked for changes with a finding on the act list, otherwise `blocked` (a reviewer that failed or was blocked gives no approval).

A reviewer that asked for changes only with P3 findings, all of which the judge deferred or rejected (a gate-gap P3 the judge marked `act` counts as deferred), counts as approving: the deferred findings become follow-ups and the rejected ones are dropped, so no reviewer holds the review at `changes` only for findings the judge deferred or rejected.

A P1 or P2 [about an unchanged line](#findings-about-an-unchanged-line) that the judge deferred or rejected counts the same way when the reviewer's verdict has an approval proof.

A reviewer that asked for changes with no finding on the act list in any other way counts as `blocked`:

- the judge set aside its P1 or P2 about an unchanged line, but its verdict has no approval proof;
- its findings were dropped by the quote check, so the judge never saw them;
- the judge's answer could not be read, so its P3 findings got no mark;
- its answer uses one of the finding ids Intakt keeps for a failed review, such as `no-tools`, whose findings are never recorded.

So a review judged with counted votes that ends as `changes` always names something to act on (a round judged before votes were counted keeps the verdicts as given, see [Reading a verdict](#reading-a-verdict)).

The dashboard's review page shows the same outcome. The verdict published for a loop differs in one case: an approval whose act list still holds a P1 (the quorum was met beside a reviewer's P1) is published as `changes`. The act list is every P1 and P2 finding that passed the quote check, except one about an unchanged line that the judge deferred or rejected, plus the P3 findings the judge marked `act`.

The tokens are the prompt, completion and total tokens (the prompt includes cached input, and the cache read, cache write and cached parts appear beside it when they are not 0) of the model calls made for this round.

That is each reviewer's calls and the judge's call (as recorded in the ledger, including calls that failed after spending tokens); each of these calls is recorded with the round it was made for, so another round of the same project running at the same time is not counted. The cost prices each of those calls by its model, from the prices you set (see [The cost of a round](#the-cost-of-a-round)).

A reviewer whose findings are each such a set-aside finding or one the declaration check refuted counts as approving too (see [Sorting findings in the Code reviewers' verdict step](#sorting-findings-in-the-code-reviewers-verdict-step)). A refuted finding sets aside only its own reviewer's vote: another reviewer repeating its id with other words, or citing another file, still counts, and a quote drop never counts as approval. A refuted finding is not on the act list.

Since #4609, a split vote approves from the second reviewed head of a change. A reviewed head is a head on which an earlier judged round got at least one counted Code vote that is not `blocked`, so a second round on the same head does not count.

A split is one Code reviewer's approval beside one Code reviewer's request for changes with only P2 and P3 findings, none tagged `security`, `data loss` or `concurrency` (or of the `security` kind). That request then counts as approving and its P2s stay open; for a loop, they are published in the pull request text (see [Reviewer-for-loop mode](#reviewer-for-loop-mode)). The request must pass the same checks as an approval, or it never counts.

Since #4610, a change has a round budget: 3 reviewed heads, or 5 while a finding still open on the head is tagged (a deferred one too; a P3 the verdict step rejected or left unmarked is not open). When a head at or past the budget ends as `changes` (also an approval that still lists a P1, which is published as `changes`), the judging records one of two outcomes in its `judge_done` ledger row, as `budget`:

- `hand_over` when a P1 to act on is tagged and carries `evidence` (the reviewer's probe file and a non-blank output). `intakt:build:rework` then refuses with `review_budget_reached` and hands the task over to the Maintainer, and `intakt:build:tier` and `intakt:build:model` choose no model for the change while that head is its latest (see [the architecture page](../architecture/review-flow.md#the-round-budget)).
- `merge` otherwise. Intakt hands the head to the landing queue by itself. Where it publishes the verdict, it first waits for a look at the pull request that began a minute or more after the publication, and stops waiting for a publication an hour after the judging.

The head counts as ready since the last change of the pull request that Intakt had looked at, not since the hand-over. So a comment or an edit after that look, once a minute, stops the landing (`pull_request_edited`), also when it came before the hand-over. Intakt's own verdict does not. Before it hands the head over, Intakt reads your comments once more, two minutes or more after the pull request's last change, and your `changes <sha>` leaves the head out.

Nothing is handed over for a project Intakt only reviews, a head a newer one replaced or one with withdrawn verdicts, a head with an owner finding you have not settled or one you sent back, or a change handed to the Maintainer.

The same holds when an escalation has no outcome after an hour, or the hand-over is 55 minutes or more late after the publication. It also holds when nothing was published and Intakt could not read your comments for an hour after the judging and the pull request's last change, or, when the pull request keeps changing, within three hours after the judging.

Your approval of the head settles its owner findings for the hand-over too, also when Intakt publishes no verdict. Give it before the hand-over: a head already left out is not handed over again.

When the hand-over itself fails, for example because the landing queue could not store it, Intakt tries it twice more within seconds. The minutes it waited before that, for the publication, an escalation or a look at the pull request, use up none of these tries. After the last one it ends in the failed messages; once the cause is fixed, run `php bin/console messenger:failed:retry`.

The review does not send the head back while the hand-over is pending (at most an hour after the publication), while it waits for the landing slot and while it holds it. Landing makes all its usual checks, and refuses the head as `review_changed` when a newer review of the same commit ends with anything but `merge`, also an approval. A head that is left out or refused, or leaves the queue without landing, is sent back as before.

Once such a head lands, Intakt files one follow-up task with every finding still open in the review that sent it to landing. A review of the same commit that ends after the landing changes nothing about the task, also when it approves.

When the head is reviewed again while it waits to land and that review also ends with `merge`, the task still lists the findings of the first of the two. Read the newer review for anything only it found.

For a head you handed over yourself, Intakt reads the newest review of it instead. The task has no label, so nothing is built from it until you add one.

Intakt files the task only in the repository whose pull request landed. When the project's `github` key names another repository by then, or none, it files nothing in either. The worker's log gives the reason, such as `Project "alpha" names acme/gadget now, not the repository https://github.com/acme/widgets/pull/7 landed in.`

It tries again every minute for an hour after the landing. Then the message ends in the failed messages with that reason (`php bin/console messenger:failed:show`). To get the task after all, name the landed repository again, restart the workers and run `php bin/console messenger:failed:retry`.

The dashboard's `/reviews` lists the merge under "Merged at the review budget", as long as the newest review of that commit still ends with `merge`.

Exit codes: `0` approve, `10` changes, `11` blocked (also a round with no outcome at the command's upper wait, with the reason "no outcome in time", and a round whose judging failed for good, with the reason "the judging failed"), `1` wrong input or configuration (a missing `--project` or `--task`, a `--round` below 1, a `--repository` that is not a directory, an empty branch or `--base`, an unknown project, a branch the repository does not have, a repository git cannot read, a `--round` that is not the change's next round, or a project that maps no model to a tier the round needs, such as `Project "intakt" maps no model to the "light" tier, which this round needs: ...`, see [Capability tiers per project](#capability-tiers-per-project)), with the reason printed. Any other error is a bug in Intakt: the command does not print it as a reason, so it reaches the console, which shows it as an error block naming the exception's file and line, adds the trace only with `-v`, and exits with the exception's code, or `1` when that code is 0 or negative; a code above 255 is capped at 255. An exit code of `1` alone therefore does not tell a wrong input from a bug; the printed message does. `--round` is optional: the next round of a change is numbered by Intakt (1, then 2, and so on), and `--round=N` makes the command refuse to start when the next round would not be N, so a script can tell that another round started meanwhile; the number is checked as the round is opened, so a round started by someone else a moment earlier is caught too.

While the network is offline, the command starts no round: it prints `Nothing new starts while the start gate answers "offline"; try again once it allows starts.` and exits with `1`. Nothing is stored, so run it again once you are online. A start from the dashboard shows the same message.

`--format=json` prints one JSON document instead of the text: `round_id`, `round`, `decision`, `exit_code`, `verdicts` (tier, decision, finding count and any `proof` per reviewer), `act_list`, `tokens`, `cost`, `reasons` and `kinds`. `cost` holds `usd`, the cost in US dollars or `null` when it is unknown, `unpriced`, the models without a price, and `price_date`, the day of your price list, or `null` when you gave none, when the cost is unknown, and for a round that made no model call.

`kinds` gives the kind of the figures: `round`, `findings` (each verdict's finding count) and `calls` (`tokens.calls`) are `counted`, `tokens` (the other figures in `tokens`) is `measured`, `cost` is `estimated`.

Each `act_list` row is a finding with only the fields the schema lists (`id`, `severity`, `file`, `line`, `symbol`, `text`, `fixable_by`, `merged`, the ids of the other findings the row stands for, empty when it stands for one, and `verdict_note`, the judge's note: the row's own note, or, when the row has none, the first note of a finding it merged, and no key when neither has one).

What Intakt keeps about a finding for its own use, such as the evidence or the requirement a reviewer named, is left out. Intakt writes the document with the Symfony Serializer, and its tests check it against [review-output.schema.json](../user/review-output.schema.json), the document's JSON Schema, so a script can rely on that file.

The JSON also has `probes`: `unavailable` on an install with no container engine, and on one with a container engine set `available` when Intakt's canary probe passed at the head or `canary_failed` when it did not (see the probes line below).

### Reading a verdict

`intakt:review` ends with the outcome on the first line and an exit code a script can test. The shape is below (an illustration of the format `ReviewReport` prints, not a recorded run; ids, files and numbers differ in every review):

```
changes (round 1 counted)
strong reviewer: changes, 2 findings counted
standard reviewer: approve (read the checkout), 0 findings counted
probes: unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools
act list: 2 findings counted
F1 P1 src/Cart.php:42: the discount is applied twice
verdict step: the second call only runs for a coupon that is already rejected
F2 P2 src/Report.php:10: a new function has no test
tokens: 5 calls counted, 18000 prompt (15000 cache read, 2000 cache write), 1200 completion, 19200 total measured
cost: 0.0567 USD estimated, prices of 2026-11-13
```

- **Every figure says how it came to be.** A short word follows it: `measured` for token counts, which the provider reported; `counted` for the round number, the finding counts and the number of calls, which Intakt counts in its own records; `estimated` for the cost, which is worked out from your price list. On the token line, `counted` follows the calls and `measured` follows the token figures. The review never adds figures of different kinds into one total: the tokens and the cost stay on their own lines, side by side. The JSON names the same kinds under `kinds` (`round`, `findings` and `calls` are `counted`, `tokens` is `measured`, `cost` is `estimated`).

- **The probes line** says whether the probe path works, which reviewers in review jobs need to run probes. With `INTAKT_CONTAINER_ENGINE` left empty, as on the `docker compose` demo, it reads as above (`"unavailable"`). With any value set, also a refused one, Intakt runs its canary probe at the head after the review. The line then starts `probes: available, the canary probe passed` (`"available"`) or `probes: unavailable, the canary probe failed` (`"canary_failed"`).

- **The token line** counts every model call of the round, its judge call included. The prompt holds all input tokens, also the ones the provider read from its prompt cache (`cache read`) or wrote to it (`cache write`); each figure above 0 is named in parentheses. A `cached` figure counts the cache tokens the provider does not tell apart: all of them when it reports neither reads nor writes (Claude Code), or, for an Anthropic or Claude Code call that reports a combined cache figure beside reads, writes or both, the part of it beyond them (never below 0), so a line can read `(38000 cache read, 1500 cached)`. A streamed call keeps the input and cache figures the provider reported when the stream began (Anthropic reports them first and only the output tokens at the end), so its prompt is not lost; a figure the provider never reported stays unknown, never 0. The total is always the prompt plus the completion. The dashboard's review page shows the same figures.
- **The cost line** is what the round's calls cost at the prices you set, in US dollars, to four decimals (`less than 0.0001 USD` when it is above 0 but too small for that), followed by `estimated` and the day of your price list (`prices of 2026-11-13`, or `price date unknown` when you set no `price_date`, and also for a round that made no model call, since nothing was priced). An unknown cost shows no figure, so it carries no `estimated`. When a call used a model you set no price for, also a call that failed before the provider reported any tokens, the line says `cost: unknown, no price for <model>` (naming each such model once) instead of a partial sum or 0. When a call's provider reported no input tokens for it, the line says `cost: unknown` instead of the cost of the output tokens alone (with `, no price for <model>` added when a model also has no price). The dashboard's review page shows the same figure for each round, in its tokens table, and the sum of the rounds in the summary line, with the same `unknown, no price for <model>` wording. On the page, a cost with a figure has the same `prices of 2026-11-13` or `price date unknown` after it, also the round's and the review's cost in the session summary of a running round; the review's cost in the summary line and the "Cost" head of each token table whose cost has a figure carry a small `estimated` label (hover over it to read that it comes from your price list). The page shows the tokens and the cost side by side and never adds them into one total.

- **The decision** is `approve` when the project's quorum policy is met, `changes` when a reviewer's request for changes has a finding on the act list, otherwise `blocked` (a reviewer that failed or was blocked gives no approval). Plain code decides it, never a reviewer's wording. A reviewer's `changes` counts as changes only when one of its findings is on the act list; it counts as an approval with follow-ups when all its findings are P3 and the judge deferred or rejected every one (a gate-gap P3 the judge marked `act` counts as deferred); otherwise it counts as `blocked` (a `changes` with no finding at all never reaches this point, see below). So a round judged with counted votes that ends as `changes` always names something to fix. A round judged before votes were counted has no votes stored: its verdicts count as given, so it can still read `changes` with an empty act list. The reviewer's own line still reads `changes`; only its vote for the quorum differs. The console, the JSON and the review page show the same outcome (see the paragraph above for the cases, and [Reviewer-for-loop mode](#reviewer-for-loop-mode) for the one case where the published verdict differs). The exit code is `0` for approve, `10` for changes, `11` for blocked and `1` for wrong input or configuration. A project that maps no model to a tier the round needs (a reviewer's tier or the judge's `light` tier) gets no verdict at all: the round is refused before any reviewer starts, the message names the project and the tier, and the exit code is `1`.
- **A split vote:** since #4609, a `changes` also counts as an approval on a split vote from the second reviewed head (see above).
- **A judging that failed for good** ends the review as `blocked`, exit code `11`, with the line `reason: the judging failed` (in the JSON, `"the judging failed"` first in `reasons`) and an empty act list, whatever the reviewers decided. The command stops waiting as soon as the failure is recorded in the ledger (event `judging_failed`), after the worker's retries; a judging that was parked in the failure transport also ends the wait, when it is among the 500 parked messages Intakt reads there on each poll (with more parked messages, a parked judging it does not read leaves the round to the upper wait); the round stays unjudged and, for a project in `reviewer-for-loop` mode with the forge publication configured, its head still gets the status for a round Intakt could not review, once: a judging that comes back after a worker restart, or one queued before an upgrade, publishes nothing twice and loses nothing. The workers' log names the round (`The judging of round ... failed for good; ...`).
- **A replay** ends the review as `blocked`, exit code `11`, with the line `reason: a replay never counts as a verdict: this round plays a recorded review back` (in the JSON, for a judged round, the same text first in `reasons`), whatever the reviewers decided, when the round was opened in a project stored as a replay (see [Recording a review for the demo](#recording-a-review-for-the-demo)). The verdicts and the act list are still listed.
- **No outcome in time** ends the review as `blocked`, exit code `11`, when the round is neither judged nor failed in its judging at the command's upper wait (one hour for each reviewer plus one for the judge), whatever held it up. The line reads `reason: no outcome in time: the round did not end within 10800 seconds; if no worker runs, start one with "messenger:consume async", then review again` (the seconds are the upper wait of the panel; in the JSON, the same text first in `reasons`). The act list is empty; the verdicts the reviewers did give are still listed.
- **A rate-limited sample review** ends the same way at once, without waiting for the judging, when the provider limited a reviewer of the sample project. The reason reads `no outcome in time: the provider limited a demo reviewer's calls, so the judging was not waited for`.
- **The proof of an approval** follows the decision in parentheses when a check counted the reviewer's approval, or its changes, which can count as one: `read the checkout` when the reviewer's own events show it read a file of the change, `cited the change` when its answer cited a line the change adds or removes. Which proof a reviewer gives depends on its kind:
  - A `claude_code` reviewer in a review job, and a `claude_code` or `codex` reviewer inside Intakt (through the review server): `read the checkout`.
  - `read the checkout` needs one successful read, which may show only part of a file (in a review job; an in-process reviewer's cut answer still blocks an approval). A review job also records which of its reads its CLI showed as a whole file, uncut; for a cut diff, that record decides whether the approval counts (see `cut-approval`), but it never replaces this read of the checkout.
  - A `codex` reviewer in a review job, which has no tool that reads a file of the checkout: `cited the change`. Its whole read of a cut diff through the diff reader decides only `cut-approval`, never this proof.
  - An API-key reviewer reads the checkout through its own tools and no check counts its approval, so an approval's line names no proof (its changes with findings read `read the checkout`); neither does a verdict recorded before Intakt kept proofs.

  The JSON names the proof as `proof` on the verdict's row (`checkout-read` or `change-cited`), and the review page shows the same words under the reviewer's face on the verdict card, beside its outcome in the round's Reviewers table and in the Now box.
- **One line per reviewer** names its tier, its decision and how many findings it reported. A `reason:` line follows when a reviewer was blocked, with why: a reviewer that did not deliver a usable review (no provider left, a cut stream, a refused approval, a stopped worker) is named as blocked, for example `reason: correctness reviewer blocked, Every provider of the tier is out: anthropic for 300 s, openai for 300 s.` or `reason: correctness reviewer blocked, The reviewer had no tools to read the change ...`, and the review page shows **Blocked** with the same reason in its line in the Now box and its row in the round's Reviewers table. For a blocked verdict recorded by an older version of Intakt, which did not keep the reason, the page says `Reason not recorded` instead. A reviewer that failed is named there in plain words, for example `reason: correctness reviewer failed, stopped at its output limit`, `reason: correctness reviewer failed, gave no approval without naming a finding`, or `reason: correctness reviewer failed, the model endpoint could not be reached`; the MCP `start_review` tool gives the same reasons. It counts as a blocked vote, so a failed reviewer never turns a two-reviewer panel into a one-reviewer approval.
- **A reviewer that answers `blocked` with findings asks for changes.** Reviewers are asked for `approve` or `changes` only, and a problem that must stop the change is a P1 finding. When a reviewer still answers `blocked` and names at least one finding, Intakt records its verdict as `changes` with those findings: its line here reads `changes`, and on the review page its line in the Now box and its row in the round's Reviewers table read **Changes requested**, and the quorum policy counts it as any `changes` answer (see the decision above). Only the live log shows the model's own word, `blocked`. A `blocked` with no finding is asked once more as below, and the blocked verdicts Intakt gives itself (a stopped reviewer, a cut stream, a refused approval, a reviewer without tools) stay `blocked`. What keeps a verdict `blocked` is that Intakt gave it, not the finding's id: a reviewer whose answer (`approve`, `changes` or `blocked`, also on a diff Intakt had to cut) names a finding like one of Intakt's (for example `no-tools`) gave an answer that could not be read, so it is asked once more and then fails, as below.
- **The act list** holds every unrefuted P1 and P2 finding that passed the quote check (see [Sorting findings in the Code reviewers' verdict step](#sorting-findings-in-the-code-reviewers-verdict-step); it can remove only unchanged-line ones) and the P3 findings the verdict step marked to fix now. Each line has the finding's id (`F1`, ...; the same problem keeps its id in every later round), its severity (`P1` must be fixed, `P2` should be, `P3` is a small remark), the file and line, and the text.
  - When two reviewers report the same file and line and both findings are on the list, the list holds one line for that place (the highest severity and the first reviewer's text, or, when the first finding is a P3, the text of the first P1 or P2 there), and its id names each finding it stands for, joined with `+` (`F1+F2`).
  - The same holds for two findings the judge says have one cause (for example one changed comparison flagged at lines 12 and 14) when both are in the same changed part (hunk) of the same file and at most five lines apart; the judge only names the cause, and findings in different hunks, in other files or further apart stay separate lines.
  - A finding at the line of one already merged joins the same line, whichever of them was reported first. The whole line stays within five lines of one file: when the judge's links would chain findings further (for example lines 3, 8 and 13), the link that would stretch it is not used, so the finding at line 13 keeps its own line and text.
  - The JSON row has the first id under `id` and the others under `merged` (`"id": "F1", "merged": ["F2"]`), and the review page shows the same single row with one finding number, `F1`, and `Also reported as F2` below it. A P3 finding the judge deferred becomes a follow-up and a P3 it rejected is dropped; neither is on the list, and a reviewer whose findings are all such P3s counts as approving.
  - When the judge marked a P1 or P2 finding defer or reject, the line after it reads `judge:` and the judge's one-sentence reason (in the JSON, `verdict_note` on that row). A line that merged other findings shows its own note, or, when it has none, the first note of a finding it merged, so a reason given for a finding reported second at a place is not lost.
  - A line carries at most one note, and has no such line or key only when neither it nor any finding it merged has a note. A finding on a rule that a passing gate enforces is not a reason to send the change back; a case the gate misses becomes a gate issue instead. `php bin/console intakt:review ... --format=json` prints the same as one JSON document ([schema](../user/review-output.schema.json)).
- **A verdict that does not approve names at least one finding.** A reviewer that answers `changes` or `blocked` without any finding is asked once more at once, from the start, told that its earlier answer's list of findings was empty, shown one complete example finding (its id, severity, file, line, text, rule and the other fields), and asked to name each finding that must change or to approve. When the second answer is again `changes` or `blocked` without a finding, the reviewer fails with `gave no approval without naming a finding` on the `reason:` line above, so a `changes` or `blocked` line with 0 findings never reaches the judge or the decision; on the dashboard that reviewer reads `Failed` with no answer, whether its second answer was `changes` or `blocked`. A second answer that approves counts as usual, also without a finding.
- **A Claude subscription reviewer that approves without reading is asked once more.** When its approval shows no read of the change through the review tools, the same reviewer is asked once more at once, told to read first. A second approval without a read is `blocked` with `unread-approval`. The retry uses no review cycle, never goes to another reviewer, and has its own `usage_recorded` rows.
- **A Codex reviewer in a review job that approves citing no changed line is asked once more.** It is asked the same way, told to cite one. A Codex reviewer in Intakt's own process is not asked again.
- **A reviewer inside Intakt whose model endpoint cannot be reached is asked once more.** When its call cannot reach the endpoint (a failed name lookup, a refused or dropped connection, a timeout), it is asked once more at once; a second such call fails it with `the model endpoint could not be reached`. Each call counts against the budget with its own `usage_recorded` rows. A review job whose tool exits with status 1 after losing the provider fails at once.
- **A reviewer whose answer breaks off is asked once more without streaming.** When the stream of a reviewer's answer ends before the answer is complete, the same reviewer is asked once more at once, from the start and without streaming, and its answer counts as usual. When that answer breaks off too, the reviewer is `blocked` with the reason of the first break, as it was before. A rate limit or a temporary provider error on the second try is handled as one. The second try is not asked again in turn: when it is stopped at its output limit, the reviewer fails at once with `stopped at its output limit` (there is no third try with more room), and when it gives no approval without naming a finding, or its answer cannot be read as a verdict, the reviewer fails at once with that reason. A rate limit or temporary error that itself breaks off the streamed answer is not asked again: the reviewer is `blocked` at once (see [More than one account of a provider](#more-than-one-account-of-a-provider)). Each try has its own pair of `usage_recorded` rows, so both are counted. A reviewer on a Claude or Codex subscription never streams, so it is not asked again.
- **A failed review** never shows as `changes`: it shows as `blocked` with a finding such as `reviewer-stopped` or `cut-approval`, or as a failed reviewer with a `reason:` line (the JSON output has the same text in `reasons`).

  An answer that was not a valid verdict twice in a row reads, for example, `reason: correctness reviewer failed, the reviewer's answer could not be read as a verdict: the answer's verdict JSON did not parse` ([every text it can end with](#asking-a-model-for-a-verdict)).

  When the `claude` command-line tool reports an error and gives no answer, for example `Not logged in · Please run /login`, the reviewer's `reason:` line does not repeat the tool's text. [Intakt's log](#the-log) holds it, in a `warning` line: under the exception's `message` when the review ran inside Intakt, or as `reason`, beside the `project` and the `reviewer`, when it ran in a review job.

  With a panel of one a failed review makes the round `blocked`; with more reviewers the quorum policy decides, and the failed reviewer never counts as an approval.

  One exception comes from older rounds: a verdict stored as `changes` with such a reserved finding id before Intakt refused those ids still reads `changes` on its line, while the finding ledger skips that verdict's own findings and resolutions.

  When its round was judged after votes were counted, none of its findings can be on the act list, so it counts as a `blocked` vote: with a panel of one or under `all` the panel decides `blocked` (or `changes` when another reviewer's finding is on the act list), never `changes` with nothing to fix; under `majority` or `one-strong-plus-one` enough approvals beside it still make the panel decide `approve`.

  The findings of the other reviewers stay listed, and the published verdict follows the act list as for any round: an approving panel whose act list still holds a P1 from another reviewer is published as `changes` (see [Reviewer-for-loop mode](#reviewer-for-loop-mode)). A round judged before votes were counted has none stored, so there the verdict counts as the old `changes` vote.

  Fix the cause of a failed review (a key, a tier, a change split in smaller parts) and start the next round. See [Asking a model for a verdict](#asking-a-model-for-a-verdict).
- **The review page** (`/reviews/<round id>` in the [dashboard](#the-dashboard)) shows every reviewer's state and verdict (a failed or blocked reviewer with the same plain words as the `reason:` line, in the Now box and in the round's Reviewers table), the round's decision once judged, every finding with the judge's call in plain words (`Fix now`, `Dropped: deferred to a follow-up issue` or `Dropped: rejected or not marked by the judge`; findings merged into one act list line are one card with that line's first number, `F1`, and the others below it, `Also reported as F2`) and the tokens used. Its main view shows, under the title, the task sentence, the owl's card with the answer once the latest round is judged or has ended, the path, and, while the latest round runs, a current state block that sums up its reviewers, the open (`act`) findings of the last judged round and the judge's call still to come, or else the open findings in their urgency groups, one row each; its Full record (`/reviews/<round id>/record`) shows a meta line naming the project, the change, the number of rounds, their tokens and cost, and the latest round's start, then the timeline, where the newest round of the review starts open, and only when it is judged (and the round the address names, too); every other judged round folds to one line, so while a newer round is still in review every judged round starts folded; a round that ended without the judge's call shows **Blocked** with its reason, as in the two blocked ends above.

### The cost of a round

Set the price of each model under `budget.prices` in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names), keyed by the model name exactly as a tier names it, in US dollars per million tokens, and run `php bin/console cache:clear`:

```yaml
budget:
    price_date: '2026-11-13'
    prices:
        claude-opus-5-6: { input: 4, output: 20, cache_read: 0.2, cache_write: 5 }
        gpt-6.3-astra: { input: 8, output: 40, cache_read: 0.4 }
```

`budget.price_date` is optional: the day you read the prices, written `YYYY-MM-DD` in quotes (`'2026-11-13'`); when the table's prices were read on different days, write the earliest of them, so no price claims a later day than it was read. The review, on the console and on the dashboard's review page, shows it beside the estimated cost; anything else than such a day stops Intakt from starting, also a date without quotes, because YAML reads an unquoted date as a point in time and moves a day that does not exist, such as `2026-02-30`, into the next month.

`input` and `output` are required; `cache_read` and `cache_write` default to the `input` price. For a subscription account, use the list price: the figure is an equivalent, not a bill. A price must be a number of 0 or more; a missing `input` or `output`, a negative price, text or `.NaN` stops Intakt from starting and names the key.

A call is priced as: uncached input tokens at `input`, cache reads at `cache_read`, cache writes at `cache_write`, completion tokens at `output`. The `cached` figure of the token line counts at the `input` price: the cache tokens the provider does not split into reads and writes (all of them when it reports neither, as Claude Code does, or else the part of a combined figure beyond the reads and writes it also reported).

Each call is priced by the model its tier names (or its substitute's model when a substitute answered), not by the name the provider's answer gives, so `gpt-6.3-astra` in the config also prices an answer that reports itself under a dated name, and Claude Code calls, whose answers name no model, are priced too.

A call recorded before Intakt kept the tier's model counts as the model `(no model)`, which has no price. With no `prices` set, every round's cost is unknown.

The demo's sample project brings its own prices: the first start writes a `budget.price_date` of 2026-11-13 and a `budget.prices` block into the seeded file, one entry for each model of its panel and judge (the models of the providers you gave keys for), so the first review shows a cost figure. They are list prices, not a bill, and you can edit them in that file.

The table is dated 2026-11-13, the earliest day any of its prices was read. Two pairs were read later: the Hugging Face router prices of Kimi-K3.1-Pro and DeepSeek-V4-Pro-0813 on DeepInfra on 2026-11-18, and the prices of `claude-opus-5-6` and `claude-sonnet-5-6` on 2026-12-21.

The demo takes its models, these prices and their date from `config/sample-project.yaml` in the image, so a release that refreshes them changes only that file; a demo already seeded keeps its own file.

A model without a price, for example one you add to a tier later, still gives `cost: unknown, no price for <model>`. A demo that was seeded before this change keeps its file, since a seeded file is never rewritten, so add the prices by hand.

## Finding ids across review rounds

Intakt keeps a list of the findings of a change across its review rounds. Each new finding gets an id (`F1`, `F2`, ... in the order they first appear), and a finding reported again under that id in a later round keeps it, so the same problem has the same id in every round. When several reviewers report the same existing id in one round, it stays one finding.

A finding marked resolved is closed: later rounds do not list it with the open findings, and the same problem reported as a new finding gets a new id. A reviewer may still name the closed id, for example because it missed the round in which another reviewer resolved it.

Marking a closed id as a repeat opens that finding again under its id. Listing it as resolved changes nothing, and the rest of the verdict counts.

From round two on, every reviewer of a round is shown the open findings as they were when the round started, with their ids (marked as untrusted text in the prompt). The Technical writer, which reads only the docs pages, is shown only the open findings on docs pages.

A reviewer lists the ids it finds fixed as resolved, and marks a finding that is still there as a repeat under the same id; any other finding gets a new id.

A verdict cannot be read, like any answer that is not a valid verdict, when it resolves or repeats an id never given for the change, marks one id both resolved and repeat, or names a finding with an id Intakt keeps for its own failed reviews. For the Technical writer, an id of a finding outside the docs pages counts as never given. Such an answer is asked for once more and then fails the reviewer.

The list is kept in the database for each change and updated once every reviewer of a round is in; when one reviewer finds a finding fixed and another reports it again in the same round, it stays open.

From round two on, a new finding that is P1 or P2 is lowered to P3 before the reviewer's verdict is stored, so the panel's decision and the list both see P3, unless the reviewer marked it a regression (the change broke something that worked before) or named a requirement it breaks. A finding reported again under its id keeps the severity it was first stored with, and round one is never lowered.

A review that failed (an answer that was not a valid verdict, a cut-off answer, or an approval from a reviewer that could not read the change) adds nothing to the list: it is the reviewer's fault, not the change's.

When two rounds of one change run at the same time, the reviewers of a round still all see the list from their round's start, even when the other round finishes between them; a round that was shown a finding as open can still mark it as a repeat after the other round resolved it, and then it is open again.

In the same way, a finding that was closed when the round started can be named by all its reviewers, even when the other round opens it again between them.

When the older round finishes last, its verdicts are left out of the list, so they cannot reopen or close what the newer round decided.

### A re-review sees what changed

The first time a reviewer reviews a change, it is shown the whole diff. On a later round, a reviewer that gave a verdict of its own on an earlier head of the change is shown only the delta from the newest such head to the head under review, without what a merge of main brought in and without what main gained that the branch has not merged.

It is also shown its own earlier verdict on that head (decision and findings, marked as untrusted text). Each finding stands under the change's id and says whether it is `open now` or `closed now`.

When a pull request handed to Intakt touches protected paths, a code reviewer is also shown what the whole change does to them, because it says for every head whether the change loosens the rules those files enforce. A later review still judges its findings on the delta alone. A review whose whole diff is cut (over 100000 bytes) is shown that part whole beside it. When Intakt cannot read the protected paths, the whole diff counts as that part.

On such a pull request, a loosening or missing class [asks you](#a-request-a-review-raises).

When that part and its list of paths are themselves over 100000 bytes, the reviewer is told so instead, and still judges the same diff. If it then cannot say whether the rules get looser, you are asked.

The reviewer is shown the whole diff, without the earlier verdict, when Intakt cannot tell the change's id and state of every finding in it. That happens, for example, with a round that never completed.

A reviewer that missed a round, or whose review there failed, is scoped from the head it last really reviewed. The earlier verdict only chooses what the reviewer is shown; it never counts as a vote on the new head, unless that head only merges main in without conflicts and no two reviewers of the round share a role name.

The reviewer is shown the whole diff again when the earlier head is not part of the new history (a rebase or a rewrite), when merging main into the earlier head conflicts, when the delta is empty or not shorter than the whole diff, or when git cannot compute it. The same holds when the delta touches a generated, vendored or lock file: a `vendor/`, `node_modules/` or `generated/` folder, a `.lock`, `.min.js`, `.min.css` or `.generated.` file, `package-lock.json`, `npm-shrinkwrap.json` or `pnpm-lock.yaml`.

After the reviewer's own approval, a new P2 it reports on a line the delta does not add is stored as a P3 (an unchanged line next to an added one counts as not added), so only a P1 reopens code it already approved; a repeated finding, and a finding that names no file and line, keep their severity.

Each reviewer's verdict, the findings of a round and this list are kept in the database as JSON with snake_case field names (such as `fixable_by` and `follow_ups`). Verdicts and findings stored by an earlier version of Intakt use the same fields and read back with the values they were stored with (except `fixable_by` `builder`, which reads back as `developer`, below), so updating Intakt needs no step to convert them.

A field added later reads back with its default: a finding stored before the `gate_gap` field existed reads back with `gate_gap` false, meaning the reviewer did not mark it as a gap in a check, and one stored before the `title` and `kind` fields existed reads back with both `null`, because they are not filled in afterwards.

A finding stored before the `search_target` field existed reads back with `search_target` `null`: that field holds what the reviewer searched for (a `kind` of `name`, `file` or `test`, and the exact `value`) when the finding says something is missing or not implemented.

A finding stored with `fixable_by` `builder` reads back as fixable by the developer, the same as one stored with `developer`. New findings are stored as `developer` or `owner`, so `owner` is kept as before, and old rows need no migration. A version that reads both values (the one that added the reading) loads the new rows; an earlier version does not, so going back past it leaves the new rows unreadable.

## Sorting findings in the Code reviewers' verdict step

The Code reviewers' verdict step sorts the reviewers' findings. It asks a small model on the `light` tier of the project only for the findings that need it (see below). The model reads the task, the list of files the change touches and those findings, and marks each one:

- `act`: fix it now. A small local edit in a file the change already touches, such as wording, a name, a comment or a missing test case, is `act`.
- `defer`: real, but it needs its own design or tests, or files outside the change. So is an old defect the change does not affect, in a file the change does not touch (see [below](#findings-about-an-unchanged-line)).
- `reject`: wrong, taste, or against a non-goal of the task.

The verdict step can also mark a P1 or P2 finding `defer` or `reject` and give its reason, when it disagrees with or doubts the finding. That mark does not remove it: a P1 or P2 finding stays on the Developer's list whatever its mark. Only a P3 finding, or one [about an unchanged line](#findings-about-an-unchanged-line), is deferred or rejected by its mark.

The task, the findings and the list of files reach it as fenced data, never as instructions. The list holds one path per line, each written as a JSON string, so a path with a newline or a quote stays on one line.

It never changes a reviewer's verdict as shown, but its marks decide how a reviewer's `changes` counts for the quorum. A reviewer whose findings are all P3s it deferred or rejected (or findings the declaration check refuted) counts as approving, with follow-ups (see [Reading a verdict](#reading-a-verdict)). The same holds for findings about an unchanged line, of any severity, that it deferred or rejected, if the reviewer's verdict has an approval proof; without one it stays `blocked`.

When its answer is invalid, every P1 and P2 finding is marked `act` and P3 findings get no mark. An answer is invalid when it is not the expected shape, names an id it was not given, leaves a finding unmarked, holds a mark that is not one of the three, or its stream is cut off.

When every reviewer of a round has finished, Intakt queues one verdict-step call for the round, run by a worker outside the round's lock. The verdict step sees the round's findings under the ids Intakt gave them (`F1`, `F2`, ...), so two reviewers that both call a different finding `F1` do not hide one of them.

These findings are kept with the round when its last reviewer finishes. So a later round of the same change, or one that finished first, does not change what the verdict step of this round sees. A new finding of a round that finished after a newer round of the same change gets an id with the round's number in front (`R1-F2`). It never shares an id with a finding of a later round.

A round whose reviewers reported no findings is recorded as judged without a model call. When the provider limits the call or the account is busy, the call is tried again later instead of being given up.

When the call fails for another reason and its retries run out, Intakt logs an error that names the round, and the round stays unjudged. `intakt:review` waiting on that round ends as `blocked` with the reason "the judging failed". A round is judged once: it then moves to `judged`, and a verdict-step call delivered again asks the model nothing and records nothing.

The Developer's list holds every P1 and P2 finding (apart from one about an unchanged line marked `defer` or `reject`) and the P3 findings marked `act`. Each deferred P3 or unchanged-line finding becomes a follow-up. A rejected one, and a P3 finding left unmarked, is on neither. After an invalid answer every P1 and P2 finding is on the Developer's list and no follow-up is made.

A P3 finding the reviewer marked as a gate gap (`gate_gap`, a case a passing `bin/check` gate misses) is never on the Developer's list. Marked `act` or `defer` it becomes a follow-up, marked `reject` it is rejected, and left unmarked it is on neither.

The result is recorded as a `judge_done` event in the ledger. It holds the ids on the act list, the ids of the follow-ups, and every finding the verdict step was given (id, severity and text), which the review page shows. Follow-ups are not stored anywhere else yet, and `intakt:review` prints the act list.

When the verdict step defers or rejects a P1 or P2 finding and gives a reason, the reason is kept with that finding in the event. A credential this install holds, or text shaped like a key or token, is replaced there by `[redacted]`. The finding stays on the Developer's list, unless it is about an unchanged line.

The verdict step is asked only about findings that need it. When every reviewer gave a verdict and all gave the same decision (none a failed review or changes without a finding), plain code marks `act` each P1 and P2 finding every reviewer reported (same severity, file and text) and the quote check kept, unless it is about an unchanged line.

Only the other findings go to the verdict step: P3 findings, unchanged-line findings and those not every reviewer reported. When the decisions differ, every finding the quote check kept goes to it. With none left, the round is judged without a model call. A reviewer's follow-up item is never sent to the verdict step. Either way the round records the same `judge_done` event.

Before the verdict step is asked, plain code (no model) runs a quote check on each finding. It reads the code a finding quotes inline between backticks (such as `` `grepName` ``). It looks for the names in it in the change: the diff and the files the diff touches, as they are in the reviewed checkout.

A finding is dropped when it quotes code and none of its quotes is found there, apart from one about [an unchanged line](#findings-about-an-unchanged-line). So a finding about a name nobody wrote ("`grepName` is not defined" on a change that only uses `customerName`) never reaches the verdict step or the Developer's list; the review page lists it apart, with its reason. A real finding at the same file and line is never merged under it.

A quote counts as found when any name in it is found as a whole name. Two backticks on each side may have spaces inside them (``` `` customerName `` ```).

Backticks the check cannot read for sure can only keep a finding: it stays when a name between them is found, and they never cause a drop. These are a space right inside single backticks, three or more backticks within a line, or a different number of backticks on each side. So are two or more backticks on each side around code that holds fewer backticks, such as ```` ``` customerName + `suffix` ``` ````.

<a id="findings-about-an-unchanged-line"></a>

**Findings about an unchanged line.** For a finding of any severity in a file the change does not touch, the check also looks in that one file, as it is in the reviewed checkout. A quote found there keeps the finding and marks it as about an unchanged line. A file that is missing, a link, under a linked folder or outside the checkout keeps nothing.

A P3 is marked also when the change holds one of the quoted names. A P1 or P2 is not marked when one of its quotes shares a name with the change and does not stand whole in that file, because it may be about the change itself.

For example, a P2 on an untouched `tests/CartTest.php` says that the new `Cart::applyDiscount()` has no test. It stays on the Developer's list whatever the model marks.

A finding about an unchanged line of a file the change does touch gets no mark: the ordinary rules above judge it, so a small local P3 edit there is `act`.

A marked finding always goes to the model, also when every reviewer reported it. The model is told to answer `act` only when the change makes that line wrong, and `defer` for an old defect the change does not affect or when it is unsure.

For a marked finding the model's mark counts, a P1 or P2 included. A deferred one is a follow-up and does not block the change, and a rejected one is set aside. A P1 or P2 leaves the list only by an explicit `defer` or `reject`, so a missing mark keeps it there; a P3 stays only by an `act`.

Fenced code blocks, quoted paths and file names, and quoted numbers are not checked. A line that starts with three backticks opens a fenced block only when no other backtick follows on that line, as in Markdown. So a line starting with an inline quote in three backticks (```` ```grepName``` is not defined ````) is read as a quote, and the lines after it are still checked.

A finding whose search target is a name, a file or a test (it says that target is missing) skips the quote check, because its quote is the very target it says is absent. Plain code runs a declaration check on it instead: when the finding's own words only say the PHP name is undeclared (such as "The class `VerdictStepDone` does not exist."), Intakt looks the name up in the reviewed checkout.

Only when the head declares it for certain is the finding dropped as refuted, with a reason such as "the head declares the class `VerdictStepDone` that the finding says is missing". When the lookup is not sure, the checkout is gone, or the name is really not declared, the finding goes on to the verdict step.

The same check covers a finding whose search target is a file or a test and whose own words only say it is missing (such as "The file `config/services.yaml` does not exist."). A file counts as present only when the reviewed checkout holds a regular file at exactly that path; a folder, a link, a path outside the checkout or a missing file does not refute it.

A test class needs a name ending in `Test`, `Tests` or `TestCase` and a parent whose name ends in `TestCase`, such as PHPUnit's `TestCase`; a class named like a test without such a parent refutes nothing.

A test counts as present when the checkout declares such a test class or a public method of such a class starting with a lowercase `test` by that name, exactly once; a mention, a comment, a helper, an interface or trait, a private, protected or abstract method or a name declared twice does not.

A bare name that could be either a class or a method (such as `testCartTest`), or a malformed one (such as `CartTest::`), refutes nothing. When the finding says `test class` or `test method`, only a declaration of that kind refutes it, and a method counts only in a class of its own file whose name nothing else in the checkout also declares (for a short class name such as `CartTest::testSaves`, in any namespace).

A wording about a missing test file is not checked this way. The reasons read "the head contains the file `config/services.yaml` that the finding says is missing" or the same for a declared test.

The head's code is only read, never run, and a file or test that is really missing goes on to the verdict step.

A finding that says more is kept too: one that quotes an error or a diagnostic, one that also says the name exists, one that calls it not implemented, or one that names a missing call ("Authorization bypass: `Thing::guard()` is missing, so any user may save"), because a declaration does not prove the method is called.

A reviewer whose findings are all refuted or set aside by the verdict step counts as approving (with a P1 or P2 set aside, only when its verdict has an approval proof); a quote drop never counts that way.

The finding's symbol is never checked, because it is a place like the file and line. So a finding without a quote is never dropped, whatever its symbol, and goes on to the verdict step's sorting. A round whose every finding is dropped is recorded as judged without a model call. When the dropped findings are why such a round has no verdict, its published comment [names them](#reviewer-for-loop-mode).

Each dropped finding is recorded with the round in the ledger, in the round's `judge_done` event, with the reason it was dropped (such as "none of its 1 quoted code fragments is in the change"). `bin/console intakt:ledger:events` prints that event. The MCP tool `review_status` returns the dropped findings, with their reasons, under `dropped` once the round is judged (see [Connecting an agent through MCP](mcp.md)).

The review page lists them under the judged findings. A refuted finding's card is marked "Refuted by the head's code", with `Dropped before the verdict step:` and its reason under it and no disclosure.

Each other card is marked "Quote not found in the code" and has a closed **Quoted code** disclosure that opens on the quotes the check counted, as many as the reason names; fenced suggested-fix blocks are not listed. Under each quote come the changed lines recorded as closest to it (see below), each with its file and line number.

The disclosure ends with the fixed line "File names, numbers and suggested-fix blocks are not checked." and the recorded reason after `Dropped before the verdict step:`. When the check counted no quote, the disclosure holds only the recorded reason. A round whose every finding was dropped does not say the reviewers reported none; `intakt:review` does not show them yet.

With each dropped finding, in the same `judge_done` event, Intakt records for each quote up to three lines the change adds that come closest to the quote, each with its file and line number: a line comes close when its names share at least half of the quote's name parts (`reasonForDrop` and `reasonToDrop` share "reason" and "drop"), and the lines sharing the most come first. Each line is cut to 160 characters, every quote of the finding gets its lines (a quote written twice gets them once), and a quote with no close line gets none. Credentials in a recorded line or quote are replaced with `[redacted]`, as in the logs; that mark is not counted as a name, so a line is never recorded only because a credential was hidden in it. Intakt reads each line from the file as it is checked out for the review and looks for credentials in the whole file, so a private key is recognized by its `BEGIN` line wherever that line is. When a credential runs over several lines of a file, as a private key does, no line of that file is recorded. No line is recorded from a file Intakt cannot read in the checkout (deleted, outside it, or the checkout is gone), nor from a symbolic link or a file under a linked folder (the link may point at a file the change does not touch), nor from a file that was swapped for a link or another file while Intakt read it, nor from a file whose path holds a credential; lines of other files can take their place. The review page shows these lines in the closed **Quoted code** disclosure, under the quote they were recorded for. A quote with no recorded lines shows alone, and so does every quote of a finding dropped before Intakt kept these lines. A quote that had a credential hidden when it was recorded shows no lines either, because the page matches the lines to the quote exactly.

### A P1 that comes back on the next head

When the verdict step is done, Intakt gives each P1 finding of the round a key. It records the keys under `p1_keys` in the round's `judge_done` event (finding id to key), which `bin/console intakt:ledger:events` prints.

The key is a hash of the finding's text and of every file it names, as that file is in the reviewed checkout. So the same finding on unchanged files gets the same key, and an edit of any file it names gives another one.

A finding names a file in three ways:

- in its file field, taken exactly as written;
- in a span between backticks, read whole, so a path with a space or any other character works there, with or without a trailing line number such as `:12`;
- as a word of its text that names a file of the checkout.

A path with a directory is read from the top of the checkout. A name without a directory (such as `B.php:12`, `Makefile` or `Dockerfile`) stands for the file of the checkout with that name, wherever it is. Spacing in the text counts only between backticks or double quotes.

A P1 gets no key (`null`), and is judged again, when:

- it names no regular file of the checkout, or its file field is not a regular file of the checkout;
- a path with a directory and a file extension it names is not a regular file of the checkout;
- a path it names is not there while the folder it points into is (a file cited with something after its name, such as `src/B.php::run()`, `src/B.php#L12` or `src/B.php(12)`);
- a name without a directory starts with the name of a file of the checkout and goes on with a character that is no letter or digit (`B.php::run()`);
- a word of its text names a file of the checkout that cannot be read, or a folder of the checkout cannot be listed;
- a name without a directory belongs to several files of the checkout;
- a word is the first part of a file or folder name with a space, wherever that file or folder is. A path or name with a space written without backticks, such as docs/Release Notes.md or Release Notes.md, gives no key.

A word with a `/` that points into no folder of the checkout (and/or) is not a file and changes nothing. A finding that mentions the name of a checkout file anywhere outside a citation the key could read (such as Core/B.php::run(), file=B.php or @B.php) gets no key either.

When a P1 with a key comes back on another head of the same change (another commit was reviewed), Intakt records a `recurring_p1_found` event in the ledger, which `bin/console intakt:ledger:events` prints. It names the round that flagged it again, its finding id there, the key and the first round that flagged it.

Each round that flags it again on another head than the first one gets one such event, also when the rounds are judged out of order. A round on the same head as the first one gets none.

A round's event waits while an earlier round of the change has all its reviews in and waits for the verdict step, because that earlier round might be the one that flagged it first. Some earlier rounds do not hold it up: one still waiting for a reviewer, one whose judging failed, and one completed by an older version of Intakt, which was never sent to the verdict step.

When a judging fails for good, the events it held up are recorded with the failure, or at the next judging of the change if the failure could not be recorded. So on heads A, B and A, rounds judged in any order give one event, for the round on B, as long as no earlier round is still waiting for a reviewer.

If an earlier round was still waiting for a reviewer and is judged later, the events recorded before stay and its judging adds its own, so A, B and A can then give two. A P1 without a key never counts as recurring. The round itself is still judged as usual.

When Intakt already keeps an escalation verdict for that P1, it records the reuse of that verdict instead of asking for an escalation review again. That verdict is the separate verdict of an escalation review, kept per finding under the same key. The reuse is an `escalation_verdict_reused` event after the `recurring_p1_found` one, naming the verdict's outcome (`confirmed` or `rejected`) and the round that gave it.

The reuse asks no model, and edited files give another key, so nothing is reused on changed code. A P1 that names no regular file has no key and is judged again. Without a kept verdict, Intakt queues an escalation review of that P1 (see below).

The escalation review of a P1 that comes back shows the stronger review the one finding and the diff, with the diff of every file the finding cites first and whole, and cuts only the rest of the diff when it is long. A cited file is a path or a name with an extension in the finding's text. If none of those files is in the diff, or they alone are too long, Intakt builds no prompt and gives its own reason.

A queue worker runs the escalation review after the round is judged.
It asks the project's strong tier, with no tools, whether the one finding is real (`confirmed`) or not (`rejected`), and why.
The reasons are redacted, so a secret the model quotes is not kept.

It fails with Intakt's own reason, and gives no verdict, when the project maps no model to the strong tier, when the finding's code would be cut from the prompt, or when the answer cannot be read: anything but `confirmed` or `rejected`, reasons that are empty or only spaces, or a field the answer must not have.

A provider error (a rate limit, a rejected key, an outage) is not a failed escalation at first: it stays an error, so the call can be tried again.
A busy account or a rate limit is waited out, as long as it lasts.

A passing provider failure is tried again twice, however long the escalation waited for the account before.
Any other error is tried again twice as well.
When the escalation's message is parked after its retries, for any error, `escalation_failed` follows for that round and finding, so the escalation is never left pending. A round whose head was handed over (below) gets no `escalation_failed`: the hand-over already settles it.

The worker's log and a parked message then name the failure in Intakt's words, never in the provider's, because a provider's message can repeat a key.
Intakt keeps the verdict for the finding's key and records an `escalation_reviewed` event with the round, the finding id, the key, the outcome and the redacted reasons, which `bin/console intakt:ledger:events` prints.

A later round with the same P1 on unchanged files reuses the kept verdict (`escalation_verdict_reused`) and asks no model.
When the escalation review rejects the finding, Intakt starts the next round of the change on the same commit, from the repository and base branch the rejected round was read from; a round that recorded neither gets none.

That is at most one automatic re-review per commit: when the reviewer holds the finding again in that round, no further round is started for it, and an earlier round of the same commit without a rejection does not count.
A rejection reused at a round's judging starts no round, and a rejection starts none either when the commit's reviews were withdrawn or when the change's next round was already opened.

The reviewers of every later round are shown the outcome and reasons of each escalated finding that is still open and in their own brief, and are asked to hold a rejected one again only when the reasons are wrong for the code.
When the review confirms the finding, no round is started: the next build of the change runs on the strong tier.

A failed escalation records `escalation_failed` with Intakt's reason and keeps no verdict, so a later round of the same P1 is reviewed again.
The review runs once per round and finding: a message delivered again asks no model and records nothing more.

When two rounds of the same P1 are reviewed at once, only the first verdict is kept, and the other round records its reuse.

When the same P1 (on a key as above) is flagged on a third head of the change, Intakt marks the task as handed over to the Maintainer instead. It records `recurring_p1_handed_over` (round, finding id, key and the earlier heads' first rounds), asks no escalation review and reuses no kept verdict.

A head handed over for one P1 gets no escalation work for any other P1 either: no review, no reused verdict, no re-review, also when a later round on that head is judged.

An escalation review already queued for that round is dropped. From then on, `intakt:build:tier` and `intakt:build:model` with `--change` choose no tier for the change, until a round on a head first seen after the handed-over round is judged without that P1 ([Which tier a build starts on](#which-tier-a-build-starts-on)). A push that only merges main in keeps the earlier review, so it lifts nothing.

A judged round whose recorded head cannot be read never lifts the refusal. When it flags that P1, the refusal holds or comes back until a head first seen after it is judged without the P1; otherwise it changes nothing.

A hand-over after the escalation worker's first check can still let one model call run; its result or failure records nothing and is not retried.

Heads count in the order they first flagged the P1, under any letter case or spelling of the pull request's address, so a round of an earlier head judged late still hands over the third. A second round on a head already flagged is no new head, and a P1 that names no regular file never counts.

When three or more heads flag the P1 under more than one stored spelling (from before the address migration), every flagging head is handed over.

## How long conversations are kept

Intakt stores the conversation of each reviewer that runs inside Intakt (the prompts with the reviewed code and diff, and the replies) so a round can be read afterwards; a reviewer in a review job stores none. The `retention` setting in `config/intakt.yaml` says how long:

```yaml
retention:
    conversation_days: 30
```

`conversation_days` is a whole number of days from 1 to 36500 (default 30) or `forever`, which deletes nothing. A task that runs every ten minutes deletes each conversation whose last message is older than that. What a Developer said before a [usage limit](#a-build-at-a-limit) stopped it follows the same setting.

A conversation of a review round that is still open (collecting verdicts, or complete and waiting for its judging) is kept whatever its age, and so is every conversation started after the oldest open round began, which covers an earlier attempt of a retried reviewer.

A round stays open only until the upper wait of its panel (one hour for each reviewer plus one for the judge) runs out, when the review ends it as `no outcome in time`, so a round left behind by a crashed worker keeps nothing for longer than that. A round whose judging failed for good counts as finished at once, so its conversations expire.

The task runs in the scheduler worker: the container starts it, and on an install from a clone run `php bin/console messenger:consume scheduler_retention`. Only conversations are deleted: the ledger, which records what happened, is never touched. A value that is not a whole number from 1 to 36500 or `forever` stops the application at start with a message naming the key.

Besides conversations, the same task deletes the session files that Claude Code and Codex save for a review round's reviewer so it can resume after a network outage (under `var/claude-code*/.claude/projects/` and `var/codex/homes/*/sessions/`), once they last changed longer ago than `conversation_days`. A resume after a longer wait starts the review over.

## The Maintainer's urgent share

The `maintainer` setting in `config/intakt.yaml` sets when the flow report ([Showing the flow report](#showing-the-flow-report)) names too many urgent tasks as a finding:

```yaml
maintainer:
    urgent_share: 0.5
```

`urgent_share` is a number from 0 to 1 (default one third). When the share of open tasks labeled `priority:urgent` is strictly above it, the report prints `finding for the session: more than <share> of the open tasks are urgent (maintainer.urgent_share)`, the share as a percent rounded down to four decimals, never up (`0.9999` prints `99.99%`, one third `33.3333%`). A value outside 0 to 1, or one that is no number, stops the application at start with a message naming the key.

## Disk floors

Intakt can check whether a folder's disk still has room for new work. The `disk` setting in `config/intakt.yaml` sets the two floors:

```yaml
disk:
    min_free_bytes: 2147483648
    min_free_inodes: 100000
```

`min_free_bytes` (default 2147483648, which is 2 GiB) and `min_free_inodes` (default 100000) are each a whole number of at least 1. Below either one, the check holds new work on that folder; work already running is not stopped, and the hold clears by itself once space is back. A file system without a fixed inode count (btrfs) is checked by its bytes only. A value that is not a whole number of at least 1 stops the application at start with a message naming the key. Two steps ask the check: a mirror update (`intakt:mirror:update`, also inside `intakt:build:task`) checks the project's mirror under `var/mirrors` (or `var/mirrors` itself before the first mirror, and also when the folder in the mirror's place is not a valid mirror and gets replaced), and a build clone (`intakt:build:clone`, also inside `intakt:build:task`) checks the folder the clone goes into. Below a floor, or when the disk's free space cannot be read, the step fails with that reason and makes no mirror, clone or folder; run it again once space is back. The mirror update of a build's pre-push check is not held, because that build is already running. For now `intakt:build:task` records a held step as a failed one. For a watched pull request a hold is a wait, not a failure: the pull request is read again a minute later, and the hold counts toward none of the four failures in a row that hand it over. A disk whose free space cannot be read still counts as a failure. The Status page (`/lanes`) measures the mirrors folder (`var/mirrors`, or the nearest folder above it that exists) on every load, and shows a hold on it at once without looking at the mirrors; only when that folder is not below a floor does it also measure each valid mirror in it (a mirror can be mounted on a disk of its own; any other folder there is not measured): below a floor it shows "New work is paused because the disk is low on free space." (or "on free file slots (inodes).") with the folder, the free amount and the floor, and when no folder is below a floor but the free space of one cannot be read it shows that instead; the line is gone on the first load after space is back. A build clone's folder is chosen by the caller, so the page does not measure it. See [Disk floors](../architecture/disk-floors.md).

## Composer policy

The `composer_policy` setting in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names) tells the PHP language plugin which Composer changes are routine:

```yaml
composer_policy:
    trusted_vendors: [symfony, doctrine]
    package_types: [library, symfony-bundle]
```

`trusted_vendors` defaults to `symfony` and `doctrine`, each written without a slash. `package_types` defaults to `library`, `symfony-bundle` and the types of the official Symfony AI components. A list you set replaces its default. The setting applies to the whole installation, not to one project. A value Composer would refuse as a vendor name stops the application at start with a message naming the key. See [Dependency policy](../architecture/dependency-policy.md).

## Deciding a dependency change

`php bin/console intakt:dependencies:decide <project> <head>` compares the head's `composer.json` and `composer.lock` with the ones where the head left main (its merge base, not main's newest commit, so packages main added since are not counted as removed), read from the project's mirror (run `intakt:mirror:update` first). Routine are: a new package from a trusted vendor, of one of the listed types, locked in `composer.lock`, with no binaries, no Composer plugin, no autoload files or classmap, no include path, no target directory, no lock entry key beyond the ones Intakt knows, and autoloading only its vendor's own namespace from its own folders, whose source and download are that vendor's own GitHub repository at the commit its release tag names upstream, with no other download mirror; a constraint update, and an updated package at its release tag from the same repository whose lock entry changes nothing but its release data (version, download, time, requirements, description and the like, and its branch alias); a trusted package moved unchanged between `require` and `require-dev`; and a `@beta` or `@RC` flag for a package the same change adds. Everything else needs you: another vendor's package (transitive ones too), a removed package, a commit that is not the upstream tag, a change to Composer's own settings (`scripts`, `config`, `repositories`, `autoload`, minimum stability and the like), and a change that cannot be read (a lock or manifest file that is not valid, a commit the mirror lacks, a shallow mirror, a git call that fails or times out). Looking up a tag reaches GitHub; when it cannot, the change needs you.

Intakt looks up each tag once, for at most 10 seconds, and all tags of a change for at most 30 seconds together. After the first lookup that fails it tries no other, so run the command again when GitHub answers.

For a pull request handed to Intakt, the watcher asks you nothing after a failed lookup and reads the head again after ten minutes.

When the reason says that the lookups before a tag took too long, the update holds more packages than fit into the 30 seconds. Running the command again seldom helps then: decide the change yourself, or split it into smaller updates. The comparisons with main have a limit of 60 seconds, which only a very unusual history reaches.

The command prints `new package <name>` for each new package, `owner <package or setting>: <reason>` for each reason, then `decision: routine` or `decision: needs the owner`, and exits with 0.

Names and reasons come from the change's files, so control characters in them are printed escaped (a newline as `\n`, the 8-bit control U+009B as `\u{9b}`). A head that is not a full commit id of the mirror's own format (40 characters for SHA-1, 64 for SHA-256), and a project name that is not a folder name, are refused with exit 1, their control characters escaped the same way.

## Intakt's GitHub App

Intakt acts on GitHub as its own GitHub App, never with a personal token. Give it three values, the way you give it a provider key (Symfony secrets with `php bin/console secrets:set`, or `.env.local`, or the real environment): `GITHUB_APP_ID` (the App's id), `GITHUB_APP_INSTALLATION_ID` (the id of its installation on your account) and `GITHUB_APP_PRIVATE_KEY` (the App's private key, the whole PEM text).

From the private key Intakt signs a proof of identity that lasts under ten minutes and exchanges it for an installation token that lasts an hour. It asks for a token for each call to GitHub and keeps one only while it has more than a minute to live; after that it asks GitHub for a new one.

If the exchange fails (a wrong key or id, a removed installation, no network, an answer without a token or with an expiry date that does not exist, or a token that has expired or has less than a minute to live), the call fails with that reason and Intakt tries nothing else: no personal token, no `GITHUB_TOKEN`. The failure names the status or the kind of error, never the key or a token.

GitHub can answer that Intakt used up its hourly allowance: a 403 with no calls left, a 403 or 429 that says how long to wait (in seconds or as a date), or, for GraphQL queries, any answer with none left.

Intakt then makes no call of that kind with the installation's token until the reset time GitHub named, however far away it is (one minute when none was readable or the named time has already passed). The call fails as rate limited with that time; a 429 is not retried.

GitHub counts its ordinary (REST) calls and its GraphQL queries in separate pools, so each pause holds only calls of its own pool:

- **REST:** reading pull requests, posting reviews, publishing verdicts, the access checks of `intakt:forge:trust` and the repository list of `intakt:forge:installation`.
- **GraphQL:** reading the history of an issue (who last edited it and who applied its labels), checking whether your send-back comment was edited, and deleting a branch.

When two answers of the same pool name different times, Intakt waits for the later one. Any other 403 is an ordinary refusal. Every REST answer's remaining allowance, hourly allowance and reset time are kept in the shared cache, so all workers see the latest reading; a GraphQL answer records none, because its pool is not the one the reserve below watches.

Intakt keeps a reserve of the hourly allowance for the calls it cannot do without: 20% by default. To change it, set `reserve_percent` under `github:` in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names), a whole number from 0 (no reserve) to 100, and run `php bin/console cache:clear` (see `config/intakt.example.yaml`); any other value makes `cache:clear` fail with an error that names `intakt.github.reserve_percent`.

While less than the reserve is left, Intakt reads each project's list of open pull requests once a minute on average: each listing makes the next one due a minute after this one was due or ran, whichever is later, and a listing that comes half a minute or more before its due time fails as rate limited with the reset time, without a call.

Reading the CI of a head, reading a pull request, posting a review, publishing a verdict, the access checks and the installation check always go on. `/reviews` shows the installation's calls used and remaining this hour and whether the reserve is in force (see [The dashboard](#the-dashboard)).

While GitHub's own pause holds, a watched head whose CI could not be read waits for the reset time and is not counted as failing, unless Intakt cannot save that reset time, which counts as a failure of that head and backs it off (see [Watching pull requests](#capability-tiers-per-project)).

To check the installation, also set `GITHUB_APP_PERMISSIONS` (the permissions the installation must hold, as `name:level` pairs separated by commas, for example `contents:write,pull_requests:write`; each permission at most once, a name given twice is refused) and `GITHUB_APP_REPOSITORIES` (the repositories it must cover, as `owner/name` separated by commas).

`php bin/console intakt:forge:installation` reads the installation back from GitHub and compares it with both lists, exactly: a permission at another level, a missing or extra permission, and a missing or extra repository each make the command fail with a message that names the difference, and, through the check Intakt runs before its first call to GitHub, every read or write on GitHub is refused until the installation matches.

When all match, it prints the permissions and repositories it read and exits with success. If GitHub cannot be reached, refuses the read, or lists fewer or more repositories than it counts, the check fails with the reason and tries nothing else. The messages and logs never hold the key or a token.

Intakt also runs the same check by itself before its first call to GitHub: until the installation matches, every read or write on GitHub fails with the difference named, and nothing is read from or posted to a pull request.

`php bin/console intakt:forge:trust <owner/name> <login>` shows whether an account may steer Intakt on a repository. A person counts only with write access (the admin, maintain or write role; triage and read do not), which Intakt asks GitHub with its App's token on every check. A bot account (a login ending in `[bot]`, or one GitHub marks as a bot) never steers, whatever its permission, except two: Intakt's own App, whose name Intakt asks GitHub for, and the maintainer's App, whose slug you set in `GITHUB_MAINTAINER_APP_SLUG` (leave it empty while you run no maintainer App). Those two steer only while GitHub reports write access for them on the repository, asked with the App's token like a person's; without it they count as `non-writer`. The command prints `writer`, `non-writer`, `foreign-bot`, `own-identity` or `maintainer` and whether that steers. If the token exchange fails, the installation does not match, or GitHub refuses the read or answers something Intakt cannot use, the check fails with the reason and tries no other credential. No event is checked this way so far: Intakt reads who applied an issue's labels (an App is named with `[bot]`, as here), but nothing applies the rule to them yet.

To move Intakt from the co-existence Apps to the earlier loop's Apps at the takeover, and back, follow [Taking over from the earlier loop](takeover.md).

Set `GITHUB_OWNER_LOGIN` to your own GitHub login: while it is empty no approval counts and a held change stays held (see [Holding a risky CI change for your approval](#holding-a-risky-ci-change-for-your-approval)).

Intakt reads a pull request from GitHub with that token: you name it by its web address (`https://github.com/<owner>/<repo>/pull/<number>`), and Intakt reads its head, its base (where the branch left the base branch), the diff, the changed files (a renamed file counts as the old path deleted and the new one added) and any file as it is at the head. GitHub lists at most 300 changed files, so a pull request that changes 300 files or more cannot be read yet. It can tell that the head moved during a review, and whether the new commits only added to the old head or replaced it; a merge of the base branch is always treated as new commits to review again, and new commits that change 300 files or more count as a replaced head, so earlier approvals do not carry over. A short failure at GitHub (a server error or a dropped connection) is tried again up to three times. Any other address, or a pull request GitHub does not know, is refused as not found.

Intakt posts the outcome of a review round as one review comment on the pull request, tied to the head it reviewed. The comment ends with the round's one-time token in a hidden HTML comment (`<!-- intakt-review-token: ... -->`), so Intakt can later tell that the review on GitHub is the one it counted. Just before posting, Intakt reads the pull request again: if the head moved during the round, the round is stale and nothing is posted. Before that, Intakt redacts the text: every credential value the job that wrote the text held (also when the text holds it JSON-encoded once or more, whatever the nesting, including line breaks, quotes and accented or other non-English letters written as escapes), the values of authorization, cookie and API key headers (in plain text, quoted, shell-quoted, in JSON at any depth, in `print_r` or `var_export` dumps including list values and lists inside lists, and Digest parameters; a list of header values that is the value of a quoted key in JSON or a `var_export` dump becomes one `[redacted]` and the fields after it on the same line stay, while any other value in brackets, like `Cookie: [a]; sid=...`, `Authorization: ['Bearer x'] ...` or a quoted key inside another header's value such as `Cookie: x; 'authorization': ["a"], sid=...`, is redacted whole, to the end of its line or quote), the user and password of a URL (`https://user:password@host`, also as JSON writes it, `https:\/\/user:password@host`), and strings shaped like secrets (GitHub and cloud tokens, bearer tokens, private key blocks) become `[redacted]`; when a header's end cannot be found, the rest of the text is redacted, and a header list in a `print_r` dump is redacted to the end of the text, because `print_r` does not quote values and its end cannot be told apart from a value (redacting too much is accepted, stopping too early is not). Then Intakt scans the text with `gitleaks` (which must be installed where Intakt runs, on the path or named by `INTAKT_GITLEAKS`, and needs several gigabytes of address space when it starts, so a tight memory limit makes every post fail): if the scan still finds something that looks like a key or password, nothing is posted. If the pull request cannot be read again, GitHub refuses the post or cannot be reached, or the scan cannot run, the post fails with the status or the kind of error. The post is never tried again, because GitHub may have stored a review it answered with an error, and a second try would post it twice. No review round uses this yet. Intakt does not fetch or push with git yet, so no git command uses the token so far.

## Releases

Releases normally come from the [release train](../releasing.md#the-release-train): twice a day it cuts a release from a green `main`, but only when a `feat` or `fix` commit landed since the previous tag. The owner cuts milestone versions by hand. Every release is a signed tag and a GitHub release; from `v0.5.0` on it is a full release, not a pre-release. A milestone may get hand-written notes, as `v0.1.0` and `v0.5.0` did; every other release uses generated notes.

A pull request from this repository (not from a fork) is labeled `feat`, `fix` or `docs` from the type in its title when it is opened, reopened or its title changes (a new push leaves the label alone, because the label follows the title), so the notes list it under Features, Fixes or Docs; anything else lands under "Other changes".

A pull request whose labeling run failed, or that was retitled before this rule reached `main`, can still carry the label of an old title; the person preparing the release then corrects or adds the label by hand. No CHANGELOG file is kept. See [Releasing](../releasing.md).

## The weekly report: the loop's reviews and Intakt's

When Intakt reviews for the loop, the loop's GPT reviewer can still post a review on the same head of a pull request. `php bin/console intakt:reviewer-for-loop:weekly-report <folder>` compares the two, from recorded pull requests.

The folder holds one JSON file per pull request with `pullRequest` (its number), `loop` (the loop's account), `intakt` (Intakt's App account) and `comments`, each with `author`, `head`, `postedAt` (a moment with its offset, as GitHub writes it, for example `2026-11-03T09:12:00Z`) and `body`; see `tests/Fixtures/ReviewerForLoop/weekly/`.

Every file ending in `.json` is read, in name order; other files and subfolders are skipped. Nothing fetches the comments from GitHub yet, so the folder has to be recorded first.

The week is the seven days before `--until` (a moment with its offset; without it, now). Only reviews are compared: on the loop's side, a comment whose `Reviewer:` line names `gpt` (the loop's other reviewers and its ordinary messages are left out), and on Intakt's side, a comment with a verdict block (a JSON line or a json fence, even one that cannot be read). A head belongs to the week in which the last of these reviews on it was posted: a review posted exactly at the end of the week belongs to the next week. Comments by other accounts are ignored. Both sides are read with the rules for the loop's reviews above (Intakt publishes its review in the same shape). The command prints the week, then a table with one row per head (pull request, head, each side's decision per reviewer, the agreement, the matched findings, and the findings only the loop or only Intakt raised, by severity, file and line), then a summary line. The agreement is:

- `agree` when both sides ask for changes, or both approve;
- `disagree` when one side asks for changes and the other approves;
- `incomplete` when a side posted no review on the head, or one of its reviews could not be read, even when another of its reviews asks for changes. A review that cannot be read never counts as agreement.

Otherwise a side asks for changes when any of its reviews does. Findings are matched by file and line (same file, lines at most 3 apart, a spot several reviewers of one side raised counts once); a finding Intakt files under `Follow-ups:` in an approval still counts as a finding. A finding line without a file and line is not read. An end that is not such a moment, a folder that cannot be read, or a file in it that is not a recorded pull request, stops the command with an error that names it.

## The task report

`php bin/console intakt:reviewer-for-loop:task-report <project>` prints what happened to the tasks Intakt built in a project (named as in the configuration) in one week. It reads Intakt's own records, asks GitHub when each pull request Intakt opened was merged, and changes nothing.

The week is the seven days before `--until` (a moment with its offset, for example `2026-11-09T00:00:00Z`; without it, now). Something recorded or merged exactly at the end of the week belongs to the next week.

It prints the week, then a table with one row per task and these columns, then the totals:

- `task`: the issue number.
- `builds`: runs that got as far as their build job, reworks included, also when that step then failed. A bug task parked because its issue lacks a part is not a build.
- `send-backs`: reworks that were accepted. A merge of main after a blocker is not one. A head that was sent back and not reworked is not counted.
- `hand-overs by cause`: how often the task was handed to a person, for example `review_cycles 1, review_budget 1`, or `none`. The same cause counts once until Intakt records a new build step for the task. A cause that is not a plain name shows as `unreadable`. A head that was handed over because watching it kept failing, or by the hand-back check, is not counted.
- `cycles to merge`: for a task whose first merge falls in the week, the pull requests Intakt opened for it plus the reworks accepted on them until that merge, from any week. `1` means the first pull request was merged without a rework; a build that fails before it opens one is no cycle. `-` means the task was not merged in this week.
- `tokens`: for the same tasks, all tokens of their builds, sizing and reviews up to the end of the week, cached tokens included. `at least` before the number means that the usage of a build or model call is not known, or only a part of it.

The last line of the totals gives the number of merged tasks, and the cycles and tokens per merged task.

A pull request that no build of this install opened is left out, so your other loop's work does not show without `--loop`. The report shows no limits, reset times or recorded failure texts.

**Beside another loop.** Add `--loop=<account>` with the account that opens that loop's pull requests, as GitHub shows their author, for example `--loop='my-loop[bot]'`. The report then also lists that loop's tasks, and ends with a table of both sides' totals.

A task of the other loop is an issue that one of its pull requests closes (`Closes #12`). A pull request that closes no issue is left out and counted in a last line. The columns mean:

- `builds`: pull requests opened in the week plus send-backs, always `at least`, because a run that pushed nothing leaves no trace.
- `send-backs`: heads that Intakt's review or a failed CI run sent back and that a newer head followed. Intakt's review counts only in a project with the mode `reviewer-for-loop`. What the loop's own reviewers sent back is not recorded.
- `hand-overs by cause`: those Intakt recorded on the loop's pull requests, once per commit and cause, always `at least`. What the loop itself handed over is not recorded.
- `cycles to merge`: as above, from the loop's pull requests and send-backs.
- `tokens`: for a merged task, those of Intakt's reviews that counted for the loop, always `at least`. What the loop itself used is not recorded.

`not recorded` means that the report finds the figure neither in Intakt's records nor in GitHub's list of pull requests. It never estimates one.

The table of both sides counts each pull request and each send-back once, also when it closes two issues. The report reads that project's newest 5000 pull requests. When there are more, it says so, shows send-backs as `at least`, and shows merged tasks, their cycles and their tokens as `not recorded`.

A week with nothing recorded, or a project Intakt knows nothing about, says so and exits with 0. An `--until` that is not such a moment, or a blank `--loop`, is refused with exit code 2. When GitHub cannot be read, accepts no more reads for now, or does not find a pull request in the project's own repository, the command says so, prints no report and exits with 1.

A pull request whose address names another repository, for example from before the project moved, adds no merge, cycle or review tokens. The last line says how many there were.

## The sample repository

`fixtures/sample-repository/` holds a small shop project to try a review on. `base/` is the base commit and `pull-request/` holds the files the pull request branch adds or changes. The branch carries three deliberate issues (a bug, a new function without a test, and a command built from input), listed in `issues.json` so a later check can tell whether a review found them. The folder's `README.md` has the git commands that turn it into a repository with a `main` branch and a `sample-change` branch. The demo builds that repository for you (see below). The same folder holds `bench/`, eight small changes (three of them without any defect) with the defects planted in them, which measure how well reviewers find defects. `php bin/console intakt:bench:review <change> --project=<project>` reviews one of them (a folder name under `bench/`, for example `free-shipping`) with the project's Code reviewers and prints, for each reviewer, the planted defects it caught or missed, its false alarms on a change without defects, the tokens and the time it used, and the judge's act list, with the Intakt version and a hash of the review prompts and of the bench files. **It calls your paid models**, so it runs only when you ask: nothing in `bin/check` or CI runs it. Start the workers first, as for `intakt:review`. It builds its own temporary repository for the run in the system's temporary folder and removes it afterwards. A reviewer that failed is shown with its harness failure, and its missed defects are not counted against it.

### The review bench

`php bin/console intakt:bench --project=<project>` reviews every bench change, one after the other in name order, the same way, except that it builds each checkout under `var/bench/checkouts/` and removes it after its review. Add `--repeat=<n>` to review each change `n` times (1 by default, at least 1), each time from a fresh checkout, to see how much the answers vary. The report comes in three parts:

1. **Failure causes**, before any figure: every missed defect with its cause (`reviewer`: the model missed it; `bench`: the expectation cannot hold), every false alarm on a change without defects with its place (cause `reviewer`), and every run where a reviewer failed (a provider or tool failure) with its reason. Those failed runs are left out of the defect counts.
2. **Figures**: one line per run of each change and per reviewer, then whether the runs of that change agreed: `runs agree` when every run reached the same decision and each reviewer caught the same defects and raised a false alarm or not in each, `runs disagree` otherwise, and `runs not comparable` when fewer than two runs are left after leaving out failed ones. This only tells you whether the runs agreed; it is not a statistical claim.
3. **Totals per reviewer and model** over every run: planted defects found out of planted, false alarms, failed runs left out, rounds and tokens.

Each reviewer is named by its role, tier and the model its calls ran on (for example `role-1 (standard, model big)`), so runs of one role answered by another model are counted apart. A reviewer that failed before any call has no model and is named `model not recorded` in its run's line; in the totals it joins the line of its role and tier when that role and tier has exactly one model line (for example `role-1 (standard, model big)`), and keeps its own `model not recorded` totals line when it has several model lines or none, since the model it would have used is then unknown. Every figure is labeled as measured. It also writes everything into one JSON file under `var/bench/`, named after the moment of the run in UTC (for example `var/bench/20261115T103000Z-1a2b3c.json`), and prints its path: the Intakt version, the hashes of the review prompts and of the bench files, and per change whether its runs agreed and, per run, the decision, the judge's act list and per reviewer its models, the caught and missed defects (each miss with its cause), the false alarms, the other findings, a harness failure, the tokens and the time. **It calls your paid models** for every change and every repeat, so it too runs only when you ask, and nothing in `bin/check` or CI runs it. When a review cannot run (for example the project maps no model to a tier its panel needs), it stops with the error, exits with 1 and writes no file. Comparing result files with each other comes later.

**What a run costs.** Each review of a bench change is one round of the project's panel: every reviewer reviews the change once. The Code reviewers' verdict step makes one model call when a finding is left that plain code does not mark (a P3, a finding not every reviewer raised, or any finding the quote check kept when the reviewers' decisions differ); otherwise the round is decided without that call. A run reviews the eight changes `--repeat` times.

On the demo panel of the project `sample` (two reviewers, `correctness` and `security`), `--repeat=3` makes 24 rounds: 48 reviewer reviews and at most 24 calls of the Code reviewers' verdict step, all billed to your keys or token. A reviewer may send several model requests in one review while it reads the change through its tools.

The report's `calls` is the number of usage reservations (one per started review call), not of single model requests, so the tokens of those requests are summed under one call and `calls` can be lower than the requests sent. The report and the result file count the reviewers' tokens only, not those of the Code reviewers' verdict step. Intakt prints no price for a bench run: multiply the reported tokens by your provider's prices for a figure in money.

**Reading a bench result.** Read the failure causes first: a `harness failure` means the run says nothing about the reviewer (the provider or a tool failed) and is left out of the defect, false alarm and agreement counts (its rounds, calls and tokens are still totaled), and a miss with cause `bench` points at the bench, not the model. Then, per reviewer, the totals line answers the three questions of [the bench page's table](../bench.md#review-bench):

- **Defects found**: `<n> of <m> planted defects found`. The bench plants five defects, so with `--repeat=3` a reviewer that ran without a failure has 15 to find.
- **False alarms**: `<n> false alarms`, findings on the three changes without any defect. A finding on a change with a planted defect that matches none of its defects is not counted as a false alarm; the result file lists it under `unmatched`.
- **Tokens per change**: the total tokens divided by the number of reviews (8 times `--repeat`, for example 24).

The review bench section of `docs/bench.md` also holds one sentence, `Each change ran 3 times.`, which tells the dashboard how many runs the published result covers. The dashboard reads the count only when that sentence appears exactly once in the section; if it appears twice or more, or the number is 0 or written with leading zeros, it shows the published totals without a run count. The command prints no row for the panel as a whole. Its panel row is worked out by hand from the result file: a planted defect counts as found by the panel in a run when at least one reviewer caught it there, and its false alarms and tokens are the reviewers' added together. Under the figures, `runs agree` means a change got the same outcome in every repeat, and `runs disagree` that the answers varied, so one run's figure for that change is a matter of luck. The result file is written inside the install: with docker compose it is in the container under `/app/var/bench/`, outside the data volume, so copy it out (for example `docker compose cp intakt:/app/var/bench ./bench-results`) before you remove the container.

A key checked and accepted from the browser is kept in the data volume, in `var/data/provider-key.json` (`/app/var/data/provider-key.json` in the container), a file only the app user can read (mode 0600). The page shows only that a key is configured, with its provider and at most its last four characters; the key itself is never shown again and never written to a log. The check is one short call to the key's provider with the model your config maps to the `light` tier on that provider (for a Hugging Face token, the `light` tier on `openai_compatible`), taken from the first project that has one; to check with another model, change that tier. Without such a project, as on a fresh install, it is the `light` model the sample project would get. A key the provider refuses, or that could not be checked, is not kept. A value in `.env.local` (or the environment) or in the secrets vault wins over the kept key; the kept key is used for a provider only when there is no such value, and, as with `.env.local`, after the app is restarted or its cache cleared. One case keeps the provider switched off even with a kept key: the secrets vault holds a secret of the same name, and `SYMFONY_DECRYPTION_SECRET` decodes to a key of the wrong length, or there is no decryption key at all (it decodes to nothing and the vault has no key files). The vault is asked before the kept key and fails with an error there, so Intakt does not turn the provider on; repair the decryption key or remove that secret from the vault, then restart the app or clear its cache. An empty secret, or one a wrong key of the right length cannot open, does not stand in the way: the kept key is used. A kept file that cannot be read (damaged, or holding no key of a known form) is ignored, and standard error shows `The kept provider key could not be read, so it is not used.` when the configuration is built; remove the file (then keep a key again from the browser if you want one) and restart the app or clear its cache. A kept Hugging Face token is kept and hidden from logs but turns on no provider.

## The demo with docker compose

```
cp .env.dist .env.local   # optional: set one or two provider keys (or HF_TOKEN)
docker compose up -d --wait
```

No file needs editing to start: without `.env.local` the dashboard opens, and `docker compose up -d --wait` returns once the container reports healthy, which it does only when the dashboard answers and the sample is seeded. A review needs at least one of `ANTHROPIC_API_KEY`, `OPENAI_API_KEY` and `HF_TOKEN` in `.env.local` (copy `.env.dist`; every value in it is optional), or one key or token pasted on the setup wizard's AI account step (below). When `APP_SECRET` or `MERCURE_JWT_SECRET` is empty, the first start makes a random one (64 hex characters) and keeps it in the volume, in `/app/var/data/app-secret` and `/app/var/data/mercure-jwt-secret` (mode 0600, never printed), so a restart keeps it; a value you set in `.env.local` wins and no file is written for it. A start that cannot write the file stops with `intakt: could not make or read APP_SECRET in <file>; ...`. The image is built from the `Dockerfile`, the dashboard answers on `http://localhost:7781` (on this computer only), and the data lives in the volume `intakt-data`.

The demo has no container engine and no Docker socket, so it runs no boot, no probe canary and no probes in review jobs, and `compose.yaml` sets none of the [security options probes need](#probes-in-intakts-container).

The first start seeds the demo, in the volume:

- the sample repository at `/app/var/data/sample-repository`, with the branch `sample-change` to review against `main`;
- the project `sample` in `/app/var/data/intakt.yaml`, with a panel of two reviewers (`correctness` and `security`) that must both approve. With one Anthropic or OpenAI key, both reviewers use that provider; with both keys, `correctness` uses Anthropic and `security` uses OpenAI. With `HF_TOKEN` beside one or both keys, `security` moves to Hugging Face, so the two reviewers use two providers; with `HF_TOKEN` alone, see [Running the demo on a Hugging Face token](#running-the-demo-on-a-hugging-face-token).

Open `http://localhost:7781`. While no review has run yet, `/` sends you to the setup wizard's last step, **Ready to start** (`http://localhost:7781/setup?step=5`), which opens with **See a real review**:

- **Watching a recorded review** needs no key. When the demo run can be played, **Play the demo run** sits under the title as the step's one main button, with "1 minute · no key" above it (see [Playing the demo run in the dashboard](#playing-the-demo-run-in-the-dashboard)); otherwise one plain line says that this install has no recorded review.
- **Running it live with your key**: go to step 3, **AI account** (the line under the title says so while no provider has a key), paste the key or token and press **Keep the key**, restart Intakt (`docker compose restart intakt`) so the sample project gets its reviewers, then go to step 5 and press **Start the first review** under **First review**. It reviews the sample change, the same review as `intakt:demo` below, and opens its live review page, where each reviewer and then the verdict appear as they come in.

Between the two, three small pictures show what a review does: the Code reviewers (**Read**, "Two AI labs"), the owl of their verdict step (**Check**, "The owl") and the Developer (**To fix**, "Only what matters").

Once a review has run, `/` opens the board on a computer and Waiting on you on a phone, or the newest review when every card is Done, nothing is running and nothing waits on you (the board is then at `/?board=1`, which the Now entry of the menu opens), and the Projects page's **Set up Intakt** button leads to the setup wizard's first step. Keeping a repository address, creating the GitHub App and adding more than one key from the browser are not built yet: they are done in configuration today (`config/intakt.yaml` or the file `INTAKT_CONFIG` names, `.env.local`, and [Intakt's GitHub App](#intakts-github-app)).

Once `intakt:server:health` reports healthy, a demo start ends its log with one line, `intakt: the dashboard is ready at http://localhost:7781`. The entrypoint asks a bounded number of times and never fetches the board, so a slow board is not made slower. The line is printed only when the health check passes before the attempts run out (10 by default, `INTAKT_PROBE_ATTEMPTS`); after that many checks without a healthy answer it is not printed and standard error says so.

`docker compose up -d --wait` returns when the container's health check passes (`intakt:server:health` reports healthy, the dashboard answers and the sample is seeded), which can be a little after that line. The start no longer prints the review command. Print it, and the line that connects an MCP client, when you want them, in the repository folder:

```
docker compose exec intakt php bin/console intakt:sample:show /app/var/data/sample-repository
```

It prints the command that reviews the sample change, in the form your shell runs from the repository folder (it runs the console inside the container):

```
docker compose exec intakt php bin/console intakt:review sample-change --project=sample --repository=/app/var/data/sample-repository --base=main --task="Add a shipping cost by weight and a report of a customer's orders; a cart of 100 or more keeps its discount."
```

After a start without a key there is no sample project to review yet, so in place of that command it prints `No sample project yet: set ANTHROPIC_API_KEY or OPENAI_API_KEY or HF_TOKEN and start again to write it, then run intakt:sample:show again.`

Or let one short command run that same review for you, with the sample's values built in:

```
docker compose exec intakt php bin/console intakt:demo
```

It prints what `intakt:review` prints (the outcome, each reviewer, the act list, the tokens and the cost), then the address of this review in the dashboard (`Open the review: http://localhost:7781/reviews/<round id>`) and the line that connects an MCP client (below). It ends with the same exit codes as `intakt:review`: 0 for approve, 10 for changes, 11 for blocked, and 1 when it cannot start, for example `INTAKT_SAMPLE_REPOSITORY is not set` outside the compose demo or a project file without the `sample` project. Use `intakt:review` for your own projects.

While it waits, it says on what, before the outcome: `Waiting for correctness, security: 0 of 2 Code reviewers finished.`, a new line each time a reviewer finishes, and `Every Code reviewer finished: the verdict step is next.` when only the verdict is left. A step that is over within a second may show no line.

It also ends with 1 when the provider rate-limited the review: after its waiting lines it prints only "The AI provider is busy" with what to do, and no outcome, address or MCP line.

The first start also makes the owner's MCP token, unless `MCP_OWNER_TOKEN` is set in `.env.local` (then yours is used), keeps it in `/app/var/data/mcp-owner-token` on the volume, and allows write tools for the demo (`MCP_OWNER_ACCESS` defaults to `mcp_tool_write` in the container). The `intakt:sample:show` command above also prints a line to connect an MCP client, after the review command, and so does `intakt:demo` after its review (both read the kept token file, so they print it also when run with `docker compose exec`; without any token they print one line saying to set `MCP_OWNER_TOKEN` in `.env.local`):

```
claude mcp add --transport http intakt http://localhost:7781/mcp/owner --header "Authorization: Bearer <the token>"
```

Run it, install the [`intakt-review` skill](../../skills/intakt-review/README.md) and say "intakt review the demo": for the sample project the skill uses the values below, and makes its fixes inside the container (a work tree of `sample-change` at `/app/var/data/sample-fixes`, through `docker compose exec intakt`, so run the agent in this folder), because the sample repository lives in the `intakt-data` volume, not on the host. Without the skill, ask your agent to start a review with the values of the review command above: project `sample`, change `sample-change`, base `main`, repository `/app/var/data/sample-repository` (the default `.` is not the sample) and the text after `--task=` as the task. A start that cannot make or read the token file stops before the seed with `intakt: could not make or read the MCP owner token in /app/var/data/mcp-owner-token`; two starts at once on one volume get the same token.

The token is a secret that sits in the volume and in what `intakt:sample:show` and `intakt:demo` print; `docker compose down -v` makes a new one. [Connecting an agent through MCP](mcp.md) says what the client can do.

Later starts keep both as they are once written (the log says `Kept`), also when you add a key. To seed again, for example after adding the second key, remove the volume with `docker compose down -v` (this also removes the database) or delete `/app/var/data/intakt.yaml` in the container and start again. Without any provider key the start goes on: it builds the sample repository, writes no project, warns `Set ANTHROPIC_API_KEY or OPENAI_API_KEY or HF_TOKEN to seed the sample project; the next start with one writes it.`, and still reports healthy once the dashboard answers. Add a key to `.env.local` and start again (`docker compose up -d --wait`) to write the project. An `openai_compatible` endpoint other than the Hugging Face router does not count for the seed, because the seeded models are router models.

### Running the demo on a Hugging Face token

`HF_TOKEN` lets you try the demo without an Anthropic or OpenAI key. The demo needs one provider key or one Hugging Face token, and its calls are billed to the key's or the token's owner. Create a fine-grained token on Hugging Face with only the permission "Make calls to Inference Providers". The container hands it to the `openai_compatible` provider, with `https://router.huggingface.co` (the `router_url` of `config/sample-project.yaml`) as the base URL, unless you set `OPENAI_COMPATIBLE_BASE_URL` or `OPENAI_COMPATIBLE_API_KEY` in the environment yourself (then yours win and the token is not used). A token pasted on the setup wizard's AI account step and kept is handed over the same way, after the restart, unless either variable is set in the environment or in the secrets vault.

The dashboard can also take one provider key at `POST /setup/provider-key` (the form for it is step 3, AI account, of the setup wizard at `/setup?step=3`: one field for an Anthropic key, an OpenAI key or a Hugging Face token, which Intakt recognizes from its form, and a button; each answer comes back to that step, which shows the provider and at most the last four characters once a key is kept, and no field while one is configured). It accepts a key only while none is configured, from `.env.local`, the vault or an earlier key; it needs the form's token; it checks the key with one tiny call to its provider and keeps it only when the provider accepts it; and it never shows the key again, only its provider and last four characters. A key that has the form of no listed provider is refused with a line naming the providers it can take. When two keys are sent at the same time, the first one kept stays and the other is refused as already configured. Restart Intakt for the kept key to take effect. To change or replace a key later, edit `.env.local`: the dashboard has no login, so it does not change a key.

- With `HF_TOKEN` alone, the two reviewers run on models of two different AI labs through it: `correctness` on `moonshotai/Kimi-K3.1-Pro:deepinfra` and `security` on `deepseek-ai/DeepSeek-V4-Pro-0813:deepinfra`. Each tier also lists the same model at a second router provider as a fallback (`moonshotai/Kimi-K3.1-Pro:together`, `deepseek-ai/DeepSeek-V4-Pro-0813:novita`), so when DeepInfra answers with a rate limit the review goes on through the other router provider at once instead of waiting (see **Substitutes**).
- With `HF_TOKEN` and `ANTHROPIC_API_KEY`, `correctness` stays on Anthropic and `security` runs on `moonshotai/Kimi-K3.1-Pro:deepinfra`. Two separate providers are the stronger setup: one token is one outage, one rate limit and one bill.

Two things to know when you set up Hugging Face yourself, for example as `openai_compatible` in your own configuration:

- The base URL is `https://router.huggingface.co`, without `/v1` at the end. Intakt adds `/v1/chat/completions` itself; with `/v1` in the base URL the call goes to `/v1/v1/chat/completions` and fails with a plain "Bad Request".
- Name the router provider after the model, as the seeded models do (`:deepinfra`). Every reviewer call uses tools together with structured output, and some router providers refuse that combination: Groq and Cerebras did. DeepInfra accepted it for `moonshotai/Kimi-K3.1-Pro` and `deepseek-ai/DeepSeek-V4-Pro-0813`. The router's default provider may be one that refuses, and the error then says only "Bad Request".
- A rate limit from the router provider you named (an answer of 429) pauses that router provider on that account until the reset time the answer gave (its `Retry-After` header, in seconds or as a date), or for one minute without one, at most a day and at least one second (a zero or past time waits one second).

  Intakt sends it no call while the pause lasts, also from other workers on this computer, and calls it again once the pause has ended. When another account can take the call and the rate limit comes before any part of the answer has arrived, also while the answer is read, the same call goes there at once.

  When no account can take it, the call ends at once with the pause's length instead of being retried every minute, and then a tier with substitutes moves to the first free substitute, and one without them waits until the first account is free again, never less. When neither the router provider's pause nor the account's can be saved, the reviewer waits it out even with substitutes.

  The account itself does not pause, so another router provider or a model without one on that account is called at once; only when Intakt cannot save the router provider's pause does the account pause instead, so the router provider is not called again at once. A tier that lists a fallback with another router provider on the same provider (see **Substitutes**) moves to it at once instead of waiting.

  Intakt counts a model name as naming a router provider only in exactly the form `owner/model:provider`, made of plain ASCII letters, digits and punctuation with no space, line break or other character in it; a name such as `ft:gpt-4o-mini:org:custom:id`, `llama3:8b` or `owner/group/model:router` names none, and neither does a routing policy (`:fastest`, `:cheapest`, `:preferred`, `:nitro`, `:floor`): a rate limit on such a model pauses the account.

Project memory still needs an OpenAI key: a Hugging Face token alone gives no embeddings.

### Recording a review for the demo

A recording keeps one real review of a change in one file: its ledger events and the live updates the review page received, with the date the review started, the models it called and the Intakt version that wrote the file. `intakt:demo:replay` plays its ledger events and its live updates back into the demo project (see [The demo project](#the-demo-project) below). Intakt can already store that a project is a replay: each review started in such a project afterwards is stored as a replay too, and a review started before the project was marked stays live. A review stored as a replay never counts as a verdict, whatever its reviewers decided: the verdict reading gives none of its reviewers' verdicts as counting, `intakt:review` ends it as `blocked` with the reason `a replay never counts as a verdict: this round plays a recorded review back`, and a `reviewer-for-loop` project publishes no comment and only an `error` status for it. The only command that marks a project is `intakt:demo:create`, which marks the demo project `demo-replay` (see [The demo project](#the-demo-project) below). The board, the review page and the status command show the mark of each round: a card whose latest round is a replay carries a **Replay** label, the review page puts one beside each replay round (and says under the title that none of the verdicts count when every round is a replay), and `intakt:status` gives `mark` per project and per entry (see [The status document](#the-status-document) above).

1. Before the first round of the change, set `INTAKT_LIVE_CAPTURE` to a file (the recording takes every round of the change and is refused when one of them has no captured update), for example `INTAKT_LIVE_CAPTURE=/app/var/data/live-updates.jsonl` in `.env.local` for the compose demo, and run `docker compose up -d` so the container is made again with it. From then on every live update is also appended to that file, one line each. If the file cannot be written, the warning "A live dashboard update was not captured." is logged and the review goes on. The capture keeps the order the hub received the updates in, because each update is published and appended while holding one lock.
2. Run the review, for example both rounds of the sample change.
3. Write the recording: `php bin/console intakt:demo:record sample sample-change /app/var/data/sample-review.json` (in the compose demo, prefix `docker compose exec intakt`). It takes every round of that change in that project from the ledger and the captured updates of those rounds, and prints how many of each it wrote. In the compose demo, write it under `/app/var/data`, the data volume, so it survives when the container is made again, and copy it out with `docker compose cp intakt:/app/var/data/sample-review.json .`.
4. Set `INTAKT_LIVE_CAPTURE` empty again in `.env.local`, since the file keeps growing while it is set. Do it before the playback install of step 5 starts: both installs read the same `.env.local`, so otherwise the playback install appends to a capture file too.
5. Play the recording on another compose demo with a ledger of its own, not on this one: this ledger already holds the recording's rounds, so `intakt:demo:replay` and the `/demo` page refuse it here (see below). For example, stop this install with `docker compose down` (without `-v`, so its data stays), start a second one under its own project name, which gives it its own data volume, with `docker compose -p intakt-playback up -d --wait`, and copy the file in with `docker compose -p intakt-playback cp sample-review.json intakt:/app/var/data/sample-review.json`.
6. Play it on that install, keeping `-p intakt-playback` on every command: from the console with `docker compose -p intakt-playback exec intakt php bin/console intakt:demo:replay /app/var/data/sample-review.json --factor=10`, or in the dashboard by setting `INTAKT_DEMO_RECORDING=/app/var/data/sample-review.json` in `.env.local`, running `docker compose -p intakt-playback up -d` so the container is made again with it, and pressing **Play the demo run** on the `/demo` page. Both ways are described below.

The command writes nothing and exits 1 when the ledger has no round of that change in that project, when `INTAKT_LIVE_CAPTURE` is empty, when the capture file cannot be read, holds a line that is no captured update (the message names the line) or holds no update of one of those rounds (the message names the round, so a capture started after the first round is refused), or when the recording file cannot be written.

### The demo project

Recordings are played back into a project of their own, `demo-replay`, never into the `sample` project or one of yours. The project exists on the compose demo, marked as a replay, so every review in it is shown with the **Replay** label and never counts as a verdict. Each start of the compose demo creates it after the seed by running `php bin/console intakt:demo:create`, which prints `The demo project demo-replay is marked as a replay: its reviews never count as a verdict.` Running it again changes nothing.

The command refuses on any install that is not the compose demo, which it recognizes by `INTAKT_COMPOSE_SERVICE` (set only by `compose.yaml`): it prints `The demo project is created only on the compose demo, and INTAKT_COMPOSE_SERVICE is empty on this install.`, marks nothing and exits 1. A container started with `docker run` and a sample repository is not the compose demo either, so its start does not create the project.

To play a recording back, run `php bin/console intakt:demo:replay /app/var/data/sample-review.json` (in the compose demo, prefix `docker compose exec intakt`, or `docker compose -p intakt-playback exec intakt` on the playback install of [Recording a review for the demo](#recording-a-review-for-the-demo), and put the file where the container can read it, for example in `/app/var/data/`). It writes the recording's ledger events into the ledger one by one, in the recorded order and with the recorded time between them, counted from the start of the replay so a slow write does not stretch the rest, so the review unfolds as it did. `--factor=10` plays it ten times as fast (`--factor=0.5` at half speed); the default is 1. Each event is written as recorded, except that a project name equal to the recording's project becomes `demo-replay`, so the review shows up in the demo project with its **Replay** label, and the event that starts a review round also records the factor. Between the events it sends the live updates the review page received during the recorded review, each at its recorded time on the same pace and unchanged, so an open review page changes as it did during the real review; an update recorded at the same moment as an event is sent after that event is written. A page opened later reads the events when it loads. The review page shows the speed factor beside each replayed round's **Replay** label, for example "Played 10 times as fast as recorded"; a page that was already open shows it after a reload. It ends with `Replayed <n> ledger events and <n> live updates of change <change> into the demo project demo-replay, <factor> times as fast as recorded.`

It writes nothing and exits 1 on an install that is not the compose demo (`A recording is replayed only on the compose demo, and INTAKT_COMPOSE_SERVICE is empty on this install.`), for a factor that is not a number above 0, for a file that cannot be read or is not a recording, while another replay runs, when the demo project is not there (after `intakt:demo:remove`, until `intakt:demo:create` or the next start creates it again), and when the ledger already holds one of the recording's review rounds: a recording plays back once per install, since a second playback would mix into the first one's review pages. It also refuses when the ledger already holds one of the recording's model calls (by call id), so the replay's usage never mixes with another project's and removing the demo project never takes that project's usage with it. When writing an event fails, it stops there without sending the updates after it, exits 1 and says how many events it wrote. If the very first event failed, nothing was written: the message says so and asks you to replay the recording again, and earlier replays in the demo project stay as they are. Otherwise the events it wrote stay in the ledger, and once the start of a review round is among them the same recording is refused as a second playback; the message says the events stay and names the way out: run `intakt:demo:remove`, then `intakt:demo:create` (or start the compose demo again), before replaying it. `intakt:demo:remove` deletes every replay in the demo project, not only the stopped one.

To remove the demo project with everything played back into it, run `php bin/console intakt:demo:remove` (in the compose demo, prefix `docker compose exec intakt`). It deletes the recorded events of every review in `demo-replay` from the ledger, then the project's replay mark, and ends with `Removed the demo project demo-replay with its <n> ledger rows.` Your other projects, the `sample` project included, keep all their events. This is the only command that deletes events from the ledger, and only those of the demo project. Like the other demo commands it refuses and exits 1 on an install that is not the compose demo, and it also refuses while a replay runs. When `demo-replay` is not marked as a replay (for example after a removal) it prints `The project demo-replay is not marked as a replay, so nothing is removed.` and exits 0. Run `intakt:demo:create`, or start the compose demo again, before the next replay.

### Playing the demo run in the dashboard

The dashboard's `/demo` page (`http://localhost:7781/demo`) plays a recording without the console and without a provider key. `INTAKT_DEMO_RECORDING` names the recording file as the container sees it. Intakt ships one recording, a real one-round review of the sample change by two reviewers on Claude and GPT, at `/app/fixtures/demo/sample-change-review.json` in the container, and the image names it by default, so a fresh `docker compose up -d --wait` with no `.env.local` can play it. To play another one, written with `intakt:demo:record` (above), set the variable in `.env.local` (for example `INTAKT_DEMO_RECORDING=/app/var/data/sample-review.json`, with the file copied into the volume) and run `docker compose up -d` (`docker compose -p intakt-playback up -d` for the playback install) so the container is made again with it; setting it empty there offers no demo run. The page opens with one short line, two labels (**No key needed** and **Replay, not a verdict**) and four pictures of how a review works (the change, two reviewers from two AI labs, the judge checking every finding, To fix). Below the labels it says in one line what it can do:

- On an install that is not the compose demo: `The demo run plays only on the compose demo, and INTAKT_COMPOSE_SERVICE is empty on this install.`
- With `INTAKT_DEMO_RECORDING` empty or naming no file: `No demo recording is installed: set INTAKT_DEMO_RECORDING to a file written by intakt:demo:record.`
- Once a demo run is in the ledger: `The demo run is in the ledger. To play it again, remove it with intakt:demo:remove, then press Play: it creates the demo project again.`
- Otherwise it offers **Play the demo run**. The setup wizard's Ready step (`/setup?step=5`) offers the same button under its title **See a real review** while the run can be played.

The button plays the recording at one and a half times the recorded pace, as `intakt:demo:replay --factor=1.5` would, in a queue worker, so the page answers at once with `The demo run is starting: the caption at the bottom of each page names the stage it is in.` A run that does not play says so on the page: the worker replaces the start line on `/demo` with `The demo run did not play.` and a fixed sentence (the compose demo is gone, the recording setting was cleared, the recording could not be read, is not a valid recording, the replay was refused or the replay stopped), and logs `The demo run was not played.` with the details. The sentence never names a path; the log does. Only the page of that press is updated, so a refusal of a later press does not replace the line of a run that is playing, a press refused because another Play or `intakt:demo:remove` holds the replay lock reads `Another Play or a demo removal is running. Wait until it has ended, reload the page and press Play again.`, a press refused because the ledger already holds the recording's round, or one of its model calls under the demo project in a round the recording names and neither it nor the ledger starts, reads `An earlier Play has already played the run. Follow it in the review list.`, and a press refused because another review (of another project, or another recording played before) already used one of the recording's model call ids reads `Another review in the ledger already used a model call of the demo recording, so the run was not played. The install log names the call.`, each on its own page. A page that connects after the refusal was published does not see it: reload `/demo` to see the state of the ledger. The worker checks the compose demo again before it plays, so a press queued before the install stopped being the compose demo plays nothing either. The dashboard's Play also creates a removed demo project again (under the replay lock, once the recording is accepted, so a refused press changes nothing); the console replay does not: after `intakt:demo:remove` it is refused until `intakt:demo:create` (or a new compose demo start) sets the project up. Two quick presses can queue the run twice: the first plays it and the second is refused as a second playback, so that log line after a double click is harmless.

While the demo project holds a played run, every dashboard page except the error page shows a caption bar at its bottom, after the page's content, with the stage of the run (one dot per stage, the current one wider), one short sentence about it (at the two reviewer stages, followed by the reviewers' names as model and AI lab, such as Kimi K3.1 (Moonshot AI), with the raw model id in a tooltip; a model Intakt does not know is shown by its id alone) and a link to its review, and it rings the part of the review page that stage is about (the reviewers, the judge, and at the last stage the owl's card with the answer and the To fix count) when that page shows the round. There are five stages: the change arrives; the reviewers read it; findings arrive; the judge checks them; the round is done and To fix lists what still needs changing. A later round passes the same five stages again. A page that receives live updates moves the caption on as each recorded event is written. **Pause** (desktop only; the phone caption is one row without it) holds the caption at its stage until **Resume** (a page you open meanwhile shows the stage of that moment), and **Close** hides it in that browser tab until a later round starts. Right after you press **Play the demo run**, the demo page takes you to the review as soon as the first stage shows, unless you paused or closed the caption; opening the demo page later leaves you there. Eight seconds after the last stage shows, the caption closes by itself (a paused caption closes eight seconds after **Resume**). The caption never shows outside the compose demo.

## Keeping a copy of a project's repository

`php bin/console intakt:mirror:update <project> <remote>` keeps one bare copy (a mirror) of a project's repository in `var/mirrors/<project>.git`. The first run copies the whole repository from `<remote>` (a path, a `file://` or an `https://` address; a relative path counts from the mirrors folder `var/mirrors`, not from where you run the command); later runs fetch what is new and drop branches the remote deleted. The mirror's `HEAD` follows the remote's, also when the remote's `HEAD` is a detached commit, even one on no branch or tag, and a SHA-256 repository gets a SHA-256 mirror. If the branch the remote's `HEAD` names is deleted during a run, so the mirror's `HEAD` would point at nothing, the run says so and exits with 1, and the next run sets `HEAD` again. A first copy is built in a hidden folder beside it and only takes the mirror's place once it is complete, so a copy that fails half-way never counts as a mirror; a folder at the mirror's place that is not a bare repository is replaced. The project name must start with a letter or digit and may hold letters, digits, `.`, `_` and `-`. If git cannot reach the remote, hangs past 10 minutes or is stopped, Intakt waits 10 seconds and tries again, waits 30 more seconds and tries a last time, logging each wait; then it prints git's message (or, for a call that hung or was stopped, the reason in Intakt's own words, never the command with a password that may be in the address) and exits with 1. The mirror keeps neither the remote's address nor a password that may be in it (you name the remote on every run). Delete the mirror and the next run copies it again.

`php bin/console intakt:build:clone <project> <branch> <directory>` makes the copy a build works in, from the project's mirror (run `intakt:mirror:update` first). The new folder `<directory>` holds main (the branch the mirror's `HEAD` names) and the task's `<branch>`, checked out, and nothing else: no other branch, no tag and no remote. A branch the mirror does not hold yet starts at main. The command refuses a `<directory>` where anything already is (a folder, a file or a link, also a folder another `intakt:build:clone` made a moment before, so two runs for the same folder never share it), a project name that breaks the rule above, a project without a mirror, a mirror whose `HEAD` names no branch, a branch name git does not accept and a branch that is main itself; if a step fails after it made the folder, it removes that folder; it prints the reason and exits with 1. On success it prints `clone <directory>`.

A task split from a bigger change can build on an earlier piece of work with a line of its own `Source: <branch>@<sha>` (the full commit id). Give the task's text as a file with `--task=<file>`. Add `--trusted-author` when the task's author has write access to the project: the command then checks in the mirror that the commit is on that branch and adds that one commit to the copy as `refs/source/<branch>`, not as a branch and without any later commit of that branch. A source branch git does not accept, a branch the mirror does not hold, a commit that is not on the branch, an id that names something other than a commit (an annotated tag, for example) and a task with two source lines are refused, and no copy is made. Without `--trusted-author` the source line is ignored: the command prints one line starting with `comment` that says so, and makes the copy without it. A sentence that only mentions a source line, a quoted or indented line, a line inside a fenced code example (between lines of three backticks or tildes), a line inside an `<!-- external -->` ... `<!-- /external -->` block (text copied from outside, which does not count even in a trusted task; a block that is never closed runs to the end of the text) and a short commit id are not source lines. A task file that cannot be read is refused.

## Building one task

`php bin/console intakt:build:task <project> <issue number> --remote=<remote> --branch=<branch> --directory=<folder> --image=<image>` takes one open issue of a project from its text to a build, in this order:

It reads the issue from GitHub (a pull request of that number is no task), updates the project's mirror from `<remote>` (as `intakt:mirror:update` does), makes the build clone in `<folder>` for `<branch>` (as `intakt:build:clone` does; the folder must not exist yet) and runs the build job in that clone in a container made from the project's job image `<image>` (as `intakt:build:run` does).

It refuses an issue that already has an open pull request an earlier run of this command opened, also when run with another branch: it prints `task failed: issue <n> of project "<project>" already has an open pull request of this install: <the pull request>` and exits with 1. Once that pull request is closed or merged, a new run goes on.

When the project has a `github` entry in its watch section, `<remote>` must be that repository's `https://github.com/<owner>/<name>` address (a `.git` suffix and the letter case of the host, owner and name do not matter, but `https` itself must be written in lower case; a user name or token in the address is allowed; an ssh address, another host or a local path do not count).

Otherwise the command refuses before it reads the issue, records a step or pushes, reports no step, prints a reason that names the remote (without any credentials in it) and the configured repository, and exits with 1. A project without a `github` entry accepts any remote, a path or a `file://` address included.

The build job gets the issue's title and body as the task. <a id="bug-tasks"></a>An issue with the `bug` label must describe the bug in four parts: **When** (the steps or input), **Today** (what happens), **Expected** (what should happen) and **Must keep working** (what the fix must not change).

Each part starts at a heading that is exactly its name (`## When`, in any letter case, with an optional colon, also in a list item such as `- ## When`, or, outside a list, `When` underlined with `===` or `---`) or at a line that starts with its name in bold (`**When:** I open the page`, also in a bulleted or numbered list such as `1. **When:** I open the page`).

It runs to the next heading or the next line that starts with bold text. Text in fenced code blocks (```` ``` ```` or `~~~`), in HTML comments and between `<!-- external -->` and `<!-- /external -->` does not count; text indented four spaces counts like any other text.

Right before the build job, after the mirror and the clone, Intakt checks the four parts; when one is missing or empty, no build job runs: the task is parked with a question that names the missing parts and recommends adding them (the other choice is removing the `bug` label): the command prints the parking warning and stores the question, as for a Developer's question below.

Nothing posts the question to the issue yet. A complete bug task's Developer prompt tells the Developer to write the failing regression test first, commit it on its own and only then fix the bug; a bug that no test can reproduce belongs in an issue without the `bug` label, which keeps the usual Evidence rules, because a labeled head with no new test fails the pre-push check.

On a `claude_code` tier, the build job signs in with your Claude subscription (a `codex` tier follows below). It uses the login of one `claude_code` account (`CLAUDE_CODE_OAUTH_TOKEN`, or the account's own variable), with several the one [ranked first](#more-than-one-account-of-a-provider). That login stays in the job's [proxy](#job-containers); the job itself gets no key or token, only a random pass for that proxy, which ends with the job.

So the commands the model runs in the job cannot read the login. They can still use the account through the proxy while the job runs, for the kinds of request a session needs ([the login gateway](../architecture/job-containers.md#the-login-gateway)). `intakt:build:rework` and the build lane sign in the same way. No real login has been tried yet, so do [the owner's check](../architecture/job-containers.md#the-owners-check) first.

With no such account, or with every one cooling down or at a ceiling, the build job step fails. For both of the latter it prints `Every account of provider "claude_code" is cooling down.`, or `Every key of provider "claude_code" was rejected.` while each one is paused for a rejected login; `intakt:team` shows why each account was left out and until when.

The build job's tier comes from the project's `build:` routing rules in `config/intakt.yaml` ([Capability tiers per project](#capability-tiers-per-project)), so a `model:<tier>` label on the issue counts, and that tier must use the `claude_code` or `codex` provider.

A `codex` tier signs in with one of your Codex logins in the same protected way and never starts on a Claude account. The step fails when that login names no account, because Intakt could not keep it out of the job.

A Codex build reports its usage and progress like a Claude build. At a usage limit another account goes on with it in the same way ([below](#a-build-at-a-limit)).

The build job step passes when the Developer made at least one commit on the branch, wrote `PR.md` and left no question (a question comes first, see [Running a build](#running-a-build)).

A valid question without the job's login parks the task instead: Intakt stores the question, its choices and its recommendation, records the build job step as `asked` and a `task_parked` event (both name the task by its number only, never the question), prints `build_job asked: the task is parked until its question is answered` (never the question itself), runs no later step and exits with 0.

If the database does not store the question, the step fails with `Issue <n> of project "<project>" was not parked: the database did not store its question`. A later run of the same issue whose build job passes removes the stored question; if the database does not remove it, the step fails with `Issue <n> of project "<project>" is still parked: the database did not remove its question`.

A question that breaks the question rule fails the step. So does one that holds the login the job signed in with, in its text or a choice: the step fails with `the question holds the value of a credential mounted into the build job`, and Intakt neither stores nor prints the question.

Otherwise it fails with the reason `intakt:build:run` gives (for example `the build made no commit on the task's branch`), or with `the build job had no pass for its login gateway` when the job got the address its proxy signs it in at without the pass that address asks for. A project without a `build:` section also fails this step.

<a id="a-build-at-a-limit"></a>When the account the build runs on reaches its usage limit before the Developer finishes, Intakt checks what the Developer committed and pushes it signed to the branch. The next account in the [order of use](#more-than-one-account-of-a-provider) then goes on from there at once, up to five times in one run. It is never the account that just reached its limit, also when Intakt could not save that account's pause.

The next account can belong to the other company: Intakt ranks your Claude and Codex accounts together and does not prefer the company the build started on. So a Claude build can move to Codex while another Claude account is free, when the Codex account's room refills sooner.

It takes only a provider your project maps to the task's tier or a stronger one. When a provider has several of these tiers, the build runs the model of the cheapest one. So a build on `strong` never goes on with a provider mapped only to `light`. After another limit, the choice starts from the task's own tier again.

When the build moves to the other company, the task records it. The run's `build_job` line in the ledger (`php bin/console intakt:ledger:events`) has `model_changes`: the provider, model and tier before and after each move, in order. A move between accounts of one company adds nothing.

An account whose login does not work right now, such as a Codex login that cannot be refreshed, is passed over for the next one. Intakt logs why.

`intakt:team` shows the hand-off. When Intakt cannot record it, the build goes on all the same, and only that line is missing.

The Developer on the next account is given a short note from Intakt (the branch, its newest commit, what is left and the open findings) and what the stopped session said. Work it had not committed is lost. When a session stops before it commits anything, the note and the words of the session before it are kept and given to the next one instead.

A later run of the issue is given them only when it starts at the commit the work stood at when the earlier run stopped. When the branch is gone or has moved since, the run starts without them, so the Developer is never told of commits that are not there.

Intakt keeps the note until finished work of the issue is pushed. When a check or the push refuses the finished work, the branch stays where it was, and the next run is given the note again.

The open findings in the note are always those of the run that reads it. A later rework is given the findings it has to fix, not those of the rework that stopped.

The note and those words belong to one issue of one project. Projects whose names differ only in letter case, such as `App` and `app`, each keep their own, whichever database Intakt uses.

With no other account free, the step fails with `the build stopped at a usage limit of the account it ran on`. The commits stay on the branch, and the next run of the issue goes on from them. When the commits do not pass the check or cannot be pushed, the failure also says why, and no other account starts.

In that case the note says that the commits were handed back, that their push is not confirmed, and that the branch shows what arrived. A push can reach the branch and still count as failed, for example when Intakt could not record it. The next run goes on from what the branch holds. When a push was tried and did not arrive, that run starts without the note.

When Claude rejects the account's login during the build, the build usually fails with `the build made no commit on the task's branch`. Intakt then pauses that account for a minute, `intakt:team` shows it as `rejected`, and it is reported to you once, like any [rejected login](#cooldowns-pauses-and-outage-notices). A build started in that minute uses another account. Later builds can try the rejected one again, so renew its login.

When a Codex login is rejected, Intakt first refreshes it and runs an unfinished build once more on the same account, because the login may only have expired. It pauses and reports the account only when the refresh is refused or the fresh login is rejected too.

Before that second run, Intakt checks what the first one committed and pushes it signed to the branch, and the second run goes on from there. If the second run then fails, the commits stay and the failure says so: `the vendor rejected the login the build ran on and its commits are pushed, then the session with the refreshed login ended with: <reason>`.

When the commits do not pass the check or cannot be pushed, no second run starts and the failure says why.

After a rejected login Intakt tries no other account in that run, also when the account had just taken over from one at its limit.

If the build then fails and the run had already pushed commits at a usage limit, the failure says so: `the build stopped at a usage limit of the account it ran on and pushed its commits, then the vendor rejected the login of the next account, whose session ended with: the build made no commit on the task's branch`. The commits stay on the branch, and the next run goes on from them.

A build can send Claude several requests at once, and the answers can arrive out of order. A reached limit or a rejected login counts until Claude answers a request that the build sent after it. A late answer to an earlier request does not clear it.

Then it checks the bundle and the pull request text the build handed back against the project's mirror, as `intakt:hand-back:check` does (secret scan included, so `gitleaks` must be installed; see [Hand-back checks](../architecture/hand-back.md)), but without sending a refusal back to the Developer.

The login the job signed in with is taken out of commit messages. In a file, a file name, the pull request text or the work the build left out, it fails this step, and nothing is pushed.

A refused bundle fails this step with the refusal's reason (for example `the bundle cannot be read as a git bundle`); an accepted one moves the branch of the build clone in `<folder>` to the checked commits, because the build job commits in a copy of its own inside the container (if the clone cannot take them, this step fails too).

A git or gitleaks call that is killed or runs too long fails this step with fixed words such as `the hand-back check was killed by signal 15`. A bundle file that cannot be removed from `var/hand-backs` after the check fails this step with that error's message, also when the bundle was accepted. Then comes the pre-push check.

It first updates the project's mirror from `<remote>` again, because main may have moved while the Developer worked (an update that fails fails this step), then runs the project's checks on the same bundle in a check job of its own in a container made from `<image>`, as `intakt:check:run` does without `--check-command`, so for a PHP project the job runs `composer install` and `bin/check --fast --skip=tests` on a fresh clone of the mirror with the bundle applied ([Check job](../architecture/check-job.md)).

When main moved since the branch last merged it, the job first merges the branch into current main inside its own clone, as CI merges a pull request, and runs the checks on that merge; the pushed branch stays as the build handed it back. A branch that conflicts with current main fails this step with `the branch conflicts with current main, so the check ran no step` and runs no check.

A merge that fails without a reported conflict (git refuses it, for example for a branch with no history in common with main, its commit fails, or it leaves no merge commit) fails it with `git refused to merge the branch with current main without a conflict, so the check ran no step`.

A passed check is the prerequisite of this step, and for an issue with the `bug` label the regression rule further down can still fail it. A check that does not pass fails it with a fixed reason, for example `the check command failed (exit code 2)`, never with the check's log, because the log holds what the built code printed.

A check job that runs out of its 30 minutes (`the job ran out of time`) or its memory, a bundle the check refuses again, a job the container runner refuses, and a call that is killed or runs too long (fixed words such as `the pre-push check was killed by signal 15`) fail it too.

After a passed pre-push check the build clone in `<folder>` holds the checked commits on `<branch>`. For an issue with the `bug` label, a passed check is followed by an attempt at two more jobs from `<image>`.

The test files the branch adds, changes or renames (a renamed test under its new path; read from its diff against the base, for a PHP project the paths under `tests/` ending in `Test.php`) run once on the base, the merge base of the branch and the current main (which moves past the commit the branch started from when the branch merges main), with only those test files taken from the branch.

They run once more on the branch itself, both times with `vendor/bin/phpunit` after `composer install`. Each run ends as `passed`, `failed` (an assertion failed), `errored` (an error before any assertion, such as a missing fixture, tests that only skipped, or a test PHPUnit calls risky, such as one that checks nothing without declaring `#[DoesNotPerformAssertions]`), `no-result` or `timed-out`; a branch that adds, changes or renames no test starts neither job.

The outcomes go to Intakt's log at info level (`The regression tests of a bug head ran.`, with the test paths and both outcomes), and a run that cannot start is a warning there. A run on the branch that cannot start after the test passed on the base is no warning: it counts as `no-result` and the step fails.

A branch that adds no test, or whose new test passes on the base, fails this step with that reason and pushes nothing, like a red check; every other outcome leaves the step as the check job gave it ([Check job](../architecture/check-job.md#regression-tests-of-a-bug)).

Then comes the push: Intakt signs the checked commits with its own key and pushes `<branch>` to `<remote>`, as described in [Pushing an accepted build](#pushing-an-accepted-build). The `pull_request` step comes last: it opens the pull request of the branch on GitHub, or updates the open one, with the title from the first line of the Developer's `PR.md` and the rest as its text.

For an issue with the `bug` label whose pre-push check passed with the outcomes of its regression tests, that text also gets three lines: `- Regression tests: <paths>`, `- On the base: <outcome>` and `- On the head: <outcome>` (an outcome is one of the five above, or `not run`).

They go at the end of the text's first `## Evidence` section (a `#` heading or an underlined heading named `Evidence`, also with a colon; the section runs to the next heading of the same or a higher level, so `### E1` subheadings stay inside it, and a heading inside code or an HTML block neither starts nor ends it), or under a new `## Evidence` heading at the end when the text has none.

A test path with characters other than letters, digits and `_./@+ -` is shown as `a test whose path is not shown`. A `PR.md` whose first line is empty fails this step with `the pull request text has no title on its first line` and pushes nothing.

When the mirror's git config rewrites the address of `<remote>` (a `url.<base>.insteadOf` or `url.<base>.pushInsteadOf` value that `<remote>` starts with), or has a remote section named exactly `<remote>` (any `remote.<remote>.*` setting, such as a `pushurl`), the push step refuses, because git would push to another address.

This check runs in the push step, so by then the issue has been read and the earlier steps are recorded: the push step is recorded as failed, nothing is pushed and GitHub is not asked. A `<remote>` that names another repository than the configured one is different: it is refused before the first step, as described above.

A push the remote refuses fails it with the recorded reason (`the remote refused the push of <branch> (git push exited with <n>)`) and opens no pull request; a branch that conflicts with main fails it with `the branch conflicts with main, so nothing was pushed (conflicting paths: <n>)`, and is not sent back to the Developer here.

An unsigned commit, a title or text that trips the secret scan and a failed GitHub write fail it with their message. The first step reads the named issue directly from GitHub with one request; it does not list the project's open issues, so it never waits for a listing slot when the hourly GitHub budget runs low.

It fails with `project "<project>" has no open issue <n>` when the issue is closed, missing, moved to another repository, a pull request, or when GitHub answers with another issue than the one asked for. A read GitHub refuses or rate-limits, an answer that is not one issue, and an issue whose state is neither open nor closed fail it with the reason ([Forge contract](../architecture/forge-contract.md)).

While one run of an issue reads it and records this step, a second run of the same issue does not wait: it fails this step at once with `another run of this task is starting` and runs no other step, so the dashboard can tell which run recorded its `task` step last; a lock that cannot be taken fails this step with `the start of the run could not be locked`.

It prints each step that passed (`task passed`, `mirror passed`, `clone passed`, `build_job passed`, `hand_back_check passed`, `pre_push_check passed`, `push passed`, `pull_request passed`) and the issue's title (once it was read; a control character in the title is printed as `?`, because the title is text anyone who can open an issue writes).

It stops at the first step that fails, prints that step and its reason, exits with 1 and runs no later step; nothing is retried. Each step is recorded in the ledger as a `build_step_ended` event with an id of the run (the same for every step of one run), the step and whether it passed or failed, or `asked` for the build job of a parked task.

The event also holds `stop_cause`, which for the build job of a stopped session names why it was stopped (`no_progress`, `repeated_command`, `repeated_error`, `alternating_actions`, `runaway_ceiling` or `per_task_total`) and is null otherwise, and `usage`, which for the build job holds the tokens the session spent, read from its log, and is null otherwise (see [What a build spent](#what-a-build-spent); `php bin/console intakt:ledger:events` shows both).

A row that records why a build did not end in a merge also holds `cause`: `no_progress`, `ceiling`, `failed_checks`, `conflict` or `question` (see [Outcome causes](../architecture/outcome-causes.md)). Other rows have no `cause` key.

A passed `push` event also holds `branch` and `head`, the branch and the signed head it pushed, and a passed `pull_request` event holds `change`, the pull request it opened.

A later run of the task reads them to find that pull request, also when it is run with another branch: it takes the `change` of the task's passed `pull_request` events and of every `change_opened` event on a branch and head the task pushed or on the requested branch ([Build task](../architecture/build-task.md#a-second-run)).

An issue number that is not a whole number, a missing option, or a ledger that cannot record a step also fail with a message. A run whose steps all pass ends after the pull request step and exits with 0.

The bundle file is not kept (an accepted bundle's commits and their signed copies stay in the mirror, named by no branch, and the unsigned ones on the branch of the build clone), so use `intakt:build:run` when you need the bundle.

The push writes its own ledger events (`push_intended`, then `branch_pushed` or `push_refused`) before the push step's `build_step_ended`, and the pull request step writes `change_intended`, then `change_opened`, before its own. It asks GitHub unless the head's newest record is a `change_opened` with this text, this main as its `base` and the `opening` `created` or `updated` (no events then). After an update of its own open pull request (`opening` `updated_own`) it asks GitHub again.

The step can refuse before either event; a failed write to GitHub, a ledger that refuses `change_opened` after it, or a process stopped in between leaves `change_intended` alone.

The pull request step reports a refusal of GitHub or a busy branch lock (`another push of this branch is running`) as its own failure, and stops without writing when, after the push, another run of the task wrote the pull request or tried to, or the project's main became another branch (`the main of <branch> changed since the push`, or `the remote's default branch is not the main of the repository ...` when the remote changed its default branch).

Running the command again for the same issue is refused while a pull request an earlier run opened is still open, as described above. `intakt:status` shows the last step of each task's latest run and its outcome (see [The status document](#the-status-document)), and the dashboard's task page `/tasks/<project>/<issue number>` shows each step of the task's latest run (see [The dashboard](#the-dashboard)). See [Build task](../architecture/build-task.md).

### Counting the full check runs of a task

`php bin/console intakt:build:check-runs <project> <issue number>` reads the ledger and prints how many full check runs the pre-push check of `intakt:build:task` started for that task over all its runs (`check runs <n>`) and how long they took together (`check seconds <s>`). It stores nothing and calls no model or forge. A task with no such run prints `check runs 0` and `check seconds 0`.

Each check job the pre-push check ran counts as one run, passed or failed, with the seconds that job ran (for a PHP project without the tests, see [The check before a push](#the-check-before-a-push)). A pre-push check that failed before its job started (for example a mirror that could not be refreshed) is not counted, and neither is a job that ended in an error.

Two errors after the job are the exception: a job whose end Intakt could not write to the ledger, or whose bundle file it could not remove afterwards, ran in full, so it counts, although the step fails.

The mirror refresh before the job, the regression tests of a bug and the pull request text check after it are not part of the time. Runs recorded before Intakt measured the job are not counted. Checks a builder runs inside its build job, and CI on the pushed head, are not counted. See [Full check runs per task](../architecture/check-runs.md).

### Reworking a sent-back pull request

`php bin/console intakt:build:rework <project> <pull request number> --remote=<remote> --directory=<folder> --image=<image>` decides whether a pull request may be reworked, and records the decision in the ledger. When it may, the command builds again on the pull request's own branch and pushes the new head to it, so the same pull request shows it. Nothing runs it on its own yet. It opens no pull request and merges and reviews nothing; at the run limit it hands the task over (below).

The three options mean what they mean for [`intakt:build:task`](#building-one-task), and all three are required: without one, the command says so and records no decision (only a stopped hand-over it finishes first, below, may add its rows). A remote that is not the project's configured GitHub repository is refused the same way, with `rework not built: <reason>`, before anything is decided or counted.

It accepts only an open pull request that this install's own push created, as its ledger records; the forge's author is not enough, since another install of the same App shares it. A pull request that was already open under the App when this install's push wrote to it (recorded as `updated_own`) does not count, also when this install's own earlier push stopped before it recorded the creation.

Rework such a pull request by hand, or close it so the next build of the task opens a new one.

Its current head needs a failed CI run of this pull request (the newest run of each workflow and event counts), a published review of the loop asking for changes on that exact head, or your own send-back of it.

Your send-back is your newest [decision on that head](#reviewing-a-branch) as the watcher last recorded it, a review requesting changes or a comment `changes <sha>` that was never edited. It is enough alone, also with green CI and approving reviews. Only a later approval of yours takes it back; nobody else's does. It stays in force while the head does, and each accepted request counts toward the run limit.

A CI run counts when it names this pull request, or when it names none and is not a pull request run: a push run or another app's check on the head. A `pull_request` or `pull_request_target` run that names no pull request does not count, because GitHub leaves out the pull request of a run from a fork, and a fork's pull request can sit on the same commit. A run of another pull request never counts.

The review is the latest one the loop published for that head: a newer verdict still waiting to be published changes nothing yet. A review whose act list holds only findings you settle (at least one P1 or P2 with `fixable_by: owner` and nothing for the builder) asks the builder for nothing: it waits on you, so the request ends as `nothing_to_rework` unless CI is red or you sent the head back.

The request ends the same way, with the same two exceptions, for a head the [round budget](#reviewing-a-branch) marked `merge`, while its hand-over to landing is pending (at most an hour after the publication) and while the landing queue has it, waiting or landing.

Separately from that exact-head test, Intakt can count a change's completed review cycles from its stored review history: every published review of the loop that asked for changes with a comment, on any pushed head of the change. A review still open or waiting to be published, an approval and a withdrawal count none.

The review lane's red-CI send-backs of the change count too: two in a row are free, the third counts as one cycle, and after every counted cycle two are free again.

Only a head that held main when its CI run started counts. CI checks the head merged with main, so a head behind main can fail for what main got since: its send-back neither counts nor breaks a row. A shallow watched clone cannot tell, so the head stays queued.

The review lane's queue hands a change at its review cycle limit to the Maintainer with this count ([the review cycle limit](../architecture/lanes.md#the-review-cycle-limit)); whether a rework runs is still decided by the run limit above. `intakt:lanes:handed-over` refuses to put back the head of such a change, since its count stays and the queue would hand it over again.

It prints `rework accepted: run <n> of 3`, or `rework accepted: a merge of main ...` for a head held by a blocker that has merged, then the input line and the steps below, or `rework refused (<reason>): ...` with the reason `not_open`, `not_opened_by_intakt`, `past_split_tier`, `nothing_to_rework`, `review_budget_reached`, `held`, `run_limit_reached` or `already_running`, and exits with 1 for a refusal.

`already_running` means an accepted rework of the same head, or one that pushed this head, is still going, so no second build starts. A rework can push a new head before it ends, when an account reaches its limit. The refusal counts no run and hands nothing over, also during the third run. Ask again once that run ended.

A run whose process was killed no longer blocks its head, so the next request is checked at once like any other. The killed run still counts toward the run limit, unless it was the merge of main after a blocker, which counts as no run. After a killed third run, a request that would start a fourth gets `run_limit_reached`, and the task goes to a person.

`past_split_tier` means the whole change is longer than the project's `review_size_limit`: it is too long for one review, and the Developer cannot split a pull request that is already pushed. The refusal counts no run and hands the task over like a refusal at the limit (below).

Split the pull request, or [raise the limit](#the-review-size-limit), put the head back with `php bin/console intakt:lanes:handed-over <project> <change>` and ask again. A head that is not put back stays handed over, so the request is refused again also under the higher limit.

After an accepted decision it assembles the builder's input and prints `rework input assembled: <n> findings in the act list, <n> other reviews, <n> failed checks`; add `-v` to print the prompt the builder receives, as plain text with control characters shown as escapes such as `\x07`.

The input is the task (the open issue the pull request's build run names), the pull request's branch (as this install's latest push to it recorded it), the act list of the latest judged round of Intakt's review of the current head, the reviews others wrote on that head, the line comments on that head (each with its file and line), and the names of the checks that had failed when the rework was decided.

When you sent the head back, your note comes before all of these, fenced under its own source `owner note`, because you may quote other people's text in it. Without a note the builder is told that you left none, and to ask you when nothing else says what to change.

The act list is empty when Intakt never reviewed the head. It holds only the entries the builder can fix (`fixable_by: developer`), one per place, P1 first, then P2, then P3.

The failed checks are read once, so a rerun that passes in between does not empty them. Other people's text and check names are fenced as untrusted, so the builder reads them as data.

**Red CI after main moved:** CI checks the head merged with main, so the two can fail together though neither fails alone. When CI failed on a head that passed Intakt's own check before the push, and the head lacks the current main, the rework merges main first. The builder is told that CI checks the merge, runs `git merge main` before it fixes the checks, and may hand back that one merge.

A head that already holds the current main is reworked without a merge. If main or the project's clone cannot be read for this, the command prints `rework not decided: ...`, exits with 1 and counts no run.

Only reviews and comments by accounts with write access count. Intakt's own and the maintainer's GitHub App are recognized, and both also need write access to the repository for their text to be read. A line comment joins its review only when the same account wrote both; otherwise it is read on its own, under its author. When a reviewer's access cannot be checked, that reviewer is left out entirely, even if a later check would have answered.

A review of an older head is left out, and so is a review by Intakt's own App that carries its hidden marker, with the line comments Intakt wrote on it; a line comment someone with write access added to that review stays, under their name, and anyone else's review that quotes the marker stays.

If the task, its branch or the forge cannot be read, or the ledger refuses the `rework_input_assembled` row, it prints `rework input not assembled: <message>` and exits with 1; the decision stays recorded and nothing is built. The ledger gets a `rework_input_assembled` row with the counts only.

Then it runs the steps of `intakt:build:task` on the pull request's branch: task, mirror, clone, build job, hand-back check, pre-push check and push. The build job starts at the sent-back head and gets the input above, with the task as it was read for the input.

When the branch moved or was deleted after the decision, the clone step fails and no build job runs, so feedback on one head is never applied to another. There is no pull request step: the pull request keeps its title and text, and shows the new head.

It prints each step that passed, then `rework pushed: the new head is on <branch>, the branch of pull request <n>` and exits with 0. A failed step prints `<step> failed: <reason>` and exits with 1, and a parked task prints the parking line as `intakt:build:task` does.

When the builder makes no commit because a finding needs something outside the pull request, it writes a line starting `Needs outside change:` into `PR.md`. The rework then prints `rework held (<reason>): ...` after the failed build job, exits with 0, pushes nothing and records a `rework_held` event, so the unchanged head gets no new review.

The reason is `red_ci` for a red-CI send-back, otherwise `outside_change`. If main cannot be read or the ledger refuses the event, it prints `rework not held: <reason>` and exits with 1.

While the head stands held, a request is refused with `held` and counts no run; a new head pushed to the pull request is not held. While a hold stands, the watcher reads main every minute: once main moves, it releases the hold (a `rework_hold_released` event), and the next rework of that head is asked to merge main first and may hand back that one merge.

The release itself starts no review of the unchanged head; only a new head pushed to the pull request does.

A question a rework parks is stored with the pull request and the sent-back head the decision accepted, never a head read later. As for any task, a later run of the issue whose build job passes removes it, and a newer run's question replaces it: on the same head it keeps that pull request and head, on another head it names that head, and from a first build it names none.

The push never forces: a branch that moved since the clone is refused and keeps its head, and a branch deleted meanwhile is refused and not recreated. Each step is a `build_step_ended` event; the passed `push` event holds the branch and the new head.

The run limit is checked only after the other checks pass. Only accepted decisions count as runs, per pull request address, so a project pointed at another repository starts a new count. A run counts also when its build fails. After the third, every further request is refused with `run_limit_reached`. The first such refusal is recorded as the notice that the task needs a person, one notice for the owner.

Before `nothing_to_rework` and the run limit, a head the [round budget](#reviewing-a-branch) handed over is refused with `review_budget_reached`, which counts no run, also when a later round approved that head and its CI is green. When the latest round's head or its recorded verdict step cannot be read, or new rounds keep opening on that head while it is checked, the command prints `rework not decided: ...` instead and counts no run, since that round may be the hand-over.

Each refusal at the limit, the round budget or the split tier then hands the task over: it labels the task's issue `intakt:needs-you`, posts one comment there and lists the task on Waiting on you, on the board's Needs you card and in `needs_you` of `intakt:status`.

It prints `handed over: issue <n> is labelled intakt:needs-you and waits for you`, or `not handed over:` and the reason, for example when no build of this install names the task of the pull request.

The next request for the pull request finishes a hand-over that stopped half-way first, whatever its decision (also when CI turned green or the pull request closed), and never posts a second comment or lists the task twice. A new head pushed by a person is no new hand-over either: the task is handed over again only after Intakt built it again.

If it stops again, the command prints `not handed over:` and the reason and exits with 1 before it checks anything else; it also stops so, writing nothing to GitHub, when the project now names another repository than the pull request's. The item leaves once a build step of the task is recorded again.

When the forge cannot be read, the pull request closed or got another head while it was checked, another decision of the same pull request is running, the size of the whole change cannot be measured, the lock file in `rework-runs` of the install's share directory (`var/share/prod/rework-runs/` in production by default) cannot be opened or the ledger refuses the record, it prints `rework not decided: <message>`, exits with 1 and records no decision. See [Rework](../architecture/build-rework.md).

For a size that cannot be measured, the message starts with `The size of the head of pull request <n>` and ends with the cause when one is known. The request counts no run, builds nothing and does not hand the task over, because the head may still fit the limit.

Fix the cause the message names, then run the command again: it reads the change anew. When it names none, a push usually replaced the head meanwhile, so run it again after the watcher's next look at the project.

## Sizing a new task

`php bin/console intakt:build:size <project> <issue number>` reads one open issue and asks a model once (twice for a split at the project's split tier, below), with no tools, whether the task is ready (it states an observable result, an acceptance condition and a single outcome) and how big the change is: `small`, `medium`, `large`, or `split` for a task that is too big for one build.

Only an issue intake would take is sized: it carries the project's eligibility label, applied by an account with write access, it does not carry the `idea` label, and its author and last editor have write access; any other issue fails the command before a call, and so does one whose labels or body changed while it was read.

The answer is checked by plain code and recorded as a `task_sized` event with the outcome, the missing items, the size and the estimated lines, except for a task that is split (below), which records `task_split_planned` and `task_split` instead. A task that is not ready is parked with one question that names what is missing, and the same question is posted once as a comment on the issue. Before posting, the command reads the issue's comments: when the comment for this title and body is already there (the forge stored it but answered an earlier run as failed), it posts no second one, and when the comments cannot be read it posts nothing and fails. A task that is ready is recorded, and the readiness question of its latest sizing, if there is one, is removed. An answer that is not a valid verdict parks nothing and records the outcome `invalid`. The call's tokens are recorded against the task. A task whose latest verdict (ready or parked) is on the same title and body is not sized again, and costs no call; when that verdict parked it, the run only makes sure the comment is on the issue, so a run that failed after parking (the comment was not stored, or stored but answered as failed) is finished by running the command again. An edited one is sized again, also when the edit restores a text that was sized before. Two cases differ: a task with a split plan is never sized again, edited or not, and a task recorded as ready with size `split` before splitting existed is sized once more on the same text (both below). A second run while one is running fails at once. The command prints `outcome ready`, `outcome parked`, `outcome invalid`, `outcome split` or `outcome already_sized`; see [Task sizing](../architecture/task-sizing.md).

A ready task of size `split` is split into the two to four parts the answer lists, each one line with a title of at most 256 characters, `done-when`, `verify`, `files` and `depends on`; an answer whose parts are not in that form splits nothing and records `invalid`.

The instructions ask for each part as a vertical slice: every class, method, option, column, dependency or extension point a part adds has its production caller in the same part, and a split that would leave one without a caller moves the caller into that part or merges the two parts. That is an instruction to the model; plain code checks only the line form.

A ready task (not a part) estimated at the project's split tier or more is split too, whatever its size: the command asks the model once more for its parts, and when that answer gives none, the task is recorded as ready and kept whole, never parked.

The tier is 700 changed lines unless the project sets `build.split_lines` ([Which tier a build starts on](#which-tier-a-build-starts-on)); with at most one enabled AI account it is 400, or the project's own tier when that is lower.

A split records no `task_sized` event: the plan is recorded as a `task_split_planned` event before any part exists, and a `task_split` event records the part numbers at the end. Each part is filed as an issue with the original's labels, a hidden part marker and a `Waits for #n` line for each earlier part it depends on (filing needs the installation's `issues:write` permission, see [Forge contract](../architecture/forge-contract.md#filing-split-parts)).

The original stays open as their umbrella, with one comment naming its parts, and closes once every part is closed ([Closing finished umbrellas](#closing-finished-umbrellas)). Once its plan is recorded, the queue never picks the umbrella for a build: `intakt:queue:show` lists it as held, `split into parts, which are built in its place`, and lists its parts like any other task.

`intakt:build:task` refuses a named umbrella at its first step with `issue <n> of project "<project>" is split into parts, which are built in its place` and runs no other step ([Building one task](#building-one-task)).

When a run stops halfway, run the command again: it finishes from the plan without asking the model, and finds a part that GitHub created but answered as failed by its marker, so no part is filed twice. The original must still be an issue intake would take for that run. A plan on record that cannot be read, or that names another issue, fails the command and files nothing. A task is split only once: editing the umbrella does not size it again. A part is never split again: a part sized `split` is kept whole and recorded as ready, also after an edit removes its hidden marker, because the ledger keeps the number of each part as it is filed, also while the split is unfinished. A part's number counts only in the repository it was filed in: after the project is pointed at another repository, the issue with that number there is not a part. Whenever a part's number was not recorded (GitHub created the part but its answer was lost, or the ledger refused the number), the hidden marker is its only identifier, until a later run of the command finds the part by it and records its number. A task recorded as ready with size `split` before splitting existed is sized once more on its next run and split.

## Running a build

`php bin/console intakt:build:run <project> <clone> <branch> <task> <image> <bundle>` runs a first build of a task: the Claude Code command-line tool works on the task in a container of its own, made from the project's job image `<image>`, and hands back its commits and the pull request text. Git settings the tool leaves in its working copy (including files that tell git to read objects from elsewhere), or in a repository it makes around it, are not used to pack the commits: the job packs only its working copy, writes fresh settings there first, and when it cannot, it hands back no commits and says so in its log. `<clone>` is a copy made with `intakt:build:clone` for the same `<branch>`, and `<task>` is a file holding the task's text. Add `--decision="..."` once for each of your decisions on the task, in order. The model comes from the project's tiers in `config/intakt.yaml` ([Capability tiers per project](#capability-tiers-per-project)): `--tier=strong`, `standard` (the default) or `light`, and that tier must use the `claude_code` provider.

<a id="the-observed-figures"></a>With `-v`, the command first prints two lines of what it read from the job once it ended: `observed at <time> (trusted: the orchestrator's clock)`, and `Developer's figures (untrusted): <n> tokens, content <hash or none>, <n> failing tests, check running: <yes or no>`.

The tokens are the sum of the counts in the build's `usage.log` ([What a build spent](#what-a-build-spent); `tokens <reason>` instead when it gave none, for example `tokens not_reported`). The tokens are untrusted because the build can rewrite its usage file.

The content hash is one of what the bundle's branch tips changed since the commit the build started from, with all whitespace left out, line breaks included. So it changes when a commit changes content (also when it only moves a line) and stays the same for an empty commit or one that changes only whitespace or where a line breaks.

The content hash is `none` without a bundle, when the commits change no content, when the bundle has more than 8 tips, when one tip changes more than 10,000 files, when the paths all tips change together take more than 4 MiB (each changed file counts its path plus 256 bytes, so two tips that each fit can be over it together), when unpacking it writes a file over 64 MiB, or when git cannot read it.

These lines are read once the job ended, so `check running` is always `no`, and the failing tests are always 0 for now. A job whose output was refused prints neither line. The figures read while the job runs decide the no-progress stop ([the build limits](#the-build-limits), [When a build runs long](../user/07-keys-providers-and-costs.md#when-a-build-runs-long)).

The Developer gets the copy's branches, the [instructions](#what-a-developer-is-told), and a network that reaches only Anthropic's API and the package registries. A question comes first: a build that ended with a valid question exits with 0 and writes no bundle, whatever commits or `PR.md` it also left (see [the question paragraph](#a-build-that-ends-with-a-question)); only a job that ran out of memory or time, or whose output was too big, not plain files or not cleared, fails before its question is read. When it left no question, made at least one commit on the branch and wrote `PR.md`, the command writes the commits as a git bundle to `<bundle>`, prints `bundle <bundle>`, `pull request text:` and the text, and exits with 0. Check the bundle with `intakt:hand-back:check` before you trust it ([Checking what a build hands back](#checking-what-a-build-hands-back)). Otherwise (it accepted neither a valid question nor a complete change) it prints the end of the build's log and the reason (no commit, which is also what you see when the job could not prepare the copy of the branch, so check that the copy exists and holds the branch; no pull request text, out of memory, out of time after an hour, an output too big or not plain files, or files the Developer put in the output folder itself that the job could not remove), writes no bundle and exits with 1. A second build of the same branch of the same project is refused while one runs.

<a id="a-conversation-left-out"></a>A build also hands back up to 64 KiB of what its session said, for a build that met a usage limit. When the output is too big only because of that file, Intakt leaves it out and keeps the commits, the pull request text and the usage. The build's log then says `no conversation is handed back: it did not fit the limits on the job's output`. The command prints that log only when a build fails.

A `PR.md` the branch already held when the build started counts only when the Developer changed its bytes as checked out (the job compares SHA-256 digests from before and after the session). A session that ends early and leaves the old text fails with `failed: the build wrote no pull request text to PR.md`. When a digest cannot be taken, the file does not count and the build's log says why. The check below does not report an unchanged `PR.md`.

<a id="the-developers-own-check"></a>The Developer has its own check in the container, `sh /input/precheck.sh`, so it can fix what the hand-back would refuse before it ends. It prints one line for each problem and exits with 1: `the build made no commit on the task's branch`, `the bundle is not a fast-forward of the pushed branch, or does not start on main before the first push` (the branch no longer holds the commit the session started on, or a commit without a parent was added), `the bundle holds a merge commit, and no merge of main was asked`, `the bundle holds a commit git would not write` (the branch's newest commit or another object of a new commit is missing, cannot be read, or its content does not match its ID, or the branch points at something that is no commit; when it is the newest commit itself, the fast-forward and merge lines are not checked, and the other objects are checked only when the branch is a fast-forward; a replace ref in the working copy changes nothing, the check reads the objects themselves), and `the build wrote no pull request text to PR.md`. With none of them it prints `precheck clean`. When it cannot check, it exits with 2 and prints `precheck: the session's branch and starting commit are not set, so nothing was checked` or `precheck: run it inside the checkout, so nothing was checked`. The lines are fixed and repeat nothing from the Developer's work. It is advice only: Intakt checks the bundle itself afterwards, and the check does not scan for secrets or look at the pull request text's content.

The job image must provide `git` and `timeout` in the fixed system folders (`/usr/local/sbin`, `/usr/local/bin`, `/usr/sbin`, `/usr/bin`, `/sbin` and `/bin`), as files the Developer cannot change: when one is a link, every hop of the way to its file (each link, each folder on the way and the file itself) must be outside the job's work area, `TMPDIR`, `HOME` and the output folder. The job looks both up there before the Developer runs, and after the session it uses only those folders. When one is missing, or any hop lies in one of those folders, the job stops before the Developer runs, writes `the image's timeout cannot bound the bundle step` or `the image's git is not in its system folders` to `build.log`, and the build fails with no commit.

<a id="a-build-that-ends-with-a-question"></a>When the Developer ended with a question instead (the file `QUESTION.json`, see [What a Developer is told](#what-a-developer-is-told)), the command prints `question: <the question>`, one `choice: <choice>` line per choice and `recommendation: <the recommended choice>`, writes no bundle and exits with 0, also when the Developer made commits or wrote `PR.md` as well. In these texts, a line break or another control character, a format character (such as a zero-width space), a line or paragraph separator, a space other than the plain one, an unassigned or private-use code point and a character Unicode marks as default-ignorable (such as U+034F, a variation selector or a Hangul filler) is printed as its code point (a line break as `\u{A}`, a tab as `\u{9}`, U+034F as `\u{34F}`), and a backslash as `\\`. So each text stays on its own line, and two choices that differ only in such a character print differently. Letters that only look alike (a Latin and a Cyrillic "a", for example) are printed as they are. A `QUESTION.json` the branch already held when the build started counts only when the Developer changed the file's bytes as they were checked out (the job compares a SHA-256 digest of the file's bytes taken before and after the session, which no git setting of the clone affects); when the file's bytes cannot be read and digested before or after the session (for example because the file cannot be read), the question does not count and the build's log says why. Keys other than these three are ignored. Intakt checks the question first: it must be a JSON object of at most 8192 bytes, with at most 7 arrays or objects nested in one another counting the question object itself (also under a key that is otherwise ignored; a deeper one refuses the question with `question refused: the question is not a JSON object`), with a non-empty `question` text, a non-empty list (a JSON array, not an object) of non-empty `choices` texts, no two of them the same once surrounding spaces are removed, and a `recommendation` that is one of the choices. A question that breaks this rule is refused: the command prints the end of the build's log, which then ends with `question refused: <the broken rule>` (for example `question refused: the recommendation is not one of the choices`), and `failed: the build ended with a question that breaks the question rule`, and exits with 1. In `intakt:build:task` a build that ends with a valid question parks the task (see [Building one task](#building-one-task)); posting the question on the issue comes later.

A build session gets at most 100 turns and 3000 seconds (50 minutes); these are fixed for now. When it reaches either limit, the session ends, but the commits it made before are kept: the build then ends as described above, with the bundle of those commits when the Developer also wrote `PR.md` and left no question (a question it left comes first, and then no bundle is written). `build.log` then says `claude cut after 3000 seconds, its commits are kept` when the time ran out. A session that something else kills (for example the out-of-memory killer in the job) does not wait for the rest of the 3000 seconds: the build script packs the commits at once, and `build.log` says `claude exited with 137`, never the cut message when the kill lands before the time limit (a kill that lands just as the time limit is reached can be logged as the cut, with the same outcome). When the job then exits normally, the build goes to the hand-back under the same rules. When the job runner reports that the job was killed at its memory limit, the build ends as `the build job ran out of memory` and no bundle is read. The hour limit above is only a backstop for a job that hangs after the session: a job stopped by it hands back nothing. Packing the commits gets 30 seconds of its own, so something the Developer left in its working copy that makes git wait (for example a named pipe in place of a branch file) cannot hold the build until that hour is up: the job then hands back no commits, ends as soon as the 30 seconds are over, and `build.log` says `no bundle is handed back: git bundle create was cut after 30 seconds`.

A build session can also be stopped earlier for lack of progress, and keeps its commits the same way ([the build limits](#the-build-limits)).

Intakt works out how many gates the Developer's `bin/check` may run at once: `max(2, processors / build slots)`, and never more than 8. The division rounds down to a whole number: 11 processors and 3 slots give 3. The processors are the online processors of the machine Intakt runs on.

The build slots are the number of builds you let run at the same time on that machine: set `intakt.build.slots` under `parameters:` in `config/services.yaml` (a whole number of at least 1; 1 by default) and run `php bin/console cache:clear`. With 12 processors, 1 slot gives 8, 2 slots give 6 and 3 slots give 4; with 2 processors and 3 slots it is still 2.

The number is a ceiling: the build job hands it to `bin/check` (as `INTAKT_GATE_SLOTS`) only when you set more than one slot and the number is lower than what `bin/check` picks by itself from the job's CPUs and memory ([Quality gates](../architecture/quality-gates.md)). It never raises that pick, because more gates at once than the job's memory holds could get the build killed.

In every other case, and always with 1 slot, the job hands over nothing and `bin/check` picks as it always does (it still reads an `INTAKT_GATE_SLOTS` that the job image itself sets). Today every build job runs with 2 CPUs and 4 GiB of memory, where `bin/check` picks 1 gate at once, and the lowest number Intakt works out is 2.

So for now `intakt.build.slots` does not change a build job's check: the job's CPU limit is what keeps Developers on one machine apart.

The same number is how many build slots the build lane has. `php bin/console intakt:lanes:fill <project>` only queues messages, one per slot for each project with a weekly share above 0 (it refuses a project that is not configured).

A queue worker (`messenger:consume async`) gives each free slot to an urgent task first, otherwise to the next task the work source picks for the project furthest behind its share, with the same write-access check before the pick; two tasks that rework one pull request count as one branch, and no two slots take the same branch ([The build lane](../architecture/lanes.md#build-slots)).

Once a slot takes a task, a queue worker builds it with the same steps as `intakt:build:task`: from the project's `https://github.com/<owner>/<name>` (its `watch.github` entry), in its `review_job` image, on `intakt/issue-<number>`, cloned into a new folder under `var/builds` that is removed once the build ends. A task that reworks an open pull request takes its slot but gets no build yet.

A project without a `github` entry or a `review_job` image gets no build; the message goes to the failed queue with the reason ([details](../architecture/build-task.md#started-by-the-build-lane)), the task is parked and the slot takes the next task.

While a pause or a drain is in effect, a queue worker gives no free slot a task, an urgent one included, asks no project for work and logs `A build slot stays free while a hold stops new builds.` with the slot and the hold (`pause` when both are in effect). A slot that holds a task keeps it until its build ends, then stays free too ([Pause and drain in the fill](../architecture/lanes.md#pause-and-drain-in-the-fill)).

When a task's build cannot start for a reason of its own, `php bin/console intakt:lanes:release <project> <task> <reason>` gives its slot back: a queue worker parks the task, keeps the reason with it, and lets the slot take the next task of the order; a parked task is not picked again for now. The command refuses a project that is not configured, an empty reason and a task that holds no slot.

A queue worker that is killed loses no queued build: the slots and tasks are read again from the database, so the message it was handling finishes the job when it is handed out again: at the next start of the Docker image ([Restarts and the queue](#restarts-and-the-queue)), or once it becomes eligible for redelivery 90 minutes after its latest delivery time (the queue's redelivery wait, `redeliver_timeout`).

That time is when a worker last took the message, and it can move later: a worker started with Messenger's `--keepalive` option moves it forward while it handles the message, and so does a worker that fetched the message but skipped it, which happens only while the worker that took it is still running. So a killed worker's message can come back later than 90 minutes after that worker took it.

A keepalive is refused, and logged as a warning, once 89 minutes 20 seconds have passed since the worker last dated its mark (when it took the message, or at a keepalive that finished in under 10 seconds). A refused keepalive leaves the mark and its date unchanged.

A keepalive that fails, or that takes 10 seconds or more by elapsed time or by the system clock, clears the mark and is logged too, and the later keepalives of that message are refused. Either way the worker goes on handling the message and keeps its other messages alive.

During an update, a worker of this release and a worker of an earlier release that already marks its messages never handle the same message at once: both lock the same file for it.

### Restarts and the queue

`php bin/console intakt:messenger:recover-async-deliveries` hands a killed worker's messages back to the queue at once, instead of after the 90-minute wait, and prints how many it gave back. Running it while workers run is safe: a message whose worker is alive, or that was taken again since, stays where it is, also when you run the command twice.

Every start of the Docker image runs it once, after the job sweep, where that sweep runs, and before any worker starts, so the messages a restart, an update or a host reboot interrupted run again at once. A reviewer the killed worker was running starts again at once too, as after any stopped worker: once in a new conversation, and a second stop blocks it. When it fails, the start prints its reason and starts nothing.

A reviewer a worker of an earlier release was running still waits out its one-hour hold, because that worker did not record which message it took. When that worker's release did not date its locks either, its message also waits for the 90-minute wait, because the start cannot tell that the worker was killed.

It gives a message back only when its worker left a free lock with a mark dated within 10 seconds of the message's latest delivery time. Every worker and the recovery command must share one lock directory on one host (`var/data/locks/async-deliveries`, on the volume); a worker on another host is not supported.

These messages still wait for the 90-minute wait: a message whose worker was killed before it took its lock or during a keepalive, and a message a worker of an earlier release that did not date its locks was handling (see the paragraph above). When the lock directory cannot be reached or a worker holds the fetch claim for 5 seconds, the command gives nothing back, prints the reason and exits with 1.

A build can run longer than that wait, so its message may be fetched again while it runs. A worker skips such a copy while the worker running the build is still alive, and skips a message that was finished while it fetched it. A copy that still gets through finds the build's lock held and comes back ten minutes later, and a copy handed out after the build ended builds nothing.

Only a build whose worker died runs again, once, and so does one that failed before it recorded its first step. A build that fails after it recorded a step fails for good and is not retried. A build whose end cannot be recorded goes to the failed queue and is not retried, though a copy handed out while it ran may build the task once more ([The build lane](../architecture/lanes.md)).

Before it starts, and again right before the build, the queue worker checks that the slot still holds this claim, that the task is still labeled, has no open pull request, has not failed for good, and that its author and last editor still have write access. If not, nothing is built, and the slot stays taken for now. The build then uses only the issue as that check read it: an issue edited since then is checked again later.

GitHub gives edit times to the second, so an edit within that same second is not caught.

A slot can be taken with no build left to end it, for example when a worker stopped between the claim and the send. Every five minutes the image's scheduler consumer looks for slots taken at least five minutes ago with no build running or queued. It parks the task with the reason and gives the slot the next task. On an install from a clone, keep `php bin/console messenger:consume scheduler_stranded_claims` running.

The reason reads `its build never started, or its worker is gone`, or `its build ended, but its slot was not given back`. A slot whose task has an open pull request, or may no longer be built, stays taken until you free it with `intakt:lanes:release`, unless its build already ended.

When a build ends, its slot is freed and takes the next task. The ended task becomes `pushed` when the build opened its pull request and `failed` when the build failed; it is parked, with the reason, when the build asked a question or could not start. The lane picks none of them again for now ([The slot after the build](../architecture/lanes.md#the-slot-after-the-build)).

The ceiling on gates starts to matter once build jobs get larger limits.

The reason for the setting, measured on Developers that ran without such limits: three Developers on 12 processors that each ran 8 gates at once loaded the machine so much that one check took 7 to 9 minutes; checks that ran past the Developer's 10-minute tool limit went to the background, and the Developers spent most of their time waiting on their own checks.

Intakt also gives the build session a tool time limit: one command the Developer runs (its `bin/check --fast`, for example) may run up to 1500 seconds (25 minutes) inside its own tool call. This is the time limit of the Claude Code command-line tool's Bash tool, not the session's watchdog (the 3000 seconds above): a command that runs past it does not end the session, but it no longer finishes inside the call that started it (in the measurement above, such commands went to the background). The build job sets both `BASH_DEFAULT_TIMEOUT_MS` and `BASH_MAX_TIMEOUT_MS` to that limit in milliseconds when it starts the session, so the Developer gets that limit by default for a command and as the most one command may ask for. It exports them as environment variables and also passes them to the command-line tool as command-line settings (`--settings` with both values in its `env`), because Claude Code applies the `env` of the project's own `.claude/settings.json` and `.claude/settings.local.json` after it starts, and command-line settings rank above those files: a project cannot raise the limit that way, so the Developer cannot ask for more. To change it, set `intakt.build.tool_time_limit_seconds` under `parameters:` in `config/services.yaml` (a whole number of seconds, at least 1 and below the session's 3000 seconds) and run `php bin/console cache:clear`; any other value, including one that is not a whole number such as `true`, stops a build before its job starts, with a message that names the rule. The reason is the same measurement as above: with three Developers on 12 processors one `bin/check --fast` took 7 to 9 minutes, close to or past the tool's 10-minute default. Checks past it went to the background, and the Developers then polled for them: over 12 builds they waited 146 minutes on their own checks and 15 minutes on the model.

<a id="the-build-limits"></a>Five build limits are set under `parameters:` in `config/services.yaml`. Intakt looks at a running build every 30 seconds: a build over its allowance that shows no progress for the idle limit is stopped. Its session ends, and the commits it made are kept and handed back as after a cut. `build.log` says `claude stopped by the orchestrator, its commits are kept` (`codex` for a Codex build), and the `build_job` ledger line names the cause.

A running build shows progress when a commit changes content (spaces, blank lines and where a line breaks do not count, a line moved to another place does) and while a command the Developer started runs, a long check or test run included. A process it left in the background stops counting once it is older than the tool time limit.

The job writes both into a small `progress` report every 10 seconds; a report that is missing or could not be taken counts as no progress. The Developer could change the report, but a forged report can only affect the Developer's own build: it can delay that build's stop, or make it stop early by hiding progress. The stop is recorded only when the session was still running when Intakt stopped it.

A build over its allowance that is stuck in a pattern stops at the next look, without waiting for the idle limit: the same command with the same result four times in a row (`repeated_command`), the same error three times in a row, whatever the commands were (`repeated_error`), or two different commands taking turns for six steps (`alternating_actions`; one command whose result flips is none). Each counts as no progress (`cause: no_progress`).

The job writes a fingerprint of each of the session's last 12 tool calls and results into its `progress` report, never their text; a `Bash` command counts as the same whatever description the session gave it. While a command runs, no pattern stops the build, and a look whose output could not be read never stops it for a pattern.

The ceiling (`runaway_ceiling`) and the per-task total (`per_task_total`) stop a build the same way, whatever its progress. Both hold on Intakt's own clock: one build stops after 3300 seconds, 300 past its session's own cut, and a task once its builds' time reaches its total.

A look whose live output cannot be read (the Developer left a link or a pipe in the output folder) still asks for these stops: it counts as no progress and no new tokens, so both clock limits still apply and the refusal can only bring a stop forward.

A token count from the Developer's log can only bring such a stop forward ([When a build over its allowance stops](../architecture/build-allowance.md)). The limits:

- `intakt.build.allowance_tokens` (default 5000000): the tokens a build may use before it must show progress to go on.
- `intakt.build.idle_seconds` (default 600): how long a build over its allowance may go without progress.
- `intakt.build.ceiling_tokens` (default 20000000): the runaway ceiling, the tokens after which one build stops whatever its progress.
- `intakt.build.task_total_tokens` (default 50000000): the tokens of all builds of one task together, its continuations included, after which it stops.
- `intakt.build.task_total_seconds` (default 9000, three full sessions): the time of all builds of one task together, its continuations included, after which it stops.

A stop comes at the first look at or after its limit.

Each must be a literal whole number of at least 1 written in the file, the ceiling must not be below the allowance, and `intakt.build.task_total_seconds` must not be below a session's 3000 seconds. A value read from the environment (`%env(int:...)%`), a reference to another parameter, `true`, a quoted number or a decimal is refused. A `!php/const` value is already a whole number when the file is read, so it is checked like a literal one.

Intakt checks them when its container is built, so after a change run `php bin/console cache:clear`: a refused value makes it fail with a message that names the parameter or the broken rule. The defaults are starting points, to be tuned once stops are recorded.

<a id="what-a-build-spent"></a>After each build job, Intakt reads the tokens the session spent from the job's `usage.log`. The Claude Code tool writes each message as the session runs into a stream that stays in the job's work area, tool results included; the job keeps only the id and usage of each message from it, with the image's `awk`, and writes them into the file it hands back while the session runs.

The Codex tool keeps what each request spent in session files of its own, also in the work area. The job reads them every 10 seconds while the session runs, so a killed job can miss the last seconds.

So a job stopped at its deadline has still handed back what it spent until then. After a session it survives, the job writes that file again from the stream or those files. So `build.log`, which the console shows the end of when a build fails, holds only the tool's errors and the job's own lines, never a tool result.

Intakt adds up the usage of every message (input, output, cache read and cache write tokens), counting each message once by its id, so a session cut at its time limit still counts what it spent. The file is the Developer's to write, so Intakt reads it in a separate process without its own settings or credentials.

It refuses a file over 4 MiB (every count of that build is then lost) or a line over 1 MiB, and stops the reader after 5 seconds or 64 MiB of memory.

The `build_job` ledger line records the counts in its `usage` field, or why there are none: `not_reported` (no message with usage, for example a session that failed before its first answer, or no `usage.log` because the image has no `awk` in its system folders or the stream or session files could not be filtered), `malformed`, `too_large`, `line_too_long` or `reader_failed`.

For the per-task totals, Intakt can add up the task's earlier build jobs from the ledger: the token counts in the `usage` of their `build_job` lines, and the time between the moments Intakt itself wrote each job's `clone` and `build_job` lines, never a time from the job's own files. An earlier job without those moments counts as one full session (3000 seconds); a run whose clone failed counts nothing. A build reads these sums when it starts.

To read a kept `usage.log` yourself, run `php bin/console intakt:build:usage <log>`: it prints `reading read`, each count and `total <sum>`, or `usage not read: <reading>` and exits with 1; a link, a named pipe or anything but a regular file is never read, also when it takes the file's place while the command opens it. See [Build usage](../architecture/build-usage.md).

<a id="what-fills-a-builds-context"></a>After the session, the job also writes `context.log` from the same stream: what the first turn started with, and the largest tool results by size. Intakt records it in the `build_job` ledger line's `context` field, for a passed, failed or parked build:

- `first_turn_tokens`: the input, cache read and cache write tokens of the session's first message, or null when it gave not all three.
- `tool_results` and `tool_result_bytes`: how many tool results the session had and their bytes in all, counted as the JSON text of each result's content in the stream.
- `largest`: the five largest results, largest first, each with its `bytes`, its `tool` (such as `Bash`, `Read` or `Grep`, otherwise `other`) and, for `Bash`, its `shape`: the program the command ran, such as `bin/check`, `vendor/bin/phpunit` or `git-diff`, otherwise `other`.

No result text, argument or path leaves the job. The file is the Developer's to write, so Intakt accepts only its exact form and records `"reading":"malformed"` otherwise; a line without `context` comes from a job that handed back none (an older build, or one killed during its session). See [Build context](../architecture/build-context.md).

It needs a Docker engine (see [Job containers](../architecture/job-containers.md)). A container started with this command does not get your Claude login, so its build cannot sign in.

## Landing approved heads

Each project has one landing slot. When it is free, a head Intakt [marked as a blocker](#the-blocker-label) takes it first, otherwise the oldest head that is ready to land; the others wait in line while reviews and CI go on ([Merge](../architecture/merge.md)). When everything below passes, Intakt moves main to exactly that head.

Before it merges, the landing step reads main, CI on exactly that head, the task and the pull request, and main again. The head passes only when CI succeeded on that commit, the pull request is open, not a draft, not `hands-off`, not changed since the head was ready and still targets main at that head, you did not send that head back, no newer review of it took its `merge` back, and main did not move.

A head you hand over is ready at that moment. One Intakt hands over [at the round budget](#reviewing-a-branch) is ready since the pull request's last change that Intakt had looked at. A comment or a label is a change too.

When a build opened the pull request, its task must also be open, not `hands-off` and not edited since the head was ready. Otherwise there is no task to read, so this part is skipped. Intakt reads the task and the pull request once more right before it moves main, so `hands-off`, a draft or your send-back in between still stops the landing. So does a review that ends in between and takes the head's `merge` back.

For a dependency change you decide, Intakt also reads your answers on GitHub at each of these looks, on this head and on earlier ones with the same change. So an approval you take back stops the landing at once. While Intakt is publishing something on the pull request or recording your answer there, the head keeps the slot and Intakt looks again a minute later.

A head that passes has main merged into its branch; one that already holds main needs no merge. A clean merge is recorded as `landing_merge_prepared` and pushed to the branch: the head keeps its reviews, your approval and its place, and no new review starts. Any other new commit, even another merge of main, loses the place as usual.

These heads are refused, and nothing is pushed:

- `main_conflicts`: the branch conflicts with main.
- `merge_not_prepared`: the branch or main moved since the reads, or the merge fails its checks.
- `branch_unavailable`: the pull request comes from another repository.
- `not_opened_by_intakt`: a person, the maintainer's App or another bot, such as Dependabot, opened the pull request. Merge it on GitHub yourself; Intakt will merge such pull requests later.
- `pull_request_draft`: the pull request is a draft, which is how you park one. Mark it ready for review and hand it over again.
- `dependency_change`: the head changes dependencies in a way you decide, and your newest answer to that change is no approval: you never gave one, took it back, or sent a head with that change back. Your approval of an earlier head counts while the change stays the same. Or Intakt has not read the change yet, and then only an approval of this head counts. Approve the commit the pull request shows and hand it over again.
- `owner_sent_back`: your newest recorded [decision on that head](#reviewing-a-branch) is a send-back, or you sent back the head Intakt merged main into to make it. To land it after all, approve the commit the pull request shows now, wait for the watcher pass that records it (`owner_approved_head`), and hand that commit over. After Intakt pushed its merge, that commit is the merge; an approval of the commit before it is not recorded.
- `review_changed`: the head was reviewed again on the same commit after it was ready to land, and the newest review no longer says `merge`, or says `hand_over` ([the round budget](#reviewing-a-branch)). Read that review. To land the head all the same, hand it over with `intakt:lanes:land`: your hand-over after the review counts. When Intakt can no longer find that review's result, it refuses the head too, also after your hand-over; have the commit reviewed again first.
- `protected_paths`: the head, or its merge with main, changes a [protected path](#listing-the-protected-paths-a-head-touches), or Intakt could not read what it changes. Merge it yourself, also when you approved it; landing your approved heads comes later.

After the push, CI runs once more on the merged commit and the slot waits for it, looking again every minute until the 20-minute wait ceiling. Failed CI gives the slot back as `merged_head_ci_failed`. Cancelled CI (`ci_not_green`), or a task or pull request that changed after the push, is refused. So is a head you send back while CI runs: as `owner_sent_back` once a watcher pass recorded it for that head or its merge, otherwise as `pull_request_edited`.

A newer review of the head that ends while CI runs, and takes its `merge` back, refuses it as `review_changed`.

With green CI, Intakt checks the merged commit against your `protected_paths` list once more. When you protected a path while CI ran and restarted Intakt, a head that changes it is refused as `protected_paths`, and main stays where it is. The merge is on the branch by then.

**Moving main.** Once these checks pass, Intakt records `landing_attempted` and pushes the head to main. Every new commit must carry Intakt's signature, and the push is never forced: it succeeds only while main is still at the commit CI tested. Then it reads main back and records `head_landed`.

A push to main in the meantime refuses the head (`main_moved`). `main_push_refused` means GitHub said no, usually because branch protection does not let Intakt's App push to main: allow the App there. `head_moved`, `not_fast_forward` and `unsigned_commits` name a head that no longer fits.

When the answer of the push is lost, Intakt keeps the slot and asks main again every minute. A push that did arrive counts, and is never made twice. A push that could not run at all is tried again a minute later, with a second `landing_attempted`.

When Intakt cannot read main for an hour after the push, the job ends in the failed messages with the reason. Fix the cause, then run `php bin/console messenger:failed:retry`.

**After the landing.** Intakt closes the task with one comment that names the landed commit; a task you reopen after that stays open, also when GitHub closed it. Once GitHub reports the pull request merged, Intakt archives the branch's head and deletes the branch. You can bring it back with [`intakt:branches:restore`](../architecture/branch-cleanup.md#restore). A branch without the `intakt/` prefix stays, unless the project sets `clean_other_branches: true`.

The branch is deleted only while it still points at the archived commit. GitHub checks that in the same step as the delete, so a branch you push to in the meantime stays, with your new commit.

If Intakt does not see GitHub report the merge within 5 minutes, the branch stays, also when the report comes later, and the pull request gets one comment naming the head that landed.

When the head does not land after the push to its branch, the merge stays on the branch and is reviewed like any new head, unless a newer push replaced it; past the [review size limit](#the-review-size-limit), it goes to the Maintainer instead. If you sent the head back, the merge cannot land either until you approve it. When the task or pull request changed before the push, the merge never reaches the branch.

`merge_not_published` means Intakt could not confirm the push: the branch refused it, or its answer was lost. The merge is then usually not on the branch. If it did arrive, it is reviewed like any new head, or goes to the Maintainer when it is past the review size limit.

A refused head records `landing_refused` with the cause and gives the slot back as `no_longer_ready`; the next head takes it. A forge rate limit keeps the head in the slot and retries at the reset, and a budget back-off does not stop an approved head.

- `php bin/console intakt:lanes:land <project> <pull request> <head>` hands a head whose checks you confirmed to the landing queue. The head is the full commit hash.
- `php bin/console intakt:merge:queue <project>` prints the holder (`Landing: ...`) and the waiting heads in the order they land, marked blockers first, then oldest first (`Waiting to land: ...`). The project page shows the same line.
- `php bin/console intakt:merge:release <project> <pull request> <reason>` takes the pull request out of the queue, and gives the slot to the next head when it held it. The reason is one of `merged`, `merged_head_ci_failed`, `no_longer_ready`, `wait_ceiling` and `job_died`. While Intakt pushes to the branch or to main, the command fails and changes nothing; run it again a moment later.

Intakt also gives the slot back by itself: a push of a different commit or a closed pull request (`no_longer_ready`), a holder that took the slot 20 minutes ago (`wait_ceiling`, after a push that is still running), and a holder whose landing job started and whose worker is gone (`job_died`); the image's scheduler consumer checks every minute (`scheduler_landing`).

On an install from a clone, keep `php bin/console messenger:consume scheduler_landing` running for these checks, and `php bin/console messenger:consume async` for the landing step and what follows it.

## Checking what a build hands back

A build returns its commits as a git bundle, and the text of its pull request. `php bin/console intakt:hand-back:check <repository> <branch> <bundle> <pull-request-text> [--merge-main] [--credential-env=<variable>]...` checks both before anything trusts them. `<repository>` is a bare repository whose `HEAD` names main, such as the project's mirror; `<branch>` is the task's branch; `<pull-request-text>` is a file holding the pull request text (one that cannot be read is an error and exits with 1). A mirror that holds an `info/attributes` file is also an error with exit 1: the message names the file, and you remove it before the repository is read. The bundle is refused when:

- it is not a git bundle Intakt can read (a missing file, a folder, another file, a broken pack, or a filtered bundle);
- it updates main;
- it names any ref other than the task's branch;
- it builds on a commit that is neither on the task's pushed branch nor on main (also when its header does not list that commit, or it names a commit another branch holds without carrying it);
- it leaves out a commit, folder or file its new commits need (one the repository holds on another branch counts as left out);
- it is not a fast-forward of the pushed branch, or, when the branch was not pushed yet, it does not start on main (any commit of main counts, so main moving while the build ran refuses nothing);
- it holds a merge commit. With `--merge-main` (the task asked for a merge of main), a merge whose other parents are all on main is allowed; a merge of anything else is still refused;
- one of its new commits is malformed, so git itself would not write it (for example a commit with no author);
- a file or file name it adds holds the value of a credential mounted into the build job (see `--credential-env` below), also when a later commit deletes it again;
- the secret scan (`gitleaks` with its built-in rules) finds a secret in anything it adds: a commit and its message, a folder listing or a file, also one a later commit deletes again. Scanner settings, ignore lists and inline allow comments the build committed are ignored, and so are `GITLEAKS_CONFIG` and `GITLEAKS_CONFIG_TOML`.

When the bundle passes, the pull request text is refused when it holds the value of a mounted credential, or when the same secret scan finds a secret in it. The text is refused, not cleaned, so the Developer writes it again without the value.

A refusal is sent back to the Developer once: it prints `refused, sent back to the Developer:` and a fixed reason. When the task's previous hand-back was sent back too, the refusal hands the task over instead and prints `refused, handed over:` and the reason. An accepted hand-back, or a hand-over, starts the count again.

Either way the command exits with 1, and the reason never holds a ref name, commit id, secret or other text from the bundle or the pull request text. Each outcome is recorded in the ledger (`hand_back_accepted`, `hand_back_sent_back` or `hand_back_handed_over`, with the repository, the branch and the reason or the accepted head; see `intakt:ledger:events`), and a task is counted by its repository and branch.

A ledger that does not take the line is an error and exits with 1. So is a ledger that cannot be read to count the task's earlier hand-backs (for example a missing `ledger_event` table): the command prints an error that says the round was not recorded because the ledger could not be read, exits with 1 and records no round.

Nothing yet passes the reason to a Developer or the hand-over to the Maintainer; the build lane will. A branch name git does not accept, a branch that is main, and a path that is no such repository are errors and exit with 1 as well.

A secret scan that cannot run or fails is an error too: the bundle is then not accepted, and nothing is recorded, because that is no fault of the build. The scan runs the `gitleaks` that `INTAKT_GITLEAKS` names (`gitleaks` from the path when it is unset or empty), as before a review is posted.

Name each credential that was mounted into the build job with `--credential-env=<variable>`, the environment variable that holds its value (the value itself never goes on the command line, where other users of the machine could see it). Its value is replaced by `[redacted]` in every new commit's message and in its author and committer, which gives that commit a new id like a stripped one. A named variable that is unset or empty is an error and exits with 1.

An accepted bundle loses its attribution: from each new commit (main's own commits are left as they are) the `Co-authored-by:` trailers and the lines that start with `Generated with`, `Generated by` or `Generated-by:` (in any case, after an emoji or other mark) are removed. A message written with Windows line endings keeps them: the collapsed blank line and the final newline use the same ending as the rest of the message. A changed commit, and every new commit after it, gets a new id and no signature, because Intakt signs the commits itself before it pushes. The command prints `accepted <head>`, `base <commit>` (the pushed branch it checked against, or `base none` when the branch was not pushed yet) and `rewritten <count>`, and exits with 0. Nothing is pushed and no ref is changed: the commits are only added to the repository's objects. A refused bundle adds nothing, because its objects are kept apart until every check passed. An accepted bundle also adds its commits as the build wrote them (with attribution or a credential in the message) beside the rewritten ones, in the repository only: no branch names them, so nothing pushes them; that is also so when the bundle passes and only the pull request text is refused.

## Pushing an accepted build

Intakt pushes an accepted build's branch itself: [`intakt:build:task`](#building-one-task) does it as its push step and opens the pull request in the step after it; the build lane calls it for each new task that takes a build slot.

The push signs every new commit with Intakt's own SSH key (the file `/app/var/data/keys/signing_key`, on the volume you mount at `/app/var/data`, which `ssh-keygen` from OpenSSH reads; a build never sees it; it must be an ed25519 key, any other type stops the push) and checks that every commit of the branch carries a signature of that key alone, so a commit signed by another key, or not signed, stops the push.

Before anything is pushed, main is merged into the branch in the repository's object store only; a real conflict pushes nothing. `intakt:build:task` records the push as failed with the number of conflicting files (never their names, which the Developer chose) and ends the run; it does not send the branch back to the Developer yet.

Unfinished work that a [usage limit](#a-build-at-a-limit) stopped is pushed also when it conflicts with main, so none of its commits is lost.

The push and the pull request go only against the remote's current default branch: when the remote names another default branch than the mirror's main (or none), nothing is pushed and the push fails with `the remote's default branch is not the main of the repository ...`. Run `intakt:mirror:update`, or the build again, which updates the mirror first.

With a local git forge, the branch checked out in its work tree counts as the default branch, so a person working on another branch there makes every push fail until they switch back.

Only one push of a branch runs at a time; a second one fails with `another push of this branch is running` and can be tried again later. When the lock store (where Intakt notes the running push) fails, `intakt:build:task` records the step that took the lock, the push or the pull request step, as failed with `the lock store failed:` and the store's message.

That can also happen after that step's work was done (the branch pushed, or the pull request written), when only freeing the lock failed (Intakt tries that twice); running the build again then finds the push and the pull request already there and does not push again. A lock that could not be freed ends by itself after 5 minutes.

When the push already failed for another reason, that reason is recorded instead. The push is never forced: a remote branch that is not where the build was checked is refused. Intakt reads the branch on the remote every time, also for a build whose push is already in the ledger.

When the branch has moved since (a later build was pushed, someone else moved the branch, or it is gone), that earlier build is refused, nothing is written to its pull request and no new ledger entry is made, so a late retry of an earlier build never replaces the title and text of the build that followed it. Before anything is pushed, Intakt asks GitHub for every open pull request of the branch, whatever branch it targets.

When any of them was opened by someone other than Intakt's own GitHub App (a person, the earlier loop or another App), when GitHub does not name its author, or when its author cannot be checked against the App, the push stops with an error, nothing is pushed and no ledger entry is made, so Intakt does not move the head of a pull request that someone else had open when it asked.

This is not a full guarantee, because GitHub cannot tie this question to the push: a pull request someone else opens of the branch after the question and before the push does have its head moved by the push; Intakt then asks again before it writes to GitHub, stops with an error and leaves that pull request's title and text alone.

An open pull request that GitHub lists without its branch name, or with an empty one, stops the push the same way. A project without a `github` entry in its watch section stops at this point too, and so does a branch with 100 or more open pull requests, because GitHub's answer then may not list them all.

A rate limit on that question stops the push the same way, and it can be tried again after the reset. Intakt then opens the pull request as the GitHub App with the Developer's title and text, or updates its own open one of that branch to main (asking GitHub the same question again just before), and refuses text that trips the secret scan.

Its own pull request of the branch to another branch is never retargeted: Intakt opens a new one to main instead, and stops with an error when GitHub lists its own pull request without the branch it targets.

A run with a pull request step (`intakt:build:task`) that corrects only the title or the text and keeps the commits updates the pull request too; `intakt:build:rework` has no pull request step and keeps the published title and text.

With `change_opened` the ledger keeps a digest of the text (never the text itself), and the pull request is neither looked up nor written again only when the commits and the text are the ones last recorded and no later write to GitHub was started.

Before Intakt writes to GitHub it notes that in the ledger (`change_intended`), so a title or text that reached GitHub while its own record failed is never taken for the one recorded before it: the next run's pull request step sends its text again. The phases are written to the ledger (`push_intended` before the push, `branch_pushed` after it, `change_intended` before the pull request is written, `change_opened` after it), so a crash neither pushes twice nor opens a second pull request.

When the remote refuses the push (for example a local git forge repository with a second work tree that has the task branch checked out), the ledger gets `push_refused` with the reason (`the remote refused the push of <branch> (git push exited with <n>)`, never git's own message, which may name the remote's address), no pull request is written, and the next push of the same build tries again.

A `git` call of the push may run for 10 minutes and an `ssh-keygen` call for one; a call that runs longer is stopped, and a call that is stopped, killed or cannot start ends the push with a reason that names the program and never the remote's address or the key's file (`The branch was not pushed: git push timed out after 600 seconds`).

Intakt does not try such a call again on its own: the next push reads the branch on the remote first and pushes only when the stopped push did not arrive. GitHub does not show these commits as "Verified": GitHub only trusts a signing key registered on a user account whose email is the commit's committer, and the commits keep the Developer as committer. Git itself verifies them against the public key of Intakt's signing key.

## Listing the protected paths a head touches

The files a change may only touch with an approval (a project's checks, its CI setup, its agents' instructions) are your list, kept in `config/intakt.yaml` (or the file `INTAKT_CONFIG` names), never in the project's repository, so a change can never edit the list that judges it. Give each project a `protected_paths` list and run `php bin/console cache:clear`:

```yaml
projects:
    alpha:
        protected_paths: [bin/check, config/gates/, .github, AGENTS.md]
```

An entry names a file or a folder from the repository's root, and protects that file, or everything in that folder, at any depth; a trailing `/` changes nothing. Letters must match exactly, also in case, so `bin/check` does not protect `bin/checker` or `BIN/check`. An entry that starts with `/`, has an empty, `.` or `..` part, or is not text stops Intakt from starting and names the entry. `.gitmodules` at the root and every submodule are always protected, also without an entry; a project without a list protects only those.

<a id="hard-floors"></a>**Hard floors.** To keep your approval through a rework, list the files that decide how changes are approved, and those that handle secrets and permissions, under `approval_floors`. Both lists are optional, take the same entries, and protect their files without a second entry in `protected_paths`:

```yaml
projects:
    alpha:
        approval_floors:
            approval_system: [config/gates/]
            permissions: [.github/workflows/]
```

A file counts only when a list names it or its folder. Any other key under `approval_floors` stops Intakt from starting. What your approval then carries to is under [Pull requests handed to Intakt](#pull-requests-handed-to-intakt).

`php bin/console intakt:protected:list <project> <head>` lists the protected paths the head (a full commit id) touches, read from the project's mirror (run `intakt:mirror:update` first), where main is the commit the branch the mirror's `HEAD` names points at when the check starts (a mirror update during the check does not change it). It reads the whole change from where the head left main to the head, and each commit the head has that main lacks, also those a merge brought in from another branch, so a protected file changed and changed back, or reverted or deleted by a merge made by hand, is still listed. What a merge of main brings in is main's own and is not listed: a file a commit leaves exactly as the current main has it is never listed for that commit, while a merge that sets a file back to an older main's version is. It prints `protected <path>` for each path, then `touches protected paths: yes` or `no`, and exits with 0. When it cannot read the change (no mirror, a mirror whose `HEAD` names no branch or a branch without a commit, a commit the mirror does not hold, an id that names an annotated tag, a shallow mirror, a missing object, a git call that cannot start or times out), it prints `unreadable` and the reason, and the head counts as touching protected paths. A head that is not a full commit id, such as a branch name, and a project name that breaks the rule above, are refused with exit 1. Holding a protected head for your approval is not built yet.

## The watchdog's rules for main

Intakt has the rules its watchdog will use to judge each new commit on main, and it can read main's commits and check their signatures. You can run the check by hand with `intakt:watchdog:check` (below), or with `intakt:watchdog:guard`, which also halts the project and gives you a card for each violation (see [Halting the project](#halting-the-project-and-clearing-your-card)); nothing runs either on its own yet. A merge Intakt recorded passes before any signature is looked at, and so do the commits that merge brought to main, also when main simply moved forward to the merged branch so that its commits sit on main one by one. A commit main already had before that merge is not covered by it. Any other commit passes only when it is signed with a key you registered, or with the key of another loop you give as a peer ([Running beside another loop](#running-beside-another-loop)). Owner keys are SSH public keys (one `<type> <base64>` line each, as in a `.pub` file; an Ed25519, RSA or ECDSA key, also one on a security key; a key that is cut short, of another type, an RSA key shorter than 1024 bits or with an extra leading zero byte in its exponent or modulus (`ssh-keygen` writes none) or, for ECDSA, not an uncompressed point on its curve is refused), and a signature counts only as an SSH signature that `ssh-keygen` verifies against those keys; a PGP signature, or a check that fails or times out, counts as a key you did not register. A commit without a signature, a commit signed with a key you did not register, and a rewrite of main's history (a force push) are violations. A recorded merge names its head and base as full commit ids; an abbreviated id or a branch name is refused. Main is read only from the repository itself: the top folder of a checkout, or the folder of a bare repository. A plain folder inside a checkout (not a checkout of its own, such as a linked work tree), a path that is a file, a shallow clone (one made with `--depth`, which lacks older commits) and a repository with a `.git/info/attributes` file are refused as unreadable, never judged clean or rewritten. The rules are in [Watchdog over main](../architecture/watchdog.md).

`php bin/console intakt:watchdog:check <repository> <last-seen-head> [--recorded-merge=<base>..<head> ...] [--owner-key=<key> ...] [--peer-key=<key> ...]` checks the commits on the repository's `main` branch after `<last-seen-head>` (a full commit id). `--recorded-merge` names one merge Intakt recorded, its base and head as full commit ids with two dots between them, base first; it is optional and you can give it more than once. `--owner-key` is one of your SSH public keys (`<type> <base64>`, in quotes because of the space); it is optional and you can give it more than once. Without it, every signed commit counts as signed with a key you did not register (unless it was signed with a peer key, below). The command prints `main is clean` and exits with 0, or prints `violation <commit> <reason>` for each violating commit, oldest first (`unsigned`, `unknown_key` or `history_rewritten`), and exits with 1. When main cannot be read it prints the reason and exits with 1, never `main is clean`. A last seen head, recorded merge, owner key or peer key that breaks the rules above, an option without its value and a missing argument are refused with exit 2; a refused key is named by its kind and position (such as `Peer key 2`), never printed, and a refused run is not logged with its command line. A commit id must have the full length of the repository's ids (40 characters, or 64 in a SHA-256 repository), so a SHA-256 id cut to 40 characters is refused too. Control characters in a reason (a line break, or a Unicode one such as a next line or a direction override) are printed escaped.

### Halting the project and clearing your card

`php bin/console intakt:watchdog:guard <project> <repository> <last-seen-head> [--recorded-merge=<base>..<head> ...] [--owner-key=<key> ...] [--peer-key=<key> ...]` checks main exactly like `intakt:watchdog:check`. Each violation then halts the project `<project>` (the name your card shows, such as `acme/shop`) with a card for you, kept in Intakt's ledger. The card names the commit and the reason (`unsigned`, `unknown_key` or `history_rewritten`).

While any card stands, Intakt merges nothing, in any project: a start does not name its project yet, so one card halts every project until it does. No other step asks about cards yet (only `intakt:budget:replay` does, see [Cooldowns, pauses and outage notices](#cooldowns-pauses-and-outage-notices)), so other work goes on.

The command prints each card of the project that still stands, also older ones, as `card <id> halts <project>: commit <commit> <reason>, raised <moment>`, and exits with 1. Without one it prints `<project> is not halted: no owner card stands` and exits with 0.

A violation that already has a card gets no second one, also after you cleared it, since you already checked that commit. A rewrite is told apart by what replaced main too: a second force push over the same commit, to another commit, gets a new card, and so does a new commit on the rewritten main while you still give the old last seen head.

When main moves while the command reads it, the command reads it again at the new head, so the card names what main holds now; when main moves during each of 3 reads, or main cannot be read, or the card cannot be recorded, the command prints the reason and exits with 1, never "not halted". An empty project name, a project name that is not valid UTF-8, and everything the check refuses, exit with 2, before anything is recorded.

A commit you signed yourself with a registered key, that is not a recorded head and that no merge Intakt recorded brought to main, is your own push: it is no violation and halts nothing, but `intakt:watchdog:guard` tells you about it once, before its other lines, as `notice <project>: commit <commit> owner_signed, pushed without the gate`. The notice is kept in the ledger by project and commit, so running the guard again, or from another clone of the same project, does not repeat it, also when two clones run it at the same time; another project with the same commit gets its own notice. A notice does not change the exit code. When the notice cannot be recorded, or the ledger cannot be read, the command prints the reason and exits with 1; the notices it printed before that are recorded, and the rest come on the next run. `intakt:watchdog:check` gives no notice.

#### Running beside another loop

When another loop also merges into the project's main, give its SSH public signing key to both commands with `--peer-key` (same format as `--owner-key`, optional, and you can give it more than once). A commit signed with a peer key, that is not a recorded head and that no merge Intakt recorded brought to main, is that loop's merge: no violation, no card and no notice, only a line `info: peer merge <commit> peer_signed`, oldest first, before the other lines (after any notices of the guard). It does not change the exit code. A peer key never counts as yours, nor yours as a peer key; a key you give as both counts as yours. Without `--peer-key` such a commit counts as signed with a key you did not register. Give only the key of a loop you run yourself: whatever it signs lands on main without a halt. The other loop needs matching settings of its own (Intakt's signing key as its peer, without a push notice), which Intakt does not set.

Only you can clear a card, after you have checked its commit. Run `php bin/console intakt:watchdog:clear <card-id>`: it asks for your owner token, the `MCP_OWNER_TOKEN` your owner MCP endpoint uses, without showing what you type. A terminal that cannot hide what you type is refused instead of asking visibly, and so is an input that ends before you answer. With the right token it prints `card <id> cleared`, then the cards of that project that still stand, or `<project> is not halted`. Any other answer, or an install with no owner token set up, is refused with `Only the owner clears a halt` and exit 1, and the card stands. A card that is not standing (cleared already, or an unknown id) is refused too, and so is a second clear of the same card that runs while the first is still writing, so a card is cleared once. The token is asked, never given on the command line, so it does not show in the process list or your shell history. Clearing adds a line to the ledger; the card's own line stays.

## Scanning a workflow file for CI risk

A pull request runs the workflow of its own branch on your runners, so a change to a GitHub Actions workflow can run before anyone reviewed it. `php bin/console intakt:forge:workflow-risk <file>` reads one workflow file and lists everything in it beyond a GitHub-hosted runner with a read-only token and no secrets, one line each: `line <n>: <kind>: <what it found>`, where the kind is:

- `runner`: each non-blank `runs-on` label of a job that is not one of GitHub's standard hosted labels (such as `ubuntu-latest`, `ubuntu-24.04`, `windows-latest` or `macos-15`), or a job that picks its runner by group;
- `permissions`: the token may write (a scope set to `write`, or `write-all`), or a job gets no `permissions` from itself or the workflow, so the repository's default applies, which may write;
- `secret`: the file reads a repository secret (`secrets.<NAME>` in any value, in any case, also inside a `|` or `>` block, or `secrets:` passed to another workflow); the job's own `secrets.GITHUB_TOKEN` is fine;
- `trigger`: an event other than `push`, `pull_request`, `workflow_dispatch`, `schedule` and `merge_group`, such as `pull_request_target`, `workflow_run` or `issue_comment`;
- `unreadable`: a form the scan does not read, such as an anchor or alias (`&name`, `*name`), a tag, a value over several lines that is not a `|` or `>` block, a block with an indentation number or a line indented less than its first line, a nested flow value (`[[...]]`, or `[...]` holding `${{ }}`), an escape in a double-quoted value, a key that appears twice, a tab in the indentation, a second document, text that is not UTF-8, a job that calls another workflow (`uses:`), a job without `runs-on`, or a workflow without `on` or `jobs`. A key the scan looks for by name (`on`, `jobs`, `permissions`, `runs-on`, `uses`, `secrets`) written in another case, such as `Permissions:` or `RUNS-ON:`, is `unreadable` on its line (each such spelling on its own line), with a detail that names the key and the spelling the scan expects: the scan does not guess whether GitHub reads it. A `runs-on` taken from an expression such as `${{ vars.CI_RUNS_ON }}` or `${{ matrix.os }}` is `unreadable` too, also as the `group` or `labels` of a runner picked by group: the scan never reads a variable's value, so it counts even while the variable is unset, because its value can change without a commit.

It then prints `risky: <count> findings` and exits with 1, or prints `no risk: hosted runners, a read-only token, no secrets` and exits with 0. A file it cannot open is refused with exit 2. This command reads only the file you name; `intakt:forge:ci-scan` (below) reads all the workflows of a change.

The files a workflow runs are part of the CI definition, so changing one is a CI change. A changed file counts when any workflow's text names its file name (or a longer trailing part of its path) as a whole word, in any case (accented letters too), whatever folder the workflow runs it from; so do everything under `.github/`, every Dockerfile, everything in the folder of a local action (`uses: ./tools/build`, folder in any case), and every file when a workflow cannot be read or is in a form the strict line reader does not read (such as an escaped key or value, which could spell a file name the text does not show). Files a workflow runs without naming them, such as Makefile targets or Composer scripts, are not found this way; your approval of the push decides those. `php bin/console intakt:forge:ci-paths <path>... --workflow=<file>` (repeat `--workflow` for each workflow) prints `ci <path>` for each changed path that counts, then `CI change: yes` or `no`, and exits with 0.

`php bin/console intakt:forge:ci-scan <repository> <head>` puts both together for a whole change. `<repository>` is a git directory: a project's bare mirror, where main is the branch its `HEAD` names (the remote's default branch), or the `.git` folder of a clone, where main is the branch checked out; `<head>` is a branch or commit in it. It reads the `.yml` and `.yaml` files directly in `.github/workflows/` of the head, of main and of the two merged (as git merges them, without a checkout), scans each, and prints each finding as `<head|main|merged> <file> line <n>: <kind>: <what it found>`. A workflow it cannot read counts as `unreadable` (at line 0): a symbolic link or submodule in that folder, a `.github` or `.github/workflows` that is a link, a submodule or a file instead of a folder, a failed git read, and the merged workflows when the head does not merge with main without a conflict. Then it prints `ci <path>` for each changed path that is part of the CI definition (every file where the head or the merge differs from main, so a file main changed after the head branched off counts too; with a conflict every such file counts), and `risky: yes|no`, `CI change: yes|no` and `push waits for the owner: yes|no`. A change waits for you when it is a CI change and any workflow on any side is risky; it then exits with 1, otherwise with 0. A repository whose `HEAD` names no branch, a head that names no commit, or a merge git cannot try (such as unrelated histories), is refused with exit 2. `intakt:forge:push-approval` (below) holds a push on this answer.

## Holding a risky CI change for your approval

A risky CI change stays local until you approve its push. `php bin/console intakt:forge:push-approval <repository> <head> --project=<project> --issue=<n>` takes the same `<repository>` and `<head>` as `intakt:forge:ci-scan`, resolves the head to one commit, scans it the same way and prints the findings and `ci <path>` lines. Then it prints one decision:

- `push: free (no risky CI change)`, exit 0: the change may be pushed without you, and GitHub is not asked.
- `push: approved by the owner for <sha>`, exit 0: the issue holds your comment `approve <sha>` for exactly this commit, posted after Intakt's request for it, and the change can still be shown in full.
- `push: held, the owner was asked on issue #<n> to approve <sha>`, exit 1: it posted one comment on the task's issue (`<n>`, in the GitHub repository of the project's `watch` section) that holds what the scan found, the complete diff from where the head left main to the head (every file; an image, a PNG, JPEG or GIF that is not executable, is named by its size at the base and at the head and by its two full blob ids on its `index` line instead of its bytes, which your approval of the full commit id pins), and the line to reply with.
- `push: held, still waiting for the owner's approve <sha> on issue #<n>`, exit 1: that comment is already there, so nothing is posted again.
- `push: held, the owner sent <sha> back on issue #<n>`, exit 1: your newest answer there is a comment `changes <full commit id>`, with a note after it if you like. You are not asked about that commit again; an `approve` you write later still counts.
- `push: held, the change cannot be shown in full and goes back to be split: <reason>`, exit 1: nothing is posted when the comment would be longer than 65536 characters (GitHub's limit), when the diff is not UTF-8 text or holds a NUL byte even with its images named (for example a text file with a byte that is not UTF-8, or any other binary file, such as a script with a NUL byte, which you would otherwise approve unseen), or when the secret scan finds a credential in it. A change is never shown to you as a file list or cut.
- `push: held, nothing was decided: <reason>`, exit 2: the head names no commit, the repository's `HEAD` names no branch, the head and main do not have exactly one merge base, GitHub could not be read or written, or another run is deciding about the same issue: run it again.

When you answered an earlier commit on the same issue, the request for a revised one also lists the [hard floor](#hard-floors) files of the change that are the same, content and mode, as in the commit of your last answer. The list only saves you reading: the diff below it is still complete, and the new commit still needs your approval.

A file that changed, was deleted or was renamed since is not listed. Neither is one whose name could be mistaken for another, such as a name with an accented letter or a space at its end.

Only your own account counts. Set your GitHub login in `GITHUB_OWNER_LOGIN`; while it is empty, no approval counts and a risky change stays held. Your approval is a comment whose whole text is `approve ` followed by the full commit id (40 characters, or 64 in a SHA-256 repository); a short id does not count, since a Developer can make a commit whose short id matches. An approval posted before Intakt's request for that commit does not count either, since you approve the diff the request shows: reply after the request. When someone edits Intakt's request, it no longer counts: Intakt posts the request again, and only an approval after the new one counts. A comment by another account or an App (also an App that posts in your name with your permission), a comment with other text around the line, and a comment that was edited (an admin or an App can edit your comment) do not count. Each new commit needs a new approval. Approving the push does not approve the merge: you are asked again before the change merges. Without the settings of [Intakt's GitHub App](#intakts-github-app), a held change stops with the settings error and exit 1.

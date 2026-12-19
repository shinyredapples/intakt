# The engine room: the words behind the loop

The dashboard and the logs use a handful of words for the loop's machinery: lanes, slots, time limits, ticks, queues, locks, cycles, generations, budgets, draining. This page explains each one in plain words, with a picture where it helps. For the step-by-step story see [the journey of a task](the-journey-of-a-task.md); for the full rules, the [design](../design/README.md). Intakt is still being built, so this describes the decided design.

## Lanes and slots: the workbenches

Think of a workshop with workbenches. Each bench does one job at a time.

- A **build slot** is a bench where a Developer works on one task. A project can have one or more.
- The **review lane** is where finished work is reviewed, then handed to the landing step. Each review takes a **review slot** (as many as build slots unless set otherwise); when all are busy, work waits until a review ends.
- The **landing step** merges approved work into main, one piece at a time per project, whichever worker approved it. Each project has one **landing slot**: the oldest piece that is ready takes it, the others wait in line, and reviews and CI go on meanwhile. Today the step only notes the hand-off and frees the slot; the real merge is being built.

The benches work **independently**: while one task is being reviewed, the next one is already being built. They hand work to each other, like an assembly line.

```mermaid
flowchart LR
  q[(Queue)] --> s1[Build slot 1]
  q --> s2[Build slot 2]
  s1 -- finished work --> rq[(Waiting for review)]
  s2 -- finished work --> rq
  rq --> r1[Review worker 1]
  rq --> r2[Review worker 2]
  r1 -- approved --> land[Landing step: one at a time per project]
  r2 -- approved --> land
  land --> main[(Main)]
  r1 -- changes needed --> q
  r2 -- changes needed --> q
```

How many build slots run at the same time depends on the budget (below): when the week's allowance is tight, only one does.

Developers on one machine share its processors. What keeps them apart today is each build job's own limit: 2 processors and 4 GiB of memory, from which the Developer's check sizes itself (one gate at a time, the tests gate included). Intakt also works out a ceiling for the checks a Developer runs at a time when more slots share the machine: the machine's processors divided by the number of slots, rounded down to a whole number (11 processors and 3 slots give 3), at least 2 and at most 8. A build job passes this number on to its Developer's check only when there is more than one slot and the number is lower than what the check would pick by itself from the job's limits; it never raises that pick, because the job's memory would not hold more. With today's job limits the ceiling (2 or more) is never lower than the check's own pick (1), so the number of slots does not change a build job's check yet. For now you set the number of slots yourself (`intakt.build.slots`, 1 by default; see the [user guide](../reference/user-manual.md#running-a-build)). Each Developer also has a time limit for one command, next to the time limit of its whole session ([below](#time-limits-one-command-and-the-whole-session)).

To try slots yourself, run `bin/console intakt:lanes:fill <project>` (one message per slot and project with a share), then a worker with `bin/console messenger:consume async`: urgent tasks first, else the project furthest behind its weekly share, never two slots per branch. It builds fresh tasks; rework is planned.

A pause or drain stops new slot assignments, urgent ones too; an occupied slot stays taken after its build.

When a task cannot start for a reason of its own, `bin/console intakt:lanes:release <project> <task> <reason>` gives its slot to the next task: the task is parked, and the reason stays with it.

To hand a pull request whose head is ready to the landing step yourself, run `bin/console intakt:lanes:land <project> <pull request> <head>`; `bin/console intakt:merge:queue <project>` shows who holds the landing slot and who waits. A holder gives the slot back when it lands, when a newer push replaces it, after 20 minutes, or when its worker died; `bin/console intakt:merge:release <project> <pull request> <reason>` does it by hand.

Another worker takes a killed worker's job, rereads the database and finishes it, when the container starts, else after 90 minutes; a reviewer redoes its interrupted review. A built task keeps its slot: freeing it after the build is not built yet.

## Time limits: one command and the whole session

A Developer works under two clocks:

- **One command** (a check, for example) gets up to 25 minutes (`intakt.build.tool_time_limit_seconds`, 1500 seconds by default), set by Intakt when it starts the Developer. That way a check as slow as the slowest measured on a busy machine (7 to 9 minutes) still finishes inside the command that started it, instead of going to the background while the Developer waits. A command that runs longer than the limit may keep running in the background after the call returns, but the session goes on. Every command gets its own 25 minutes.
- **The whole session** gets 50 minutes. Then a watchdog stops the Developer, whatever command is running; what it committed until then is kept. The limit for one command is always shorter than this, because a command can never outlive its session.

```mermaid
gantt
  title One build session
  dateFormat HH:mm
  axisFormat %M min
  section The session
  The whole session, 50 minutes, then the watchdog stops it : 00:00, 50m
  section Its commands
  One command, at most 25 minutes : 00:05, 25m
  The next command, its own 25 minutes, cut at the session's end : 00:32, 18m
```

## Queues: who is next

There are two queues: tasks **waiting to be built** and finished work **waiting to be reviewed**. They are sorted differently. *(Planned:)* Intakt does not yet take tasks from the queue on its own. Today two commands run the intake rules: `php bin/console intakt:queue:show <project>` prints the order they compute (see [the journey of a task](the-journey-of-a-task.md)), and `intakt:umbrellas:close <project>` closes a split task once all its parts are closed. That order still puts priority before the milestone. The designed build queue goes milestone by milestone: `urgent` tasks come first, then the tasks of the milestone due soonest (tasks with no milestone, or a milestone without a due date, come last, unless an earlier milestone waits on them: then they are built with the earliest milestone that needs them), and only within one milestone does priority decide (`high`, then `normal`, then `low`; a task with no priority counts as `normal`), then the oldest task. Milestones due on the same day, or with no due date, count as one stage: priority decides between their tasks. So a later milestone only gets build time when every ready task of the earlier one is taken or blocked. One exception in the build queue: a task whose pull request is already open (it needs a fix or an update) goes before any task not started yet, even an `urgent` one, so open work lands before new work begins (the order `intakt:queue:show` prints already does this); an approved one goes first of all. *(Planned:)* A task or open pull request that has waited counts one priority step higher every few days (5 by default, per project), never up to `urgent` and never into another milestone; [the journey of a task](the-journey-of-a-task.md) explains it. A task held back because its files are in use never lets a later milestone go ahead (see [the journey of a task](the-journey-of-a-task.md)). Today the review queue goes priority first (`urgent`, `high`, `normal`, `low`), then age. *(Planned:)* Pull requests waiting for review move up the same way, one priority step every few days, never up to `urgent`. One exception in the review queue: a change that is approved, has green checks and needs nothing else is merged before any new review starts, whatever its priority, because waiting only creates more work.

Planned: within one priority and milestone, a task that more other tasks wait on, counted down the whole chain, goes before an older one; among finished changes waiting for review, the same holds within one priority (the review queue does not look at milestones). For builds it never moves a task ahead of a higher priority or an earlier milestone; for reviews it never moves one ahead of a higher priority. A follow-up made from a reviewer's nice-to-have note joins the next milestone instead of its original's, unless it fixes something that blocked the original or no later milestone is open. That is the default: you can put it on the list of settings the Maintainer may try out within limits you set ([a weekly look at speed and quality](how-intakt-works.md#a-weekly-look-at-speed-and-quality-planned)).

**The review cap** (partly built: the build lane leaves a slot free while it is full; new work joins the review line, not yet the cap) stops Developers running too far ahead: when a few pieces of finished work with passing checks wait for a reviewer (2 by default), Developers pause. Waiting work goes stale, so more building creates waste.

An `urgent` task still starts while it is full, one at a time. Closed work stops counting toward the cap.

Only work waiting for a reviewer, or being read by one, counts (work being read is not counted yet). Work waiting for its checks, with failed checks, waiting to be merged, waiting for *you* or on hold doesn't count, because no reviewer can move it.

**The in-flight limit** is a second bound, set per project. It counts the project's open pull requests, whatever they wait for, a person's too, but not drafts, which is how you park one. When that count reaches the limit, no new task of the project starts. A rework or an update from main still starts, because it finishes work already counted.

By default the limit is the number of build slots, and 0 turns it off. The project page shows the open pull requests against it. It keeps the pile of unmerged work small: every piece may clash with the others when merged and needs its checks run.

Model time expiring unused lifts the limit while above one typical build per new task started past it and still running, plus one. Until #4539 measures it, the limit holds.

## Ticks, events and deadlines: what makes things move

Some loops run on a **tick**: a clock that wakes every lane every few minutes ("anything to do?"). Intakt mostly doesn't need one. It reacts to **events** the moment they happen:

| Event | What follows |
|---|---|
| a Developer finishes | its work is checked and pushed |
| GitHub reports CI is green | the review starts once admitted |
| a reviewer finishes | the verdicts are judged; merge or back to the Developer |
| you approve something | it moves on |

Everything that waits has a **deadline** that wakes it, for example "check again in 2 minutes whether CI started". A slow **heartbeat** runs as a safety net, in case GitHub forgets to send an event. When nothing needs doing, nothing runs.

*(Planned:)* GitHub does not tell Intakt when CI finishes or you approve something unless webhooks are set up, so Intakt has to look. While a bench waits for GitHub (CI, an approval, a new version of a bot's pull request), it will look again within seconds: after 30 seconds, then 1, 2 and 4 minutes, then at its usual pace. When its usual pace is already quicker than the next early look, the usual look takes over sooner. A look that finds GitHub still busy moves on to the next, longer wait, counted from that look, and the bench's usual look leaves alone whatever is not due yet, so the two never add up. A look that falls between two usual looks happens at its own time, not at the next usual look. If the bench is busy with something else when a look is due, the look happens as soon as the bench is free. Anything the bench actually does starts the count again, but never pushes a look later: a look that is already due still happens as soon as the bench is free. Each bench has at most one such early look waiting, and it never runs at the same time as the bench's usual look. When the hour's GitHub allowance runs low, the early looks stop until it refills. You can turn them off in your settings; they are on unless you do. The dashboard says when a bench looks next and what for, for example "next check in 60s, waiting for CI".

## CI: the second opinion

**CI** (continuous integration) is the project's full check run again on the pushed version, on a machine the Developer does not control. For Intakt's own repository it runs on every pull request from the same repository and on every push to main, except a push whose commit already passed as a pull request into main with exactly the same files. Such a push still shows a green run in which only the `main` job ran. Today that is GitHub running the project's checks on its own machines.

Before pushing, Intakt runs the project's check itself (`bin/check --fast` for a PHP project, the quick version). CI repeats that check in full after the push (with the exception above) and can add jobs of its own. For Intakt's own repository it also runs:
- the journeys, which walk through a first install and the live review page;
- the database tests on MySQL, MariaDB and PostgreSQL (the check before the push uses SQLite only), when a pull request touches the database layer, its migrations, the dependencies, the persistence tests or their setup, or the CI files;
- building the app image, with a smoke test and a check that it starts on an empty volume, unless a pull request changes only files under `docs/`, `tests/` or `upstream/`;
- an upgrade check, when a pull request touches migrations, mapped database classes, the `Dockerfile`, the `docker/` folder or the locked dependencies: the image starts on a copy of the data of the version the change starts from, and then that older version starts again on its untouched original data.

On main, the database tests, the image build and the upgrade check run on every push, except one that already passed CI as a pull request with the same files.

The database tests and the slow gate tests that a pull request's own filters left out then run on the next full run on main: the nightly one, one started by hand, or a direct push or release before it. When the nightly run fails, it opens or updates the issue "Nightly CI failed on main".

The upgrade check of that later run starts from the version just before it, so once main has moved on, the upgrade across the skipped change is not checked on main. So the reviewers wait for CI.

Review admission picks [blockers](the-journey-of-a-task.md#when-things-go-wrong) first, then finished CI, then CI pending 30 minutes (runner wait included); red CI after a pending start withdraws approvals. A chosen head stays queued until its review start is saved.

*(Planned; this is the decided design:)* CI is the project's full check, tests included, run on the pushed version after every push: by default a fresh container that Intakt starts itself, or the forge's CI (GitHub's machines) where the project sets it, or both. That run is the Developer's check. It is a second, independent opinion, and reviewers start once the lane admits the head. While it runs, the build slot is free for the next task.

For Intakt's own repository it is GitHub's CI, and the checks before the push are only the quick ones that do not run the change's code. Another project runs before the push whatever pre-push command it configures, and its whole check when it configures none.

Intakt's own checks run on GitHub's machines by default.

Whoever maintains a copy of the Intakt repository can move them to a machine of their own by setting the repository variable `CI_RUNS_ON`, but only to a machine that is wiped back to a clean state before every job and cannot reach their home or office network: a change under review runs its own code there, and a machine that keeps anything between jobs would let it leave something behind for the next one.

The machine also needs Docker and a few system settings, and a paid runner service that hands out a fresh machine for every job needs two: the [setup page](../reference/self-hosted-ci.md) lists them. A few jobs always stay on GitHub's machines. One checks that a nightly or hand-started run is on main.

Some need GitHub's own command-line tool: they report a failed nightly CI run, file tasks for failing daily checks, label a pull request by its title and point `latest` at the newest release. The one that builds the highlights page downloads from Docker Hub without logging in.

`CI_RUNS_ON` also leaves alone the job that builds and starts the demo on an ARM machine after every merge: it stays on GitHub's ARM machine unless the separate variable `CI_ARM_RUNS_ON` names another one.

If CI never starts (GitHub occasionally misses an update), Intakt notices after a few minutes, nudges GitHub once, and alerts the Maintainer if that didn't help. *(Planned:)* first it looks at the pull request once: if the change clashes with the newest main, it goes back to a Developer to join the two (or to the Maintainer when the task has no build tries left), except a clash only in the project's shared lists (such as the lock file), which Intakt tries to join itself and checks before it sends the result. If it cannot join them safely, or the joined result fails its checks, nothing is sent and the change takes the same way back to a Developer (or to the Maintainer). A dependency bot's change that clashes is never joined or sent to a Developer: it waits for the bot's next version. A wait for CI never blocks a bench: the work is parked and the bench takes the next job.

## Locks: one at a time

A **lock** is a "one at a time" sign on something that must not be used by two jobs at once:
- the landing step, so two approved changes never merge into main at the same moment, even while several reviews run side by side;
- an AI account, so too many calls don't hit the same company at once (a *semaphore*: a lock that lets a set number through);
- the moment of an update, so no job starts while Intakt is being replaced.

Locks are short-lived: a job that waits for something outside (CI, you) gives its lock back and comes back later.

## Reviewers, substitutes and catch-ups

- The **Code reviewers** are the set of reviewers for a change: a fixed core of reviewers plus specialists the change calls for ([which reviewers](how-intakt-works.md#which-reviewers-look-at-a-change)).
- When a reviewer's account is over its limit, the same company's next account takes over, if you added one. That is just a move to another account: the same reviewer, no catch-up owed.
- A **fallback** is the same model at another router provider you listed. It answers while the first one is paused, and owes nothing.
- A **substitute** steps in only when no account of that company can serve the reviewer's model right now: each is over its own limit, or the router provider the model names is paused on it. A substitute you named, a model from another company or another model at the same one, then reviews in its place. The first one that can answer takes over; when none can, the review ends blocked.

  Without a named substitute the reviewer waits instead.

  A review never changes company halfway: if a limit or a temporary error cuts it off before the reviewer starts answering, it starts again from the beginning, on its own company if that has room again, else on the substitute. If it is cut off while the answer is being written, the review ends blocked, because a half-written answer cannot be picked up again.

  If the answer breaks off on its own, the same reviewer is asked once more from the beginning, without streaming the answer; if that is cut too, the review ends blocked. A reviewer whose AI company cannot be reached is also asked once more, then fails.

  A reviewer that asks for changes, or says it is blocked, without naming a single problem gets one more chance, and fails if it names none again.
- A **stand-in** is something else: a cheaper reviewer on an in-between version while a company's allowance is tight. The usual reviewer still reviews the final version, so a stand-in never has the last word.
- A **catch-up review** is the missing reviewer's review, done later once its company is available again. Today Intakt only notes that a catch-up is owed, each time a substitute reviews. Planned: Intakt runs it by itself and checks the change as it was merged. It will never block a merge; if it finds a real problem, that becomes a new task, which waits for you to label it before the Developers pick it up; smaller suggestions go to the [follow-up inbox](the-journey-of-a-task.md#7-afterwards) like any review's.

## Router providers and their pause

Some AI companies are routers: Hugging Face, for example, passes each call on to another company that runs the model. You can name that company, the **router provider**, after a colon in the model's name, such as `moonshotai/Kimi-K3.1-Pro:deepinfra`, and every call for that model goes to it.

A routing policy there (`:fastest`, `:cheapest`) names none: the router picks the company for each call, so a rate limit pauses only the account.

When a router provider you named says "too many calls" (a rate limit), Intakt pauses it on that account for as long as the answer asked, or one minute when it gave no time, at most a day and at least a second (also for a zero or past time).

Meanwhile, no worker on this computer calls it from that account.

The account does not pause: its other router providers and models that name none can be called at once. It pauses instead only when Intakt cannot save the pause.

What happens to the call then:
- When another account of the same company is free, the call goes there at once, as long as no part of the answer has arrived yet.
- When a fallback you listed is free, it answers at once.
- When neither is free and you named other substitutes, the first substitute that can answer reviews in its place. When none can answer, the review ends blocked, with the reason on it.
- Without a named substitute, the reviewer waits until an account can take the call again, never before the pause on it ends.

## Cycles and generations: second chances

A **cycle** is one round of *build, check, review*. When the reviewers leave something that must be fixed, the task goes around again.

```mermaid
flowchart LR
  c1[Cycle 1] -- changes --> c2[Cycle 2] -- changes --> c3[Cycle 3]
  c3 -- still not approved --> g2[Generation 2:<br/>a stronger model,<br/>fresh cycles]
  g2 -- still not approved --> m[The Maintainer decides]
  sb([Third send-back,<br/>counted across cycles]) -. planned .-> s[Split into smaller tasks, once]
  s -. "no way to split,<br/>first hand-over" .-> r[Rewrite the task, or one more try<br/>with a stronger model]
  s -. "no way to split,<br/>second hand-over" .-> o[It comes to you]
```

A slot taking a task without an open pull request starts its build and stays taken afterwards ([what works today](../reference/user-manual.md)); still planned: the task moves on to generation 2 after its last cycle. The dotted arrows came later: at the third send-back, in any cycle, the task is split once instead (bullet below).

- A task gets a **limited number of cycles** (four by default), then the next admission hands the head over. Reviews asking for changes count, and every third failed-check return in a row.
- A **generation** is a set of cycles with one kind of Developer. Generation 1 uses the normal model; if it runs out of cycles, **generation 2** starts with a stronger model.
- If that doesn't work either, the **Maintainer** decides: split the task, rewrite it (only the first time the task reaches it), or ask you.
- *(Planned:)* the third time a task is sent back (by reviewers asking for changes, or by failing checks; within one cycle the first two failing-check returns in a row do not count, the third counts as one, and bringing in the newest project is never a send-back), it gets no further rebuild: the Maintainer splits it into smaller tasks, once. If its open problems give no way to split it, the Maintainer rewrites what the task must do or gives it one more try with a stronger model, but only when this is the first time the task reaches the Maintainer; the second time, it comes to you, as the next bullet says. A task that was already split this way is never split by this rule again.
- *(Planned:)* the **second time a task reaches the Maintainer**, whatever brought it there either time (reviews that ran out, the newest project, a broken environment, a change grown too big, a failure, running out of memory), the Maintainer only splits it: no rewrite and no other try with a stronger model. If it cannot be split, it comes to you.

A cycle that changes nothing (the Developer couldn't fix the problem because it needs something outside the task) doesn't loop: the task goes **on hold** instead, unless what it needs is the newest project: then it is rebuilt once with it, or goes straight to the Maintainer if it has no try left or the rebuild leaves it stuck ([holds](how-intakt-works.md#when-something-gets-stuck)).

## Budgets, windows and pace

AI subscriptions come with allowances that refill over time, usually a **five-hour window** and a **weekly window**. Intakt reads how much of each is used, as the AI company measures it.

Before another job starts on an account, Intakt checks: no window at its ceiling (90% by default), a lower five-hour ceiling when your accounts together are ahead of the weekly pace, and a second job only on a fresh reading with room to spare.

The pace compares each account's use with how much of its week has passed, over readings from the 30 minutes before the decision. One behind offsets one ahead only by its gap. If no account has one, the decided account is paced alone on its last weekly reading until that week resets.

A held account starts at the exact second Intakt names; old readings still count, and a start may precede the refill.

The same decision knows an account's **cooldown** (once the AI company says its limit is reached, that account waits for the named reset; others carry on) and holds that stop every account: a budget back-off or a pause still lets approved work merge, a failure back-off or a drain stops merges too.

Intakt starts a 15-minute failure back-off itself only for a problem no single pull request causes, such as GitHub refusing its credentials or a full disk ([all causes](why-isnt-anything-happening.md#common-reasons)). One pull request that keeps failing only waits itself.

When an account sends no reading for three hours, Intakt warns you once in its log. `intakt:budget:replay` shows these decisions over a made-up day without changing anything ([user guide](../reference/user-manual.md#cooldowns-pauses-and-outage-notices)).

`intakt:pause` holds builds and reviews, `intakt:drain` new builds (running builds finish, reviews continue; merge holds planned); `intakt:resume` and `intakt:undrain` end each early, but drain and undrain are refused while a deploy holds its lock. Reading windows, asking that decision before each job, dashboard hold controls, and the pace's slots and models below are planned.

Three rules, the first two planned. An extra Developer starts only while your accounts would still have more than one build's worth of the week left when they refill, and no reviewing AI company is about to use up its week.

While such room is left, a task's first attempt gets a stronger model unless its label names a tier, save a few random tasks kept on a cheaper model to measure the gain; when room is short the extra Developer gives way first. A window is known by its length and reset, never by its name.

```mermaid
flowchart LR
  read[Measured use<br/>vs. time passed] --> pace{Pace}
  pace -- "behind: room would go unused" --> left{"More than one build's worth<br/>left over at the refill?"}
  left -- no --> same
  left -- yes --> strong["Stronger first attempts<br/>(planned)"]
  strong --> extra{"Room for an extra slot too,<br/>and the reviewers' companies<br/>keep enough of their week?"}
  extra -- yes --> up["One more slot<br/>(planned)"]
  extra -- no --> same[The usual slots]
  pace -- "on track" --> keep[As planned]
  pace -- "ahead: spending fast" --> down[One slot,<br/>a cheaper model]
  read --> ceiling{Window nearly full?}
  ceiling -- yes --> wait[Use another account with room,<br/>or wait until it refills]
```

- **Shares:** with several projects, each gets a share of the week, for example 70% and 30%. A project with nothing to do lends its share to the others. A share of 0 keeps the project out of build slots (planned: a full pause, with no reviews either, open pull requests included).
- **Ceilings:** near the top of a window, no new job starts on that account. Another account with room takes the work first (a build may move to any company's account; a review stays with its own company), and jobs wait for a refill only when no account has room. A running job is never stopped just because the window is nearly full or its estimate was too low.

  Past its allowance it stops after a set time without progress (no new content or running command), or at once when repeating itself (one command, one error, or two actions in turn). A ceiling (at most 55 minutes) or the task's total stops it too. It keeps its commits.

  On an account that bills overage, a missing usage reading or a call running past the ceiling stops work instead of being let through, and your spending cap applies if you set one ([costs](accounts-and-costs.md)).
- **Back-off:** after a failure (an AI company error, a broken environment), a bench waits a little before trying again (a minute for a quick internal hiccup, longer for real failures) instead of hammering. Four failures in a row stop it and call the Maintainer. When one pull request fails (its checks cannot be read, or its review cannot start), only that pull request waits, a minute and then twice as long each time but never more than half an hour, while the others go on; four failures in a row send it to the Maintainer (planned), and it is still tried at those waits, so it moves on by itself once the problem is gone. A pull request held back because the disk is low is not failing: it waits a minute and counts toward none of those four. The Reviews page shows a card with the reason. A failing reviewer is set aside alone in the same way, so one broken item never stops the rest.

## Draining and updates

Intakt updates itself without stopping your work (planned; this is the decided design). A normal update has no draining at all: no slot waits for its job to finish, and new work stops only for the one short restart of Intakt's control process. **Draining** (a part of Intakt starts no new jobs and lets the running ones finish) happens only when a new version says it needs it.

```mermaid
flowchart LR
  a[New version ready] -- normal update --> b[Installed beside the old one<br/>the old one keeps working]
  a -- drains for a contract<br/>or isolation change --> n[Every slot drains,<br/>a build still running<br/>at the deadline is saved]
  n --> o[Intakt's control process<br/>restarts, hands out<br/>nothing else yet]
  o --> p{First checks and<br/>its own check fine?}
  p -- no --> h
  p -- yes --> r[One Developer slot tries<br/>the new version, the<br/>others stay drained]
  r --> s{A build fine there,<br/>or quiet for a while?}
  s -- "one failed build:<br/>another try" --> r
  s -- "same error on 2 tasks,<br/>or the deadline" --> h
  s -- yes --> q[The other slots resume,<br/>saved builds continue]
  q --> l
  b --> c{Its own check passes?<br/>a failure the old one<br/>has too doesn't count}
  c -- no --> g[Drop the new version,<br/>alert you]
  c -- yes --> d[One Developer slot<br/>switches at once,<br/>its next job is new]
  d --> e{First build fine,<br/>or quiet for a while?}
  e -- no --> h[Roll back,<br/>alert you]
  e -- yes --> f[The other slots<br/>switch at once]
  f --> j[Intakt's control process<br/>restarts once, in seconds,<br/>running jobs keep going]
  j -- its first checks fail --> h
  j --> l{Live and on trial:<br/>its check and the first<br/>job of each kind fine?}
  l -- no --> h
  l -- yes --> m[Done, the old version<br/>goes once none of<br/>its jobs is running]
```

- **Beside the old one:** the new version is checked while the old one keeps building and reviewing. Intakt compares the two checks test by test: if a test fails the same way on the old version too (the same test, stopping at the same line with the same failure message), that is a problem of your project, not of the update, so you hear about it and the update goes on. A test that fails only on the new version, or fails there at a different line or with a different message, stops the update.
- **A job keeps its version:** in a normal update, a job always finishes on the version it started on; the update never stops or restarts it. Only three things stop a running job: a failed update (it stops the jobs on the failed version, see below), a security release, and the deadline of a drain that a version declared (see "Draining only when a version says so"). So a slot switches at once, without waiting: the job it is running carries on, and its next job takes the new version. The dashboard shows which running jobs are still on an older version until none are left.
- **One slot first:** one Developer slot tries the new version. The others switch together once a build on it ended without trouble from Intakt itself, or after a set time with no failure. One failed build there only leads to another try, because it may be that task's own problem. Only failures of 2 tasks with the same error within an hour, when no build on the old version showed that error in that hour, or reaching the deadline before the others could follow, take Intakt back to the old version, and it tells you. Once the others are set to follow, the deadline no longer applies.
- **The old one stays in charge:** the old version alone hands out work and keeps the records until the one short restart; from then on the new version does, while it is still on trial, so nothing is ever picked up twice. The restart takes seconds (an old one that hangs is stopped after a short deadline, so new work never waits on it; a new one that does not take over in time, or takes over but whose first checks fail by their deadline, gives way to the old version again). Jobs and reviews keep running through it, and the new version picks up their results, each exactly once.
- **Live, then on trial:** the new version is *live* once it holds the one right to write the records (the owner generation) and its start checks passed (the code host and the AI companies answer). From then on it hands out all new work (a version that drained for a contract or isolation change first hands out only its own check and one slot's builds, until that slot has proved itself). It stays on trial until its own check after the update and the first job of each kind it started look right; only then is the old version removed, once none of its jobs is still running.
- **Results across versions:** each job records the version of Intakt's control process that started it and the version of the "contract" it uses to talk to Intakt (what it reads and what it hands back). Before the restart, the old control process also starts jobs on the new version (its check and the switched slots' builds); those record the old version, because that is what started them. The new version accepts a job's result only when both hold: the job was started by its own version or the one it was updated from, and the job's contract is its own or the one before it. A job started two or more updates back, on an older contract, or with a version Intakt cannot read, has its work done again on the new version, with the reason in the record.
- **Draining only when a version says so:** a version that changes how jobs talk to Intakt by more than one step, or how jobs are kept apart, says so. Its jobs cannot run under the old version, so every slot drains first: it starts nothing new while its job finishes, up to a deadline. A build still running then is saved (its commits kept); a review or check still running is stopped and run again later.
- **A drain version checks itself after the restart:** once no job of the old version runs, Intakt restarts, and the new version, handing out nothing else, runs its own check and then tries one slot while the other slots and reviews stay drained; they resume once a build on that slot ended without trouble from Intakt itself, or after a set time with no failure, and the saved builds continue. One failed build on that slot only leads to another try, as in "One slot first". If the restart's first checks or its own check fail, or that slot fails as "One slot first" says (2 tasks with the same error within an hour, or its deadline), Intakt goes back to the old version and the saved builds continue there from their commits.
- **Stored data the old version cannot read:** a version that changes stored data so the old version could not read it pauses all work, as one short drain of everything.
- **Update windows:** updates that are not urgent wait for the times of day you set in the settings, at most a few a day; at the next window Intakt installs the newest version published by then. An urgent release (a security fix, or a fix for something that stops work) and a version you pick yourself install right away.
- **If anything fails,** Intakt goes back to the old version, which stays installed until the update has proved itself, and tells you at once. Normally both versions can read the stored data, so going back loses nothing recorded since. Jobs on the old version are left alone; jobs on the failed version are stopped and done again. One case cannot go back: when an update that changes stored data fails after work has resumed, the old version can no longer read the data, so Intakt pauses all work, tells you, and a newer version fixes it.

While a slot drains, the dashboard says "draining" on that slot; it usually takes minutes. Work that is only waiting (for CI, for you, on hold) doesn't hold a drain up.

## Holds, hand-overs and caps

| Word | Meaning |
|---|---|
| **Hold** | a pause with a reason, which lifts by itself when the reason is gone |
| **Hand-over** | the task goes to the Maintainer, which decides what happens next; the second time, it splits the task or, when it cannot, passes it to you (planned) |
| **Owner cap** | at most a few things wait for you at once, so you're never flooded; more work of that kind waits its turn |
| **Review cap** (partly built) | at most a few pieces of finished work wait for a reviewer (or are being reviewed) before the Developers pause; work waiting for checks, sent back, merged or closed doesn't count |
| **In-flight limit** | at most this many open pull requests per project, whatever they wait for, before new tasks of the project wait; the number of build slots by default, 0 for no limit |
| **Parked** | a job that is waiting for something outside (CI, you) and has given its bench back |

# Journey: how Intakt is taking over its own kitchen

Intakt is a crew of AI agents for your code: its Code reviewers read a change, its Judge makes one list of what to fix,
and plain code decides the verdict. An older crew, the build loop that developed Intakt, still cooks here: it builds and
merges Intakt's own code. This page tells how Intakt takes over that kitchen station by station. Today it does the
tasting, and it is learning the stove.

<!-- journey:begin this-week -->

**Where we are this week** (from Monday 2026-12-07 to 2026-12-13): pull requests merged: 166 counted (in the whole week before: 114 counted); issues opened: 295 counted; issues closed, done or dropped: 195 counted; issues open now: 299 counted. The first milestone by due date with an open issue is M7 Builder half: 754 counted done, 151 counted open.

Counted: from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC).
<!-- journey:end this-week -->

## The story so far

### An empty kitchen

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-asleep-dark-288.webp"><img src="pages/assets/octopus-asleep-light-288.webp" alt="Intakt's octopus, still asleep, its baton on the floor" width="200"></picture>

On October 24, 2026, Intakt was a name and an empty first commit. Two days later it had a design. A day after that the
design had become 31 plan tasks ([#5](https://github.com/shinyredapples/intakt/issues/5) to
[#35](https://github.com/shinyredapples/intakt/issues/35)), each saying how to tell when it is done.

Writing such a menu is work for a Tech lead, a seat [on the team](https://shinyredapples.github.io/intakt/team.html) that was
still empty. AI sessions did it instead, and on October 27 the older loop started to cook its own replacement. The
ingredients were PHP 8.5, Symfony and Symfony AI; what became of them is on
[Highlights](https://shinyredapples.github.io/intakt/highlights/).

### One missing program stops the line

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-waiting-dark-288.webp"><img src="pages/assets/octopus-waiting-light-288.webp" alt="The octopus waiting, its eyes on the lowered baton" width="200"></picture>

On November 2 one pull request held up everything behind it for hours. The CI image lacked a program, FrankenPHP, so
CI could not turn green. Adding a package also needed the owner's yes, and the loop asked for that only once CI was
green. Each side waited for the other.

Getting stuck work moving is the job of the Maintainer, the tortoise
[on the team page](https://shinyredapples.github.io/intakt/team.html), who had not joined yet. So the older loop learned
it the hard way: since that day every stall gets a named cause and a way out, and the owner is asked on first sight
([#595](https://github.com/shinyredapples/intakt/issues/595)).

### Right answers on unreadable slips

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/code_reviewer-dark.webp"><img src="pages/assets/code_reviewer-light.webp" alt="The Code reviewer, a meerkat with a magnifying glass" width="200"></picture>

On November 9 Intakt's [Code reviewers](https://shinyredapples.github.io/intakt/team.html) got their first tasting, started
by hand: three pull requests that the older loop judged too. The verdicts matched on all three. Then came the check of
the records, and every single verdict failed it. The taste was right, and nobody could have used the slip it was written on.

That was fixed before anything else ([#1253](https://github.com/shinyredapples/intakt/issues/1253)). The plan grew bolder
the same day: no stage of only watching. Intakt would take one reviewer's seat, on real pull requests
([#1251](https://github.com/shinyredapples/intakt/issues/1251)).

### The first guest finds four faults

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/dashboard-review-dark.webp"><img src="pages/assets/dashboard-review.webp" alt="The dashboard on November 22, 2026: the replayed review of the demo's sample change, with five things to fix" width="640"></picture>

November 22 was the deadline of the hackathon Intakt was started for. Nine days before it, Intakt was set up the way a
guest would do it: a clean machine, a clone, `docker compose up`. After 202 measured seconds it was running, and at 210 the
octopus conductor, [Intakt itself](https://shinyredapples.github.io/intakt/team.html), printed the review command to try.

Then the review with a Hugging Face token failed in two of three runs. That one visit found four faults no test had
([#1801](https://github.com/shinyredapples/intakt/issues/1801) to [#1804](https://github.com/shinyredapples/intakt/issues/1804)).
Four days later ten runs in a row reached a verdict
([the timed run](https://github.com/shinyredapples/intakt/blob/main/docs/bench.md#timed-run)), and on December 6 v0.5.0
was the first full release.

### Every seat at the tasting table

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/judge-dark.webp"><img src="pages/assets/judge-light.webp" alt="The Judge, an owl with a gavel" width="200"></picture>

For a month the plan gave Intakt one seat, next to a reviewer of the older loop whose vote stayed required. On
December 8 the owner decided otherwise: Intakt takes every seat, and its word counts from the first day
([the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#reviewer-for-the-loop-issue-1251)).

On December 9 it did. Since then the octopus conductor sends each new version of the loop's pull requests to all its
[Code reviewers](https://shinyredapples.github.io/intakt/team.html), and the verdict counts for the merge. When it is late,
the loop waits. The older loop reads a change itself only when Intakt hands it back or when the change repairs the
review. So Intakt now judges the code it is made of.

### One slow run, 281 alarms

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-dark.webp"><img src="pages/assets/octopus-light.webp" alt="The octopus conductor, raising its baton" width="200"></picture>

In the first hours of December 23 one CI run was slow. The
[octopus conductor](https://shinyredapples.github.io/intakt/team.html) filed an issue about it, as it should. Then it
filed the same issue again, and again, from 00:40 to 07:22 UTC: 281 counted alarms for one slow run.

GitHub's answer did not name the app that had filed the issue, so Intakt took each success for a failure and tried once
more. All but one were closed as duplicates. Now the issue number in the answer is proof enough
([#5813](https://github.com/shinyredapples/intakt/issues/5813)).

### Learning the stove

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/developer-dark.webp"><img src="pages/assets/developer-light.webp" alt="The Developer, a beaver with a wrench" width="200"></picture>

This is the chapter being written now, milestone **M7 Builder half**. Three members join
[the team](https://shinyredapples.github.io/intakt/team.html) with it: the Tech lead, the Developer and the Maintainer. As of
December 23 one command takes an issue to a pushed pull request
([running one task](https://github.com/shinyredapples/intakt/blob/main/docs/guide/running-one-task.md)), and a new task
that gets a build slot is built without another command
([the build lane](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/lanes.md)).

Three things are missing. Handing out the slots is still started by hand, the lane does not build work that was sent
back, and Intakt does not move main yet ([merge](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/merge.md)).
So the older loop still builds and merges Intakt's changes.

M7 closes when Intakt takes tasks from the issue to the merge on one project in a test repository
([the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#m7-builder-half)). The next chapter here waits
for that, or for the first change Intakt builds and merges on its own. After it comes M8 Switch, when the older crew
hands over the keys.

## At a glance

<!-- journey:begin glance -->

| | |
|---|---|
| First merged pull request | 2026-10-26 |
| Pull requests merged | 1845 counted (to 2026-12-13) |
| Issues closed | 2483 counted (2338 done, 145 dropped) |
| Busiest day | 109 counted merges (2026-11-22) |
| Tokens per merged pull request | 2.42M measured (4417M measured tokens over 1823 counted merges, both from 2026-10-27 to 2026-12-12; not included: 25.61M estimated tokens reserved for killed steps) |

Counted: from the pull requests and issues the GitHub API lists. Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`. Estimated: the reservations of steps that were killed before they reported usage, from the `reserved` field of `docs/journey/usage.jsonl` and never added to the measured tokens.

The token figures and the merges they are divided by run from 2026-10-27 to 2026-12-12, the days in `docs/journey/usage.jsonl`; all other counts run to 2026-12-13, the day the page was generated.
<!-- journey:end glance -->

Merged pull requests per week:

<!-- journey:begin merges-per-week -->

![Pull requests merged per week (counted)](journey/merges-per-week.svg)

Counted: from the pull requests the GitHub API lists, by the UTC day of their merge, in weeks from Monday to Sunday, each named by its last day; the last one runs to the day the page was generated.

<details markdown="1"><summary>Pull requests merged per week (counted), as a table</summary>

| Week to | Pull requests merged (counted) |
|---|---|
| 11-01 | 214 |
| 11-08 | 228 |
| 11-15 | 302 |
| 11-22 | 523 |
| 11-29 | 298 |
| 12-06 | 114 |
| 12-13 | 166 |

</details>
<!-- journey:end merges-per-week -->

## Token usage

<!-- journey:begin token-totals -->

From 2026-10-27 to 2026-12-12 the loop spent 4417M measured tokens on Intakt across every account: Claude 3683M measured (building 3090M measured, reviewing 592M measured) and GPT 735M measured (building 44.31M measured, reviewing 690M measured). Building took 71% measured, reviewing 29% measured.

Up to 2026-11-21, the last full day before the hackathon deadline, with usage recorded from 2026-10-27 to 2026-11-21, the loop spent 2213M measured tokens on Intakt across every account: Claude 1929M measured (building 1612M measured, reviewing 317M measured) and GPT 285M measured (reviewing 285M measured). Building took 73% measured, reviewing 27% measured.

Beside them, 25.61M estimated tokens were reserved for steps that were killed before they reported usage; the totals and the charts leave them out.

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`. Estimated: the reservations of steps that were killed before they reported usage, from the `reserved` field of `docs/journey/usage.jsonl` and never added to the measured tokens.
<!-- journey:end token-totals -->

What GPT reviewed before 11-04 is counted as Claude's ([why](#about-these-numbers)).

<!-- journey:begin account-days -->

The Claude API key spent 118M measured tokens, first on 2026-11-06 and last on 2026-11-19. GPT spent 44.31M measured tokens on building, first on 2026-12-07 and last on 2026-12-12.

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.
<!-- journey:end account-days -->

Tokens per merged pull request, per week:

<!-- journey:begin tokens-per-merge -->

![Tokens per merged pull request, per week (measured)](journey/tokens-per-merge.svg)

Measured: the week's tokens from the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`, divided by the pull requests merged in the same days, counted from the GitHub API, in weeks from Monday to Sunday (UTC), each named by its last day; the first and the last one hold only the days the file covers.

<details markdown="1"><summary>Tokens per merged pull request, per week (measured), as a table</summary>

| Week to | Tokens per merge (measured) |
|---|---|
| 11-01 | 716,863 |
| 11-08 | 1,472,302 |
| 11-15 | 1,877,804 |
| 11-22 | 2,670,622 |
| 11-29 | 3,088,739 |
| 12-06 | 4,504,955 |
| 12-12 | 3,641,150 |

</details>
<!-- merges counted for usage sha256:7757231b5c3e78f8a4f8bbbb29b9100d621d0a408a0d336e0c1c14faefb48958: 2026-10-27=16 2026-10-28=23 2026-10-29=52 2026-10-30=22 2026-10-31=51 2026-11-01=48 2026-11-02=42 2026-11-03=49 2026-11-04=34 2026-11-05=18 2026-11-06=32 2026-11-07=30 2026-11-08=23 2026-11-09=17 2026-11-10=30 2026-11-11=34 2026-11-12=73 2026-11-13=51 2026-11-14=52 2026-11-15=45 2026-11-16=62 2026-11-17=64 2026-11-18=80 2026-11-19=51 2026-11-20=76 2026-11-21=81 2026-11-22=109 2026-11-23=78 2026-11-24=66 2026-11-25=45 2026-11-26=28 2026-11-27=3 2026-11-28=47 2026-11-29=31 2026-11-30=39 2026-12-01=13 2026-12-02=6 2026-12-05=21 2026-12-06=35 2026-12-07=32 2026-12-08=19 2026-12-09=28 2026-12-10=28 2026-12-11=19 2026-12-12=20 -->
<!-- journey:end tokens-per-merge -->


## Issues closed and still open

<!-- journey:begin issue-totals -->

From 2026-10-27 to 2026-12-13, the number of issues opened is 2782 counted. By their state today, done: 2338 counted, dropped: 145 counted, open: 299 counted.

Counted: from the issues the GitHub API lists, without those closed as a duplicate.
<!-- journey:end issue-totals -->

Most new issues come from the work itself: plan tasks split into parts, review follow-ups and design findings.

<!-- journey:begin issues-closed-and-open -->

![Issues closed and still open at the end of each week (counted)](journey/issues-closed-and-open.svg)

Counted: from the issues the GitHub API lists, without those closed as a duplicate, at the end of each Sunday (UTC), and in the last row up to the latest creation or closing.

<details markdown="1"><summary>Issues closed and still open at the end of each week (counted), as a table</summary>

| Week to | Closed so far, done or dropped (counted) | Still open (counted) |
|---|---|---|
| 11-01 | 225 | 106 |
| 11-08 | 514 | 217 |
| 11-15 | 1,040 | 309 |
| 11-22 | 1,728 | 328 |
| 11-29 | 2,146 | 202 |
| 12-06 | 2,288 | 199 |
| 12-13 | 2,483 | 299 |

</details>
<!-- journey:end issues-closed-and-open -->

## Timeline

```mermaid
timeline
    title Intakt since 2026-10-24
    section Design
        10-24 : Repository created, name chosen : Second build slot on
        10-26 : Design written, core decisions (PHP 8.5, Symfony, MIT, Symfony AI beta) : First pull requests merged : CI on GitHub-hosted runners
        10-27 : 31 plan tasks filed with acceptance criteria, milestones M1 to M5 : The build loop starts on Intakt
    section Review core
        10-29 : First day over 50 counted merges
        10-30 : CI on disposable self-hosted runners
        10-31 : Switch plan adds M6 Shadow, M7 Builder half, M8 Switch : A pool of AI subscriptions, each job picks one with room
        11-02 : CI image deadlock stalls the critical path, stalls get causes and routes : Third build slot
        11-03 : Take over as soon as possible, strict milestone pick order : M3 Agents and memory done, 11 days early
        11-04 : API key as overflow after the subscriptions : Team roles, Designer among them
        11-05 : Dashboard design system and page mocks
        11-06 : M1 Review core and M4 Live dashboard done
    section Toward the switch
        11-09 : No observe-only stage, Intakt reviews real pull requests : First hand trial, every verdict failed validation, fixed first
        11-10 : CI moves to Ubicloud runners
        11-11 : v0.1.0, release train twice a day, test instance follows each tag
        11-12 : M2 Panel and rounds done : v0.2.0 and v0.3.0 : 73 counted merges in one day : Second review worker, CI run becomes the build's check
        11-13 : Build slots 4 and 5, third review worker, CPU weights : Older work gains priority with age : Backlog cut, 70 issues closed as not planned, 84 parked : First clean-machine run of the judged path finds four defects : Trials of the claude_code and Codex reviewers : Cooldown exception for Symfony 8.2.0-BETA2 (installed on 11-15 in #1960)
        11-14 : Three fixes sent upstream already in the beta : Review bench repository : Review figures labeled measured, counted or estimated
    section Deadline
        11-21 : M5 Demo due
        11-22 : Hackathon deadline 18:00 CET, repository public : v0.4.1 is the tested submission
    section After the deadline
        12-06 : v0.5.0, the first full release
        12-09 : Intakt becomes the build loop's whole review panel
```

## Milestones

<!-- journey:begin milestones -->

| Milestone | Goal | Due | Last issue closed | Done / open (counted) |
|---|---|---|---|---|
| M0 Unblock | Fixes the build loop needs before anything else | 10-27 | 11-05 | 7 / 0 |
| M1 Review core | One reviewer returns a schema\-valid verdict for a local branch, recorded in the ledger; Intakt boots and runs probes offline | 11-02 | 11-06 | 58 / 0 |
| M2 Panel and rounds | A configured panel, quorum, persistent finding ids, the judge, a console command | 11-09 | 11-12 | 53 / 0 |
| M3 Agents and memory | MCP server and client, the Store briefing, labels, GitHub, branch cleanup | 11-14 | 11-03 | 31 / 0 |
| M4 Live dashboard | Rounds, streaming progress, verdicts and cost, live | 11-17 | 11-06 | 25 / 0 |
| M5 Demo | Image in worker mode with no state leaks, docker compose up, sample repository, the five\-minute path, hardening | 11-21 | 11-25 | 651 / 0 |
| M6 Reviewer for the loop | Plan T37 to T43 \(\#319 to \#325\) and their parts; readied early by the owner on 2026\-11\-01\. | 11-24 | 12-12 | 222 / 0 |
| M7 Builder half | Plan T44 to T69 \(\#326 to \#351\)\. | 12-14 | open | 754 / 151 |
| M8 Switch | Plan T70 to T74 \(\#352 to \#356\)\. | 2027-01-07 | open | 74 / 22 |
| After the hackathon | Planned, but not part of the hackathon release \(2026\-11\-22\)\. | none | open | 284 / 80 |

Counted: from the issues the GitHub API lists, by each issue's milestone.
<!-- journey:end milestones -->

The current milestone is M7: [its chapter](#learning-the-stove) says what closes it. M6 was planned as **Shadow** and
became **Reviewer for the loop** ([its chapter](#every-seat-at-the-tasting-table)).

## What we learned

- **Fix small findings before the merge, not after.** A polish round inside the pull request cost about 74k measured
  tokens; the same items as a follow-up issue cost about 490k measured.
- **Rules belong in gates, not in prompts.** Rules the reviewers kept repeating became static checks
  ([#604](https://github.com/shinyredapples/intakt/issues/604)); `AGENTS.md` keeps the judgement.
- **Prove races by construction.** A flaky test is reproduced with a forced order, never by running it a hundred times.
- **Rework, not capacity, was the drag.** From 11-05 to 11-13, 57% measured of the tokens on merged issues were spent
  after the first build and first review; 47% counted of merged issues passed the first review.
- **More builders do not by themselves mean more merges.** 11-12: 73 counted merges for 81M measured tokens with three
  builders. From 11-14 to 11-21 five builders merged 45 to 81 counted pull requests a day, at 1.8M to 3.8M measured
  tokens each: the tickets were harder, and builders waited for the checks.

## About these numbers

<details markdown="1"><summary>What each number counts, and how this page is made</summary>

**Three kinds of number.** *Counted* merges, issues and review rounds come from the GitHub API or the build loop's
records. *Measured* tokens are what the AI providers' usage answers reported. *Estimated* tokens were reserved for steps
that were killed before they reported any; no total adds them to the measured ones. The page shows no cost.

**Tokens.** Claude and GPT are counted alike: input and output in full, cached input at a tenth. The numbers come from
`docs/journey/usage.jsonl`, which holds tokens per day, vendor, account and kind of work.

**GPT's reviews before 11-04.** Until 11-03 a review was booked as one charge on its Claude account, so GPT's tokens of
those days count as Claude's reviewing tokens. From 11-04 the records name the model of each call.

**Accounts.** The loop started on one Claude account; since 10-31 each job picks one from a pool. An API key was added
on 11-04 as overflow. GPT has an account of its own, first for reviewing only and later for building too.

**Issues and milestones.** An issue closed as a duplicate is not counted. Milestones carry the names GitHub had when the
page was generated. M5 holds far more than its 8 planned tasks, because on 11-03 every quality and robustness issue a
demo visitor could hit moved into it.

**Written by hand.** The chapters, the lessons and the timeline are. A number in them is a snapshot of 2026-11-13 unless
it names another day, and a claim links its issue or pull request where there is one.

**Generated.** `bin/journey` works out the other numbers, tables and charts from GitHub and the usage file, and says
under each where it comes from ([how it works](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/journey-page.md)).

</details>

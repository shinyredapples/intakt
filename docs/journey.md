# Journey: how Intakt is taking over its own kitchen

Intakt is a crew of AI agents for your code: its Code reviewers read a change, its Judge makes one list of what to fix,
and plain code decides the verdict. An older crew, the build loop that developed Intakt, still builds and merges its
code. This page tells how Intakt takes over that kitchen station by station. Today it does the tasting, and it is
learning the stove.

<!-- journey:begin this-week -->

**Where we are this week** (from Monday 2026-12-07 to 2026-12-13): pull requests merged: 166 counted (in the whole week before: 114 counted); issues opened: 295 counted; issues closed, done or dropped: 195 counted; issues open now: 299 counted. The first milestone by due date with an open issue is M7 Builder half: 754 counted done, 151 counted open.

Counted: from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC).
<!-- journey:end this-week -->

## The story so far

### An empty kitchen

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-asleep-dark-288.webp"><img src="pages/assets/octopus-asleep-light-288.webp" alt="Intakt's octopus, still asleep, its baton on the floor" width="200"></picture>

On October 24, 2026, Intakt was a name and an empty first commit. Two days later it had a design, and a day after that
31 plan tasks ([#5](https://github.com/shinyredapples/intakt/issues/5) to
[#35](https://github.com/shinyredapples/intakt/issues/35)). Such a menu is work for a Tech lead, a seat
[on the team](https://shinyredapples.github.io/intakt/team.html) that was still empty. AI sessions wrote it instead, and
on October 27 the older loop started to cook its own replacement.

### One missing program stops the line

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-waiting-dark-288.webp"><img src="pages/assets/octopus-waiting-light-288.webp" alt="The octopus waiting, its eyes on the lowered baton" width="200"></picture>

On November 2 one pull request held up everything behind it for hours. CI could not turn green, because its image lacked
a program. Adding a package needed the owner's yes, and the loop asked for that only once CI was green. Getting stuck
work moving is the job of the Maintainer [on the team](https://shinyredapples.github.io/intakt/team.html), who had not
joined yet. Since that day every stall gets a named cause and a way out
([#595](https://github.com/shinyredapples/intakt/issues/595)).

### Right answers on unreadable slips

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/code_reviewer-dark.webp"><img src="pages/assets/code_reviewer-light.webp" alt="The Code reviewer, a meerkat with a magnifying glass" width="200"></picture>

On November 9 Intakt's [Code reviewers](https://shinyredapples.github.io/intakt/team.html) got their first tasting: three
pull requests that the older loop judged too. The verdicts matched on all three, and every one failed the check of the
records: the taste was right, but nobody could have used the slip it was written on. That was fixed first
([#1253](https://github.com/shinyredapples/intakt/issues/1253)).

### The first guest finds four faults

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/dashboard-review-dark.webp"><img src="pages/assets/dashboard-review.webp" alt="The dashboard on November 22, 2026: the replayed review of the demo's sample change, with five things to fix" width="640"></picture>

Nine days before the hackathon deadline of November 22, Intakt was set up the way a guest would do it. After 202 measured
seconds the octopus conductor, [Intakt itself](https://shinyredapples.github.io/intakt/team.html), was running. Then the
review failed in two of three runs. That one visit found four faults no test had
([#1801](https://github.com/shinyredapples/intakt/issues/1801) to
[#1804](https://github.com/shinyredapples/intakt/issues/1804)). Four days later ten runs in a row reached a verdict
([the timed run](https://github.com/shinyredapples/intakt/blob/main/docs/bench.md#timed-run)).

### Every seat at the tasting table

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/judge-dark.webp"><img src="pages/assets/judge-light.webp" alt="The Judge, an owl with a gavel" width="200"></picture>

For a month the plan gave Intakt one seat, next to a reviewer of the older loop. On December 8 the owner gave it every
seat ([the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#reviewer-for-the-loop-issue-1251)). Since
December 9 its [Code reviewers](https://shinyredapples.github.io/intakt/team.html) read each new version of the loop's
pull requests, and the verdict counts for the merge. The older loop reads a change itself only when Intakt hands it back
or when the change repairs the review. So Intakt now judges the code it is made of.

### One slow run, 281 alarms

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/octopus-dark.webp"><img src="pages/assets/octopus-light.webp" alt="The octopus conductor, raising its baton" width="200"></picture>

In the first hours of December 23 the [octopus conductor](https://shinyredapples.github.io/intakt/team.html) filed an
issue about one slow CI run, as it should. Then it filed the same issue again and again: 281 counted alarms. GitHub's
answer did not name the app that had filed the issue, so Intakt took each success for a failure. Now the issue number in
the answer is proof enough ([#5813](https://github.com/shinyredapples/intakt/issues/5813)).

### Learning the stove

<picture><source media="(prefers-color-scheme: dark)" srcset="pages/assets/developer-dark.webp"><img src="pages/assets/developer-light.webp" alt="The Developer, a beaver with a wrench" width="200"></picture>

This is the chapter being written now, milestone **M7 Builder half**: the Tech lead, the Developer and the Maintainer join
[the team](https://shinyredapples.github.io/intakt/team.html). As of December 23 one command takes an issue to a pushed
pull request ([running one task](https://github.com/shinyredapples/intakt/blob/main/docs/guide/running-one-task.md)). But
build slots are still handed out by hand, and Intakt lands only the heads somebody hands to it, so the older loop still
builds and merges.

M7 closes when Intakt takes tasks from the issue to the merge on one project in a test repository
([the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#m7-builder-half)). After it comes M8 Switch,
when the older crew hands over the keys.

## At a glance

<!-- journey:begin glance -->

| | |
|---|---|
| First merged pull request | 2026-10-26 |
| Pull requests merged | 1845 counted (to 2026-12-13) |
| Issues closed | 2483 counted (2338 done, 145 dropped) |
| Busiest day | 109 counted merges (2026-11-22) |
| Tokens per merged pull request | 2.42M measured (4417M measured tokens over 1823 counted merges, both from 2026-10-27 to 2026-12-12; not included: 25.61M estimated tokens reserved for killed steps) |

Counted: from the pull requests and issues the GitHub API lists. Measured: the providers' usage answers in `docs/journey/usage.jsonl`. Estimated: the reservations in the same file, never added to the measured tokens.
<!-- journey:end glance -->

<!-- journey:begin merges-per-week -->

![Pull requests merged per week (counted)](journey/merges-per-week.svg)

Counted: the pull requests merged in each week, from the GitHub API.

<details><summary>Pull requests merged per week (counted), as a table</summary><table><tr><th>Week to</th><th>Pull requests merged (counted)</th></tr><tr><td>11-01</td><td>214</td></tr><tr><td>11-08</td><td>228</td></tr><tr><td>11-15</td><td>302</td></tr><tr><td>11-22</td><td>523</td></tr><tr><td>11-29</td><td>298</td></tr><tr><td>12-06</td><td>114</td></tr><tr><td>12-13</td><td>166</td></tr></table></details>
<!-- journey:end merges-per-week -->

<!-- journey:begin tokens-per-merge -->

![Tokens per merged pull request, per week (measured)](journey/tokens-per-merge.svg)

Measured: the week's tokens from the providers' usage answers in `docs/journey/usage.jsonl`, divided by the counted merges of the same days.

<details><summary>Tokens per merged pull request, per week (measured), as a table</summary><table><tr><th>Week to</th><th>Tokens per merge (measured)</th></tr><tr><td>11-01</td><td>716,863</td></tr><tr><td>11-08</td><td>1,472,302</td></tr><tr><td>11-15</td><td>1,877,804</td></tr><tr><td>11-22</td><td>2,670,622</td></tr><tr><td>11-29</td><td>3,088,739</td></tr><tr><td>12-06</td><td>4,504,955</td></tr><tr><td>12-12</td><td>3,641,150</td></tr></table></details>
<!-- merges counted for usage sha256:7757231b5c3e78f8a4f8bbbb29b9100d621d0a408a0d336e0c1c14faefb48958: 2026-10-27=16 2026-10-28=23 2026-10-29=52 2026-10-30=22 2026-10-31=51 2026-11-01=48 2026-11-02=42 2026-11-03=49 2026-11-04=34 2026-11-05=18 2026-11-06=32 2026-11-07=30 2026-11-08=23 2026-11-09=17 2026-11-10=30 2026-11-11=34 2026-11-12=73 2026-11-13=51 2026-11-14=52 2026-11-15=45 2026-11-16=62 2026-11-17=64 2026-11-18=80 2026-11-19=51 2026-11-20=76 2026-11-21=81 2026-11-22=109 2026-11-23=78 2026-11-24=66 2026-11-25=45 2026-11-26=28 2026-11-27=3 2026-11-28=47 2026-11-29=31 2026-11-30=39 2026-12-01=13 2026-12-02=6 2026-12-05=21 2026-12-06=35 2026-12-07=32 2026-12-08=19 2026-12-09=28 2026-12-10=28 2026-12-11=19 2026-12-12=20 -->
<!-- journey:end tokens-per-merge -->

<!-- journey:begin issues-closed-and-open -->

![Issues closed and still open at the end of each week (counted)](journey/issues-closed-and-open.svg)

Counted: the issues closed so far and still open at the end of each week, from the GitHub API.

<details><summary>Issues closed and still open at the end of each week (counted), as a table</summary><table><tr><th>Week to</th><th>Closed so far, done or dropped (counted)</th><th>Still open (counted)</th></tr><tr><td>11-01</td><td>225</td><td>106</td></tr><tr><td>11-08</td><td>514</td><td>217</td></tr><tr><td>11-15</td><td>1,040</td><td>309</td></tr><tr><td>11-22</td><td>1,728</td><td>328</td></tr><tr><td>11-29</td><td>2,146</td><td>202</td></tr><tr><td>12-06</td><td>2,288</td><td>199</td></tr><tr><td>12-13</td><td>2,483</td><td>299</td></tr></table></details>
<!-- journey:end issues-closed-and-open -->

## What we learned

- **Fix small findings before the merge, not after.** A polish round inside the pull request cost about 74k measured
  tokens; the same items as a follow-up issue cost about 490k measured.
- **Rules belong in gates, not in prompts.** Rules the reviewers kept repeating became static checks
  ([#604](https://github.com/shinyredapples/intakt/issues/604)).
- **Prove races by construction.** A flaky test is reproduced with a forced order, never by running it a hundred times.
- **Rework, not capacity, was the drag.** From 11-05 to 11-13, 57% measured of the tokens on merged issues were spent
  after the first build and first review.
- **More builders do not by themselves mean more merges.** 11-12: 73 counted merges for 81M measured tokens with three
  builders. From 11-14 to 11-21 five builders merged 45 to 81 counted pull requests a day.

## About these numbers

<details markdown="1"><summary>What each number counts, and how this page is made</summary>

**Three kinds of number.** *Counted* numbers come from the GitHub API or the build loop's records. *Measured* tokens are
what the AI providers' usage answers reported: input and output in full, cached input at a tenth. *Estimated* tokens
were reserved for steps that were killed before they reported any. The page shows no cost.

**Weeks and issues.** A week runs from Monday to Sunday (UTC) and is named by its last day; the newest one ends on the
last day its numbers cover. An issue closed as a duplicate is not counted.

**How the page is made.** The chapters and the lessons are written by hand; a number in them is a snapshot of 2026-11-13
unless it names another day. `bin/journey` works out the rest from GitHub and the usage file
([how it works](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/journey-page.md)).

</details>

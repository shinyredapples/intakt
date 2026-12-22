# Journey: from an empty repository to a review panel that builds itself

<!-- journey:begin this-week -->
**Where we are this week** (from Monday 2026-12-07 to 2026-12-13): pull requests merged: 166 counted (in the whole week before: 114 counted); issues opened: 295 counted; issues closed, done or dropped: 195 counted; issues open now: 299 counted. The first milestone by due date with an open issue is M7 Builder half: 754 counted done, 151 counted open.

Counted: from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC).
<!-- journey:end this-week -->

Intakt was started on 2026-10-24 for the Symfony AI & MCP Hackathon (deadline 2026-11-22). Most of it was built by the
build loop that developed Intakt, an AI runner Intakt is designed to replace: sessions wrote the design and the plan, the loop built the
issues, and a panel of AI reviewers approved or sent back every pull request. This page follows that path milestone by
milestone: what was planned, what happened, what changed, and what we learned. The Symfony and Symfony AI features
behind it are on [Highlights](https://shinyredapples.github.io/intakt/highlights/).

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
| Week (Monday to Sunday) | Pull requests merged (counted) |
|---|---|
| 10-26 to 11-01 | 214 |
| 11-02 to 11-08 | 228 |
| 11-09 to 11-15 | 302 |
| 11-16 to 11-22 | 523 |
| 11-23 to 11-29 | 298 |
| 11-30 to 12-06 | 114 |
| 12-07 to 12-13 | 166 (so far, to 12-13) |

Counted: from the pull requests the GitHub API lists, by the UTC day of their merge.
<!-- journey:end merges-per-week -->

## Token usage

<!-- journey:begin token-totals -->
From 2026-10-27 to 2026-12-12 the loop spent 4417M measured tokens on Intakt across every account: Claude 3683M measured (building 3090M measured, reviewing 592M measured) and GPT 735M measured (building 44.31M measured, reviewing 690M measured). Building took 71% measured, reviewing 29% measured.

Up to 2026-11-21, the last full day before the hackathon deadline, with usage recorded from 2026-10-27 to 2026-11-21, the loop spent 2213M measured tokens on Intakt across every account: Claude 1929M measured (building 1612M measured, reviewing 317M measured) and GPT 285M measured (reviewing 285M measured). Building took 73% measured, reviewing 27% measured.

Beside them, 25.61M estimated tokens were reserved for steps that were killed before they reported usage; the totals and the charts leave them out.

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`. Estimated: the reservations of steps that were killed before they reported usage, from the `reserved` field of `docs/journey/usage.jsonl` and never added to the measured tokens.
<!-- journey:end token-totals -->

Tokens are counted the same way for both vendors: input and output in full, cached input at a tenth.

The loop's records name the model of each call from 11-04. Until 11-03 a review step was booked as one charge on its
Claude account, so the GPT reviewer's tokens of those days are in "Claude, reviewing" and GPT stands apart from 11-04
only.

<!-- journey:begin tokens-by-lane -->
![Tokens per day by lane (measured)](journey/tokens-by-lane.svg)

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.

<details markdown="1"><summary>Tokens per day by lane (measured), as a table</summary>

| Day | Claude, building (measured) | Claude, reviewing (measured) | GPT, building (measured) | GPT, reviewing (measured) |
|---|---|---|---|---|
| 10-27 | 9,743,937 | 1,414,394 | 0 | 0 |
| 10-28 | 15,080,151 | 3,670,947 | 0 | 0 |
| 10-29 | 17,634,626 | 6,574,144 | 0 | 0 |
| 10-30 | 10,410,087 | 2,367,409 | 0 | 0 |
| 10-31 | 26,116,605 | 5,239,242 | 0 | 0 |
| 11-01 | 46,799,005 | 6,924,580 | 0 | 0 |
| 11-02 | 41,154,441 | 6,110,315 | 0 | 0 |
| 11-03 | 39,788,254 | 5,790,708 | 0 | 0 |
| 11-04 | 29,590,671 | 5,350,060 | 0 | 2,500,734 |
| 11-05 | 21,101,440 | 4,680,068 | 0 | 3,739,786 |
| 11-06 | 33,312,742 | 10,665,505 | 0 | 7,309,720 |
| 11-07 | 49,929,733 | 9,935,324 | 0 | 7,827,106 |
| 11-08 | 43,452,349 | 7,051,200 | 0 | 6,394,760 |
| 11-09 | 42,880,259 | 3,963,324 | 0 | 3,873,823 |
| 11-10 | 39,897,375 | 9,158,252 | 0 | 7,698,675 |
| 11-11 | 51,627,169 | 10,428,636 | 0 | 9,198,870 |
| 11-12 | 58,288,733 | 12,208,582 | 0 | 10,917,017 |
| 11-13 | 101,198,931 | 15,536,852 | 0 | 13,895,732 |
| 11-14 | 71,332,146 | 11,797,420 | 0 | 10,436,301 |
| 11-15 | 64,468,859 | 9,724,824 | 0 | 8,565,064 |
| 11-16 | 105,518,060 | 14,690,667 | 0 | 14,580,305 |
| 11-17 | 109,156,502 | 13,078,776 | 0 | 13,499,648 |
| 11-18 | 181,425,471 | 42,277,979 | 0 | 41,089,351 |
| 11-19 | 125,886,392 | 32,973,980 | 0 | 36,583,816 |
| 11-20 | 120,385,619 | 35,960,111 | 0 | 43,822,852 |
| 11-21 | 155,668,124 | 29,421,304 | 0 | 42,619,710 |
| 11-22 | 178,528,964 | 23,351,549 | 0 | 36,216,455 |
| 11-23 | 127,677,077 | 23,241,963 | 0 | 32,778,181 |
| 11-24 | 135,927,482 | 24,177,840 | 0 | 35,393,796 |
| 11-25 | 105,109,705 | 24,135,862 | 0 | 33,960,937 |
| 11-26 | 28,578,636 | 7,971,497 | 0 | 8,945,826 |
| 11-27 | 4,823,273 | 586,551 | 0 | 8,769,847 |
| 11-28 | 153,249,107 | 32,866,444 | 0 | 40,875,593 |
| 11-29 | 56,849,230 | 13,573,717 | 0 | 20,951,793 |
| 11-30 | 73,412,041 | 29,842,890 | 0 | 38,523,385 |
| 12-01 | 3,491,385 | 15,007,053 | 0 | 19,358,981 |
| 12-02 | 22,912,782 | 5,439,842 | 0 | 7,751,644 |
| 12-03 | 0 | 0 | 0 | 0 |
| 12-04 | 2,569,797 | 833,154 | 0 | 1,357,115 |
| 12-05 | 60,640,558 | 11,087,263 | 0 | 16,489,085 |
| 12-06 | 152,944,496 | 20,208,276 | 0 | 31,695,210 |
| 12-07 | 80,463,166 | 12,162,859 | 1,625,735 | 20,485,671 |
| 12-08 | 57,640,503 | 9,649,691 | 7,270,124 | 17,333,781 |
| 12-09 | 44,044,386 | 7,364,624 | 7,028,793 | 12,176,030 |
| 12-10 | 50,375,411 | 4,024,681 | 8,156,879 | 5,697,905 |
| 12-11 | 56,309,029 | 2,382,060 | 10,194,459 | 4,273,006 |
| 12-12 | 82,871,291 | 7,385,980 | 10,034,059 | 12,657,792 |

</details>
<!-- journey:end tokens-by-lane -->

By account. Until 10-31 the loop ran on Claude account 1 alone. From 10-31 each job picks the account with the most
room that would otherwise go unused.

From 11-04 an API key takes over only when the subscriptions are spent. GPT reviews every head from its own
subscription, which later also carries building.

<!-- journey:begin account-days -->
The Claude API key spent 118M measured tokens, first on 2026-11-06 and last on 2026-11-19. GPT spent 44.31M measured tokens on building, first on 2026-12-07 and last on 2026-12-12.

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.
<!-- journey:end account-days -->

<!-- journey:begin tokens-by-account -->
![Tokens per day by account (measured)](journey/tokens-by-account.svg)

Measured: the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`.

<details markdown="1"><summary>Tokens per day by account (measured), as a table</summary>

| Day | Claude account 1 (measured) | Claude account 2 (measured) | Claude API key (measured) | GPT subscription (measured) |
|---|---|---|---|---|
| 10-27 | 11,158,331 | 0 | 0 | 0 |
| 10-28 | 18,751,098 | 0 | 0 | 0 |
| 10-29 | 24,208,770 | 0 | 0 | 0 |
| 10-30 | 12,777,496 | 0 | 0 | 0 |
| 10-31 | 10,486,257 | 20,869,590 | 0 | 0 |
| 11-01 | 45,679,626 | 8,043,959 | 0 | 0 |
| 11-02 | 47,264,756 | 0 | 0 | 0 |
| 11-03 | 32,292,324 | 13,286,638 | 0 | 0 |
| 11-04 | 17,948,260 | 16,992,471 | 0 | 2,500,734 |
| 11-05 | 8,055,479 | 17,726,029 | 0 | 3,739,786 |
| 11-06 | 23,325,996 | 6,381,578 | 14,270,673 | 7,309,720 |
| 11-07 | 0 | 46,652,972 | 13,212,085 | 7,827,106 |
| 11-08 | 43,688,655 | 5,637,377 | 1,177,517 | 6,394,760 |
| 11-09 | 46,843,583 | 0 | 0 | 3,873,823 |
| 11-10 | 49,055,627 | 0 | 0 | 7,698,675 |
| 11-11 | 53,519,507 | 8,536,298 | 0 | 9,198,870 |
| 11-12 | 58,839,235 | 11,658,080 | 0 | 10,917,017 |
| 11-13 | 60,220,210 | 35,039,491 | 21,476,082 | 13,895,732 |
| 11-14 | 51,987,410 | 28,212,581 | 2,929,575 | 10,436,301 |
| 11-15 | 66,163,336 | 8,030,347 | 0 | 8,565,064 |
| 11-16 | 96,617,604 | 23,591,123 | 0 | 14,580,305 |
| 11-17 | 111,384,836 | 10,850,442 | 0 | 13,499,648 |
| 11-18 | 105,689,441 | 65,078,453 | 52,935,556 | 41,089,351 |
| 11-19 | 9,953,278 | 136,648,527 | 12,258,567 | 36,583,816 |
| 11-20 | 51,060,125 | 105,285,605 | 0 | 43,822,852 |
| 11-21 | 181,570,862 | 3,518,566 | 0 | 42,619,710 |
| 11-22 | 86,004,267 | 115,876,246 | 0 | 36,216,455 |
| 11-23 | 75,038,151 | 75,880,889 | 0 | 32,778,181 |
| 11-24 | 100,933,004 | 59,172,318 | 0 | 35,393,796 |
| 11-25 | 93,771,279 | 35,474,288 | 0 | 33,960,937 |
| 11-26 | 36,550,133 | 0 | 0 | 8,945,826 |
| 11-27 | 0 | 5,409,824 | 0 | 8,769,847 |
| 11-28 | 0 | 186,115,551 | 0 | 40,875,593 |
| 11-29 | 67,746,094 | 2,676,853 | 0 | 20,951,793 |
| 11-30 | 87,161,828 | 16,093,103 | 0 | 38,523,385 |
| 12-01 | 5,751,691 | 12,746,747 | 0 | 19,358,981 |
| 12-02 | 10,897,881 | 17,454,743 | 0 | 7,751,644 |
| 12-03 | 0 | 0 | 0 | 0 |
| 12-04 | 0 | 3,402,951 | 0 | 1,357,115 |
| 12-05 | 0 | 71,727,821 | 0 | 16,489,085 |
| 12-06 | 131,500,109 | 41,652,663 | 0 | 31,695,210 |
| 12-07 | 60,106,293 | 32,519,732 | 0 | 22,111,406 |
| 12-08 | 56,078,244 | 11,211,950 | 0 | 24,603,905 |
| 12-09 | 48,554,996 | 2,854,014 | 0 | 19,204,823 |
| 12-10 | 54,400,092 | 0 | 0 | 13,854,784 |
| 12-11 | 37,553,576 | 21,137,513 | 0 | 14,467,465 |
| 12-12 | 14,661,967 | 75,595,304 | 0 | 22,691,851 |

</details>
<!-- journey:end tokens-by-account -->

Tokens per merged pull request, per day:

<!-- journey:begin tokens-per-merge -->
![Tokens per merged pull request (measured)](journey/tokens-per-merge.svg)

Measured: the day's tokens from the providers' usage answers, summed per day from the `tokens` field of `docs/journey/usage.jsonl`, divided by the pull requests merged that day, counted from the GitHub API.

<details markdown="1"><summary>Tokens per merged pull request (measured), as a table</summary>

| Day | Tokens per merge (measured) |
|---|---|
| 10-27 | 697,395 |
| 10-28 | 815,265 |
| 10-29 | 465,553 |
| 10-30 | 580,795 |
| 10-31 | 614,820 |
| 11-01 | 1,119,241 |
| 11-02 | 1,125,351 |
| 11-03 | 930,182 |
| 11-04 | 1,101,219 |
| 11-05 | 1,640,071 |
| 11-06 | 1,602,748 |
| 11-07 | 2,256,405 |
| 11-08 | 2,473,839 |
| 11-09 | 2,983,376 |
| 11-10 | 1,891,810 |
| 11-11 | 2,095,725 |
| 11-12 | 1,115,264 |
| 11-13 | 2,561,402 |
| 11-14 | 1,799,343 |
| 11-15 | 1,839,083 |
| 11-16 | 2,174,016 |
| 11-17 | 2,120,858 |
| 11-18 | 3,309,910 |
| 11-19 | 3,832,238 |
| 11-20 | 2,633,797 |
| 11-21 | 2,811,223 |
| 11-22 | 2,184,375 |
| 11-23 | 2,355,092 |
| 11-24 | 2,962,107 |
| 11-25 | 3,626,811 |
| 11-26 | 1,624,855 |
| 11-27 | 4,726,557 |
| 11-28 | 4,829,598 |
| 11-29 | 2,947,572 |
| 11-30 | 3,635,341 |
| 12-01 | 2,912,109 |
| 12-02 | 6,017,378 |
| 12-03 | none |
| 12-04 | none |
| 12-05 | 4,200,805 |
| 12-06 | 5,852,799 |
| 12-07 | 3,585,544 |
| 12-08 | 4,836,531 |
| 12-09 | 2,521,922 |
| 12-10 | 2,437,674 |
| 12-11 | 3,850,450 |
| 12-12 | 5,647,456 |

</details>
<!-- merges counted for usage sha256:7757231b5c3e78f8a4f8bbbb29b9100d621d0a408a0d336e0c1c14faefb48958: 2026-10-27=16 2026-10-28=23 2026-10-29=52 2026-10-30=22 2026-10-31=51 2026-11-01=48 2026-11-02=42 2026-11-03=49 2026-11-04=34 2026-11-05=18 2026-11-06=32 2026-11-07=30 2026-11-08=23 2026-11-09=17 2026-11-10=30 2026-11-11=34 2026-11-12=73 2026-11-13=51 2026-11-14=52 2026-11-15=45 2026-11-16=62 2026-11-17=64 2026-11-18=80 2026-11-19=51 2026-11-20=76 2026-11-21=81 2026-11-22=109 2026-11-23=78 2026-11-24=66 2026-11-25=45 2026-11-26=28 2026-11-27=3 2026-11-28=47 2026-11-29=31 2026-11-30=39 2026-12-01=13 2026-12-02=6 2026-12-05=21 2026-12-06=35 2026-12-07=32 2026-12-08=19 2026-12-09=28 2026-12-10=28 2026-12-11=19 2026-12-12=20 -->
<!-- journey:end tokens-per-merge -->


## Issues created and closed

<!-- journey:begin issue-totals -->
From 2026-10-27 to 2026-12-13, the number of issues opened is 2782 counted. By their state today, done: 2338 counted, dropped: 145 counted, open: 299 counted.

Counted: from the issues the GitHub API lists.
<!-- journey:end issue-totals -->

Most new issues come from the work itself: plan tasks split into parts, review follow-ups and design findings. Closing kept pace in the first days; from 10-31, when the switch plan added M6 to M8, more were filed than closed almost
every day, and 11-12 was the first day since 10-30 that closed more than it filed.

<!-- journey:begin issues-per-day -->
![Issues created and closed per day (counted)](journey/issues-per-day.svg)

Counted: from the issues the GitHub API lists.

<details markdown="1"><summary>Issues created and closed per day (counted), as a table</summary>

| Day | Created (counted) | Closed (counted) |
|---|---|---|
| 10-27 | 49 | 4 |
| 10-28 | 27 | 27 |
| 10-29 | 55 | 53 |
| 10-30 | 25 | 26 |
| 10-31 | 86 | 57 |
| 11-01 | 89 | 58 |
| 11-02 | 54 | 49 |
| 11-03 | 81 | 57 |
| 11-04 | 70 | 39 |
| 11-05 | 42 | 23 |
| 11-06 | 45 | 40 |
| 11-07 | 56 | 42 |
| 11-08 | 52 | 39 |
| 11-09 | 50 | 31 |
| 11-10 | 77 | 47 |
| 11-11 | 56 | 44 |
| 11-12 | 92 | 108 |
| 11-13 | 182 | 158 |
| 11-14 | 85 | 76 |
| 11-15 | 76 | 62 |
| 11-16 | 127 | 91 |
| 11-17 | 46 | 91 |
| 11-18 | 198 | 116 |
| 11-19 | 74 | 71 |
| 11-20 | 81 | 109 |
| 11-21 | 88 | 99 |
| 11-22 | 93 | 111 |
| 11-23 | 56 | 97 |
| 11-24 | 67 | 78 |
| 11-25 | 55 | 87 |
| 11-26 | 24 | 28 |
| 11-27 | 10 | 13 |
| 11-28 | 51 | 72 |
| 11-29 | 29 | 43 |
| 11-30 | 34 | 41 |
| 12-01 | 15 | 14 |
| 12-02 | 7 | 8 |
| 12-03 | 0 | 0 |
| 12-04 | 5 | 0 |
| 12-05 | 20 | 33 |
| 12-06 | 58 | 46 |
| 12-07 | 25 | 44 |
| 12-08 | 45 | 19 |
| 12-09 | 66 | 30 |
| 12-10 | 40 | 29 |
| 12-11 | 49 | 24 |
| 12-12 | 39 | 25 |
| 12-13 | 31 | 24 |

</details>
<!-- journey:end issues-per-day -->

Open issues at the end of each day (a day that was not over when the page was generated: up to that moment):

<!-- journey:begin open-issues -->
![Open issues per day (counted)](journey/open-issues.svg)

Counted: from the issues the GitHub API lists.

<details markdown="1"><summary>Open issues per day (counted), as a table</summary>

| Day | Open issues (counted) |
|---|---|
| 10-27 | 45 |
| 10-28 | 45 |
| 10-29 | 47 |
| 10-30 | 46 |
| 10-31 | 75 |
| 11-01 | 106 |
| 11-02 | 111 |
| 11-03 | 135 |
| 11-04 | 166 |
| 11-05 | 185 |
| 11-06 | 190 |
| 11-07 | 204 |
| 11-08 | 217 |
| 11-09 | 236 |
| 11-10 | 266 |
| 11-11 | 278 |
| 11-12 | 262 |
| 11-13 | 286 |
| 11-14 | 295 |
| 11-15 | 309 |
| 11-16 | 345 |
| 11-17 | 300 |
| 11-18 | 382 |
| 11-19 | 385 |
| 11-20 | 357 |
| 11-21 | 346 |
| 11-22 | 328 |
| 11-23 | 287 |
| 11-24 | 276 |
| 11-25 | 244 |
| 11-26 | 240 |
| 11-27 | 237 |
| 11-28 | 216 |
| 11-29 | 202 |
| 11-30 | 195 |
| 12-01 | 196 |
| 12-02 | 195 |
| 12-03 | 195 |
| 12-04 | 200 |
| 12-05 | 187 |
| 12-06 | 199 |
| 12-07 | 180 |
| 12-08 | 206 |
| 12-09 | 242 |
| 12-10 | 253 |
| 12-11 | 278 |
| 12-12 | 292 |
| 12-13 | 299 |

</details>
<!-- journey:end open-issues -->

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

The names are those GitHub had when the page was generated. M6 was planned as **Shadow** and became **Reviewer for the loop**
([its chapter](#m6-intakt-becomes-the-whole-review-panel-12-09)).

M3 and M4 finished eleven days early. M5 grew far beyond its 8 planned tasks: on 2026-11-03 every quality and
robustness issue a demo visitor could hit moved into it.

### M0 to M2: the review core (10-24 to 11-12)

**Planned:** one reviewer, then a panel with quorum and a judge.
**Happened:** the design was written in two days and split into 31 plan tasks with acceptance criteria
([#5](https://github.com/shinyredapples/intakt/issues/5) to [#35](https://github.com/shinyredapples/intakt/issues/35)). From there the loop built and reviewed each task.
**Decided on the way (10-26):** PHP 8.5 and Symfony, MIT license, several projects per install, vendor accounts as
a prioritized list, and Symfony AI 1.0 beta used to its limits, with bugs reported upstream.

### M3 and M4: agents and a live dashboard (to 11-06)

**Happened:** MCP server and client, the Store briefing, GitHub integration and the live dashboard landed ahead of
schedule.
**Learned:** a stall needs a named cause. On 11-02 one pull request blocked the whole critical path for hours: the CI
image lacked FrankenPHP, and the owner's approval for a new package was only asked after CI went green, which it could
not. Since then every stall gets a cause and a route, and owner decisions are asked on first sight ([#595](https://github.com/shinyredapples/intakt/issues/595)).

### The plan changes (10-31 to 11-09)

- **10-31, switch plan.** The hackathon release covers reviews. Three milestones were added after it: M6 Shadow,
  M7 Builder half, M8 Switch, built from Intakt's design with the earlier loop as reference only ([#318](https://github.com/shinyredapples/intakt/issues/318)).
- **11-03, take over as soon as possible.** The loop starts M7 before the deadline, protected by a strict pick order:
  urgent first, then milestone by milestone ([#742](https://github.com/shinyredapples/intakt/issues/742)).
- **11-09, no observe-only stage.** Intakt's review replaces one of the loop's reviewers on real pull requests at once
  ([#1251](https://github.com/shinyredapples/intakt/issues/1251)). The first hand trial matched the loop's verdicts on three pull requests, but every recorded verdict failed
  validation ([#1253](https://github.com/shinyredapples/intakt/issues/1253)): fixed before anything else.

### M5: the demo (to 11-21)

**Planned:** container image, `docker compose up`, a sample repository, the five-minute path.
**Happened:** the five-minute path was timed in ten runs in a row on 11-17
([the timed run](https://github.com/shinyredapples/intakt/blob/main/docs/bench.md#timed-run)).
**Releases:** v0.1.0 on 11-11, then a release train twice a day (13:00 and 21:00); a test instance follows each tag.

The week before the deadline:

- **11-13, the backlog cut.** After an audit of every ticket, pull request and CI run, 70 issues were closed as not
  planned and 84 were parked under the `parked` label. What is left open is what the deadline needs.
- **11-13, the judged path on a clean machine.** The first run the way a juror will do it: clone,
  `docker compose up`, then the review command the install prints. The install was running after 202 s and printed
  the command at 210 s, but the Hugging Face path failed in 2 of 3 runs. The run produced four issues
  ([#1801](https://github.com/shinyredapples/intakt/issues/1801), [#1802](https://github.com/shinyredapples/intakt/issues/1802),
  [#1803](https://github.com/shinyredapples/intakt/issues/1803), [#1804](https://github.com/shinyredapples/intakt/issues/1804)).
- **11-13, the subscription reviewers.** Trials of `claude_code` and Codex as reviewers that run on a subscription
  instead of an API key showed where they differ from the API path
  ([#1822](https://github.com/shinyredapples/intakt/issues/1822), [#1823](https://github.com/shinyredapples/intakt/issues/1823),
  [#1824](https://github.com/shinyredapples/intakt/issues/1824), [#1835](https://github.com/shinyredapples/intakt/issues/1835),
  [#1836](https://github.com/shinyredapples/intakt/issues/1836)): since 11-14 an approval from either counts only when
  the reviewer has read the change through the review server.
- **11-13, Symfony 8.2.0-BETA2.** The beta came out that day, and the owner allowed a one-time exception to the
  3-day release cooldown for `symfony/*` at 8.2.0-BETA2 ([#1842](https://github.com/shinyredapples/intakt/issues/1842),
  [#1900](https://github.com/shinyredapples/intakt/issues/1900)). The move itself was installed on 11-15, in
  [#1960](https://github.com/shinyredapples/intakt/issues/1960).
  [#4248](https://github.com/shinyredapples/intakt/issues/4248) later moved the lock file to 8.2.0-RC1,
  and the update to 8.2.0 followed once that release was past the cooldown.

  Three fixes Intakt sent upstream are in the beta, so Intakt has run them since 11-15
  (Config: a NaN value skips validation, [symfony/symfony#67911](https://github.com/symfony/symfony/pull/67911);
  Messenger: an early SIGTERM is ignored, [symfony/symfony#67912](https://github.com/symfony/symfony/pull/67912);
  Serializer: a list of objects accepts any object, [symfony/symfony#67913](https://github.com/symfony/symfony/pull/67913)).
  On 11-14 two more Symfony AI reports were filed ([symfony/ai#2944](https://github.com/symfony/ai/issues/2944),
  [symfony/ai#2945](https://github.com/symfony/ai/issues/2945)) and a comment on
  [symfony/ai#2617](https://github.com/symfony/ai/pull/2617); the full list is in "Found in the beta" on Highlights.
- **11-14, measuring the reviews.** The review bench ([#1938](https://github.com/shinyredapples/intakt/issues/1938))
  got its repository: eight changes with the findings a review should report; the command that runs it comes later.
  The review report labels every figure as measured, counted or estimated
  ([#1939](https://github.com/shinyredapples/intakt/issues/1939)); the dashboard follows.

### After the deadline: the first full release (12-06)

**Happened:** the submission the judges tested is
[v0.4.1](https://github.com/shinyredapples/intakt/releases/tag/v0.4.1). Work on main went on, and M5's last issue closed
after the deadline (the day is in the [milestone table](#milestones)). On 12-06
[v0.5.0](https://github.com/shinyredapples/intakt/releases/tag/v0.5.0) was cut, the first release after the hackathon.

**Changed:** from v0.5.0 on, every release is a full release instead of a pre-release
([how versions are chosen](https://github.com/shinyredapples/intakt/blob/main/docs/releasing.md#how-versions-are-chosen)).

### M6: Intakt becomes the whole review panel (12-09)

**The first arrangement:** Intakt takes the seat of the build loop's Claude reviewer only. The loop's own GPT reviewer
stays as a required second vote ([#1251](https://github.com/shinyredapples/intakt/issues/1251)).

**Decided (12-08):** Intakt takes every seat, and its reviews count from the first day, without a shadow period
([the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#reviewer-for-the-loop-issue-1251)).

**Happened (12-09):** since that day Intakt is the loop's whole review panel. It reviews each new head of the loop's
pull requests with all its Code reviewers, and its verdict counts for the merge
([reviewer-for-loop mode](https://github.com/shinyredapples/intakt/blob/main/docs/guide/accounts-and-costs.md)).

**The rule for a late verdict:** the loop waits and records the delay; time alone never moves a review back to it. It
reviews a head itself only when Intakt hands that head back, or when the pull request repairs the review itself (also in
[the plan](https://github.com/shinyredapples/intakt/blob/main/docs/plan.md#reviewer-for-the-loop-issue-1251)).

### M7: Intakt learns to build (open)

**Planned:** Intakt takes a task from its issue to the merge. M7 started before the deadline: 29 counted issues of it
were done by 11-13.

**So far (12-22):** one command takes an issue to a pushed pull request
([running one task](https://github.com/shinyredapples/intakt/blob/main/docs/guide/running-one-task.md)). The build lane
starts that build on its own for each new task that takes a build slot
([#4501](https://github.com/shinyredapples/intakt/issues/4501)). A finished change can wait its turn in the project's
landing slot ([#5313](https://github.com/shinyredapples/intakt/issues/5313)).

**Still missing (12-22):** handing out the slots is started by hand, a slot is not freed when its build ends, and the
lane starts no reworks ([the build lane](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/lanes.md)).
Landing pushes main merged into the branch and waits for its CI, but does not move main yet
([merge](https://github.com/shinyredapples/intakt/blob/main/docs/architecture/merge.md)).

So the earlier loop still builds and merges Intakt's own changes. GPT now builds there too, beside Claude; the days are
under [Token usage](#token-usage). M8, the switch to Intakt, comes after M7.

## Capacity: accounts, builders, reviewers and CI

The loop grew from one builder and one reviewer to five builders and three review workers in three weeks, each step
measured first.

| Date | Change | Why |
|---|---|---|
| 10-24 | Second build slot | two issues build at once |
| 10-31 | A pool of AI subscriptions; each job picks the account with the most room that would otherwise go unused | one account capped the whole loop |
| 10-31 | GPT reviews in Claude's place while every Claude account is out, with a catch-up review later | a review never waits for one vendor |
| 11-02 | Third build slot, first only on room that would expire at the weekly reset, always on from 11-03 | about half an account-week went unused |
| 11-03 | GPT reviews every head, next to Claude | every head gets a second vendor's review, low-risk ones included |
| 11-04 | An API key as overflow after the subscriptions | paid capacity only when the subscriptions are spent |
| 11-12 | Second review worker | builders stood idle 158 times in one day waiting for review |
| 11-13 | Build slots 4 and 5 (subscriptions first, the API key as backup), a third review worker | the API key had spent nothing in the week to 11-12 while 118 ready issues waited |
| 11-13 | CPU weights: reviews 400, slots 1 to 3 100, slots 4 and 5 25 | extra builders use only idle CPU, reviews never wait behind tests |

### CI

| Date | Change | Why |
|---|---|---|
| 10-26 | GitHub-hosted runners, pinned actions, Dependabot | a gate on every pull request from day two |
| 10-28 | Persistence tests on MySQL, MariaDB and PostgreSQL | the ledger must work on all three |
| 10-29 | CI code runs as an unprivileged user in a built image, without a Docker socket; database engines only when persistence changes | untrusted pull request code, faster runs |
| 10-30 | Disposable self-hosted runners, the runner chosen by a repository variable | Docker job containers that are thrown away after each job, and more minutes than a private repository's free tier |
| 11-02 | FrankenPHP in the CI image | the live dashboard's tests could not run, which stalled the critical path |
| 11-10 | Ubicloud runners (4 vCPU) | hosted machines, so the home server's CPU stays with the build loop |
| 11-12 | Composer cache restored from the Actions cache | 25 "withheld log" failures were empty-cache downloads, not tests |
| 11-12 | The head's CI run is the build's check | three local check runs pushed the build container to load 27 |

### Dashboard design

The dashboard was designed before most of it was built. 10-27: lessons from running several projects on shared
accounts went into the design. 11-04: a Designer joined the team roles (UI only: checks, a scored rubric and a blind
pairwise taste ladder calibrated by the owner's votes). 11-05 and 11-06: a design system, a logo and mocks for every
page. The board and the task detail page are built against the mocks for the demo; the remaining pages (projects,
team, history, settings, setup) follow after the hackathon.

## What we learned

- **Fix small findings before the merge, not after.** A polish round inside the pull request cost about 74k measured tokens;
  the same items as a follow-up issue cost about 490k measured. Polish-before-merge became the default (89 counted polish rounds,
  77 counted merged in one week).
- **Rules belong in gates, not in prompts.** Coding rules the reviewers kept repeating (final classes, no magic
  strings, typed module contracts) became static gates ([#604](https://github.com/shinyredapples/intakt/issues/604), [#841](https://github.com/shinyredapples/intakt/issues/841) to [#845](https://github.com/shinyredapples/intakt/issues/845)); `AGENTS.md` keeps judgement only.
- **Prove races by construction.** A flaky test is reproduced with a forced order, never by running it a hundred times.
- **CI and the local check must match.** Failures that only appeared in CI came from a ZTS build of PHP in CI against
  NTS locally; the check now runs in the CI image itself.
- **Hosted runners need a dependency cache.** Withheld CI logs ([#897](https://github.com/shinyredapples/intakt/issues/897)) were Composer downloads failing on an empty
  cache, not test failures.
- **New work starves old work.** With 30 to 70 new issues a day, tasks from the original plan sat behind fresh
  high-priority ones. Ready issues and open pull requests now gain priority with age ([#1733](https://github.com/shinyredapples/intakt/issues/1733)).
- **A test audit pays for itself.** A dedicated test engineer role reviewed coverage and filed 15 tasks ([#1297](https://github.com/shinyredapples/intakt/issues/1297) to
  [#1312](https://github.com/shinyredapples/intakt/issues/1312)).
- **Rework, not capacity, was the drag.** From 11-05 to 11-13, 57% measured of the tokens on merged issues were spent after
  the first build and first review; 47% counted of merged issues passed the first review; 349 of 1,091 counted issues were follow-ups.
- **Run the judged path the way a juror will.** The first clean-machine run happened on 11-13 and found four defects
  no test had ([#1801](https://github.com/shinyredapples/intakt/issues/1801) to [#1804](https://github.com/shinyredapples/intakt/issues/1804)).
- **More builders do not by themselves mean more merges.** 11-12: 73 counted merges for 81M measured tokens with three
  builders. Builders 4 and 5 started on 11-13. From 11-14 to 11-21 five builders merged 45 to 81 counted pull requests
  a day at 1.8M to 3.8M measured tokens each, against 1.1M on 11-12: harder tickets, and builders waited for the two
  check slots. The limit is tokens per week, not builders.
- **Cut the backlog on purpose.** More issues were opened than closed on almost every day; the cut of 11-13 (70
  closed as not planned, 84 parked) made the deadline's work visible again.

## How this page is made

[#1740](https://github.com/shinyredapples/intakt/issues/1740): `bin/journey` writes the regions between `journey:begin` and `journey:end` markers: the this-week line, the At a glance table, the weekly merges, the token totals, the days of the API key and of GPT building, the issue totals, the milestone table and the charts with a table of their numbers.

They come from the GitHub API (milestones, issues and pull requests, read when the page is built) and token use from `docs/journey/usage.jsonl`. It draws the charts and the timeline above as SVG files in `docs/journey/`.

The numbers written by hand in the text are a snapshot of 2026-11-13 unless they name another day.
`docs/journey/usage.jsonl` holds tokens per day, vendor, account and lane, nothing about
limits; Claude and GPT are counted alike (input and output in full, cached input at a tenth). A step that was killed (out of memory, a restart) reports no usage and
counts at its reservation.

The file keeps these reservations in a `reserved` field apart from the measured `tokens`, the charts and the measured figures leave them out, and the At a
glance table shows their total beside the measured one. The milestone stories and lessons are written by hand and link
to the issue or pull request behind a claim where there is one.

Each figure is followed by its kind, as in Intakt's review report: `measured` for tokens the providers' usage answers
reported, `counted` for merges, issues and rounds counted from the GitHub API or the build loop's records, `estimated`
for the tokens reserved for killed steps. The page shows no cost. Each table and chart names its kind in its column or
title and says under it where its figures come from; a figure that divides measured tokens by counted merges shows both
parts beside it, each with its own kind, and no total adds measured and estimated tokens.

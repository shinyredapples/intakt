# The journey page

The [journey page](../journey.md) tells how Intakt is being built, as a story in a few short chapters: from an empty repository to the day it does all the work on its own code itself, which is still ahead. It is not the same as the [journey checks](checking-the-whole-product.md), which test the product. This guide explains in plain words how the page stays up to date. The technical details are in [the journey page's architecture](../architecture/journey-page.md).

## Two kinds of text on one page

The story comes first and the numbers follow. The story is written by hand, and so are the timeline of key days, the lessons and the notes about the numbers. Each chapter tells one moment worth remembering, such as a first, a mistake or a decision, and names the member of [the team](https://shinyredapples.github.io/intakt/team.html) it belongs to.

Each chapter opens with one picture, chosen by hand: a member of the team, the octopus, or a screenshot of the dashboard from that time. Every picture comes in a light and a dark version, and your browser shows the one that fits your settings.

These parts are not typed by hand:

- the line "Where we are this week" near the top;
- the figures at a glance;
- the token totals, and the sentences that say when the paid API key and GPT's building were first and last used;
- how many issues were opened so far, and how many of them are done, dropped or still open (an issue closed as a duplicate is not counted);
- the milestone table and the three picture charts.

The dates in those parts are worked out too, so the words and the numbers cannot disagree. The tokens per merged pull request use the merges of the same days as the tokens. A small program, `bin/journey`, works all of this out again from two sources:

- **GitHub**: the milestones, issues and pull requests of the project, read when the program runs;
- **the usage file** `docs/journey/usage.jsonl`: how many tokens the AI accounts used each day, as the AI companies reported them.

Each generated part sits between two hidden markers in the page. The program rewrites only what is between them and leaves every other line exactly as it was, so a hand-written sentence is never overwritten. When nothing changed, it writes nothing.

The story grows with events, not with the calendar. A new chapter is written when a milestone closes or something happens for the first time, such as the day Intakt became the whole review panel of the build loop. It starts as an issue, like any other change to the docs. The last chapter is always about the milestone Intakt is working on now, and says what will close it.

```mermaid
flowchart LR
  gh[GitHub: milestones,<br/>issues, pull requests] --> j[bin/journey]
  u[The usage file:<br/>tokens per day] --> j
  j --> parts[Its marked parts of the page:<br/>figures, milestones, charts]
  j --> svg[The charts as pictures<br/>in docs/journey/]
  hand[Hand-written text<br/>and the timeline] -. left as it is .-> page[The journey page]
  parts --> page
```

## About these numbers

The page ends with a part called "About these numbers". It is folded, so it does not stand in the way of the story: click its line to open it. It says in plain words:

- what counted, measured and estimated numbers are;
- how tokens are counted, and which AI account they belong to;
- which issues are left out, and why one milestone is so large;
- which numbers were written by hand, and on which day they were true;
- how the page is made.

Between the charts and tables stand only a few short sentences. The list "What we learned" comes just before the folded part.

## The charts

The page has three picture charts, each with one step per week:

- how many pull requests were merged in the week;
- how many tokens the week took per merged pull request;
- how many issues were closed by the end of the week (done or dropped), and how many were still open.

A week runs from Monday to Sunday and is named by its last day. The newest week may not be over yet; then it is named by the last day it counts.

Each picture chart comes with a short line saying where its numbers come from, and under it a table with the same numbers, so you can read them without seeing the colors.

Each figure carries a word saying how it came to be: **counted** (Intakt counted it from GitHub), **measured** (the AI companies reported it) or **estimated** (worked out, such as tokens reserved for steps that were stopped before they reported their use).

## The kept merge count

The chart of tokens per merged pull request divides each week's tokens by the pull requests merged in it, up to the last day in the usage file. More pull requests can be merged on that day after the file was written, so counting them again every time would change old figures.

So the first time the program counts the merges for a given usage file, it writes the count of each day into a hidden line at the end of that chart's part. While the usage file stays the same, later runs reuse those counts, and the chart stays exactly as it was. Once the usage file changes, the merges are counted again and the line is written anew.

## A journey page for every project (planned)

Today only Intakt has a journey page. The plan is to give every project one on the dashboard, with the same kinds of figures worked out from what Intakt records. When a milestone closes, the Maintainer will draft a short dated entry from the issues' decisions, the stalls and the send-backs, each claim linking its issue or pull request.

You approve that entry, and a pull request adds it to the project's `docs/journey.md`; the first one creates the file when the project has none. How close you are to your subscription limits shows only in the dashboard's admin area, on Team and accounts, never on the journey page or in the repository. A project can turn the page off. The design is in [the dashboard design](../design/05-architecture/13-dashboard.md#journey-page).

## Where you can read it

On GitHub the page shows as it is. The project's published site carries a copy beside the highlights page, with the same chapter pictures and charts, and with the timeline drawn as a picture, because the site cannot draw the timeline itself.

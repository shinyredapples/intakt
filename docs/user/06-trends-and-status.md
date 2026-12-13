# 6. Trends and Status

*Chapter 6 of 9 in [the Intakt user guide](README.md).*

## A week later

Intakt has reviewed a dozen of your changes. A colleague asks whether the second reviewer earns its keep, and how long a review takes. Open **History** in the menu and its **Trends** sub-tab: Intakt has already counted.

## What Trends shows

![The Trends page in dark mode: the octopus beside "The Code reviewers found 15 of 15 planted defects, 3 false alarms in all 3 runs, measured, run of 2026-11-21"; four tiles: 1 pass, 4 to fix, 60 percent one reviewer only, 34 s time to verdict; below, the chart Catches by reviewer with bars per severity for Correctness and Security; a Demo review toggle at the top right](../assets/guide/trends.webp)

**The headline** at the top is the review bench result, such as "The Code reviewers found 15 of 15 planted defects", with the date of the run. It tells how well the Code reviewers did on a test with known answers.

**The tiles** each give one figure:

- **Passes:** review rounds started so far.
- **To fix:** P1 and P2 findings the owl kept.
- **One reviewer only:** the share of kept findings that no other reviewer of the same pass raised.
- **Time to verdict:** the median time from the start of a round to the owl's call.
- **Cost per pass:** the mean estimated cost of the rounds with a known price.

A tile appears only when there is a figure for it, never as a made-up 0. Point at a label, or reach it with the Tab key, to read more. Press Esc to close the explanation; focus stays on the label.

## The charts answer three questions

1. **Which reviewer finds what?** *Catches by reviewer* has one small chart per reviewer role, with a bar per urgency. The number in brackets counts the findings only that reviewer reported.
2. **What does the owl keep?** *Checked findings* counts the findings kept to fix, merged as duplicates, deferred and rejected. Only the owl's own calls count: a pass where the owl's answer could not be read is left out. Passes from before Intakt wrote this down are left out too.
3. **How busy were you?** *Passes and cost per day* appears once reviews ran on 3 or more days.

Each chart carries a chip that says whether its figures are counted or estimated.

## Leave the demo out

When you have played the demo run, a **Demo review** toggle sits at the top. Press it to count your own reviews only; again to bring the demo back.

## Up next: the rounds going on now

At the bottom of Trends, **Up next** lists the open review rounds, also before the first review and with the demo left out.

- **In progress:** rounds whose reviewers have started, with the reviewers that did.
- **Waiting to start:** rounds no reviewer has picked up yet. After them come pull requests the watcher queued that have not started yet, marked "Queued, not started yet".

Click a round to open its review page, which a queued pull request lacks until its round starts. With nothing going on, it says "Nothing running or queued.".

Trends stays current: **Up next** as rounds open and reviewers start, **Passes** and passes per day as one starts, the findings as the owl decides. The headline stays. Without live updates, reload.

## History: what changed and who changed it

Open `/history` to read the ledger as a table, newest first. Two sub-tabs above it, **Ledger** and **Trends**, switch between this page and Trends; press Tab to reach them and Enter to open one.

Each row has the time, the source (who made the change), what it was and its project, the change, and until when it holds. Where a value changed, the Change column shows it before and after; an expiry shows in the Until column when the change has one. A secret never shows, only its fingerprint.

Above the table, press a chip (such as **By Intakt** or **Limits**) to see only that kind, or type in **Filter by text**. The project filter at the top shows one project or all, and a reviewer's step counts for the project of its review; a row that belongs to no project shows under every project.

Add `?project=` and a project name to the address to open the page with that project chosen; choose **All projects** to clear only the project filter, while a chip or text you chose still applies. On a phone the top bar has no project filter, so the row of chips holds its own **Project** picker, which keeps your choice for the next page like the top bar's; each row lists its details one under the other.

While the page is open, each new change appears at the top of the table, and an empty page gets its table with the first one. A new row follows the project, chip and text you chose, and a project only a new row names is added to the project filter. Where the keyboard focus was, it stays.

A change the page missed shows when you reload. When live updates are not set up, the page shows what the ledger held when you opened it.

## Now: what is running right now

Open **Now** in the menu. The board's status line sums it up, such as "Running smoothly · 1 reviewer working" or "Quiet · nobody working".

![The board in dark mode: the sleeping octopus above the status line "Quiet, nobody working" with an arrow to the Status page, then the columns Waiting on you, In review and Done](../assets/guide/board.webp)

A small map above a wide board names the columns in view; click one to jump to it. A phone shows one column: tap its name above, or swipe. **Show more** opens the next page of the chosen project, or of all projects.

1. Click the status line.
2. The **Status** page lists every reviewer still at work, with its role, its change, its project and its round. One that started an hour ago or more is left out.
3. Click a lane to open the review it is working on.

When nobody works, it says "No reviewer is working right now: reviewers appear here while they review a change".

A build's card under Working now comes from the last step of the task's newest build run, and the board reads only that step, so it stays as quick however many earlier runs a task had. Right after an upgrade, or while an older release runs, the board reads every build step until the next build step is stored: it shows the same cards, only a little more slowly.

A "waits for its head" banner means a pull request waits for a fetch from its origin. Nothing failed. These banners read only each pull request's latest lines.

## When the Status page says new work is paused

When the disk of the mirrors folder, or of a mirror on its own disk, runs low on space or file slots (inodes), Intakt pauses new work. The Status page says which ran low, on which folder, and how much is left. Another folder you keep inside the mirrors folder is not measured.

To clear it:

1. Free space on that disk.
2. Reload the Status page: the line is gone.
3. Run again any mirror update or build step that was refused meanwhile, because it does not start by itself.

When the free space cannot be read, the page shows a red "Free disk space unknown" line instead, and a mirror update or build clone fails until it can be read.

## Projects: every project at a glance

To see how each project is doing, open **Projects** in the menu. Every project you configured or that has had a review gets one card.

1. Read the word under the name: **Running** while a review runs, **Quiet** when none does, **Failing** when the watcher keeps failing to start a review of one of its pull requests, followed by the reason.
2. Check the middle of the card: what the project has used so far (cost and tokens), how many of its reviews are running and checked, and, under Failing, how many of its pull requests keep failing and are still retried. A pull request can fail before any review of it starts.
3. On the right, see which changes are being reviewed now and how the last three decided ones ended. Click one to open its review.
4. An orange count means some of its reviews wait on you. Click it to open the board at its **Waiting on you** column. A pull request handed over to the Maintainer waits on the Maintainer, so it is not counted there.
5. Click the project's name to see all of its reviews. Point at a long name to read it whole.
6. Click **Open project page** to see the project on its own page. It shows its state, its Running, Checked and Failing counts, its open pull requests against its limit, its cost and tokens, each tier's model, the changes in review, how the last decided ones ended, and a link to all its reviews.

   The limit line says when expiring room let a new task start past the limit, until that build ends or a newer count is below the limit. The room is not measured yet, so not today.

   The Waiting on you count is on the card only. Click **Projects** in the breadcrumb to go back. Nothing can be changed from this page. A project named `.` or `..` has no **Open project page** link, because a browser drops those names from every address; its card still links to its reviews.

The cards and the project page update by themselves when a reviewer starts, when a round changes and when the watcher records a pull request's state. If the live connection is down, reload.

## Status for scripts

Your own scripts can ask the same question. The dashboard serves one JSON document at `/status`, for example <http://localhost:7781/status> on the demo. Inside the container, `php bin/console intakt:status --format=json` prints it too.

It lists the reviews in progress, the last outcome of each change and how many background jobs wait in each queue. It reads only Intakt's database, so it answers even when no worker runs. It never holds a secret. The fields are described in [status.schema.json](status.schema.json).

Next: [Keys, providers and costs](07-keys-providers-and-costs.md)

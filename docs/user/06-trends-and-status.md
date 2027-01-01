# 6. Trends and Status

*Chapter 6 of 11 in [the Intakt user guide](README.md).*

## A week later

Intakt has reviewed a dozen of your changes. A colleague asks whether the second reviewer earns its keep, and how long a review takes. Open **History** in the menu and its **Trends** sub-tab.

## What Trends shows

![The Trends page in dark mode: the octopus beside "The Code reviewers found 15 of 15 planted defects, 3 false alarms in all 3 runs, measured, run of 2026-11-21"; four tiles: 1 pass, 4 to fix, 60 percent one reviewer only, 34 s time to verdict; below, the chart Catches by reviewer with bars per severity for Correctness and Security; a Demo review toggle at the top right](../assets/guide/trends.webp)

**The headline** at the top is the review bench result, such as "The Code reviewers found 15 of 15 planted defects", with the date of the run. It tells how well the Code reviewers did on a test with known answers.

**The tiles** each give one figure:

- **Passes:** review rounds started so far.
- **To fix:** P1 and P2 findings the owl kept.
- **One reviewer only:** the share of kept findings that no other reviewer of the same pass raised.
- **Time to verdict:** the median time from the start of a round to the owl's call.
- **Cost per pass:** the mean estimated cost of the rounds with a known price.

A tile appears only when there is a figure for it, never as a made-up 0. Point at a label, or Tab to it, to read more. Esc closes the explanation; focus stays on the label.

## The charts answer three questions

1. **Which reviewer finds what?** *Catches by reviewer* has one small chart per reviewer role, with a bar per urgency. The number in brackets counts the findings only that reviewer reported.
2. **What does the owl keep?** *Checked findings* counts the findings kept to fix, merged as duplicates, deferred and rejected. Only the owl's own calls count: a pass where the owl's answer could not be read is left out. Passes from before Intakt wrote this down are left out too.
3. **How busy were you?** *Passes and cost per day* appears once reviews ran on 3 or more days.

A chip on each chart says whether its figures are counted or estimated.

## Leave the demo out

After the demo run, a **Demo review** toggle sits at the top. Press it to count your own reviews only; again to bring the demo back.

## Up next: the rounds going on now

At the bottom of Trends, **Up next** lists the open review rounds, also before the first review and with the demo left out.

- **In progress:** rounds whose reviewers have started, with the reviewers that did.
- **Waiting to start:** rounds no reviewer has picked up yet. After them come pull requests the watcher queued that have not started yet, marked "Queued, not started yet".

Click a round to open its review page, which a queued pull request lacks until its round starts. With nothing going on, it says "Nothing running or queued.".

Trends stays current: **Up next** as rounds open and reviewers start, **Passes** and passes per day as one starts, the findings as the owl decides. The headline stays. Without live updates, reload.

## History: what changed and who changed it

Open `/history` to read the ledger as a table, newest first. Two sub-tabs above it, **Ledger** and **Trends**, switch between this page and Trends; press Tab to reach them and Enter to open one.

History opens with the latest 250 entries. Choose **Older entries** to go back another 250 or **Latest entries** to return to the start. Filters apply to the current page. Choose **Load all entries** to filter the entire history. This can take longer on a busy installation.

Each row has the time, the source (who made the change), what it was and its project, the change, and until when it holds. Where a value changed, the Change column shows it before and after; an expiry shows in the Until column. A secret never shows, only its fingerprint.

Above the table, press a chip (such as **By Intakt** or **Limits**) to see only that kind, or type in **Filter by text**. The project filter at the top shows one project or all, and a reviewer's step counts for the project of its review; a row that belongs to no project shows under every project.

Add `?project=` and a project name to the address to open the page with that project chosen; choose **All projects** to clear only the project filter, while a chip or text you chose still applies. On a phone the top bar has no project filter, so the row of chips holds its own **Project** picker, which keeps your choice for the next page like the top bar's; each row lists its details one under the other.

While the page is open, each new change appears at the top of the table. A new row follows the project, chip and text you chose, and a project only a new row names is added to the project filter. The keyboard focus stays.

Reload to see a change the page misses. Without live updates, the page shows what the ledger held when you opened it.

## Now: what is running right now

Open **Now**. Its status line reads like "Quiet · nobody working". **Check times** list recent `check` durations. One over 17 minutes on main, or a pull request's last two measured commits, files or updates one issue. It names the slowest test files and says whether the gates' own tests ran, if known.

![The board in dark mode: the sleeping octopus above the status line "Quiet, nobody working" with an arrow to the Status page, then the columns Waiting on you, In review and Done](../assets/guide/board.webp)

Above a wide board, click a map piece to jump to its column. A phone shows one column: tap its name, or swipe. **Show more** opens the next page; the counts and Working now include every page. A live update returns to the first page and keeps **Show more**. The board also updates after a new commit, your approval or a measured check.

Working now shows a build until its newest try fails, finishes or asks you a question. An ended build's project stays in the filter.

1. Click the status line.
2. The **Status** page lists every reviewer at work, with its role, change, project and round, except one that started an hour ago or more.
3. Click a lane to open its review.

When nobody works, it says so.

"Waits for its head" is no failure. "Does not boot" stays until main boots; Intakt retries one silent timeout.
## When the Status page says new work is paused

When the disk of the mirrors folder, or of a mirror on its own disk, runs low on space or file slots (inodes), Intakt pauses new work. The Status page says which ran low, on which folder, and how much is left. Another folder inside the mirrors folder is not measured.

To clear it:

1. Free space on that disk.
2. Reload the Status page: the line is gone.
3. Rerun any mirror update or build step refused meanwhile: it does not start by itself.

When the free space cannot be read, the page shows a red "Free disk space unknown" line, and a mirror update or build clone fails until it can be.

## Projects: every project at a glance

Open **Projects** in the menu: every configured or reviewed project gets one card.

1. Read the word under the name: **Running** while a review runs, **Quiet** when none does, **Failing** when the watcher keeps failing to start a review of one of its pull requests, with the reason.
2. The middle shows cost and tokens so far, how many reviews are running and checked, and, under Failing, how many pull requests keep failing and are retried. One can fail before any review.
3. On the right, see changes in review and how the last three decided ones ended. Click one to open its review. **Green, verdict overdue** lists pull requests green for 20 minutes without the verdict Intakt owes them, and why.
4. An orange count means reviews wait on you. Click it for the board's **Waiting on you** column. A pull request handed to the Maintainer is not counted there.
5. Click the project's name for all its reviews. Point at a long name to read it whole.
6. Click **Open project page**: the card's figures, open pull requests against the limit, the landing slot's holder and queue, each tier's model and a link to all reviews.

   One pull request lands at a time: Intakt merges main in and waits up to 20 minutes for CI. Green, it lands, unless edited, commented on, protected, sent back or refused by a newer review. An eligible, unmoved branch is deleted.

   The limit line says when expiring room let a new task start past the limit, until that build ends or a newer count is below the limit. No weekly use is read yet, so not today.

   Only the card has the Waiting on you count. **Projects** in the breadcrumb goes back. Nothing can be changed here. A name with a `.` or `..` segment, such as `team/../alpha`, has no **Open project page** link; its card still links to its reviews.

Both pages update as reviews and pull requests change. Without live updates, reload.

## Status for scripts

Scripts read the same: `/status` on the dashboard (<http://localhost:7781/status> on the demo), or `php bin/console intakt:status --format=json` inside the container.

It lists running reviews, last outcomes, waiting jobs and CI `check` seconds, to compare with CI's time limit (`main_checks`: main's last ten runs; `pull_request_checks`: each open pull request's last five).

`overdue_green_heads` lists every project's [**Green, verdict overdue**](#projects-every-project-at-a-glance) pull requests and why, card or not. No secrets. Fields: [status.schema.json](status.schema.json).

Next: [Keys, providers and costs](07-keys-providers-and-costs.md)

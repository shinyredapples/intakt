# Steering Intakt

You steer Intakt from GitHub (labels and comments on issues and pull requests, from any device) or from the dashboard. This page lists every way to tell it what you want. Intakt is still being built, so this describes the decided design ([labels](../design/05-architecture/04-labels.md), [questions and steering](../design/05-architecture/05-questions-and-steering.md)).

**Who can steer:** only people with write access to the repository. A label or comment from anyone else is ignored, whatever it says. Bot accounts never steer, even with write access, except Intakt's own and that of the Maintainer, and those two only while they have write access themselves. How the maintainers of Intakt's own repository handle an issue or pull request from someone without write access today is in the [contributor guide](../../CONTRIBUTING.md#how-your-issue-or-pull-request-is-handled).

## Labels on a task

```mermaid
flowchart LR
  issue[An issue] -- "the eligibility label (and no idea)" --> eligible[Intakt may build it]
  issue -- idea --> discussion[For discussion only]
  eligible -- "priority:" --> order[Its place in the queue]
  eligible -- "model:" --> tier[Which AI model starts]
  eligible -- "review:" --> panel[Which reviewers]
  eligible -- "plan:" --> plan[Plan first or not]
```

| Label | What it does |
|---|---|
| the project's eligibility label (`intakt` by default) | Intakt may build this task |
| `idea` | for discussion only: Intakt never builds or plans it, even if the eligibility label is also set |
| `priority:urgent`, `high`, `normal`, `low` | its place in the queue; no label means `normal`. An urgent task may start even when the Developers are paused for review |
| `class:core`, `feature`, `tooling`, `process` | what kind of work it is; Intakt proposes one when it is missing |
| `model:strong`, `standard`, `light` | the AI model it starts on; Intakt can still move it up if it struggles |
| `plan:required`, `plan:skip` | the Tech lead writes a plan for your approval first, or skips it |
| `review:full` | all the Code reviewers, specialists included, on every round, even for small changes (not the Technical writer) |
| `review:<role>` | adds a specialist reviewer, for example `review:security` |
| `keep` | on a closed pull request: don't delete its branch |
| `hands-off` | you work on this issue or pull request yourself: Intakt stays off it |
| `take-over` | Intakt works on an issue or pull request it did not create |

To park an idea, label the issue `idea`; to turn it into work, remove `idea` and add the project's eligibility label (`intakt` unless the project names another).

Intakt also writes `status:` labels (`queued`, `building`, `in-review`, `waiting-on-you`, ...) so the issue list shows where each task stands. Those are for reading only: changing one does nothing, and Intakt puts it back.

## Taking an item over by hand and giving it back

Every issue or pull request has one driver: Intakt or you. Two labels switch it (planned, like the rest of this page; only people with write access count, and Intakt never adds or removes them itself):
- **To work on an item yourself,** add `hands-off`. This works on any issue or pull request, Intakt's own included, and beats every other label, even `urgent`. Intakt starts nothing on it. If a job is running, it stops at its next step, nothing it did after the label is published, and its unpushed work is saved rather than lost. Everything Intakt already knew about the item is kept. The rest of the project keeps going.
- **To give it back,** remove `hands-off`. Intakt takes the item as it now stands, tells the Developer what was committed by hand (to build on, not undo), and has every reviewer look at the whole thing once. Your hand-made commits do not use up a round of the review limit. A dependency bot's pull request (an automatic update of the packages your project uses) is the exception: removing `hands-off` from it gives the Developer nothing to work on. It simply goes back to the usual way such updates are handled: the bot itself brings it up to date, you approve it, and a failing check becomes a task of its own ([how](how-intakt-works.md#updates-from-a-dependency-bot)).
- **To hand Intakt something it did not create,** add `take-over` to the issue or pull request. A pull request someone else opened gets its review findings fixed by the Developer, then is reviewed and merged like Intakt's own. (Planned, like the rest of this flow: today Intakt refuses to push to a branch with an open pull request someone else opened, the check `refuseForeignChange`, so take-over will need its own way past that check.) If it comes from a fork Intakt cannot push to and is small enough to review, Intakt makes a new pull request that links the original, keeps each original author as a co-author, and leaves one comment on the original. Two kinds of pull request are not taken over. One that changes the protected rules: Intakt says so once, naming the files, and leaves it to you. And a dependency bot's: Intakt says so once, and the pull request stays on the usual way for bot updates (the bot keeps it up to date, you approve it, a failing check becomes a task of its own), so the Developer never edits it. A pull request someone else opened that is too big to review is not split until you add `take-over`; until then it gets one comment asking its author to split it. Your own too-big pull requests, and the Maintainer's, are split without the label ([how](how-intakt-works.md#when-something-gets-stuck)). An issue written by someone without write access becomes a task the same way; its text is still treated as information, never as orders, and if it is edited afterwards you add the label again.

Until `take-over` is built, outside work is handled this way ([contributor guide](../../CONTRIBUTING.md#how-your-issue-or-pull-request-is-handled)):
- An issue from someone without write access is not built as it stands. A maintainer opens a task of their own from it, with the issue's text copied between `<!-- external -->` and `<!-- /external -->`.
- A pull request from someone without write access, in a repository Intakt watches, is reviewed once the review lane admits its head (CI finished or pending 30 minutes), with no label. When that repository's CI skips its jobs on a fork's pull request, the skipped jobs count as green, so the review follows the approved run. The review only reads it (its code is never started), and a maintainer merges it by hand.

The Technical writer has its own trigger, the label `review:technical_writer` on a pull request: with it, the writer also reads changed reference and technical pages, not only the user guide, these guides and the README. A change with no changed page under `docs/` and no README still gets no writer, label or not, and `review:full` does not add it.

Until a dashboard button exists, the labels are the control.

## Checking which reviewers a change would get

Ask which reviewers a change would get, without model cost. Run `php bin/console intakt:review:panel <project> --lines=300 --path=src/Foo.php`, adding `--label=review:full` to see every Code reviewer the change could get. It lists the reviewers and the rule for agreeing. Extra reviewers for big or sensitive changes come from your configuration file. For now you type the size, paths and labels: Intakt does not yet read them from a pull request.

## Reviewing a head again

Intakt reviews each commit of a watched pull request once. When that review could not finish (the head shows an `error`, or never got a verdict), run `php bin/console intakt:review:retry <pull request address>` to review the same commit again. It refuses a commit that already has an approval, a request for changes or a question waiting for the owner, and it skips none of the usual checks, so it never approves anything by itself.

## Checking which model tier a build would get

Ask which tier (strong, standard or light) a build would start on, without model cost: `php bin/console intakt:build:tier <project> --label=model:light --path=config/gates/phpstan.neon` prints tier and reason (`default`, `label`, `sensitive-path`; `setback` and `confirmed-escalation` with `--setback` and `--change`). A sensitive path beats a `model:` label.

After the same P1 on a third head of `--change`, it prints an error until a judged review of a head first seen after that round lacks that P1. After the review budget handed the task to the Maintainer, it does until a review starts on a newer head. Full order: [which tier a build runs on](../user/README.md#which-tier-a-build-runs-on).

First builds and reworks use the labels' tier; no setback or escalation raises it yet.

## Lines in the task text

| Line | What it does |
|---|---|
| `Waits for #12` | don't start until #12 is done; a line inside an `<!-- external -->` block (text copied from outside) never counts (planned) |
| `Source: <branch>@<sha>` | build from an earlier piece of work (for a task split from a bigger change); counts only from someone with write access, and only when that commit is on that branch; a line inside an `<!-- external -->` block (text copied from outside) never counts |

## Answering a question

When a Developer needs a decision the task doesn't cover, it doesn't guess: it ends its build with a question, choices and a recommendation, which Intakt checks. Read it on the task's page or in the status. (Planned:) Intakt posts it on the issue, and your answer there becomes a decision in the task, which starts again.

A question from a rework of a sent-back pull request is stored with that pull request and the version (head) being fixed; a later rework whose build job succeeds clears it before pushing ([details](../reference/user-manual.md#reworking-a-sent-back-pull-request)).

## Changing course

- **On a task in flight:** comment on the issue with the new instruction. The task restarts with it (a limited number of times, so it can't loop).
- **Sending work back:** on the pull request, request changes in a review (or comment `changes <sha>`); your notes go to the Developer as findings, ahead of the reviewers'.
- **From the dashboard:** open the task's card to **stop** the job running now, **continue** it, or **send it back with a note**.
- **New work from the dashboard** *(planned)*: describe it in plain words in the **New task** box and pick the project; you approve the draft before it becomes an issue ([starting a task from the dashboard](a-tour-of-the-dashboard.md#starting-a-task-from-the-dashboard)).

## Approving

When something needs you, the dashboard's "Waiting on you" column says what to do. You are asked only about a version that passed review and CI; one sent back reaches you again as a new version once its fix passed. (Planned:) A decision only you can make, such as a new outside package, is asked once it shows up instead, and your answer holds for later versions that leave that part unchanged. The approvals are:

| What | How |
|---|---|
| merge a protected change | on the pull request, after Intakt's review: a comment `approve <sha>` naming that exact version (planned: an approving review) |
| an owner finding | `approve <sha>` after its review's comment |
| a plan, when plan approval is on | approve the plan comment on the issue |
| a CI change that could reach more than a throwaway machine | on the task's issue, where Intakt shows the whole change (a PNG, JPEG or GIF image whose contents match its format appears by its size and the ids of its two versions, not by its contents): a comment `approve <sha>` naming that exact version, before it is pushed (the command that asks you, `intakt:forge:push-approval`, is built, but `intakt:build:task`, which already pushes, does not call it yet) |

An approval names one exact version. If the change is pushed again, Intakt asks again (planned: an answer about a package or protected file carries over while that part is unchanged, and after a merge you approved past a limit such as secrets, a fix hitting the same limits in the same files does not ask again).

For a merge, a clean update from main that leaves the change identical keeps your approval; for a CI change before its push, every new commit (an update from main too) needs a new approval, and allowing the push never approves the merge.

## Pausing and priorities across projects

- **Pause** (`intakt:pause`) and **drain** (`intakt:drain`) start no builds; unlike a drain, a pause holds reviews. `intakt:resume`, `intakt:undrain` end each. Drain and undrain fail during a deploy (planned), which holds reviews from idle until both end. [Dashboard](a-tour-of-the-dashboard.md#pausing) pausing is planned.
- A drain held over two hours is a card on [Waiting on you](a-tour-of-the-dashboard.md#waiting-on-you).
- **Shares:** for now a share only decides which project gets a free build slot, counted in builds started this week; 0 keeps it out of build slots. Reviews and pausing open pull requests are not affected yet. The rest is planned ([several projects](several-projects.md)).

## Labels on a reviewed pull request

On GitHub, three labels steer a review. `review:full` asks for every Code reviewer the change could get, `review:technical_writer` asks for the Technical writer when your project has one and the change touches a docs page, and `model:<tier>` (`strong`, `standard` or `light`) sets the tier the reviewers start on. Code reviewers that need one strong reviewer keeps that reviewer strong. A reviewer also keeps its configured tier when your project maps the labeled tier to another provider than the reviewer's, or to no model, so a label never moves a reviewer to another provider. Only labels a person with write access applied, and still on the pull request, count. If Intakt cannot read the labels, none counts and the review runs with the configured Code reviewers. A review keeps the labels it started with.

When two values of one family (two `model:` labels, say) are present, the one applied last wins, and Intakt removes the other with a comment. If the pull request changed after Intakt listed it, Intakt removes nothing this time, so a label you just applied again stays. If you apply it again in the very moment of the removal, it is removed anyway (GitHub cannot remove a label only if it is unchanged); the comment then asks you to apply it once more, and that value counts. A `model:` label that names no tier steers nothing and never pushes out a valid one. This holds for the one-value families `priority:`, `class:`, `model:` and `plan:`; Intakt never removes `review:` labels or labels of your own, such as `area:docs`.

### The status label of a reviewed pull request

Intakt puts one status label on a reviewed pull request. `status:waiting-on-you` means you must decide now: a protected head awaits your approval, or a finding only you can settle is open on the current version. Your `approve <sha>` comment after Intakt's review moves both the label and its board card ([board](a-tour-of-the-dashboard.md#the-board)) on at the next watcher pass. Otherwise it is `status:in-review`. The label is read-only.

Intakt tries to write the label when a worker picks up the round's start message, and again right after publishing a verdict. If you change it, the first watcher pass that starts online and writes it puts it back; one that starts offline reconciles nothing.

A pass that finds another writer holding the lock, or cannot read the round, leaves the repair to a later pass. When a pass undid your change, it posts one comment saying so; a failed comment is not retried and can leave the repair unfinished until a later pass, which posts no comment.

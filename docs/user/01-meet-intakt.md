# 1. Meet Intakt

*Chapter 1 of 11 in [the Intakt user guide](README.md).*

## Your agent says it is done

It is late afternoon. Your coding agent has spent an hour on a change: a shipping cost by weight and a report of a customer's orders. It ends with a cheerful summary. The tests pass, it says, and everything is done.

Should you believe it? The agent wrote the code and also judged it. You could read every line yourself, but then why have an agent at all?

## What Intakt does in one review

Intakt gives your change to a small panel of AI reviewers, from different AI labs, and lets each one read it on its own. Then the Code reviewers' verdict step, the owl, goes through what they found and makes one short list of what to fix.

One review, from start to verdict:

1. **The change arrives.** A branch of a git repository and one sentence saying what it should do.
2. **The reviewers read it.** Each reviewer, the meerkat on the dashboard, reads the branch as it was when the review started, with read-only tools. When Intakt checked that exact version before pushing it, the reviewer is also told the check's result, so it does not run the check again.
3. **Every finding must quote the code.** Before the verdict step sees a finding, plain code checks that the code it quotes is really in the change. A finding about a name nobody wrote is dropped.
4. **The owl gives its verdict.** It sorts the findings into fix now, follow up later, or reject.
5. **You get one verdict.** Approve, changes, or blocked, with the list To fix.

![An earlier version of the review page, the Now box of a judged review: two reviewers, correctness on Opus from Anthropic and security on GPT 6.2 Sol from OpenAI, both asking for changes; in the middle the list To fix with two P1, two P2 and one P3 findings, each with its id and text; on the right the owl and "The judge's call: Changes requested, 5 findings to fix"](../assets/guide/verdict-now-box.webp)

*The demo's review of that shipping change: two labs read it, the owl kept five findings.*

## Why two labs and not one

Every model has blind spots, and a model from the same lab often shares them. Two reviewers from different labs disagree in useful ways. In the review above, each reviewer found things the other missed, and both caught the same command injection.

The verdict itself comes from plain code, never from a reviewer's wording. Your project's panel has a rule, such as "every reviewer approves" or "a majority approves", and Intakt counts the votes against it.

## Why the list is short

Reviewers like to talk. The owl's job is to keep only what matters for this change:

- **P1** must be fixed, **P2** should be. Every P1 and P2 finding that passed the quote check (for a finding that only says a PHP name, a file or a test is missing: that the head's code does not hold it) stays on the list, whatever the owl thinks of it, also when a reviewer marked it as a gap in a `bin/check` gate. A P3 marked that way goes to the follow-ups instead.
- **P3** is a small remark. It stays only when the owl marks it to fix now.
- When two reviewers report the same problem at the same place, the list shows it once.

So you read five findings instead of fifteen, and each one names a file and a line.

## How well it works

Intakt ships a review bench: small changes with planted defects. On 2026-11-21 a panel on Claude and GPT caught all 5 planted defects in each of 3 runs, 15 of 15. On low-cost open models it caught 11 of 15. The [bench page](../bench.md) shows how it was measured.

## What Intakt is not, yet

Today Intakt reviews branches of a local git repository, from the dashboard, the command line or your agent. It also watches pull requests on GitHub, reviews each new head once its CI passes or has been pending for 30 minutes (time waiting for a runner included), and lets you steer that review with labels ([Steering Intakt](../guide/steering-intakt.md#labels-on-a-reviewed-pull-request)).

It marks each reviewed pull request with a `status:in-review` or `status:waiting-on-you` label for reading only, and places its card on the board from the same status. A changed label is put back by the next watcher pass that writes it successfully.

Watching keeps working as your review history grows over months. Each watcher pass looks up only the pull requests it is checking, and the **Projects** cards it refreshes add up what each project used a slice at a time, so neither runs out of memory on a large history.

`status:waiting-on-you` and the Waiting on you column mean you must act on its current version now: a protected change needs only your approval, a review left a finding only you can settle (like evidence you provide), or its builder asked you a question. Once you approve the version or send it back, or a later build clears the question, the label and the card move on at the next watcher pass.

A pull request waiting for its builder, CI or the merge stays `status:in-review`.

When main fails the dependency audit and a pull request a build of Intakt opened passes it afterwards, Intakt adds the label `blocker` to that pull request and its task: it is likely the fix. Intakt reviews it first when a place is free. Hand it to landing yourself; it lands first. The label needs the GitHub App's `issues:write`, and one you add by hand changes no order and holds back no rework.

Intakt sees this in main's CI, or in two other pull requests failing the audit without touching dependency files or checks. Either way, it audits main and files one `blocker` issue, or records `unknown` if unable.

While such a fix is open, a pull request whose only failure is that audit is not sent back to its builder: it waits, because its own change did not cause the failure.

Once the fix merges, `intakt:build:rework` merges main into the pull request, so its checks include it. If the fix closes unmerged or anything else fails, it goes back as usual.

When only you can settle a finding, approve that version with a review or comment `approve <sha>`, also for later reviews. To send it back, request changes or comment `changes <sha>` with a note: it cannot land until you approve; the rework gets the note. For the Maintainer's own, `intakt:maintainer:sent-back` prints it. Edited comments never count.

Intakt also builds the tasks you label for it ([chapter 11](11-giving-intakt-a-labelled-share.md)). You can check one first: Intakt parks it with one comment when it is not ready ([Running one task](../guide/running-one-task.md#before-you-build-is-the-task-ready)).

The reviewers of a watched pull request read its title and description first, when its author has write access and its branch is in the project's own repository, then the instruction you set in the project's `watch` section.

A pull request opened by a GitHub App counts the same way when GitHub shows that the App itself pushed the latest commit to the project's repository, which needs write access. The same-repository rule applies to people and Apps alike: a pull request from a fork supplies neither title nor description, even when its author has write access. Otherwise the reviewers read only the instruction you set in the project's `watch` section ([User manual](../reference/user-manual.md#capability-tiers-per-project)).

When the reviewers read the title and description and you edit them later, Intakt reviews that version again. The list of open P2 findings Intakt writes there itself is no edit, also when an earlier review of the same version writes it.

A head whose CI fails, or whose changed project does not start, goes back without a review and stops counting as work that waits for a reviewer. The one exception is the dependency audit wait above. If its CI fails or it stops starting after its review started, the review's approvals are withdrawn.

A waiting head needs no push: Intakt reads it again once its CI ends.

A failure that is not the code's fault, such as a package registry out of reach or a runner that shut down, first gets its failed job run once more, and the head waits for it. A second failure goes back. A project whose failed CI another tool already reruns can switch this off (`rerun_transient_ci: false`); its failures then go back at once.

A head of a pull request into main that GitHub reports in conflict leaves the review queue without waiting for CI, because GitHub runs no pull request checks on it. A pull request Intakt built goes back to its builder to merge main. Any other pull request gets one comment naming the files both it and main changed, and is reviewed again once a new head is pushed.

When a task is handed to you, a fix for main stalls, Intakt files a security issue or a catch-up review fails three times, it notifies your phone once through [Home Assistant](../reference/user-manual.md#notices-on-your-phone), once set up. `php bin/console intakt:notifier:test` sends a test, or prints why it failed. None is resent; check **You** or GitHub.

Next: [The first five minutes](02-the-first-five-minutes.md)

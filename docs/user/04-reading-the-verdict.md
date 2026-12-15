# 4. Reading the verdict

*Chapter 4 of 9 in [the Intakt user guide](README.md).*

## The owl has spoken

The review page stops moving. The owl's card reads "Changes needed", with "5 to fix" in large type, an urgency bar and the counts in words under it (for example "2 urgent, 2 should fix, 1 nice to have").

One meerkat stands for each reviewer, labelled with its model's AI lab (or the model's id when Intakt does not know the lab) and marked with a check (approved) or a cross (changes needed); a reviewer without a verdict shows a dash and its status in words.

Under an approval, a line says how Intakt knows the reviewer read the change: "read the checkout" when it opened a file of the change, even in part, or "cited the change" when it named a line the change adds or removes. A Claude Code reviewer, and a Codex reviewer inside Intakt, read the checkout; a Codex reviewer in a review job cites the change. A reviewer with its own file tools shows no such line.

A review from before Intakt recorded the model labels each meerkat with the reviewer's tier instead, such as "Strong tier". Pointing at the label says "strong tier, model not recorded", and the **Full record** keeps the same words.

A line under the faces says whether the reviewers agree; it appears only when at least one reviewer gave a verdict. Below it the findings stand in three groups: Urgent, Should fix and Nice to have. This chapter reads the verdict with you.

## The verdict step's call

The owl's call is one of three outcomes:

- **Approve:** the panel's rule is met, for example every reviewer approved.
- **Changes:** a reviewer asked for changes, and at least one of its findings is on the list To fix.
- **Blocked:** no approval could be counted, for example because a reviewer failed or the round is a replay.

Plain code decides the outcome from the votes and the list, never from how a reviewer worded its answer. So a verdict of changes always names something to fix.

When the reviewers agree, the Code reviewers' verdict step needs no model call: every reviewer approves, or every reviewer raises the same urgent and should-fix findings. A nice-to-have (P3) still needs the model, even when every reviewer approves.

So does a finding not every reviewer raised. When the reviewers give the same decision, an urgent or should-fix finding every reviewer raised is on the list without the call, which gets only the P3 findings and the ones that remain unshared after the quote check. When their decisions differ, the call gets every finding the quote check kept. When the quote check keeps none, no model call runs.

## No verdict on a merged pull request

A pull request merged or closed before the review reads it or posts its verdict gets no comment or `intakt/review` status; the log says why ([details](../reference/user-manual.md#reviewer-for-loop-mode)).

## No verdict on an empty pull request

An open pull request whose diff is empty (no changes since its branch diverged from the target branch, for example an empty commit) gets no verdict either: no reviewer sees it, so no finding is raised against the change. Intakt records the head as failed with the cause `the review input is empty` (if the connection drops before it can record this, the head stays due and is retried once the connection returns), which is a problem with what was given to review, not with the change. Push a commit that changes something, or close the pull request ([details](../reference/user-manual.md#reviewer-for-loop-mode)).

## The list To fix

On the main view, each row is one thing to change. It sits in its urgency's group and shows only the finding's short title, with a small symbol for its kind (security, logic, no test, tidy-up or other), and the place. A finding recorded before titles and kinds were kept shows its first sentence and no symbol. On a desktop the three groups stand side by side; on a phone they stack, Urgent first. A group with nothing in it says "None". Press a row to open the finding's own page: the whole text, where it sits (the file as a few lines with the finding's line marked, or with no line marked and "Line not recorded" when the line is not known, and any code the reviewer quoted, as written; Intakt keeps no copy of the code itself, so it shows none), who reported it and how serious each reviewer found it, and the owl's call. **Back to the review** returns to the list.

![Five finding cards from the list To fix: F1, P1, the discount check changed from "amount >= 100" to "amount > 100", at src/discount.js:3, also reported as F6, Fix now; F2, P1, command injection through customerName and execSync, at src/report.js:4, also reported as F5 and F7, Fix now; F3 and F4, P2, new functions without tests; F8, P3, a base charge written twice in src/shipping.js:6, Fix now](../assets/guide/findings.webp)

The **Full record** lists the same findings as cards. Read a card from left to right:

1. **The urgency.** P1 must be fixed, P2 should be, P3 is a small remark.
2. **The id,** such as F1. It names this problem for the rest of the review.
3. **The text.** What is wrong, and often how to fix it.
4. **The place,** a file and a line, such as `src/discount.js:3`.
5. **Also reported as,** when another reviewer found the same problem at the same place. You fix it once. Each other id is listed once.
6. **The owl's call,** in plain words: **Fix now**.

Start with the P1 cards. In the demo, F1 brings back a discount bug and F2 lets a customer name run shell commands.

## Why every finding quotes the code

Reviewers sometimes report a problem in code that does not exist. Before the owl sees any finding, plain code looks for the names it quotes between backticks in the change. A finding whose quotes are all missing is dropped.

A dropped finding still shows, apart from the others, marked **Quote not found in the code**. Open its **Quoted code** to see what it quoted and the changed lines that come closest. File names, numbers and suggested-fix blocks are not checked.

A finding that only says a PHP name does not exist skips that check: if the head's code surely declares the name, the card reads **Refuted by the head's code** and it no longer counts.

## What the owl may drop, and what it may not

The owl marks each finding to fix now, to defer to a follow-up, or to reject. Its power has a limit: a P1 or P2 finding stays on the list whatever the owl marks it. Only a P3 leaves the list when the owl defers or rejects it.

A P3 finding a reviewer marks as a gap in a `bin/check` gate is never on the list: it goes to the follow-ups, even when the owl says to fix it now, and only a reject drops it. Those cards read **Dropped: deferred to a follow-up issue** or **Dropped: rejected or not marked by the Code reviewers' verdict step**.

A rejected finding is also remembered, when the project memory has an embedding model. Reviewers of later changes to that file are told it is settled and why, until it changes. A reviewer may raise it again to show the reason no longer holds.

## When the change is too long

A change over about 100 kilobytes is cut to fit a reviewer's prompt, with a note. A subscription reviewer (Claude or Codex) in a review job also gets the whole change as a file, named in the note.

An approval counts only when the job's record shows one whole read of that file; otherwise it is `blocked` with `cut-approval`.

## The next pass keeps the ids

You fix F1 and F2, commit to the branch and press **Start round 2**. The path grows: Pass 1, Fix, Pass 2.

In the second pass, every reviewer is shown the findings still open, with their ids. The Technical writer is shown only open findings on docs pages. It marks fixed ones as resolved and the rest as repeats, under the same id. So F2 is F2 in every round.

Missing work your Decisions move to a named later issue stays a follow-up on every commit until the change adds it or drops or changes that number. A decision inside a code example moves nothing. A bug stays a finding ([details](../reference/user-manual.md#asking-a-model-for-a-verdict)).

From round two on, a new P1 or P2 is lowered to P3, unless the reviewer marks it a regression or names a requirement it breaks.

From the second reviewed commit, an approval beside a request for only P2 or P3 fixes approves, unless a finding is tagged security, data loss or concurrency; the open P2s are listed.

A change gets three reviewed commits, five while a tagged finding is open. When a commit at that budget is sent back, a tagged P1 a test proved goes to the Maintainer; any other send-back is recorded as fit to merge, yet still sent back (planned: merged with one follow-up).

## The rest of the page

The **Full record** link at the bottom of the main view opens the rest of the page:

- **Timeline** lists every round. The newest checked round starts open; older ones fold to one line.
- **Reviewers** in each round shows each reviewer's model, outcome and number of findings, and how an approval was proved.
- **Tokens and cost** shows what the round used. Chapter 7 explains the figures.
- **Live log** keeps what each reviewer read and said.

Next: [Let your agent drive](05-let-your-agent-drive.md)

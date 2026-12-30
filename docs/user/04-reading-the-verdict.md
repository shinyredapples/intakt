# 4. Reading the verdict

*Chapter 4 of 11 in [the Intakt user guide](README.md).*

## The owl has spoken

The review page stops moving. The owl's card reads "Changes needed", with "5 to fix" in large type, an urgency bar and the counts in words under it (for example "2 urgent, 2 should fix, 1 nice to have").

One meerkat stands for each reviewer, labelled with its model's AI lab (or the model's id when Intakt does not know the lab) and marked with a check (approved) or a cross (changes needed); a reviewer without a verdict shows a dash and its status in words.

Under an approval, a line says how Intakt knows the reviewer read the change: "read the checkout" when it opened a file of the change, even in part, or "cited the change" when it named a line the change adds or removes. A Claude Code reviewer, and a Codex reviewer inside Intakt, read the checkout; a Codex reviewer in a review job cites the change. A reviewer with its own file tools shows no such line.

A review from before Intakt recorded the model labels each meerkat with its tier instead, such as "Strong tier".

A line under the faces says whether the reviewers agree, once at least one has given a verdict. Below it the findings stand in three groups: Urgent, Should fix and Nice to have.

## The verdict step's call

The owl's call is one of three outcomes:

- **Approve:** the panel's rule is met.
- **Changes:** a reviewer asked for changes, and at least one of its findings is on the list To fix.
- **Blocked:** a reviewer failed, its findings were dropped, the round is a replay, or approvals missed quorum. A comment says why only when no reviewer gave a verdict or dropped findings are the reason, naming each.

Plain code decides the outcome from the votes and the list, never from a reviewer's wording.

When the reviewers agree, the Code reviewers' verdict step needs no model call: all approve, or all raise the same urgent and should-fix findings. A nice-to-have (P3) still needs the model, even when every reviewer approves.

So does a finding not every reviewer raised, or one about a line in a file your change does not touch. With the same decision, any other urgent or should-fix finding every reviewer raised is listed without the call, which gets the rest. When decisions differ, it gets every finding the quote check kept. With none kept, no call runs.

## No verdict on a merged pull request

A pull request merged or closed before its verdict is posted gets no comment or status; the log says why. An empty diff is a failed input, not a finding ([details](../reference/user-manual.md#reviewer-for-loop-mode)).

## When posting fails

Intakt reposts a refused verdict after 5, 15 and 45 minutes, then hourly, until posted or the head is replaced. A restarted review resumes likewise ([details](../reference/user-manual.md#reviewer-for-loop-mode)).

## Handed to the Maintainer

A loop change then shows the `intakt/review` error starting "Review cycles used up (4 of 4)" or "Change over the review size limit (216370 of 200000 characters)", and a comment saying the same ([details](../reference/user-manual.md#reviewer-for-loop-mode)).

## The list To fix

On the main view, each row is one thing to change. It sits in its urgency's group and shows only the finding's short title, with a small symbol for its kind (security, logic, no test, tidy-up or other), and the place. A finding recorded before titles and kinds were kept shows its first sentence and no symbol. On a desktop the three groups stand side by side; on a phone they stack, Urgent first. A group with nothing in it says "None". Press a row to open the finding's own page: the whole text, where it sits (the file as a few lines with the finding's line marked, or with no line marked and "Line not recorded" when the line is not known, and any code the reviewer quoted, as written; Intakt keeps no copy of the code itself, so it shows none), who reported it and how serious each reviewer found it, and the owl's call. **Back to the review** returns to the list.

![Five finding cards from the list To fix: F1, P1, the discount check changed from "amount >= 100" to "amount > 100", at src/discount.js:3, also reported as F6, Fix now; F2, P1, command injection through customerName and execSync, at src/report.js:4, also reported as F5 and F7, Fix now; F3 and F4, P2, new functions without tests; F8, P3, a base charge written twice in src/shipping.js:6, Fix now](../assets/guide/findings.webp)

The **Full record** lists the same findings as cards. Read a card from left to right:

1. **The urgency.** P1 must be fixed, P2 should be, P3 is a small remark.
2. **The id,** such as F1. It names the problem for the whole review.
3. **The text.** What is wrong, often with a fix.
4. **The place,** a file and a line, such as `src/discount.js:3`.
5. **Also reported as,** when another reviewer found the same problem at the same place. You fix it once.
6. **The owl's call,** in plain words: **Fix now**.

Start with the P1 cards.

## Why every finding quotes the code

Reviewers sometimes report nonexistent code. A finding is dropped when the change holds none of the names it quotes between backticks.

A finding may also quote the file it names. In a file your change does not touch, the owl keeps it, even a P1 or P2, only when your change makes that line wrong. An old defect there becomes a follow-up and never blocks you.

A dropped finding shows apart, marked **Quote not found in the code**. Its **Quoted code** shows its quotes and the closest changed lines. File names, numbers and suggested-fix blocks are not checked.

A finding that only says a PHP name, file or test is missing skips that check: if the head surely holds it, the card reads **Refuted by the head's code** and it stops counting.

## What the owl may drop, and what it may not

The owl marks each finding to fix now, to defer to a follow-up, or to reject. Its power has a limit: a P1 or P2 stays listed whatever the owl marks it, unless it is about a line your change did not touch. Otherwise only a P3 leaves the list when the owl defers or rejects it.

A P3 finding a reviewer marks as a gap in a `bin/check` gate is never on the list: it goes to the follow-ups, even when the owl says to fix it now, and only a reject drops it. Those cards read **Dropped: deferred to a follow-up issue** or **Dropped: rejected or not marked by the Code reviewers' verdict step**.

A rejected finding is also remembered, when the project memory has an embedding model. Reviewers of later changes to that file are told it is settled and why, until it changes.

## When the change is too long

A change over about 100 kilobytes is cut to fit a reviewer's prompt. A Claude or Codex reviewer in a review job gets it as a file.

Its approval counts after it reads that file whole. A Codex reviewer inside Intakt must read each changed file whole, so no text file over 100 kilobytes. Otherwise: `cut-approval`.

## The next pass keeps the ids

You fix F1 and F2, commit to the branch and press **Start round 2**. The path grows: Pass 1, Fix, Pass 2.

In the second pass, each reviewer judges what changed since the commit it last reviewed, and sees its own earlier verdict and the findings still open, with ids (the Technical writer: only those on docs pages). It marks fixed ones resolved, the rest repeats: F2 stays F2.

Missing work your Decisions move to a named later issue stays a follow-up on every commit until the change adds it or drops or changes that number. A decision inside a code example moves nothing. A bug stays a finding ([details](../reference/user-manual.md#asking-a-model-for-a-verdict)).

From round two, a new P1 or P2 drops to P3, unless marked a regression or naming a requirement it breaks.

From the second reviewed commit, an approval beside a request for only P2 or P3 fixes approves, unless a finding is tagged security, data loss or concurrency; the open P2s are listed.

A change gets three reviewed commits, five while a tagged finding is open. If the last is rejected, a tagged, proven P1 goes to the Maintainer. Otherwise Intakt merges it automatically, or sends it back if it can't. Approving it settles findings only you can. Once landed, **Reviews** lists it; that review's open findings become one follow-up, unless your project then names another repository ([details](../reference/user-manual.md#reviewing-a-branch)).

To stop it, comment `changes <sha>`; any unread comment or edit also does.

## The rest of the page

The **Full record** link at the bottom opens the rest of the page:

- **Timeline** lists every round. The newest checked round starts open; older ones fold to one line.
- **Reviewers** in each round shows each reviewer's model, outcome and number of findings, and how an approval was proved.
- **Tokens and cost** shows what the round used. Chapter 7 explains the figures.
- **Live log** keeps what each reviewer read and said.

Next: [Let your agent drive](05-let-your-agent-drive.md)

# 3. Your first real review

*Chapter 3 of 11 in [the Intakt user guide](README.md).*

## From a recording to the real thing

The replay convinced you enough to try. Now Intakt reviews the same sample change live, on models you pay for, and you watch the reviewers work. The sample is already set up: a small repository, a branch with planted mistakes, and a panel of two reviewers.

## Choose a key

A live review calls AI models, so Intakt needs one key. Any one of these works:

- an Anthropic API key,
- an OpenAI API key,
- a Hugging Face token with only the permission "Make calls to Inference Providers".

The calls are billed to whoever owns the key. With one key, both reviewers come from that company. With a Hugging Face token, both go through Hugging Face but run on models from two different AI labs. Chapter 7 says more about mixing providers.

## Add the key in the setup wizard

1. Open <http://localhost:7781/setup?step=3>, step 3 of the setup wizard, **Add an AI account**.
2. Paste the key and press **Keep the key**.
3. Intakt asks the provider one tiny question with the key. Only a key the provider accepts is kept, and the step says what happened.
4. Restart Intakt so it uses the key:

   ```
   docker compose restart intakt
   ```

The page never shows the key again, only its provider and at most its last four characters. If you prefer a file, copy `.env.dist` to `.env.local` and put the key there instead.

A restart while a review runs usually costs its reviewers only the restart: the next start hands their messages back, and the reviewers usually start again at once (a reviewer stopped a second time is blocked). There are exceptions:

- A reviewer that was running during the first update to this release waits once, up to an hour, because the earlier release did not record which message it took.
- A reviewer whose worker was killed before it took its lock or during a keepalive waits for the 90-minute transport timeout.
- A reviewer whose message was taken by a worker of an earlier release that did not date its locks also waits for the 90-minute transport timeout, because the next start cannot tell that worker was killed.
- A worker that stops while the containers keep running is different too: its reviewer waits until 90 minutes have passed since its message's latest delivery time.

See [Restarts and the queue](../reference/user-manual.md#restarts-and-the-queue).

![The "First review" part of the setup wizard's last step: the line "No review has run yet: start the review of the change sample-change of the sample project", a Start the first review button and the note "Two reviewers read the sample change; its live page opens"](../assets/guide/first-review-button.webp)

## Start the review

1. Go to step 5, **Ready to start** (<http://localhost:7781/setup?step=5>).
2. Under **First review**, press **Start the first review**.
3. The live review page opens.

Prefer the terminal? `docker compose exec intakt php bin/console intakt:demo` runs the same review, names the reviewers it is waiting for, and prints the outcome, the list of things to fix and the address of the review in the dashboard. Its `probes: unavailable` line (`unavailable` in JSON) is expected: the demo has no container engine, so reviewers read the change and run nothing.

If the provider rate-limits the review, it stops within seconds with "The AI provider is busy" and exit code 1: try again in a few minutes, or add a key for another provider.

On an install with a container engine set (`INTAKT_CONTAINER_ENGINE`), Intakt runs a small probe of its own, the canary, at the commit it just reviewed, through your project's `bin/probe`. First `composer install` runs with network; then the probe itself runs offline. The line then starts one of two ways, and the JSON output (`--format=json`) gives the value in brackets as `probes`:

- `probes: available, the canary probe passed` (`available`): the probe path works for this commit, so each Claude Code or Codex reviewer in its review job (bar the Technical writer) can run small probes there, up to 10 runs and 300 seconds per review. A finding a reviewer proves with a probe shows that probe and its output, as Intakt recorded it. A reviewer with a spent budget or a failed canary gets no output.
- `probes: unavailable, the canary probe failed` (`canary_failed`): something in the path is broken, for example `bin/probe` is missing on main, `composer install` fails, or the app does not answer. It is never counted as a finding against the change. Run `php bin/probe tests/Probe/<a small script>.php` in your project to see why.

## What you see while it runs

The top of the page tells the story so far. Under the title comes the task sentence, then a path from **Pass 1** to **Merge**, where the meerkat stands on the pass that is being read. The rounds, tokens and estimated cost are in the **Full record**, which a link at the bottom of the page opens.

On a phone, a long model name in the cost wraps beside the word "Cost:", and the word stays whole.

![An earlier version of a live review page: "Review of sample-change in sample", the task sentence, the meerkat on Pass 1 of the path to Merge, the line with 1 round and 0 tokens so far, a Stop button, and the Now box: 0 of 2 reviewers finished, correctness on Kimi K3.1 Pro and security on DeepSeek V4 Pro both running, "No finding is open" under To fix, and the owl with "The judge has not judged this round yet"](../assets/guide/review-running.webp)

While the round is in review, a box headed **Now** has three parts:

- **Reviewers** counts who has finished and shows each reviewer's role, model and state.
- **To fix** stays empty in a first round until the Code reviewers' verdict step has run; on a later pass it shows the findings of the last checked round that are still open.
- **The Code reviewers' verdict step**, beside the owl, says it has not run for this round yet.

To watch more, open the Full record: its live log shows each reviewer at work, the files it reads, the searches it runs, and finally its verdict and one line per finding.

The live log shows `[redacted]` in place of a recognized credential (a known token or key format) in a searched text or a path. The summary's list of files read does the same for a path.

A reviewer's heading, its role and model, appears with that reviewer's first live update: a tool call, streamed text, an answer or a retry notice. When a reviewer is asked again, the new try's text replaces the old one and the heading already shown stays as it is; a reload shows the model of the latest try. Everything else updates by itself without a reload. A reviewer that runs in a review job shows no live updates yet.

## While you wait

On the board, the sample change sits in **In review** while the panel reads it. On an older 4-core desktop, the demo review took 42 seconds to its verdict (median of ten runs). A provider under load can take longer.

On the default SQLite database, a reviewer may wait a moment before it starts while another job saves its work. It starts once that save is done; you do not need to do anything.

Before starting a review, the watcher checks the size of the whole change. It counts changed lines of code and changed words in prose, in characters, allowing for moved text. If that count exceeds the project's review size limit (200,000 characters by default), the head goes to the Maintainer for a split. A change exactly at the limit still fits. See the user manual for [`review_size_limit`](../reference/user-manual.md#the-review-size-limit).

If you change your mind, the **Stop** button beside the title asks the running reviewers to stop. On a phone, Stop sits under the review path. Press it twice: the first press asks you to confirm.

On a pull request, a newer push ends the round as well. A page you left open then says **Blocked** and its Stop goes away, without a reload. In the Full record, a reviewer still at work keeps its **Stop this reviewer** button until it ends. If an open page still shows **Stop** after its round ended in another way, or **Stop this reviewer** after that reviewer finished, a press stops nothing.

## When the owl is done

The Now box goes, and the owl's card and the things to fix take its place. The card gives the owl's call, such as "Changes needed", with "5 to fix". Below it, the findings stand in three groups, **Urgent**, **Should fix** and **Nice to have**, one row each with its short title (its first sentence for an older finding) and its file and line. The rows are the list where your next half hour goes; each one opens its finding's own page.

Where Intakt also comments on a GitHub pull request, an issue of another project named in that comment shows as code, not as a link, so nothing appears on that issue's page ([details](../reference/user-manual.md#references-to-other-projects-in-what-intakt-posts)).

Next: [Reading the verdict](04-reading-the-verdict.md)

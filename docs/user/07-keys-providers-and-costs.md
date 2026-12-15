# 7. Keys, providers and costs

*Chapter 7 of 9 in [the Intakt user guide](README.md).*

## Whose models, and whose bill

Your first live review ran on one key. Now you want the real setup: two labs on every change, and a cost figure you can show your manager. This chapter covers where keys go, how a project picks its models, and how Intakt counts the money.

## The providers Intakt knows

| Provider | What it is | What it needs |
|---|---|---|
| `anthropic` | Claude through the API | `ANTHROPIC_API_KEY` |
| `openai` | GPT through the API | `OPENAI_API_KEY` |
| `openai_compatible` | any endpoint that speaks the OpenAI API, Hugging Face among them | `OPENAI_COMPATIBLE_BASE_URL` and `OPENAI_COMPATIBLE_API_KEY` |
| `claude_code` | a reviewer or the verdict step on a Claude subscription | `CLAUDE_CODE_OAUTH_TOKEN` |
| `codex` | a reviewer or another caller on a Codex subscription; needs `codex` installed in Intakt's container (see below) | a login file, see the reference |

A provider without its key is switched off, and Intakt still starts. Step 3 of the setup wizard, **Add an AI account**, lists each one, for example: Provider "openai" is disabled: set OPENAI_API_KEY to enable it.

![Step 3 of the setup wizard, "Add an AI account", on an install with no key: a field to paste a key, then four lines saying the anthropic, openai, openai_compatible and claude_code providers are disabled and which variable enables each, and the Back, Skip and Keep the key buttons](../assets/guide/add-a-key.webp)

## Where a key goes

Keys never go into a committed file. Put them in one of these places:

1. **The setup wizard,** for your first key: paste it on step 3, **Add an AI account**. It is checked with the provider before it is kept.
2. **`.env.local`,** for everything else: copy `.env.dist` to `.env.local` and fill in the variables above.
3. **Symfony secrets,** for example `php bin/console secrets:set ANTHROPIC_API_KEY`.

A key in `.env.local` or in the secrets always wins over one kept from the setup wizard. Restart Intakt after you add or change a key.

## Two labs, one Hugging Face token

A Hugging Face token (`HF_TOKEN`) is the cheapest way to get two labs. In the container, Intakt hands it to `openai_compatible` with the Hugging Face router, unless you set that provider's own variables. The demo then runs `correctness` on Kimi K3.1 Pro and `security` on DeepSeek V4 Pro.

The demo also pins each model at a second company behind the router and uses it when the first company rate-limits the model.

Two separate providers are stronger, though. One token is one outage, one rate limit and one bill. With `HF_TOKEN` and an Anthropic key, correctness stays on Anthropic and security moves to Kimi.

A model name on the router can end in a routing policy such as `:fastest` or `:cheapest`. The router then picks the company that runs each call, so a rate limit on that model pauses only the account, not one company behind the router.

## Tiers: how a project picks its models

A project never names a model per reviewer. It maps three tiers to a provider and a model each:

- **strong,** usually your most capable model,
- **standard,** a mid-range model,
- **light,** a small model; the owl runs on it.

Each reviewer names a tier. So one changed line moves every reviewer on that tier to a newer model. Use the newest model of each maker for reviews; the example configuration names the ones the project recommends today. The tiers live in the project file ([chapter 9](09-running-it-for-a-team.md#your-project-and-its-panel) says which file that is).

## When a build runs long

A build past its allowance may go on while it makes progress. Two limits stop it even then: the runaway ceiling for one build, and the per-task total across its continuations. A stopped build keeps its commits, and they are checked and pushed like any other.

Intakt watches a running build. One over its allowance with no progress for the idle limit is stopped. Progress is a commit that changes content (not only spaces, blank lines or line breaks), or a command of the Developer's still running, such as a long test run.

One that goes round in circles is stopped at once: the same command and result four times in a row, the same error three times, or two different actions taking turns six times. A long test run is never one. The ledger names the pattern, as no progress.

The ceiling and the per-task total stop builds on Intakt's clock: one build after 55 minutes, a task at its total time. You can set the limits ([user manual](../reference/user-manual.md#the-build-limits)).

The ledger line of a stopped build's job step names why, also when the job then fails at its end (say, Docker failed). Intakt confirms a stop from what the job handed back; if the runner fails first, no cause is recorded.

To see what Intakt reads from a finished build, run `intakt:build:run -v`. It prints, marked untrusted, the tokens of its usage file and a fingerprint of what its commits changed (an empty commit, or one changing only whitespace, does not change it). Failing tests cannot be seen from outside yet ([user manual](../reference/user-manual.md#the-observed-figures)).

## What a build spent

A Claude subscription does not tell Intakt, but the build hands back a small file, `usage.log`: only the token counts of each of its messages. The file is written while the build runs, so a build that is stopped still hands back what it spent until then.

1. After each build, Intakt reads that file in a locked-down process and writes its counts into the build's ledger line.
2. The file is the build's to write, so a file too big, or with no counts or broken ones, gets a reason instead of a number, never a zero.
3. To check a kept file, run `intakt:build:usage <log>` ([details](../reference/user-manual.md#what-a-build-spent)).
4. Its `context` shows the first turn's size and largest tool results ([details](../reference/user-manual.md#what-fills-a-builds-context)).

## When a provider says "slow down"

When a provider limits a call, the account that made it cools down until the reset time the provider sent, at most one day and at least one second. For a router model such as `moonshotai/Kimi-K3.1-Pro:deepinfra`, only that router provider cools; the account does when that pause cannot be saved.

Before the answer's first chunk, the call moves at once to the next ranked account of the same provider, never to another provider's; `intakt:team` shows that hand-off. A streamed answer cut off later is not continued.

With no free account, a fallback of the same model at another router provider answers first, then the first free substitute listed. With all substitutes out, the review ends blocked; with none named, the reviewer waits out the reset. When no pause can be saved, it waits even with substitutes.

The ledger names a fallback's model and the one it stood in for ([details](../reference/user-manual.md#more-than-one-account-of-a-provider)).

## Reading the cost

Every review page shows the tokens and the cost of each round. The cost is an estimate: Intakt multiplies the tokens by the prices you set, in US dollars per million tokens.

1. Open the project file ([chapter 9](09-running-it-for-a-team.md#your-project-and-its-panel)).
2. Under `budget.prices`, add each model with its `input` and `output` price.
3. Optionally set `budget.price_date`, the day you read the prices, in quotes. If you read them on different days, use the earliest.
4. Run `php bin/console cache:clear`.

The tokens table splits the prompt's cache tokens. **Cache read** and **Cache write** are the ones the provider named as such; **Cached** is the rest it did not tell apart. Optional `cache_read` and `cache_write` prices apply to the first two, and the cached figure costs the `input` price.

The page then shows a figure, an **estimated** label and the price date. A model without a price makes the cost read "unknown, no price for" that model, never a partial sum. A call still running or cut off counts the same way: with no price for its model the round's cost is unknown, otherwise it adds nothing. The demo brings its own list prices, dated 2026-11-13, the earliest day any of them was read.

## Checking what is in force

You raised a ceiling in the project file and want to know whether Intakt took it.

1. Open **Settings** in the dashboard's menu (under **More** on a phone).
2. Find the row, such as **Weekly ceiling**. It shows the value Intakt runs with and where it comes from: "Default", "Project file" or "Config".
3. Still the old value? Run `php bin/console cache:clear` and reload.

The page changes nothing itself: each row says how to change it today, or that it is not built yet.

## Running on a subscription

A reviewer, or the owl, can run on a Claude subscription through the `claude` command-line tool. Create the token with `claude setup-token` and store it as `CLAUDE_CODE_OAUTH_TOKEN`. A Codex subscription works through the `codex` tool.

Some callers run inside Intakt's own process: the owl (the judge, `light` tier), sizing (`standard`) and the escalation review (`strong`), and a reviewer when no container engine is set. At start, Intakt checks the tool of every tier that such a caller uses on `claude_code` or `codex`. If that tool cannot run in Intakt's container, the start stops, and the log names the project, the tier and the tool.

The image ships `claude` but not `codex`. So a tier mapped to `codex` with such a caller needs `codex` installed in the container. Calls of reviewers in review jobs are not checked, so they alone never stop the start. Today the three callers above cover all three tiers, though, so any tier on `codex` needs it. The [reference](../reference/user-manual.md#capability-tiers-per-project) shows the message and how to run the check by hand.

A subscription reviewer's approval counts only when it shows it read the change (a Codex one names a changed line); otherwise it is blocked. A Claude or job reviewer is asked again first.

Which plans may be used this way is the vendor's decision: read its terms, and use an API key when in doubt.

The [complete reference](../reference/user-manual.md#configuring-providers-and-api-keys) has every variable, several accounts per provider, substitutes and subscription limits.

Next: [When something goes wrong](08-when-something-goes-wrong.md)

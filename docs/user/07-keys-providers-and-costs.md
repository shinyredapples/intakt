# 7. Keys, providers and costs

*Chapter 7 of 11 in [the Intakt user guide](README.md).*

## Whose models, and whose bill

Your first live review ran on one key. Now you want the real setup: two labs on every change, and a cost figure you can show your manager.

## The providers Intakt knows

| Provider | What it is | What it needs |
|---|---|---|
| `anthropic` | Claude through the API | `ANTHROPIC_API_KEY` |
| `openai` | GPT through the API | `OPENAI_API_KEY` |
| `openai_compatible` | any endpoint that speaks the OpenAI API, Hugging Face among them | `OPENAI_COMPATIBLE_BASE_URL` and `OPENAI_COMPATIBLE_API_KEY` |
| `claude_code` | a reviewer, the verdict step or a build on a Claude subscription | `CLAUDE_CODE_OAUTH_TOKEN` |
| `codex` | a reviewer, another caller or a build on a Codex subscription | a login file, see the reference |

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

Each reviewer names a tier. So one changed line moves every reviewer on that tier to a newer model. Use each maker's newest model for reviews; the example configuration names today's. The tiers live in the project file ([chapter 9](09-running-it-for-a-team.md#your-project-and-its-panel)).

## When a build runs long

A build past its allowance may go on while it makes progress. Two limits stop it even then: the runaway ceiling for one build, and the per-task total across its continuations. A stopped build's commits are checked and pushed like any other.

Intakt watches a running build. One over its allowance with no progress for the idle limit is stopped. Progress is a commit that changes content (not only spaces, blank lines or line breaks), or a command of the Developer's still running, such as a long test run.

One that goes round in circles is stopped at once: the same command and result four times in a row, the same error three times, or two different actions taking turns six times. A long test run is never one. The ledger names the pattern, as no progress.

The ceiling and the per-task total stop builds on Intakt's clock: one build after 55 minutes, a task at its total time. You can set the limits ([user manual](../reference/user-manual.md#the-build-limits)).

A stopped build's ledger line names why, also when its job then fails. If the runner fails first, no cause is recorded.

A Codex build reports no usage or progress yet. So it is never stopped for no progress or for going in circles; only the clock limits stop it.

`intakt:build:run -v` prints, marked untrusted, what Intakt reads from a finished build: its usage file's tokens and a fingerprint of what its commits changed. Failing tests cannot be seen from outside yet ([user manual](../reference/user-manual.md#the-observed-figures)).

## What a build spent

A Claude subscription does not tell Intakt, but the build hands back `usage.log`, the token counts of each of its messages, written as it runs, so a stopped build still hands back what it spent. A Codex build hands back no such file yet.

1. After each build, Intakt reads that file in a locked-down process and writes its counts into the build's ledger line.
2. A file that is too big, or has no counts or broken ones, gets a reason instead of a number.
3. To check a kept file, run `intakt:build:usage <log>` ([details](../reference/user-manual.md#what-a-build-spent)).
4. Its `context` shows the first turn's size and largest tool results ([details](../reference/user-manual.md#what-fills-a-builds-context)).

## When a provider says "slow down"

When a provider limits a call, its account cools down until the reset, between one second and one day. For a router model such as `moonshotai/Kimi-K3.1-Pro:deepinfra`, only that router provider cools.

Before the answer's first chunk, the call moves to the provider's next account; `intakt:team` shows it. A later cut isn't continued. A Claude [build](../reference/user-manual.md#a-build-at-a-limit) moves likewise, even if cooldown or recording fails; a Codex build ends there.

With no free account (Codex ones need a login file), a fallback of the same model at another router provider answers first, then the first free substitute listed, unless a rejection stands. A substitute's verdict counts fully; the reviewer [catches up](../reference/user-manual.md#substitutes) after merging, shown on **Reviews**. With all out, the review ends blocked; with none, the reviewer waits out the reset.

The ledger names a fallback and the model it replaced ([details](../reference/user-manual.md#more-than-one-account-of-a-provider)).

When Claude rejects a build's login and answers no later request, its account pauses one minute, reported once. Builds started meanwhile use another. Renew it: later ones retry it.

## Reading the cost

Every review page shows the tokens and the cost of each round. It counts only that round's calls, however long your install has run. The cost is an estimate: Intakt multiplies the tokens by the prices you set, in US dollars per million tokens.

1. Open the project file ([chapter 9](09-running-it-for-a-team.md#your-project-and-its-panel)).
2. Under `budget.prices`, add each model with its `input` and `output` price.
3. Optionally set `budget.price_date`, the day you read the prices, in quotes. If you read them on different days, use the earliest.
4. Run `php bin/console cache:clear`.

The tokens table splits the prompt's cache tokens. **Cache read** and **Cache write** are the ones the provider named as such; **Cached** is the rest it did not tell apart. Optional `cache_read` and `cache_write` prices apply to the first two, and the cached figure costs the `input` price.

The page then shows a figure, an **estimated** label and the price date. A model without a price makes the cost read "unknown, no price for" that model, never a partial sum. A call still running or cut off counts the same way: with no price for its model the round's cost is unknown, otherwise it adds nothing. The demo brings its own list prices, dated 2026-11-13.

## Checking what is in force

Did Intakt take a ceiling you raised?

1. Open **Settings** in the dashboard's menu (under **More** on a phone).
2. Find the row, such as **Weekly ceiling**. It shows the value Intakt runs with and where it comes from: "Default", "Project file" or "Config".
3. Still the old value? Run `php bin/console cache:clear` and reload.

Each row says how to change it today, or that it is not built yet.

## Running on a subscription

A reviewer, the owl or a build can run on a Claude subscription through the `claude` tool. Create the token with `claude setup-token` and store it as `CLAUDE_CODE_OAUTH_TOKEN`. A Codex one uses the `codex` tool.

A build's commands cannot read the login, but can use your account while it runs ([how builds sign in](../guide/running-one-task.md#how-a-build-signs-in)). A Codex build shows no usage or progress yet, and a limit ends it.

Each start checks each tier's tool where it runs and stops, naming project, tier and tool, when missing. Intakt's image ships `claude`, not `codex`, so a `codex` tier used in Intakt needs it installed ([details](../reference/user-manual.md#capability-tiers-per-project)).

A job reviewer whose Codex login ends early or cannot renew gets a fresh one and tries once more.

A subscription reviewer's approval counts only when it shows it read the change (a Codex one names a changed line); otherwise it is blocked. A Claude or job reviewer is asked again first.

The vendor decides which plans allow this: read its terms, and use an API key when in doubt.

The [complete reference](../reference/user-manual.md#configuring-providers-and-api-keys) has every variable, several accounts per provider, substitutes and subscription limits.

Next: [When something goes wrong](08-when-something-goes-wrong.md)

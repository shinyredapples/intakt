# 9. Running it for a team

*Chapter 9 of 9 in [the Intakt user guide](README.md).*

## From your laptop to your team

Your team saw the Trends page and wants Intakt on its own repository, with its own panel. This last chapter shows the pieces you set once: the project, its panel, the keys of a team, and where the team-scale runbooks live.

## Your project and its panel

The demo's sample project was set up for you. Your own project lives in the project file: the file `INTAKT_CONFIG` names, or `config/intakt.yaml` when that variable is not set. Under `docker compose`, `INTAKT_CONFIG` names `/app/var/data/intakt.yaml` on the data volume, so editing `config/intakt.yaml` in your clone changes nothing there.

The dashboard's **Add a project** (on the Projects page, or "add" in the search) walks through the same steps by mouse or keyboard: it checks the repository address, shows which watched projects fail to boot, and checks a weekly share and an issue label. It keeps nothing yet, so a project and its `weekly_share` ([orders build slots](../reference/user-manual.md#the-weekly-share)) go in the project file below.

This chapter's commands run on an install started from a clone with PHP, not in the demo container: the container sees only its data volume, never a repository on your machine, and Intakt must be able to read the repository it reviews.

1. Copy `config/intakt.example.yaml` to `config/intakt.yaml`, or to the file `INTAKT_CONFIG` names.
2. Under `projects:`, give your project a name and map its three tiers to models ([chapter 7](07-keys-providers-and-costs.md#tiers-how-a-project-picks-its-models)).
3. In its `review:` section, list the reviewers: each has a role, a tier, a provider, a prompt and a budget.
4. Choose the panel's rule with `quorum`:
   - `all`: every reviewer approves,
   - `majority`: more than half approve,
   - `one-strong-plus-one`: at least two approve, one of them a strong reviewer.
5. Run `php bin/console cache:clear`.

Optional `rules` add reviewers to a bigger change or to sensitive paths, for example a security reviewer for anything under `config/`.

To have the Technical writer read your documentation, add a `technical_writer` entry under `review:` ([user manual](../reference/user-manual.md)). Once it joins a change, that change needs its approval as well as the reviewers' quorum.

Step 4 of the setup wizard, **Check the project** (<http://localhost:7781/setup?step=4>), shows each project Intakt has read with its reviewers, and whether its main branch failed to boot.

Reviewer conversations, and the transcripts Claude Code and Codex save for resuming after outages, hold your code. Intakt keeps a conversation 30 days after its last message (longer while its round is open, at most an hour per reviewer plus one for the verdict step) and a transcript 30 days after its file last changed. A run every ten minutes deletes both.

The number of days is `retention.conversation_days` in Intakt's installation-wide config file, `config/intakt.yaml` (or the file `INTAKT_CONFIG` names; see `config/intakt.example.yaml`). It applies to every project; set it to `forever` to keep them all ([the reference](../reference/user-manual.md#how-long-conversations-are-kept)). On an install from a clone, the cleanup runs only while a scheduler worker runs: keep `php bin/console messenger:consume scheduler_retention` running beside the `async` worker.

The same file can hold a `composer_policy` section: `trusted_vendors` (default `symfony` and `doctrine`, each written without a slash) and `package_types` (default `library`, `symfony-bundle` and the Symfony AI component types). They tell Intakt which Composer changes are routine and which need your decision. `php bin/console intakt:dependencies:decide <project> <head>` shows that decision for one head, compared with where the branch left main. It lists each new package once, in name order; the build loop starts holding a head on it in a later task. The section applies to every project, a list you set replaces its default, and a value Intakt cannot accept (a vendor name Composer would refuse) stops it from starting.

![Step 4 of the setup wizard, "Check the project": "1 project is configured", then "sample: Code reviewers" with its reviewers, correctness on the strong tier and security on the standard tier, both on anthropic, and "sample: no failed boot of main recorded"; below, the Back, Run again and Continue buttons](../assets/guide/add-a-project.webp)

## Check the panel, then review

Before you spend a token, see which panel a change would get:

```
php bin/console intakt:review:panel <project>
```

Then review a branch of your local repository:

```
php bin/console intakt:review <branch> --project=<project> --task="..."
```

The task is one sentence saying what the branch should do. The reviewers read a snapshot of the branch's head, so you can keep working in your checkout meanwhile. The command needs running workers (`php bin/console messenger:consume async`).

## Use it in scripts

`intakt:review` ends with an exit code a script can test: `0` approve, `10` changes, `11` blocked, `1` wrong input or configuration. Add `--format=json` for one JSON document, described in [review-output.schema.json](review-output.schema.json).

## Several keys of one provider

A team often has more than one key per provider, say a personal and a team key. List them under `accounts:` in your order of preference:

```yaml
accounts:
    anthropic: [default, team]
```

The `team` account reads `ANTHROPIC_API_KEY_TEAM`. Before each model call Intakt looks at how much room each subscription account has left, from the usage it last measured for that account alone. An account that a recent reading shows at its five-hour or weekly ceiling, or that is cooling down, is left out, and the call goes to the account whose window resets soonest. An account without a recent reading (older than 30 minutes, or none) is tried only after every account with a recent reading, even if its old reading showed a ceiling, and an API-key account only after every subscription account with room. Your order breaks a tie. When every account is left out, no call starts: the reviewer moves to a substitute you listed for its tier, or else waits until the first account can start again: its reset (the later reset when both its five-hour and weekly windows are at their ceiling; a five-hour window that is below its own ceiling and held back only because the week is being used up too fast is free again as soon as the week has gone on far enough to allow its use, or at the weekly reset or its own reset if one of those comes first) or the end of its cooldown, and the later of the two for an account that is both at a ceiling and cooling down. To see the order Intakt would pick on a given day, add `rank` steps to a day replay (`intakt:budget:replay`, see the user manual). When a call is refused after it started, for example by a rate limit, the reviewer moves to the next account as before.

Open **Team** in the dashboard's menu (in the bottom bar on a phone) to see each account once with its state and the roles it serves, as Developer or reviewer. Each measured window shows as a bar; an API key shows its estimated cost today and this week, or "unknown".

`php bin/console intakt:team` prints the accounts, states and roles. Below them, one line per provider shows which account the last call started on and why each other was left out, until when; when no account could start, it names the earliest reset. A last line shows the newest call that moved off one of its accounts, why, and which account took it.

## Who can open the dashboard

The dashboard has no login. By default it answers only on `localhost` ([adding a name](../reference/user-manual.md#behind-a-reverse-proxy)), and `compose.yaml` publishes its port on loopback only. Published elsewhere, it serves anyone who reaches it. Keep it on your machine, or behind your own access control.

## Running Intakt's own CI on your machines

A copy of the Intakt repository can run its CI on your own runner: set the repository variable `CI_RUNS_ON` to its labels. The runner must be ephemeral: one job per clean machine, without network access to your other machines.

A push to main that passed with the same tree as this repository's pull request into main only saves caches.

Nightly, or on demand, full CI checks main. A nightly failure opens or updates the issue "Nightly CI failed on main".

Steps: [Running Intakt's CI on your own runner](../reference/self-hosted-ci.md).

## Pausing, draining and deploying

You steer the whole install from its console:

- `bin/console intakt:pause` stops new builds and new reviews until `intakt:resume` (running ones finish); add `--until=2026-12-24T18:00` (UTC) and it ends by itself then.
- `bin/console intakt:drain` stops new builds until `intakt:undrain`; reviews go on. A drain left on for two hours sends you a notice.
- `bin/console intakt:drain --wait -- <your deploy command>` deploys safely: Intakt stops new builds and new reviewers, waits until nothing runs (at most an hour), runs your command once, stops anything it left running and lets work go on again. If something still runs after an hour, your command does not run.
- Only one deploy runs at a time: a second one is refused. A deploy still running keeps its drain, also through `intakt:undrain`. If your deploy replaces the process that started it, `intakt:undrain` lets work go on at once instead of two hours later.
- `bin/console intakt:budget:override <account> <window> <percent> <until>` lets one account use more (or less) of a window until the moment you give, for example `intakt:budget:override claude_code five-hour 95 2026-12-24T18:00`.

Details: [the complete reference](../reference/user-manual.md).

## Moving a project over from another build loop

A runbook moves a project from an earlier build loop to Intakt, and back. It needs Intakt to build tasks on its own, so it cannot run on the current code. Read it in [the takeover runbook](../reference/takeover.md).

## What comes next

Reviewing and posting on GitHub are planned, and so is Intakt building tasks itself. Part of the build lane is in place: Intakt saves where each task stands, so a restart does not lose it, and gives each free build slot its next task. A pause or a drain stops new slot assignments; a slot already occupied stays occupied until its build ends. Nothing runs a build yet. [The plan](../plan.md) shows the order.

## The end of the day

You started the morning with an agent that said "done". You end it with a panel from two labs, an owl that keeps the list short, and an agent that runs the loop for you and stops by clear rules. Every detail you skipped today waits in the [complete reference](../reference/user-manual.md).

Next: back to [the user guide](README.md)

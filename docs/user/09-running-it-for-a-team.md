# 9. Running it for a team

*Chapter 9 of 9 in [the Intakt user guide](README.md).*

## From your laptop to your team

Your team saw the Trends page and wants Intakt on its own repository, with its own panel. This last chapter shows what you set once: the project, its panel and a team's keys.

## Your project and its panel

The demo's sample project was set up for you. Your own project lives in the project file: the file `INTAKT_CONFIG` names, or `config/intakt.yaml` when that variable is not set. Under `docker compose`, `INTAKT_CONFIG` names `/app/var/data/intakt.yaml` on the data volume, so editing `config/intakt.yaml` in your clone changes nothing there.

The dashboard's **Add a project** (on the Projects page, or "add" in the search) walks through the same steps: it checks the repository address, shows which watched projects fail to boot, and checks a weekly share and an issue label. It keeps nothing yet, so a project and its `weekly_share` ([orders build slots](../reference/user-manual.md#the-weekly-share)) go in the project file below.

The release image ships `claude`, not `codex`; job containers need folders [at the same path](../reference/user-manual.md#running-intakt-in-docker-with-job-containers).

This chapter's commands run on an install from a clone with PHP, not in the demo container.

1. Copy `config/intakt.example.yaml` to `config/intakt.yaml`, or to the file `INTAKT_CONFIG` names.
2. Under `projects:`, give your project a name and map its three tiers to models ([chapter 7](07-keys-providers-and-costs.md#tiers-how-a-project-picks-its-models)).
3. In its `review:` section, list the reviewers: each has a role, a tier, a provider, a prompt and a budget.
4. Choose the panel's rule with `quorum`:
   - `all`: every reviewer approves,
   - `majority`: more than half approve,
   - `one-strong-plus-one`: at least two approve, one of them a strong reviewer.
5. Run `php bin/console cache:clear`.

Optional `rules` add reviewers to a bigger change or to sensitive paths, for example a security reviewer for anything under `config/`.

To have the Technical writer read your documentation, add a `technical_writer` entry under `review:` ([user manual](../reference/user-manual.md)). Once it joins a change, that change needs its approval too.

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

The `team` account reads `ANTHROPIC_API_KEY_TEAM`. Before each model call Intakt looks at how much room each subscription account has left, from the usage it last measured for that account. An account that a recent reading shows at a ceiling, or that is cooling down, is left out, and the call goes to the account whose window resets soonest.

An account without a reading from the last 30 minutes comes after every account with one, even if its old reading showed a ceiling, and an API-key account after every subscription account with room. Your order breaks a tie.

When every account is left out, no call starts: the reviewer moves to a substitute you listed for its tier, or waits until the first account can start again, at its reset or the end of its cooldown; with both, at the first moment after the cooldown that its ceiling allows.

To let an account at its ceiling go on for a while, raise that ceiling until a time you choose with `intakt:budget:override` (see the user manual). An override that frees the account and runs for at least 5 minutes also ends a budget back-off; a crash back-off still holds every start until it ends.

The weekly pace looks at all your accounts together, so a five-hour window held back only by that pace is free at the first moment Intakt would let it start.

To see the order Intakt would pick on a given day, add `rank` steps to a day replay (`intakt:budget:replay`, see the user manual). When a call is refused after it started, for example by a rate limit, the reviewer moves to the next account as before.

Open **Team** in the dashboard's menu (in the bottom bar on a phone) to see each account once with its state and the roles it serves, as Developer or reviewer. Each measured window shows as a bar; an API key shows its estimated cost today and this week, or "unknown".

`php bin/console intakt:team` prints the accounts, states and roles. Below them, one line per provider shows which account the last call started on and why each other was left out, until when; when no account could start, it names the earliest reset. A last line shows the newest call that moved off one of its accounts, why, and which account took it.

## Who can open the dashboard

The dashboard has no login. By default it answers only on `localhost` ([adding a name](../reference/user-manual.md#behind-a-reverse-proxy)), and `compose.yaml` publishes its port on loopback only. Published elsewhere, it serves anyone who reaches it. Keep it on your machine, or behind your own access control.

## Running Intakt's own CI on your machines

A copy of the Intakt repository can run its CI on your own runner: set the repository variable `CI_RUNS_ON` to its labels. The runner must be ephemeral: one job per clean machine, without network access to your other machines.

A push to main whose tree already passed as a pull request only saves caches.

Nightly, or on demand, full CI checks main. A nightly failure opens or updates the issue "Nightly CI failed on main".

Steps: [Running Intakt's CI on your own runner](../reference/self-hosted-ci.md).

## Moving a project over from another build loop

A [runbook](../reference/takeover.md) moves a project from an earlier build loop to Intakt, and back. It needs Intakt to build tasks on its own, so it cannot run on the current code.

## Holding work

`intakt:pause "tomorrow 08:00"` (UTC) holds builds and reviews; `intakt:drain` holds builds and merges, letting running builds finish. `intakt:resume`, `intakt:undrain` end each; undrain keeps a running deploy's drain until it ends or is killed ([details](../reference/user-manual.md#draining-and-undraining)).

A drain held over two hours puts a card on **You**: check whether its update stalled ([details](../reference/user-manual.md#the-dashboard)).

## What comes next

Reviewing and posting on GitHub are planned. Intakt keeps each task's state across restarts (each Docker-backed start removes [job containers](../reference/user-manual.md#job-containers) a restart left), gives each free slot its next task and queues its build ([Running a build](../reference/user-manual.md#running-a-build)). A pause or drain stops new slot assignments. Freeing slots, also one whose build never got queued, is planned ([the plan](../plan.md)).

A start also gives back to the queue the messages that workers of the earlier start were handling, before new workers start, so that work resumes at once; the cleanup of job containers still runs only on a Docker-backed start. A reviewer's message still waits 90 minutes ([Restarts and the queue](../reference/user-manual.md#restarts-and-the-queue)).

## The end of the day

You started the morning with an agent that said "done". You end it with a panel from two labs, an owl that keeps the list short, and an agent that runs the loop for you and stops by clear rules. Every detail you skipped today waits in the [complete reference](../reference/user-manual.md).

Next: back to [the user guide](README.md)

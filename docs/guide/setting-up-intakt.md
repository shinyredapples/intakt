# Setting up Intakt

This page explains what happens when you install Intakt, and what changes when you add it to a project you already have or start a new one. Intakt is still being built, so this describes the decided design ([setup](../design/05-architecture/11-setup.md), [new and existing projects](../design/05-architecture/12-new-and-existing-projects.md)).

## Installing

Intakt is one container, and Docker or Podman is all you need: the image ships everything else ([requirements](../architecture/requirements.md)). You start the container and open the dashboard, where the setup wizard at `/setup` walks you through five steps.

The five steps (Repository, GitHub App, AI account, Check, Ready) can be opened today, but the actions that save things are still planned: the wizard does not keep the repository address, its app button does nothing yet, and a kept key is the one part of step 3 that works. For now you create the GitHub App yourself and give Intakt its identity through three environment variables: `GITHUB_APP_ID`, `GITHUB_APP_INSTALLATION_ID` and `GITHUB_APP_PRIVATE_KEY` ([the user guide](../reference/user-manual.md) explains each). The planned flow of the whole wizard:

```mermaid
flowchart TD
  run[Start the container] --> open[Open the dashboard]
  open --> repo[1. Enter your repository]
  repo --> app[2. Create Intakt's own GitHub identity<br/>one click to confirm]
  app --> ai[3. Add your AI accounts]
  ai --> read[4. Intakt reads your project]
  read --> defaults[5. Confirm the proposed defaults]
  defaults --> go[It starts on tasks labeled intakt]
```

There is no login, password or setup code: by default the dashboard's port is published on the computer's loopback address only, so only someone at the computer Intakt runs on can open it, and whoever can open it can use it; publish it on another address and anyone who reaches that address can use it too ([steering budgets and pauses](a-tour-of-the-dashboard.md#steering-budgets-and-pauses)). The wizard goes straight to:

1. **Your repository:** paste its address; Intakt detects GitHub or Gitea.
2. **Its own identity:** Intakt creates a GitHub App that acts as itself, never as you, so its comments and your approvals can always be told apart. It is installed only on the repositories you choose, with the narrowest permissions. You confirm once; you never hand Intakt a personal token. Before its first call to GitHub, Intakt reads the App's installation back and refuses to go on if its permissions or repositories differ from what you configured, naming the difference.
3. **AI accounts:** for each subscription, paste its long-lived token (Intakt shows the command that creates it) or log in where the AI company has no such token; or paste an API key. You can add more than one account per company ([accounts and costs](accounts-and-costs.md)).
4. **Reading the project:** see below.
5. **Defaults:** one Developer, at most two finished changes waiting for review, the label `intakt`. Everything ends up in one config file you can edit later.

A new project starts with the smallest team: the Tech lead, the Developer, the Code reviewers and the Maintainer, nothing more. The Designer, the Security engineer and the AI engineer are opt-in per project, off until you turn one on, and so is every tool they need (security scanners, accessibility and page-quality tools, a scan of the running app); the wizard proposes none of them (planned, [details](../design/05-architecture/11-setup.md#the-starting-team)). Without the Security engineer, every change to the project's protected files comes to you.

## When something does not work

Start here, also when the dashboard does not open. In the folder with Intakt's `compose.yaml`, run `docker compose exec intakt php bin/console intakt:doctor`. It checks that the web server answers, its workers and figures, the live-update hub, the background workers and the GitHub App connection (read-only, with no GitHub App set it passes), and prints one line for each: `pass`, or `fail` with what to do next.

When Intakt runs its jobs in Docker containers, it also checks that Docker can see each job folder at the same path, one line per folder; without job containers it says it skips this.

The only thing it leaves behind is the image of the program that limits which sites a job can reach, which it builds when Docker does not have it yet. It ends with an error code when any check fails, so a script can use it too. [When something goes wrong](../user/08-when-something-goes-wrong.md) lists more cases.

Intakt stops right at start, and its log names a project, a tier and `claude` or `codex`? The judge, sizing and the escalation review run inside Intakt, so a tier on `claude_code` or `codex` needs that tool in Intakt's container, and every start checks it. The image ships `claude`, not `codex`: install the missing tool there, or map the tier to another provider.

If the log says the tool is not in the build manifest of the review image, the tier is used only by reviewers in review jobs, and the tool is missing from the review image's tool list instead. `php bin/console intakt:ai:check-startup-clis` checks again without a restart ([details](../reference/user-manual.md#capability-tiers-per-project)).

## Adding Intakt to a project you already have

Intakt looks at what your project already uses, says how sure it is, and asks you to confirm each item:

| It looks at | To learn |
|---|---|
| package files (`composer.json`, `package.json`, `go.mod`, ...) | the languages and tools, and their versions |
| a devcontainer, `Dockerfile` or compose file | the environment to build in, used as it is |
| your CI setup | the commands CI already runs, and the services tests need (databases, caches) |
| task runners (`Makefile`, scripts, `bin/check`) | the one command that checks everything |
| agent instructions (`AGENTS.md`, `CONTRIBUTING.md`, ...) | your conventions, passed to every Developer and protected from changes |

Then it **runs your checks once on main**. If main is already failing, it tells you and doesn't start building, because no change could pass. A project without tests isn't an error: Intakt proposes a minimal check, and optionally a first task "add a check command and CI".

## Starting a new project

An empty repository starts with a foundation before any features:

```mermaid
flowchart LR
  spec[1. You describe the project] --> found[2. A foundation build:<br/>skeleton, checks, CI, conventions]
  found --> approve[3. You approve the foundation<br/>once, explicitly]
  approve --> plan[4. Intakt drafts a plan:<br/>milestones and tasks]
  plan --> edit[You edit and approve it]
  edit --> loop[The loop starts on the tasks]
```

The checks the foundation creates become **protected**: you approve them once, and from then on no Developer can weaken them ([why](why-the-ai-cant-wreck-your-project.md)).

## The smallest setup

One subscription and one modest machine is enough. This part is planned, not built yet. Intakt looks at what the install has each time it starts work, and with one account it runs one Developer and one reviewer. It does not run two builds at once, because one build can need about 5 GB of memory. A change to protected files, a security-relevant change or a large change gets a second review by another model of the same vendor; a change that only touches docs or tests gets one review, because there is no second company to ask. Tasks that would be big are split earlier, because redoing a large change costs the most.

Intakt works out how many Developers and reviewers fit each time it starts work, so adding an account or memory is picked up on its own; a second account from another company brings back the second reviewer from that company. Only if you want more than that default do you raise the numbers yourself. See [accounts and costs](accounts-and-costs.md#the-smallest-setup).

## Updating

New versions install themselves safely (planned): in a normal update, Intakt checks the new version beside the old one while work goes on, tries it on one build slot first, then moves the other slots over at once. In a normal update, a running job finishes on the version it started on, so no slot waits, and new work stops only for one restart of a few seconds. Only a version that says it needs a drain makes work wait: one that changes how jobs talk to Intakt or how they are kept apart lets the running jobs finish, restarts, and only then checks itself and tries one slot (going back to the old version if that fails), and one that changes stored data so the old version could not read it pauses all work. Updates that are not urgent wait for the update windows you set; an urgent one (a security fix, or a fix for something that stops work) and a version you pick yourself install right away. If anything fails, it rolls back and tells you; only when such a data-changing update fails after work has resumed can it not go back, so work pauses until a newer version fixes it ([draining](the-engine-room.md#draining-and-updates)).

# Writing a plugin

Intakt connects to the outside world through **plugins**: small classes behind small interfaces. To add a forge, an AI company or a notifier, you write one plugin; nothing else in Intakt changes. Intakt is still being built, so the interfaces below are sketches from the design ([details](../design/05-architecture/02-plugins.md)); they become real with the tasks that need them.

## The kinds of plugin

```mermaid
flowchart LR
  core[Intakt's core] --> forge[Forge plugin<br/>GitHub, Gitea]
  core --> vendor[Vendor plugin<br/>an AI company]
  core --> gate[Gate plugin<br/>the project's check]
  core --> source[Work source plugin<br/>where tasks come from]
  core --> notifier[Notifier plugin<br/>where notices go]
```

| Kind | What it must do | Built in for v1 |
|---|---|---|
| **Forge** | list work, read an issue, open or update a pull request, read CI status, merge, comment | GitHub, Gitea |
| **Vendor** | run a build, run a review, report usage, report prices and limits | Claude Code, Codex, an OpenAI-compatible API |
| **Gate** | name the steps of the check and the hosts its downloads come from (built); name the files a dependency install depends on, a probe that prints the platform the install runs on, how to install from them cleanly apart from the files made from the project's own code (refusing a project whose install could not be shared safely), and the install a check runs when it has no shared install (built; a check uses the dependency install when it has no saved one for the same lock files); name the files it protects (planned) | PHP: `composer install` and `bin/check --fast --skip=tests`, or the project's own command (`make check`, ...) |
| **Language** | decide whether a change to the package files is routine or needs the owner (built); compare two versions of a file without comments, set the memory limit of a job's processes (planned) | PHP: Composer's `composer.json` and `composer.lock` |
| **Work source** | say which tasks are eligible, and in what order | forge issues with a label, with `Waits for #n` |
| **Notifier** | deliver a notice and report whether it arrived, as a `Delivery` (built; the shared `intakt:notifier:test` command sends the test notice through it) | Home Assistant (built); browser push, ntfy, webhook, email (planned) |

## How a plugin fits in

A plugin is its own module in `src/Plugin/<Kind>/`, listed in `config/modules.php`. The rest of Intakt only ever sees the plugin's kind's **contract** (its interface and the typed objects it passes), never the plugin's own classes, and the `architecture` gate enforces that.

```mermaid
flowchart LR
  usecase[A use case in Intakt] -- "only the contract" --> contract[Forge contract]
  contract -. implemented by .-> gh[GitHub plugin]
  contract -. implemented by .-> gt[Gitea plugin]
  contract -. implemented by .-> yours[Your plugin]
```

## Steps

1. **Pick the kind** and read its contract under `src/Plugin/<Kind>/Contract/`.
2. **Create the module** `src/Plugin/<YourName>/`, with the implementation in `Infrastructure/`, and register it in `config/modules.php`.
3. **Implement the contract** following [`AGENTS.md`](../../AGENTS.md): final classes, typed objects across the boundary (no array shapes, arrays of scalars or untyped arrays; a `list` of objects or enums, or a map of them keyed by string, is fine), time only through the clock, no state kept between requests.
4. **Make it selectable in config**, so an owner can choose it per project.
5. **Test it offline:** a plugin's tests never call the real service. Use recorded responses, or a scripted stand-in for an AI model (see the vendor tests), and test the failure paths: a rate limit, a timeout, a bad answer.
6. **Document it:** a section in `docs/user/` (how to set it up), and a line in [what Intakt connects to](what-intakt-connects-to.md).

## Rules every plugin keeps

- **It never decides what may be approved or merged.** That stays in Intakt's core, behind the protected rules.
- **Secrets stay in the orchestrator.** A plugin reads its credentials from Intakt's configuration; jobs never see them.
- **It fails clearly.** An error the service reports becomes a typed error Intakt can act on (for example "rate limited, retry after 40 seconds"), never a silent empty result.
- **Vendor plugins describe their models** (cost class, and what each is good at: building, reviewing, quick sorting), so Intakt can choose without code specific to that company.
- **Notifiers never carry secrets and never approve anything.**

# Goals and non-goals

## Goals

1. **Anyone can run it.** One container image, one command, a first-run wizard. No host scripts, no hand-made users, no systemd units.
2. **Modular.** Forges, AI vendors, gates and work sources are plugins behind small interfaces.
3. **Efficient.** Idle costs nothing: no polling model agents (the cheap forge poll is plain code), no long-lived model sessions. Each job is one short-lived container.
4. **Uses the capacity it has.** It knows each vendor's limits (subscription windows or API spend), measures what is left, and plans model choice and pace to end each window near its ceiling, not far below it.
5. **Safe by construction.** A Developer can never push, sign, merge or read secrets. What it hands back is checked in a clean place before anyone trusts it.
6. **Visible.** A dashboard shows what each lane is doing, what it costs, and what needs a human.

## Non-goals (v1)

- Multi-tenant hosting. One install serves one owner, possibly several projects later.
- Its own model hosting. Vendors are reached through their own CLIs or APIs.
- Replacing CI. The forge's CI stays the authority on whether a change is green.
- No API Platform in v1 (open to correction). Intakt's interfaces are a server-rendered dashboard (Twig, Mercure, Live Components where needed), a few internal endpoints for the CLI, an optional forge webhook endpoint (last, only for installs with a public endpoint; forge changes are polled by default), and the MCP server (MCP Bundle). None of them is a public resource API for third-party clients. Revisit when one is needed, for example a documented read API over tasks, runs and reviews.

## v1 scope

- Forges: GitHub, Gitea.
- Vendors: Claude Code and Codex (subscription and API key), one OpenAI-compatible API vendor.
- Runtime: Docker or Podman.
- Dependencies: bundled sidecars (images, compose services, sibling repos) and external instances; stubs later.
- Several projects per install, each new (spec and plan phase) or existing (its tickets or issues are the tasks), with a budget share per project.
- Dashboard and wizard.

## Milestones

1. Orchestrator skeleton: SQLite ledger, lanes, one forge (Gitea), one vendor, job containers, check job.
2. Reviews with JSON verdicts, two vendors, budget probes and the model planner.
3. GitHub forge, wizard with detection for existing codebases and the foundation flow for new projects, dashboard. Test both paths on real repos: a Symfony monorepo, a Node app, a Go service, and an empty repo.
4. Shared memory.
5. Adoption in stages on a live project that a loop already builds: first reviewer for the loop, then Intakt's verdicts count on the pull requests handed to it, then it builds a labeled share of tasks, then full takeover once parity is checked item by item.

   As reviewer for the loop, Intakt is the loop's whole review panel and its reviews count from the first day, without a shadow period or a measured exit.

   If Intakt's verdict is missing, the loop records the delay and keeps waiting. Elapsed time alone never transfers a review. The loop can review a green head when Intakt explicitly hands it back after exhausting its review cycles. It reviews no other head, except those of pull requests that repair the review itself, which reach it by a separate route.

   The loop keeps building and merging; Intakt never merges, pushes or approves protected heads, and the only label it sets is `status:`.

   Intakt publishes its verdict on each exact head under its App identity as a commit status `intakt/review`: `success` for approve, `failure` for changes and `error` when it could not review.

   It also posts one pull request comment headed `**Review by Intakt** (head <12-hex>)` with `[P1|P2|P3] file:line: text` finding lines and a final fenced JSON block `{"verdict": "approve"|"changes", "head": "<40-hex>", "summary": "..."}`, the shape of the loop's own reviewer comments.

   Since #4872 that block also holds `"findings": [{"id": "...", "severity": "P1"|"P2"|"P3", "fixable_by": "developer"|"owner"}]`, one entry per finding line, so the loop can tell a `changes` only the owner settles from one a rework settles.

   The status, the comment and, for an approval on a split vote, the open P2 section in the pull request text (#4609) are the whole contract with the loop.

   The rollback is the loop switching back to its own reviewers. A weekly report compares Intakt's published verdicts with the loop's GPT reviews on the same heads.
6. Public release: docs, license, example project. The name `intakt-runner` is reserved as a private, unconfigured GitHub App in the `shinyredapples` organization for a possible Intakt product App; the plain `intakt` is blocked by an existing account. Each install still creates its own App, named `intakt-<project>`. The docs are published with GitHub Pages from the repository's `docs/` at shinyredapples.com/intakt (the organization site's custom domain), user guide and technical pages side by side.

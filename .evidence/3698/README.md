# Health page evidence (#3698)

Taken on `bin/instance` (migrated, with a temporary `config/intakt.yaml` listing the project `acme-shop` and the Codex account `work` without a login), with Playwright, axe-core and the exported `measureFloors` of `bin/ui-check`, in headless Chromium.

- `health-mock-<theme>-<width>.png`: `docs/design/mocks/health.html` at the same size and color scheme.
- `health-page-<theme>-<width>-working.png`: FrankenPHP worker instance (admin API reachable): server pieces working, forge idle without an App, the login broken.
- `health-page-<theme>-<width>-broken.png`: built-in server instance (no admin API, so the address is refused): worker threads, server metrics and hub broken with "See it on the board", the login broken.

Both instances, all six runs each:

```
health light 1440: axe critical 0, serious 0, moderate 0, minor 0
health light 1920: axe critical 0, serious 0, moderate 0, minor 0
health light 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
health dark 1440: axe critical 0, serious 0, moderate 0, minor 0
health dark 1920: axe critical 0, serious 0, moderate 0, minor 0
health dark 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
UI check: 6 runs, 0 serious or critical axe violations, 0 phone floor findings, 0 page errors.
```

Keyboard walk of D6 (built-in server instance, 1440 light; every stop showed the 2px solid focus ring):

```
/projects Tab 15: <a> "Open project page" /projects/acme-shop ring=2px solid
  Enter opened /projects/acme-shop
project Tab 10: <a> "Projects" /projects ring=2px solid   (breadcrumb)
  Enter on the breadcrumb opened /projects
/projects Tab 13: <a> "Health 4 broken" /projects/health ring=2px solid
  Enter opened /projects/health
  search opened: true, closed by Esc: true
  broken rows: ["Worker threads broken","Server metrics broken","Hub broken","Account login: work broken"]
/projects/health Tab 13: <a> "See it on the board" /#infrastructure ring=2px solid
  Enter opened /#infrastructure, infrastructure row present: true
```

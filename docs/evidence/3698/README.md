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

Projects before any kept count (decision 5): FrankenPHP worker instance, migrated, the same `config/intakt.yaml`, no scheduler push yet. Playwright with axe-core and `measureFloors` of `bin/ui-check`, in headless Chromium.

- `projects-mock-<theme>-<width>.png`: `docs/design/mocks/projects.html` at the same size and color scheme.
- `projects-page-<theme>-<width>-no-count.png`: `/projects` with the Health sub-tab and no count.

```
projects light 1440: HTTP 200, theme light, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, page errors 0
projects light 1920: HTTP 200, theme light, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, page errors 0
projects light 390: HTTP 200, theme light, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0, page errors 0
projects dark 1440: HTTP 200, theme dark, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, page errors 0
projects dark 1920: HTTP 200, theme dark, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, page errors 0
projects dark 390: HTTP 200, theme dark, sub-tab "Health" <span id="health-count"></span>, axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0, page errors 0
```

Keyboard walk of D6 (built-in server instance, 1440 light; every stop showed the 2px solid focus ring). Taken before the board link carried the board flag and before only the scheduler's push kept the Projects count: the link is now `/?board=1#infrastructure` (test `ShowHealthControllerTest::testABrokenServerPieceLinksToItsFiguresOnTheBoard`), and the Projects sub-tab shows "Health" without a count until the first push:

```
/projects Tab 15: <a> "Open project page" /projects/acme-shop ring=2px solid
  Enter opened /projects/acme-shop
project Tab 10: <a> "Projects" /projects ring=2px solid   (breadcrumb)
  Enter on the breadcrumb opened /projects
/projects Tab 13: <a> "Health 4 broken" /projects/health ring=2px solid
  Enter opened /projects/health
  search opened: true, closed by Esc: true
  broken rows: ["Worker threads broken","Server metrics broken","Hub broken","Account login: work broken"]
/projects/health Tab 13: <a> "See it on the board" /?board=1#infrastructure ring=2px solid
  Enter opened /?board=1#infrastructure, infrastructure row present: true
```

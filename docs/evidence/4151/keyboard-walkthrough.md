# Keyboard walk-through and axe check of History with live updates on (#4151, part 3 of #3744)

The D5 flow of #3836 (open History, filter by project, switch to Trends, switch back), at 1440x900 and 390x844, on SQLite, now with the Mercure hub running and ledger events appended while the page is open. Only `Tab`, `Shift+Tab`, `Enter`, `Space`, `ArrowDown`, `ArrowRight`, `Escape` and typed letters are sent; the mouse is never used. The step-by-step tables are in [walk-output.md](walk-output.md).

## The install

- FrankenPHP runs the repository's `Caddyfile` (app workers and the built-in hub with the `bolt` transport) on one port, with `APP_ENV=dev`, `SERVER_PORT` and `DASHBOARD_PORT` equal, `MERCURE_URL`, `MERCURE_PUBLIC_URL` and `MERCURE_JWT_ISSUER` on that port, `MERCURE_JWT_SECRET` set (a random 32-byte value, not shown), `MERCURE_BOLT_PATH`, `CADDY_ADMIN` and `DATABASE_URL` in a scratch folder, and `INTAKT_CONFIG=config/intakt.example.yaml`.
- The database is migrated with `doctrine:migrations:migrate` and seeded with `seed.php` of [#3836](../3836/keyboard-walkthrough.md#seedphp) (121 events, projects `sample` and `alpha`).
- The import map's two packages (`@hotwired/stimulus` 3.2.2, `@hotwired/turbo` 8.0.23) come from the npm registry into `assets/vendor/`, because the sandbox cannot reach the CDN `importmap:install` uses.
- A live row is appended through the application, so it passes the ledger's commit-time announcing: `bin/console intakt:check:pull-request-text task.md pr.md <scratch git repository> feat/x` runs the pull request text round in plain code and appends one `pull_request_text_passed` event (no project, so it shows under every project).

## Result

- `/history` has one private stream source for `dashboard/shell` and `dashboard/history` with a cursor: `last_event_id=urn:uuid:<id of the newest row>` (1440 row 6, 390 row 5).
- Project filter narrows the rows as before: at 1440, 132 rows before ArrowDown picks `alpha` and 72 after (rows 17 and 21); at 390, through the toolbar's picker, 134 and 74 (rows 30 and 34).
- An event appended while the project filter holds focus arrives as the first row and stays shown with `alpha` chosen, and the focus stays on the filter with its whole ring visible: 1440 row 22 (`select#projfilter`, 72 to 73 rows), 390 row 35 (`select#history-project`, 74 to 75 rows). Every pushed row of this walk names no project (`project undefined` in the step tables: the row has no `data-project`), so it shows under every project; the walk does not show that a pushed row naming another project is hidden (`tests/Core/Dashboard/UseCase/history-filter.test.mjs` covers that: "on a wider screen choosing an earlier project after a pushed row leaves only that project's rows shown").
- Enter on the Trends sub-tab opens `/trends` with the top bar filter still on `alpha` (1440 row 59; 390 row 85); Enter on Ledger comes back to `/history` with the picker on `alpha` (1440 row 110, 390 row 134).
- An event appended after the way back arrives as the first row (1440 row 111, 73 to 74 rows; 390 row 135, 75 to 76 rows), and Tab then moves on from the top of the page as before (1440 row 113, 390 row 137).
- Chips, the text filter, the search dialog, Escape on tips and the Trends tab order behave as in #3836, with the pushed rows counted in.
- The ring notes left are the four #3836 recorded as not fixed: 390 row 16 (More sheet backdrop) and 390 rows 37, 74 and 75 (the History table region taller than the screen). None comes from a pushed row.
- Turbo's cached preview: right after Enter on a sub-tab, Turbo first shows its cached copy of the page, with the chip pressed before, and then renders the fresh page, where Everything is pressed (the new visit of #3836). The walk waits until `data-turbo-preview` is gone before it reads the page; an earlier version that did not wait read the preview and then saw the fresh render after the push, which looked like the push had reset the chip. A separate probe showed the reset happens 3 seconds after the visit with no push at all, and within one visit a pushed row keeps the pressed chip (13 rows shown before and after the push, the pushed row hidden by the "From the dashboard" chip).

## Axe check

`bin/ui-check http://localhost:<port>` against the same install, hub running (`NODE_PATH` naming Playwright and axe-core, Playwright's headless Chromium shell):

```
history light 1440: axe critical 0, serious 0, moderate 0, minor 0
history light 1920: axe critical 0, serious 0, moderate 0, minor 0
history light 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
history dark 1440: axe critical 0, serious 0, moderate 0, minor 0
history dark 1920: axe critical 0, serious 0, moderate 0, minor 0
history dark 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
trends light 1440: axe critical 0, serious 0, moderate 0, minor 0
trends light 1920: axe critical 0, serious 0, moderate 0, minor 0
trends light 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 1
  target 19 px: span.term "PassesCounted by the day each pass start"
trends dark 1440: axe critical 0, serious 0, moderate 0, minor 0
trends dark 1920: axe critical 0, serious 0, moderate 0, minor 0
trends dark 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 1
UI check: 120 runs, 0 serious or critical axe violations, 2 phone floor findings, 0 page errors.
```

The script exits 1 for the two phone floor findings: the glossary term **Passes** in the caption (`figcaption.sub-h`) of the first small chart under the Trends heading "Passes per day" is a 19 px touch target at 390. It is not an axe violation and does not come from live updates (the chart shows because the seed spans more than 3 days).

`bin/ui-check` loads each page fresh, so it does not wait for a pushed row. `axe-live.js` (below) runs the same axe-core and the same phone floors (`measureFloors` and `report` of `bin/ui-check`) on `/history` only after a pushed row has arrived: it opens the page, with all projects or with `alpha` chosen by ArrowDown on the project filter, appends one event as above, waits until the table has one more row and its first row is a new one, and then runs axe. Run as `WT=<worktree> node axe-live.js http://localhost:<port>` on the same install (axe-core 4.14.1):

```
history (all projects, 134 to 135 rows, pushed 01a22643-26e... shown, 135 shown) light 1440: axe critical 0, serious 0, moderate 0, minor 0
history (all projects, 135 to 136 rows, pushed 01a22643-357... shown, 136 shown) light 1920: axe critical 0, serious 0, moderate 0, minor 0
history (all projects, 136 to 137 rows, pushed 01a22643-431... shown, 137 shown) light 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
history (all projects, 137 to 138 rows, pushed 01a22643-528... shown, 138 shown) dark 1440: axe critical 0, serious 0, moderate 0, minor 0
history (all projects, 138 to 139 rows, pushed 01a22643-611... shown, 139 shown) dark 1920: axe critical 0, serious 0, moderate 0, minor 0
history (all projects, 139 to 140 rows, pushed 01a22643-6df... shown, 140 shown) dark 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
history (alpha, 140 to 141 rows, pushed 01a22643-7c0... shown, 81 shown) light 1440: axe critical 0, serious 0, moderate 0, minor 0
history (alpha, 141 to 142 rows, pushed 01a22643-8a0... shown, 82 shown) light 1920: axe critical 0, serious 0, moderate 0, minor 0
history (alpha, 142 to 143 rows, pushed 01a22643-97d... shown, 83 shown) light 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
history (alpha, 143 to 144 rows, pushed 01a22643-a5c... shown, 84 shown) dark 1440: axe critical 0, serious 0, moderate 0, minor 0
history (alpha, 144 to 145 rows, pushed 01a22643-b0e... shown, 85 shown) dark 1920: axe critical 0, serious 0, moderate 0, minor 0
history (alpha, 145 to 146 rows, pushed 01a22643-bc8... shown, 86 shown) dark 390: axe critical 0, serious 0, moderate 0, minor 0, phone floor findings 0
UI check: 12 runs, 0 serious or critical axe violations, 0 phone floor findings, 0 page errors.
```

This run is on a fresh scratch install seeded the same way; its counts start higher than the walk's because the events appended in the runs before it stay in the ledger. With the hub stopped, the same append stores the row and logs the warning `A live dashboard update was not published.` (`topic` `dashboard/history`, a `TransportException` for the hub's address), and the command still passes: the row shows only on reload.

## axe-live.js

```js
// usage: node axe-live.js <address>  (axe and the phone floors of bin/ui-check, run on /history after a pushed row has arrived)
const { execSync } = require('child_process');
const path = require('path');
const { chromium } = require('playwright');
const { measureFloors, report } = require(path.join(process.env.WT, 'bin/ui-check'));
const axe = require.resolve('axe-core/axe.min.js');
const addr = process.argv[2];
const t = process.env.TMPDIR;
(async () => {
  const b = await chromium.launch();
  const runs = [];
  for (const filter of ['all projects', 'alpha']) {
    for (const theme of ['light', 'dark']) {
      for (const [width, height] of [[1440, 900], [1920, 1080], [390, 844]]) {
        const ctx = await b.newContext({ viewport: { width, height }, colorScheme: theme, bypassCSP: true });
        const p = await ctx.newPage();
        const errors = [];
        p.on('pageerror', (e) => errors.push(e.message));
        await p.goto(addr + '/history', { waitUntil: 'load' });
        await p.evaluate(() => document.fonts.ready);
        if (filter === 'alpha') {
          await p.focus(width < 761 ? '#history-project' : '#projfilter');
          await p.keyboard.press('ArrowDown');
        }
        await p.waitForTimeout(1500);
        const before = await p.evaluate(() => ({ n: document.querySelectorAll('.ledger tbody tr').length, first: document.querySelector('.ledger tbody tr')?.id }));
        execSync(`php bin/console intakt:check:pull-request-text ${t}/task.md ${t}/pr.md ${t}/prrepo feat/x`, { cwd: process.env.WT, stdio: 'ignore' });
        await p.waitForFunction((b) => document.querySelectorAll('.ledger tbody tr').length > b.n && document.querySelector('.ledger tbody tr').id !== b.first, before, { timeout: 20000 });
        const pushed = await p.evaluate(() => { const f = document.querySelector('.ledger tbody tr'); return { id: f.id, shown: getComputedStyle(f).display !== 'none', rows: [...document.querySelectorAll('.ledger tbody tr')].filter((r) => getComputedStyle(r).display !== 'none').length }; });
        await p.addScriptTag({ path: axe });
        const violations = await p.evaluate(async () => (await axe.run(document, { resultTypes: ['violations'] })).violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.map((n) => n.target.join(' ')) })));
        const floors = width === 390 ? await p.evaluate(measureFloors, { text: 15, target: 44 }) : [];
        const page = `history (${filter}, ${before.n} to ${before.n + 1} rows, pushed ${pushed.id.slice(12, 24)}... ${pushed.shown ? 'shown' : 'hidden'}, ${pushed.rows} shown)`;
        runs.push({ page, theme, width, errors, violations, floors });
        await ctx.close();
      }
    }
  }
  await b.close();
  console.log(report(runs));
})();
```

## walk.js

`lib.js` and `seed.php` are those of [#3836](../3836/keyboard-walkthrough.md#the-exact-scripts). Against #3836's `walk.js`, this one adds the `(source)` reading, the `live()` step after the project pick and after the way back, and waits for Turbo's fresh render after each Enter on a sub-tab. Run as `WT=<worktree> node walk.js http://localhost:<port>` with the install's variables in the environment and `task.md`, `pr.md` and the scratch git repository `prrepo` (branch `feat/x`) in `$TMPDIR`.

```js
// usage: node walk.js <address>  (keys only: Tab, Shift+Tab, Enter, Space, ArrowDown, ArrowRight, Escape, typed letters)
const { launch, describe } = require('./lib.js');
const addr = process.argv[2];
const { execSync } = require('child_process');
(async () => {
  const b = await launch();
  for (const [w, h] of [[1440, 900], [390, 844]]) {
    const ctx = await b.newContext({ viewport: { width: w, height: h } });
    const p = await ctx.newPage();
    const out = [];
    let n = 0;
    const note = async (key, result) => {
      const d = await describe(p);
      out.push(`| ${++n} | ${key} | ${d.name.replace(/\|/g, '/')} | ${result ?? ''} | ${d.ring} | ${(d.issues || []).length ? d.issues.join('; ') : 'whole ring visible'} |`);
    };
    const press = async (key, result) => { await p.keyboard.press(key); await note(key, typeof result === 'function' ? await result() : result); };
    const tabTo = async (match, back = false) => {
      for (let i = 0; i < 60; i++) {
        await press(back ? 'Shift+Tab' : 'Tab');
        const id = await p.evaluate(() => { const e = document.activeElement; if (e === document.body) return 'BODY'; return (e.id ? '#' + e.id : '') + ' ' + (e.getAttribute('aria-label') || e.innerText || '').trim(); });
        if (id.includes(match)) return;
      }
      throw new Error('never reached ' + match);
    };
    const live = async (label) => {
      const before = await p.evaluate(() => document.querySelectorAll('.ledger tbody tr').length);
      const focusBefore = await p.evaluate(() => { const a = document.activeElement; return a.tagName.toLowerCase() + (a.id ? '#' + a.id : ''); });
      const t = process.env.TMPDIR;
      execSync(`php bin/console intakt:check:pull-request-text ${t}/task.md ${t}/pr.md ${t}/prrepo feat/x`, { cwd: process.env.WT, stdio: 'ignore' });
      await p.waitForFunction((n) => document.querySelectorAll('.ledger tbody tr').length > n, before, { timeout: 20000 });
      const r = await p.evaluate(() => { const f = document.querySelector('.ledger tbody tr'); return { id: f.id, project: f.dataset.project, shown: getComputedStyle(f).display !== 'none', what: f.innerText.replace(/\s+/g, ' ').slice(0, 50) }; });
      await note('(live)', `${label}: first row ${r.id.slice(0, 24)}... (project ${r.project}, "${r.what}") ${r.shown ? 'shown' : 'hidden'}; focus before the push ${focusBefore}; ${await rows()}`);
    };
    const rows = () => p.evaluate(() => [...document.querySelectorAll('.ledger tbody tr')].filter((r) => getComputedStyle(r).display !== 'none').length + ' rows shown');
    const state = () => p.evaluate(() => { const a = document.activeElement; return 'aria-pressed=' + a.getAttribute('aria-pressed') + ', ' + [...document.querySelectorAll('.ledger tbody tr')].filter((r) => getComputedStyle(r).display !== 'none').length + ' rows shown'; });
    await p.goto(addr + '/', { waitUntil: 'networkidle' });
    const phone = w < 761;
    const picker = phone ? '#history-project' : '#projfilter';
    await tabTo('History');
    await p.keyboard.press('Enter');
    await p.waitForURL('**/history', { waitUntil: 'commit' });
    await p.waitForFunction(() => !document.documentElement.hasAttribute('data-turbo-preview') && document.querySelector('turbo-mercure-stream-source, .ledger, main')); await p.waitForTimeout(1500);
    await note('(page)', 'URL ' + p.url().replace(addr, ''));
    await note('(source)', await p.evaluate(() => { const s = document.querySelector('turbo-mercure-stream-source'); return s ? 'stream source ' + decodeURIComponent(s.getAttribute('src')).replace(/^.*\?/, '') : 'no stream source'; }));
    await tabTo('Search');
    await press('Enter', () => p.evaluate(() => 'dialog open: ' + !document.getElementById('search').hidden));
    await press('Escape', () => p.evaluate(() => 'palette open: ' + !document.getElementById('search').hidden));
    if (phone) { await tabTo('More', true); await press('Enter', () => p.evaluate(() => 'expanded=' + document.activeElement.getAttribute('aria-expanded'))); await press('Escape', () => p.evaluate(() => 'expanded=' + document.activeElement.getAttribute('aria-expanded'))); }
    await tabTo(picker);
    await note('(rows)', 'before the project pick: ' + await rows());
    await press('ArrowDown', async () => p.evaluate(() => document.activeElement.value + ' chosen'));
    await press('Space', 'sent; headless Chromium draws no native list, so only the focus is observed');
    await press('Escape', async () => (await p.evaluate(() => document.activeElement.id)) + ' keeps focus');
    await note('(rows)', 'after the project pick: ' + await rows());
    await live('appended while the project filter holds focus');
    await tabTo('Everything');
    await note('(state)', 'Everything: ' + await state());
    await tabTo('#history-text');
    await note('(rows)', 'before typing, Everything pressed: ' + await rows());
    for (const c of 'cooled') await p.keyboard.press(c);
    await note('type "cooled"', 'Everything pressed, after typing: ' + await rows());
    await p.keyboard.press('Control+a'); await p.keyboard.press('Backspace');
    await note('(clear)', 'text cleared: ' + await rows());
    await tabTo('From the dashboard', true);
    await press('Space', async () => 'before: see above; ' + await state());
    await press('Space', async () => 'Space again: ' + await state());
    await tabTo('#history-text');
    await press('Tab', () => p.evaluate(() => { const a = document.activeElement; a.scrollTop; return 'scrollWidth ' + a.scrollWidth + ' client ' + a.clientWidth; }));
    await press('ArrowRight', () => p.evaluate(() => 'scrollLeft ' + document.activeElement.scrollLeft));
    await tabTo('Trends', true);
    await p.keyboard.press('Enter');
    await p.waitForURL('**/trends', { waitUntil: 'commit' });
    await p.waitForFunction(() => !document.documentElement.hasAttribute('data-turbo-preview') && document.querySelector('turbo-mercure-stream-source, .ledger, main')); await p.waitForTimeout(1500);
    await note('Enter', 'URL ' + p.url().replace(addr, '') + (phone ? '' : ', top bar filter: ' + await p.evaluate(() => document.querySelector('#projfilter').value)));
    const tip = () => p.evaluate(() => { const t = document.activeElement.querySelector?.('.term-tip'); return t ? 'tooltip ' + (getComputedStyle(t).display === 'none' ? 'hidden' : 'shown') : ''; });
    let tipped = false, barTipped = false;
    const chartTip = () => p.evaluate(() => { const t = document.querySelector('[data-chart-target=tip]'); return t ? 'chart tip ' + (t.hidden ? 'hidden' : 'shown') : 'no chart tip'; });
    for (let i = 0; i < 150; i++) {
      await p.keyboard.press('Tab');
      const d = await describe(p);
      if (d.name === 'body') break;
      await note('Tab', await tip());
      if (!tipped && d.name.startsWith('span.term')) { tipped = true; await press('Escape', tip); }
      if (!barTipped && d.name.startsWith('rect')) { barTipped = true; await note('(bar)', await chartTip()); await press('Escape', async () => (await chartTip()) + ', focus kept on ' + await p.evaluate(() => document.activeElement.tagName.toLowerCase())); }
    }
    await tabTo('Ledger', true);
    await p.keyboard.press('Enter');
    await p.waitForURL('**/history', { waitUntil: 'commit' });
    await p.waitForFunction(() => !document.documentElement.hasAttribute('data-turbo-preview') && document.querySelector('turbo-mercure-stream-source, .ledger, main')); await p.waitForTimeout(1500);
    await note('Enter', 'URL ' + p.url().replace(addr, '') + ', ' + await p.evaluate((sel) => 'project picker ' + document.querySelector(sel)?.value, picker) + ', ' + await rows());
    await live('appended after Trends and back');
    await press('Shift+Tab');
    await press('Tab');
    console.log(`## ${w} wide\n\n| # | Key | Focus lands on | Result | Ring | Whole ring visible |\n|---|---|---|---|---|---|\n${out.join('\n')}\n`);
    await ctx.close();
  }
  await b.close();
})();
```

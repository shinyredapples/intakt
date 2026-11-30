// A focused per-day bar of Trends keeps the keyboard focus and the tip of its date when a push adds or drops an earlier day:
// walked by keyboard in a headless browser with the Turbo and Stimulus versions importmap.php pins, because only the real morph shows it.
// TrendsPerDayIdentityTest keeps the two files in trends-per-day-push/ equal to the whole figures part, which trends.stream.html.twig morphs into this target.
// Usage: node --test tests/Core/Dashboard/UseCase/*.browser.mjs, after bin/console importmap:install.
// Needs Node.js 22 and Playwright (NODE_PATH names where it is installed); CHROME_PATH names a system Chrome or Chromium.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { after, before, test } from 'node:test';

const fixture = (name) => readFileSync(new URL(`trends-per-day-push/${name}-days.html`, import.meta.url), 'utf8');
const asset = (path) => readFileSync(new URL(`../../../../assets/${path}`, import.meta.url), 'utf8');
const ORIGIN = 'http://localhost';
const SCRIPTS = { '/turbo.js': 'vendor/@hotwired/turbo/turbo.index.js', '/stimulus.js': 'vendor/@hotwired/stimulus/stimulus.index.js', '/chart.js': 'controllers/chart_controller.js' };
const HEAD = `<title>Trends</title><script type="importmap">{"imports":{"@hotwired/stimulus":"/stimulus.js"}}</script>
<script type="module">import * as Turbo from '/turbo.js'; import { Application } from '@hotwired/stimulus'; import Chart from '/chart.js'; Application.start().register('chart', Chart); window.Turbo = Turbo;</script>`;

const { chromium } = createRequire(import.meta.url)('playwright');
let browser;

before(async () => {
    browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {});
});

after(async () => {
    await browser?.close();
});

async function trendsOf(days) {
    const page = await browser.newPage();
    await page.route(`${ORIGIN}/**`, (route) => {
        const script = SCRIPTS[new URL(route.request().url()).pathname];

        return route.fulfill(script
            ? { contentType: 'text/javascript', body: asset(script) }
            : { contentType: 'text/html', body: `<!doctype html><html lang="en"><head>${HEAD}</head><body><main>${days}</main></body></html>` });
    });
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => undefined !== window.Turbo);

    return page;
}

async function pushed(page, days) {
    await page.evaluate((html) => window.Turbo.renderStreamMessage(`<turbo-stream action="replace" method="morph" target="trends-with-demo"><template>${html}</template></turbo-stream>`), days);
    await page.waitForFunction(() => 0 === document.querySelectorAll('turbo-stream').length);
}

async function tabTo(page, id) {
    for (let stop = 0; stop < 60; ++stop) {
        await page.keyboard.press('Tab');
        if (id === await page.evaluate(() => document.activeElement.id)) {
            return;
        }
    }
    assert.fail(`Tab never reached #${id}`);
}

async function held(page) {
    return page.evaluate(() => {
        const tip = document.querySelector('#chart-per-day .chart-tip');

        return { bar: document.activeElement.id, label: document.activeElement.getAttribute('aria-label'), tip: tip.hidden ? null : tip.textContent.trim() };
    });
}

for (const chart of ['passes', 'cost']) {
    for (const [change, from, to] of [['adds an earlier day', 'three', 'four'], ['drops the earliest day', 'four', 'three']]) {
        test(`every ${chart} bar that stays keeps focus and its day's tip when a push ${change}`, async () => {
            for (const day of ['2026-10-27', '2026-10-28', '2026-10-29']) {
                const page = await trendsOf(fixture(from));
                await tabTo(page, `chart-per-day-${chart}-${day}`);
                const before = await held(page);
                assert.notEqual(before.tip, null);

                await pushed(page, fixture(to));

                assert.deepEqual(await held(page), before);
                await page.close();
            }
        });
    }

    test(`a ${chart} bar without a day's id moves to another day, so the check above can fail`, async () => {
        const nameless = (html) => html.replaceAll(/ id="chart-per-day-(passes|cost)-[^"]+"/g, '');
        const page = await trendsOf(nameless(fixture('three')));
        await page.locator('#chart-per-day figure').nth('passes' === chart ? 0 : 1).locator('.c-hit').first().focus();
        const { label } = await held(page);

        await pushed(page, nameless(fixture('four')));

        assert.notEqual((await held(page)).label, label);
        await page.close();
    });
}

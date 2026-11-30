// A jump from the column map or the phone switcher shows the column it focuses, wherever the page stands: checked in a headless
// browser with the dashboard's own style sheets, because only a layout has sticky bars, scroll limits and scroll padding.
// Usage: node --test tests/Core/Dashboard/UseCase/*.browser.mjs.
// Needs Node.js 22 and Playwright (NODE_PATH names where it is installed); CHROME_PATH names a system Chrome or Chromium.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { after, before, test } from 'node:test';

const assets = new URL('../../../../assets/', import.meta.url);
const asset = (file) => readFileSync(new URL(file, assets), 'utf8');
const ORIGIN = 'http://localhost';
const COLUMNS = ['waiting-on-you', 'in-review', 'done'];
const CAPTION = '<aside class="tour-caption"><p class="tour-line">The change arrives.</p></aside>';

const { chromium } = createRequire(import.meta.url)('playwright');
let browser;

before(async () => {
    browser = await chromium.launch(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {});
});

after(async () => {
    await browser?.close();
});

// The long second column lets the page scroll far past the short third one.
function markup(caption) {
    const columns = COLUMNS.map((slug, i) => `<section class="col" id="col-${slug}" tabindex="-1"><div class="col-head"><h3>${slug}</h3></div><div class="col-cards"><div style="height: ${1 === i ? 3000 : 120}px">card</div></div></section>`).join('');
    const buttons = (type) => COLUMNS.map((slug) => `<button type="button"${type} aria-controls="col-${slug}"><span>${slug}</span></button>`).join('');

    return `<!doctype html><html lang="en"><head><title>Board</title>${['tokens', 'base', 'components'].map((sheet) => `<style>${asset(`styles/${sheet}.css`)}</style>`).join('')}</head><body>
<div class="shell"><aside class="rail"><div class="rail-in"><a class="nav" href="/">Now</a></div></aside><div class="main"><header class="topbar"></header><main class="content wide">
<div style="height: 1500px"></div><section><nav class="colswitch">${buttons('')}</nav>
<div class="stagemap" hidden><span class="sm-text"></span><span class="sm-bar">${buttons(' class="sm-seg"')}</span></div>
<div class="board-wrap"><div class="board" tabindex="0">${columns}</div></div></section></main>${caption}</div></div>
<script type="module">import { mapBoardColumns } from '/board-map.js'; mapBoardColumns(document, window); window.mapped = true;</script></body></html>`;
}

async function boardAt(viewport, reducedMotion, caption) {
    const context = await browser.newContext({ viewport, reducedMotion });
    const page = await context.newPage();
    await page.route(`${ORIGIN}/**`, (route) => route.fulfill('/board-map.js' === new URL(route.request().url()).pathname
        ? { contentType: 'text/javascript', body: asset('board-map.js') }
        : { contentType: 'text/html', body: markup(caption) }));
    await page.goto(`${ORIGIN}/`);
    await page.waitForFunction(() => window.mapped);

    return page;
}

// Puts the bar's bottom at the given distance from the viewport's bottom edge, activates the last jump in it as a keyboard would, and waits until the page and the board stand still.
async function jumpedFrom(page, bar, below) {
    return page.evaluate(async ([selector, distance]) => {
        const element = document.querySelector(selector);
        scrollTo({ top: element.getBoundingClientRect().bottom + scrollY - innerHeight + distance, behavior: 'instant' });
        const jumps = element.querySelectorAll('button');
        jumps[jumps.length - 1].focus({ preventScroll: true });
        jumps[jumps.length - 1].click();
        const board = document.querySelector('.board');
        for (let still = 0, last = ''; still < 15;) {
            await new Promise((resolve) => requestAnimationFrame(resolve));
            const now = `${scrollY} ${board.scrollLeft}`;
            still = now === last ? still + 1 : 0;
            last = now;
        }
        const column = document.querySelector('#col-done');
        const box = column.getBoundingClientRect();
        const hit = document.elementFromPoint(box.left + box.width / 2, box.top + 10);

        return { focused: document.activeElement === column, shown: column.contains(hit) };
    }, [bar, below]);
}

const FORMS = [
    ['desktop map', { width: 839, height: 700 }, '.stagemap'],
    ['desktop map in a short window', { width: 839, height: 160 }, '.stagemap'],
    ['phone switcher', { width: 390, height: 700 }, '.colswitch'],
    ['phone switcher in a short window', { width: 390, height: 216 }, '.colswitch'],
];
const PLACES = [['flush with the bottom of the viewport', 0], ['just above the bottom of the viewport', 60], ['below the viewport', -300], ['in the middle of the viewport', 350], ['scrolled far above', 2000]];

for (const [form, viewport, bar] of FORMS) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
        for (const [demo, caption] of [['', ''], [' of the demo', CAPTION]]) {
            test(`the ${form}${demo} shows the column it focuses from every place on the page, motion ${reducedMotion}`, async () => {
                const page = await boardAt(viewport, reducedMotion, caption);
                for (const [place, below] of PLACES) {
                    assert.deepEqual(await jumpedFrom(page, bar, below), { focused: true, shown: true }, place);
                }
                await page.context().close();
            });
        }
    }
}

// End to end: the image behind a second web server on another host name over plain http (#4489). The board open in a browser
// changes without a reload when the demo review is removed, with no connection words and no Offline badge.
// Usage: node --test tests/Core/Dashboard/UseCase/behind-a-proxy.e2e.mjs (not *.browser.mjs, because it needs Docker)
// Builds and starts both containers with Docker Compose (behind-a-proxy/compose.yaml), and removes them with their volume.
// For an install that already runs on an empty database, INTAKT_DASHBOARD_URL names the address to open and INTAKT_CONSOLE
// its bin/console command (words split at spaces); the test then starts and stops nothing.
// Needs Node.js 22 and Playwright (NODE_PATH names where it is installed); CHROME_PATH names a system Chrome or Chromium.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../../../', import.meta.url));
const compose = ['compose', '--project-name', 'intakt-behind-a-proxy', '--file', 'compose.yaml', '--file', 'tests/Core/Dashboard/UseCase/behind-a-proxy/compose.yaml'];
const address = process.env.INTAKT_DASHBOARD_URL ?? 'http://intakt.test:8080';
const running = process.env.INTAKT_CONSOLE?.split(' ');
const [command, ...words] = running ?? ['docker', ...compose, 'exec', '-T', 'intakt', 'php', 'bin/console'];
const DEMO_CARD = '#col-done a.card[href^="/reviews/"]';
const WAIT_MS = 30000;

const { chromium } = createRequire(import.meta.url)('playwright');
let browser;

function run(program, args) {
    execFileSync(program, args, { cwd: root, stdio: 'inherit' });
}

function intakt(...args) {
    run(command, [...words, ...args]);
}

before(async () => {
    if (!running) {
        run('docker', [...compose, 'up', '--detach', '--build', '--wait']);
    }
    intakt('intakt:demo:create');
    intakt('intakt:demo:replay', '--factor=1000', 'fixtures/demo/sample-change-review.json');
    // The browser resolves the name, so no DNS or hosts entry is needed, and runs without the proxy variables, because it would send that name to a system proxy instead of the server under test.
    browser = await chromium.launch({
        args: ['--host-resolver-rules=MAP intakt.test 127.0.0.1'],
        env: Object.fromEntries(Object.entries(process.env).filter(([name]) => !/^(https?|all)_proxy$/i.test(name))),
        ...(process.env.CHROME_PATH ? { executablePath: process.env.CHROME_PATH } : {}),
    });
});

after(async () => {
    await browser?.close();
    if (!running) {
        run('docker', [...compose, 'down', '--volumes']);
    }
});

test('an open board changes without a reload', async () => {
    const page = await browser.newPage();
    await page.goto(`${address}/`);
    // Waited for before the change, because a change published before the stream opened would never reach this page.
    await page.waitForFunction(() => EventSource.OPEN === document.querySelector('turbo-mercure-stream-source')?.es?.readyState, null, { timeout: WAIT_MS });
    await page.locator(DEMO_CARD).waitFor({ timeout: WAIT_MS });
    await page.evaluate(() => { window.sameDocument = true; });

    intakt('intakt:demo:remove');

    await page.locator(DEMO_CARD).waitFor({ state: 'detached', timeout: WAIT_MS });
    assert.equal(await page.evaluate(() => window.sameDocument), true, 'the board was reloaded');
    assert.equal(await page.getByText("Live updates can't connect.").isVisible(), false);
    assert.equal(await page.locator('.offline-marker').isVisible(), false);
});

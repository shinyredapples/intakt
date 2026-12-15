import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Browser } from './shell-page.mjs';
import { root } from './stimulus-controller.mjs';

const { showMoreCards } = await import(new URL('assets/column-more.js', root));

test('a first visit shows the rail open', () => {
    const page = new Browser('light').open();

    assert.equal(page.rail(), undefined);
    assert.equal(page.railToggle.getAttribute('aria-expanded'), 'true');
    assert.equal(page.railToggle.title, 'Collapse menu');
});

test('collapsing the rail marks it collapsed and offers to expand it', () => {
    const page = new Browser('light').open();

    page.toggleRail();

    assert.equal(page.rail(), 'collapsed');
    assert.equal(page.railToggle.getAttribute('aria-expanded'), 'false');
    assert.equal(page.railToggle.title, 'Expand menu');
});

test('a collapsed rail opens again', () => {
    const page = new Browser('light').open();

    page.toggleRail();
    page.toggleRail();

    assert.equal(page.rail(), undefined);
    assert.equal(page.railToggle.getAttribute('aria-expanded'), 'true');
});

test('a collapsed rail stays collapsed after a reload', () => {
    const browser = new Browser('light');
    browser.open().toggleRail();

    const page = browser.open();

    assert.equal(page.rail(), 'collapsed');
    assert.equal(page.railToggle.getAttribute('aria-expanded'), 'false');
});

test('a reopened rail stays open after a reload', () => {
    const browser = new Browser('light');
    const page = browser.open();
    page.toggleRail();
    page.toggleRail();

    assert.equal(browser.storage.get('intakt-rail'), 'open');
    assert.equal(browser.open().rail(), undefined);
});

test('an unknown stored rail value shows the rail open', () => {
    const browser = new Browser('light');
    browser.storage.set('intakt-rail', 'sideways');

    assert.equal(browser.open().rail(), undefined);
});

test('the rail still collapses when storage refuses access', () => {
    const page = new Browser('light', { storageRefused: true }).open();

    page.toggleRail();

    assert.equal(page.rail(), 'collapsed');
});

// The search script answers it (search.test.mjs), so the shell script must not take the key first.
test('ctrl k is left to the search script', () => {
    const page = new Browser('light').open();

    const key = page.press('k', { ctrlKey: true });

    assert.ok(!key.defaultPrevented);
});

test('a mac shows the command key in the search hint', () => {
    assert.equal(new Browser('light', { platform: 'MacIntel' }).open().shortcutHint(), '⌘K');
});

test('other systems keep the ctrl hint', () => {
    assert.equal(new Browser('light').open().shortcutHint(), 'Ctrl K');
});

test('a first visit shows every project', () => {
    const page = new Browser('light').open();

    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('choosing a project hides the rows of every other project', () => {
    const page = new Browser('light').open();

    page.chooseProject('beta');

    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
});

test('choosing all projects shows every row again', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');

    page.chooseProject('');

    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('choosing a project with no rows shows the empty line', () => {
    const page = new Browser('light', { projects: ['alpha', 'beta', 'gamma'] }).open();

    page.chooseProject('gamma');

    assert.deepEqual(page.shownRows(), []);
    assert.equal(page.emptyLineShown(), true);
});

test('choosing a project with rows keeps the empty line hidden', () => {
    const page = new Browser('light', { projects: ['alpha', 'beta', 'gamma'] }).open();

    page.chooseProject('alpha');

    assert.equal(page.emptyLineShown(), false);
});

test('choosing all projects hides the empty line again', () => {
    const page = new Browser('light', { projects: ['alpha', 'beta', 'gamma'] }).open();
    page.chooseProject('gamma');

    page.chooseProject('');

    assert.equal(page.emptyLineShown(), false);
});

test('a phone shows no empty line, because it shows every project', () => {
    const page = new Browser('light', { projects: ['alpha', 'beta', 'gamma'], phone: true }).open();

    page.chooseProject('gamma');

    assert.equal(page.emptyLineShown(), false);
});

test('a stored project with no rows shows the empty line after a reload', () => {
    const browser = new Browser('light', { projects: ['alpha', 'beta', 'gamma'] });
    browser.open().chooseProject('gamma');

    assert.equal(browser.open().emptyLineShown(), true);
});

test('the chosen project stays chosen after a reload', () => {
    const browser = new Browser('light');
    browser.open().chooseProject('alpha');

    const page = browser.open();

    assert.equal(browser.storage.get('intakt-project'), 'alpha');
    assert.equal(page.projectFilter.value, 'alpha');
    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('a stored project the install no longer lists shows every project', () => {
    const browser = new Browser('light', { projects: ['alpha'], rows: ['alpha'] });
    browser.storage.set('intakt-project', 'gone');

    const page = browser.open();

    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('a project named all is filtered like any other project', () => {
    const page = new Browser('light', { projects: ['all', 'beta'], rows: ['all', 'beta'] }).open();

    page.chooseProject('all');

    assert.deepEqual(page.shownRows(), ['all']);
});

test('the project filter names the chosen project in its tooltip', () => {
    const page = new Browser('light', { projects: ['a-project-with-a-name-too-long-for-the-top-bar'], rows: [] }).open();

    assert.equal(page.projectFilter.title, 'All projects');
    page.chooseProject('a-project-with-a-name-too-long-for-the-top-bar');

    assert.equal(page.projectFilter.title, 'a-project-with-a-name-too-long-for-the-top-bar');
});

test('a project link chooses its project over the stored one', () => {
    const browser = new Browser('light', { address: 'http://localhost/reviews?project=beta' });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.equal(page.projectFilter.value, 'beta');
    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
    assert.equal(browser.storage.get('intakt-project'), 'beta');
});

test('another project can be chosen after following a project link', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    page.chooseProject('beta');

    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
});

test('all projects can be chosen after following a project link', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    page.chooseProject('');

    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('choosing a project drops the project link from the address, so a reload keeps the choice', () => {
    const browser = new Browser('light', { address: 'http://localhost/reviews?project=alpha&page=2' });
    const page = browser.open();

    page.chooseProject('beta');

    assert.equal(browser.address, 'http://localhost/reviews?page=2');
    assert.deepEqual(page.history.state, { turbo: { restorationIdentifier: 'visit' } });
    assert.equal(browser.open().projectFilter.value, 'beta');
});

test('a board page link without a project shows every project over the stored one', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&column=done&page=2#col-done' });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.equal(page.projectFilter.value, '');
    assert.equal(browser.storage.get('intakt-project'), 'alpha');
});

test('another page whose address names a column and a page keeps the stored project', () => {
    const browser = new Browser('light', { address: 'http://localhost/reviews?column=done&page=2' });
    browser.storage.set('intakt-project', 'alpha');

    assert.equal(browser.open().projectFilter.value, 'alpha');
});

test('choosing a project on another page whose address names a column and a page keeps both in the address', () => {
    const browser = new Browser('light', { address: 'http://localhost/reviews?column=done&page=2' });

    browser.open().chooseProject('beta');

    assert.equal(browser.address, 'http://localhost/reviews?column=done&page=2');
});

// Show the newest 12 names its column and the first page, so going back over every project does not bring the stored project back.
test('the link back to the first board page without a project shows every project over the stored one', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&column=done&page=1#col-done' });
    browser.storage.set('intakt-project', 'alpha');

    assert.equal(browser.open().projectFilter.value, '');
});

test('a board page link of a project still chooses its project', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=beta&column=done&page=2#col-done' });
    browser.storage.set('intakt-project', 'alpha');

    assert.equal(browser.open().projectFilter.value, 'beta');
});

test('choosing all projects on a project board page drops its page from the address, so a reload opens the first page', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done' });

    browser.open().chooseProject('');

    assert.equal(browser.address, 'http://localhost/?board=1#col-done');
});

test('choosing a project on the board page over every project drops its page from the address', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&column=done&page=2#col-done' });

    browser.open().chooseProject('beta');

    assert.equal(browser.address, 'http://localhost/?board=1#col-done');
});

// A phone shows the board's linked scope, so a choice that drops the link from the address drops it from the board too, or narrowing the window would bring the other project's later page back.
test('choosing a project on a project board page leaves every project for a window that narrows to a phone', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done' });
    const page = browser.open();
    const scopes = [];
    page.document.addEventListener('intakt:project-shown', () => scopes.push(page.boardScope()));

    page.chooseProject('beta');
    page.resize(true);

    assert.deepEqual(scopes, ['', '']);
});

// assets/column-more.js shows a later page only while its column carries the marks, so a choice, even back to the paged project, shows first pages.
test('choosing a project on a later board page drops the column marks of that page', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done' });
    const page = browser.open();
    const before = page.pagedMarks();

    page.chooseProject('beta');
    page.chooseProject('alpha');

    assert.deepEqual([before, page.pagedMarks()], [['alpha/2', 'alpha'], [null, null]]);
});

// The board accepts a project any card carries, so a link to a project the picker does not list must not leave the stored project hiding its cards.
test('a board link to a project the picker does not list chooses it there over the stored one without storing it', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet', projects: ['alpha', 'beta'], rows: ['quiet', 'alpha'] });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.deepEqual([page.projectFilter.value, page.shownRows(), page.boardScope(), browser.storage.get('intakt-project')], ['quiet', ['quiet'], 'quiet', 'alpha']);
});

test('a board link to a project the picker does not list adds it in the server order as the page option a pushed list keeps', () => {
    const page = new Browser('light', { address: 'http://localhost/?board=1&project=gamma', projects: ['alpha', 'zeta'], rows: ['gamma'] }).open();
    const added = () => page.projectFilter.options.map((option) => [option.value, 'pageOption' in option.dataset]);
    const before = added();

    page.pushStream('projfilter', ['alpha', 'zeta']);

    assert.deepEqual([before, added(), page.projectFilter.value], [[['', false], ['alpha', false], ['gamma', true], ['zeta', false]], [['', false], ['alpha', false], ['gamma', true], ['zeta', false]], 'gamma']);
});

// With the linked project chosen in the picker, All projects is a change, so the reader can leave the linked scope even when no other project is listed.
test('choosing All projects after a link to a project the picker does not list shows every projects first page', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet', projects: [], rows: ['quiet', 'alpha', 'alpha'], cardScopes: [['quiet'], ['', 'alpha'], ['']] });
    globalThis.matchMedia = () => ({ matches: false });
    const page = browser.open();
    showMoreCards(page.document);
    const before = page.shownCards();

    page.chooseProject('');

    assert.deepEqual([before, page.shownCards(), page.boardScope()], [['quiet'], ['alpha', 'alpha'], '']);
});

// The layout's filter hides cards and assets/column-more.js only marks pages, so the two together must leave the linked project's first page in sight on a desktop.
test('a first page link to a project the picker does not list shows its cards on a desktop with another project stored', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet', projects: ['alpha', 'beta'], rows: ['quiet', 'alpha', 'alpha'], cardScopes: [['quiet'], ['', 'alpha'], ['']] });
    browser.storage.set('intakt-project', 'alpha');
    globalThis.matchMedia = () => ({ matches: false });
    const page = browser.open();

    showMoreCards(page.document);

    assert.deepEqual(page.shownCards(), ['quiet']);
});

// Turbo's cache keeps the option the shell added on the first visit, unmarked by the server, so Back to the page must find it as the page's own and not fall back to every project.
test('back to a later board page of a project the picker does not list chooses it again from the cached picker without storing it', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=2#col-done', projects: ['alpha', 'beta', 'quiet'], linked: [], pageProjects: ['quiet'], rows: ['quiet', 'alpha'] });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.deepEqual([page.projectFilter.value, page.shownRows(), page.pagedMarks(), browser.storage.get('intakt-project')], ['quiet', ['quiet'], ['quiet/2', 'quiet'], 'alpha']);
});

// A pushed picker list carries no server mark, so Turbo's cache of a listed project's later page has none either, and Back to it must still choose that project rather than every project.
test('back to a later board page of a listed project after a pushed picker list chooses it again without storing it', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=2#col-done', projects: ['alpha', 'quiet'], linked: [], rows: ['quiet', 'alpha'] });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.deepEqual([page.projectFilter.value, page.shownRows(), page.pagedMarks(), browser.storage.get('intakt-project')], ['quiet', ['quiet'], ['quiet/2', 'quiet'], 'alpha']);
});

// The board keeps the linked project's cards when the picker no longer lists it, so a pushed list that drops it keeps it as the page's option and the picker names what the board shows.
test('a pushed picker list without the linked project keeps it chosen as the page option', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=1#col-done', projects: ['alpha', 'quiet'], rows: ['quiet', 'alpha'] });
    browser.storage.set('intakt-project', 'alpha');
    const page = browser.open();

    page.pushStream('projfilter', ['alpha']);

    assert.deepEqual([page.projectFilter.value, page.projectFilter.options.map((option) => [option.value, 'pageOption' in option.dataset]), page.shownRows(), browser.storage.get('intakt-project')], ['quiet', [['', false], ['alpha', false], ['quiet', true]], ['quiet'], 'quiet']);
});

// The cached page is the one a push left: its picker has no server mark, so Back must show the project's requested later card and its first page card stays off the page.
test('back to a listed project later page cached after a pushed picker list shows that page of its cards', () => {
    globalThis.matchMedia = () => ({ matches: false });
    const input = { address: 'http://localhost/?board=1&project=quiet&column=done&page=2', projects: ['alpha', 'quiet'], rows: ['alpha', 'quiet', 'quiet'], cardScopes: [['', 'alpha'], ['quiet'], ['quiet/2']] };
    const first = new Browser('light', input).open();
    first.pushStream('projfilter', input.projects);
    const browser = new Browser('light', { ...input, linked: first.projectFilter.options.filter((option) => option.defaultSelected).map((option) => option.value) });
    browser.storage.set('intakt-project', 'alpha');
    const restored = browser.open();
    const cards = restored.document.querySelectorAll('.col-cards > [data-scopes]');
    const column = { dataset: { pagedProject: 'quiet', pagedScope: 'quiet/2' } };
    cards.forEach((card) => { card.parentElement = column; });

    showMoreCards(restored.document);

    assert.deepEqual([restored.projectFilter.value, cards.map((card) => card.hasAttribute('data-off-page')), browser.storage.get('intakt-project')], ['quiet', [true, true, false], 'alpha']);
});

test('a pushed picker list without the linked project keeps its cards and the picker naming them', () => {
    globalThis.matchMedia = () => ({ matches: false });
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=1', projects: ['alpha', 'quiet'], rows: ['quiet', 'alpha'], cardScopes: [['quiet'], ['', 'alpha']] });
    browser.storage.set('intakt-project', 'alpha');
    const page = browser.open();
    showMoreCards(page.document);

    page.pushStream('projfilter', ['alpha']);

    assert.deepEqual([page.projectFilter.value, page.shownCards()], ['quiet', ['quiet']]);
});

// Turbo's cache keeps the picker's options as the page left them, so Back to a project link the reader left by choosing another project must not take the server's mark for a choice again.
test('back to a project link after choosing another project keeps the new choice shown and stored', () => {
    const input = { address: 'http://localhost/?board=1&project=quiet', projects: ['alpha', 'quiet'], rows: ['quiet', 'alpha'] };
    const first = new Browser('light', input);
    const page = first.open();
    page.chooseProject('alpha');
    const back = new Browser('light', { ...input, address: first.address, linked: page.projectFilter.options.filter((option) => option.defaultSelected).map((option) => option.value) });
    back.storage = first.storage;

    const restored = back.open();

    assert.deepEqual([first.address, restored.projectFilter.value, restored.shownRows(), back.storage.get('intakt-project')], ['http://localhost/?board=1', 'alpha', ['alpha'], 'alpha']);
});

// The picker lists a project it does not know only for the board address that names it, so choosing it again keeps that address, without the later page, and a reload still shows its cards.
test('choosing a project the picker does not list again after All projects keeps it in the address a reload shows', () => {
    const first = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=2#col-done', projects: ['alpha'], rows: ['quiet', 'alpha'] });
    const page = first.open();
    page.chooseProject('');
    const left = first.address;
    page.chooseProject('quiet');
    const reload = new Browser('light', { address: first.address, projects: ['alpha'], rows: ['quiet', 'alpha'] });
    reload.storage = first.storage;

    const reloaded = reload.open();

    assert.deepEqual([left, first.address, reloaded.projectFilter.value, reloaded.shownRows()], ['http://localhost/?board=1#col-done', 'http://localhost/?board=1&project=quiet#col-done', 'quiet', ['quiet']]);
});

// A phone shows the board's linked scope, so choosing the linked project again after All projects must make it the board's scope again, or a narrow window shows another project's cards.
test('choosing a project the picker does not list again after All projects shows only its cards at every width', () => {
    let phone = false;
    globalThis.matchMedia = () => ({ matches: phone });
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=quiet&column=done&page=2#col-done', projects: ['busy'], rows: ['quiet', 'busy'], cardScopes: [['quiet'], ['', 'busy']] });
    const page = browser.open();
    showMoreCards(page.document);
    page.chooseProject('');
    page.chooseProject('quiet');
    const desktop = page.shownCards();

    phone = true;
    page.resize(true);

    assert.deepEqual([desktop, page.shownCards(), page.boardScope()], [['quiet'], ['quiet'], 'quiet']);
});

test('a board link to a listed project still chooses its project over the stored one', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=beta' });
    browser.storage.set('intakt-project', 'alpha');

    assert.equal(browser.open().projectFilter.value, 'beta');
});

test('a project board page keeps its linked scope while no project is chosen', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done', phone: true });

    assert.equal(browser.open().boardScope(), 'alpha');
});

test('choosing a project leaves an address without a project link alone', () => {
    const browser = new Browser('light');
    const page = browser.open();
    page.history.replaceState = () => assert.fail('the address was replaced');

    page.chooseProject('beta');

    assert.equal(browser.address, 'http://localhost/reviews');
});

test('a project link keeps its breadcrumb and the Projects mark while its project is chosen', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    assert.equal(page.breadcrumbShown(), true);
    assert.equal(page.projectsMarked(), true);
});

test('choosing another project after a project link removes its breadcrumb and the Projects mark', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    page.chooseProject('beta');

    assert.equal(page.breadcrumbShown(), false);
    assert.equal(page.projectsMarked(), false);
});

test('choosing all projects after a project link removes its breadcrumb and the Projects mark', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    page.chooseProject('');

    assert.equal(page.breadcrumbShown(), false);
    assert.equal(page.projectsMarked(), false);
});

test('a pushed project list without the linked project removes its breadcrumb and the Projects mark', () => {
    const page = new Browser('light', { address: 'http://localhost/reviews?project=alpha' }).open();

    page.pushStream('projfilter', ['beta']);

    assert.equal(page.breadcrumbShown(), false);
    assert.equal(page.projectsMarked(), false);
});

test('a phone keeps the breadcrumb of a project link, because its top bar has no project filter', () => {
    const page = new Browser('light', { phone: true, address: 'http://localhost/reviews?project=alpha' }).open();

    assert.equal(page.breadcrumbShown(), true);
    assert.equal(page.projectsMarked(), true);
});

test('a project link to a project the install does not list leaves the stored project chosen', () => {
    const browser = new Browser('light', { address: 'http://localhost/reviews?project=gone' });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.equal(page.projectFilter.value, 'alpha');
});

test('a page that marks two options selected shows, filters and stores one and the same project', () => {
    const browser = new Browser('light', { projects: ['01', '1'], rows: ['01', '1'], address: 'http://localhost/reviews?project=1', linked: ['01', '1'] });

    const page = browser.open();

    assert.equal(page.projectFilter.value, browser.storage.get('intakt-project'));
    assert.deepEqual(page.shownRows(), [page.projectFilter.value]);
    assert.equal(page.projectFilter.title, page.projectFilter.value);
});

test('a project link still chooses its project when storage refuses access', () => {
    const page = new Browser('light', { storageRefused: true, address: 'http://localhost/reviews?project=alpha' }).open();

    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('the project filter still filters when storage refuses access', () => {
    const page = new Browser('light', { storageRefused: true }).open();

    page.chooseProject('alpha');

    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('a phone shows every project, because its top bar has no project filter', () => {
    const browser = new Browser('light', { phone: true });
    browser.storage.set('intakt-project', 'alpha');

    const page = browser.open();

    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('a phone shows every project after following a project link', () => {
    const page = new Browser('light', { phone: true, address: 'http://localhost/reviews?project=alpha' }).open();

    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('a window that narrows to a phone shows every project again', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');

    page.resize(true);

    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('a phone that widens to a desktop shows the chosen project only', () => {
    const browser = new Browser('light', { phone: true });
    browser.storage.set('intakt-project', 'alpha');
    const page = browser.open();

    page.resize(false);

    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('a page left behind by a visit leaves its rows alone when the width changes', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');
    page.leave();

    page.resize(true);

    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('several visits leave one width listener and one stream listener of the shell', () => {
    const page = new Browser('light').open();

    const visited = page.visit().visit().visit();

    assert.deepEqual(visited.listeners(), { streamRender: 1, widthChange: 1 });
});

test('after several visits a window that narrows to a phone and widens again filters the current page', () => {
    const page = new Browser('light').open().visit().visit();
    page.chooseProject('alpha');

    page.resize(true);
    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);

    page.resize(false);
    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('after several visits a pushed project list keeps the project the current page chose', () => {
    const page = new Browser('light').open().visit().visit();
    page.chooseProject('beta');

    page.pushStream('projfilter', ['alpha', 'beta', 'gamma']);

    assert.equal(page.projectFilter.value, 'beta');
    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
    assert.equal(page.projectFilter.title, 'beta');
});

test('the history page keeps a project only its rows name, and its choice, when a pushed list lacks it', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['alpha', 'Beta10', 'beta2'], rows: ['beta2', 'alpha', 'Beta10'], pageProjects: ['beta2'] }).open();
    page.chooseProject('beta2');

    page.pushStream('projfilter', ['alpha', 'Beta10', 'gamma']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'alpha', 'beta2', 'Beta10', 'gamma']);
    assert.equal(page.projectFilter.value, 'beta2');
    assert.deepEqual(page.shownRows(), ['beta2']);
});

test('a kept page project stays marked as the page own, so a second push keeps it too', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['alpha', 'zeta'], rows: ['zeta'], pageProjects: ['zeta'] }).open();
    page.chooseProject('zeta');

    page.pushStream('projfilter', ['alpha']);
    page.pushStream('projfilter', ['alpha', 'beta']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'alpha', 'beta', 'zeta']);
    assert.equal(page.projectFilter.value, 'zeta');
});

test('a kept page project goes back where the server put it, also before a shared name a loose comparison calls equal', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['alpha', 'zeta-02', 'zeta-2'], rows: ['zeta-02'], pageProjects: ['zeta-02'] }).open();

    page.pushStream('projfilter', ['alpha', 'zeta-2']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'alpha', 'zeta-02', 'zeta-2']);
});

test('a kept page project that differs from shared ones only in case goes back between them in byte order', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['ZETA', 'Zeta', 'zeta'], rows: ['Zeta'], pageProjects: ['Zeta'] }).open();

    page.pushStream('projfilter', ['ZETA', 'zeta']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'ZETA', 'Zeta', 'zeta']);
});

test('a kept page project that differs from a shared one only in case goes before it when its bytes do, as on the server', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['Alpha', 'alpha'], rows: ['Alpha'], pageProjects: ['Alpha'] }).open();

    page.pushStream('projfilter', ['alpha']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'Alpha', 'alpha']);
});

test('a kept page project that differs from a shared one only in case goes after it when its bytes do, as on the server', () => {
    const page = new Browser('light', { address: 'http://localhost/history', projects: ['Zeta', 'zeta'], rows: ['zeta'], pageProjects: ['zeta'] }).open();

    page.pushStream('projfilter', ['Zeta']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'Zeta', 'zeta']);
});

test('after several visits a pushed list without the chosen project falls back to all projects', () => {
    const page = new Browser('light').open().visit().visit();
    page.chooseProject('beta');

    page.pushStream('projfilter', ['alpha', 'gamma']);

    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
});

test('a page without pages under more runs the shell without a more item', () => {
    const page = new Browser('light').open();

    page.toggleRail();

    assert.equal(page.more, null);
    assert.equal(page.rail(), 'collapsed');
    assert.equal(page.press('Escape').defaultPrevented, false);
});

test('more opens its sheet and marks itself expanded', () => {
    const page = new Browser('light', { more: true }).open();

    page.tapMore();

    assert.equal(page.sheetOpen(), true);
    assert.equal(page.more.getAttribute('aria-expanded'), 'true');
});

test('more closes its open sheet again', () => {
    const page = new Browser('light', { more: true }).open();

    page.tapMore();
    page.tapMore();

    assert.equal(page.sheetOpen(), false);
    assert.equal(page.more.getAttribute('aria-expanded'), 'false');
});

test('a tap beside the sheet closes it', () => {
    const page = new Browser('light', { more: true }).open();
    page.tapMore();

    page.tapBackdrop();

    assert.equal(page.sheetOpen(), false);
    assert.equal(page.more.getAttribute('aria-expanded'), 'false');
});

test('a tap on a page in the sheet is left to its link', () => {
    const page = new Browser('light', { more: true }).open();
    page.tapMore();

    page.tapSheetLink();

    assert.equal(page.sheetOpen(), true);
});

test('escape closes the sheet and returns the focus to more', () => {
    const page = new Browser('light', { more: true }).open();
    page.tapMore();

    page.press('Escape');

    assert.equal(page.sheetOpen(), false);
    assert.equal(page.more.getAttribute('aria-expanded'), 'false');
    assert.equal(page.moreHasFocus(), true);
});

test('escape with the sheet closed leaves the focus where it is', () => {
    const page = new Browser('light', { more: true }).open();

    page.press('Escape');

    assert.equal(page.sheetOpen(), false);
    assert.equal(page.moreHasFocus(), false);
});

test('a pushed project list keeps the project this tab chose', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');

    page.pushStream('projfilter', ['alpha', 'beta', 'gamma']);

    assert.equal(page.projectFilter.value, 'beta');
    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
    assert.equal(page.projectFilter.title, 'beta');
});

test('a pushed project list that no longer names the chosen project falls back to All projects and shows every row', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');

    page.pushStream('projfilter', ['alpha']);

    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['beta', 'alpha', 'beta']);
    assert.equal(page.projectFilter.title, 'All projects');
});

test('a pushed project list adds the new project as an option without choosing it', () => {
    const page = new Browser('light').open();

    page.pushStream('projfilter', ['alpha', 'beta', 'gamma']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'alpha', 'beta', 'gamma']);
    assert.equal(page.projectFilter.value, '');
});

test('a pushed project list leaves the stored choice untouched', () => {
    const browser = new Browser('light');
    const page = browser.open();
    page.chooseProject('beta');

    page.pushStream('projfilter', ['alpha']);

    assert.equal(browser.storage.get('intakt-project'), 'beta');
});

test('a stream for another target leaves the project filter alone', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');

    page.pushStream('somewhere-else', ['alpha']);

    assert.deepEqual(page.projectFilter.options.map((option) => option.value), ['', 'alpha']);
    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
});

test('a pushed project list does nothing to a page Turbo has left', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');
    page.leave();

    page.pushStream('projfilter', ['alpha', 'beta']);

    assert.equal(page.projectFilter.value, '');
    assert.deepEqual(page.shownRows(), ['beta', 'beta']);
});

test('the project filter keeps filtering through a dropped connection and a push after it reconnects', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');
    page.pushStream('projfilter', ['alpha', 'beta']);

    // The connection drops: no stream event arrives, only the person's own choices.
    page.chooseProject('alpha');
    assert.deepEqual(page.shownRows(), ['alpha']);

    // It reconnects and the hub pushes the list again: the tab keeps its choice.
    page.pushStream('projfilter', ['alpha', 'beta', 'gamma']);

    assert.equal(page.projectFilter.value, 'alpha');
    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('choosing a project tells the page after it has hidden the other rows', () => {
    const page = new Browser('light').open();
    const seen = page.listenForShownProjects();

    page.chooseProject('beta');

    assert.deepEqual(seen, [['beta', 'beta']]);
});

test('a window that narrows to a phone tells the page it shows every row again', () => {
    const page = new Browser('light').open();
    page.chooseProject('beta');
    const seen = page.listenForShownProjects();

    page.resize(true);

    assert.deepEqual(seen, [['beta', 'alpha', 'beta']]);
});

test('a visit tells the page once the new rows are filtered', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');
    const seen = page.listenForShownProjects();

    page.visit();

    assert.deepEqual(seen, [['alpha']]);
});

// assets/column-fold.js folds a column on Escape only when the reader opened it from its strip, and a push must not forget that.
test('a pushed column keeps the mark that this tab opened it from its strip', () => {
    const page = new Browser('light').open();
    page.column('col-in-review').setAttribute('data-opened', '');

    page.pushColumn('col-in-review');

    assert.equal(page.column('col-in-review').hasAttribute('data-opened'), true);
});

// A push shows the column's first pages, so the rewrite keeps the address in line with what the column shows, and a reload shows the first pages.
test('a pushed column drops its later page from the address and keeps the project', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done' });
    const page = browser.open();

    page.pushColumn('col-done');

    assert.deepEqual([browser.address, page.history.state], ['http://localhost/?board=1&project=alpha#col-done', { turbo: { restorationIdentifier: 'visit' } }]);
});

test('a pushed column leaves an empty project address as it is and a reload keeps All projects', () => {
    const address = 'http://localhost/?board=1&project=&column=done&page=2#col-done';
    const browser = new Browser('light', { address });
    browser.storage.set('intakt-project', 'alpha');
    const page = browser.open();

    page.pushColumn('col-done');
    const reloaded = browser.open();

    assert.deepEqual([browser.address, page.projectFilter.value, reloaded.projectFilter.value], [address, '', '']);
});

test('a pushed column leaves the later page of the other column in the address', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done' });
    const page = browser.open();

    page.pushColumn('col-in-review');

    assert.equal(browser.address, 'http://localhost/?board=1&project=alpha&column=done&page=2#col-done');
});

// The startup shows All projects on every project's later page over the stored project, so a push must leave that address alone or a reload would switch to the stored project.
test('a pushed column on every project\'s later page keeps the address, so a reload keeps All projects', () => {
    const browser = new Browser('light', { address: 'http://localhost/?board=1&column=done&page=2#col-done' });
    browser.storage.set('intakt-project', 'alpha');
    const page = browser.open();

    page.pushColumn('col-done');

    assert.deepEqual([browser.address, page.projectFilter.value, browser.open().projectFilter.value], ['http://localhost/?board=1&column=done&page=2#col-done', '', '']);
});

test('a pushed column this tab never opened carries no such mark', () => {
    const page = new Browser('light').open();

    page.pushColumn('col-in-review');

    assert.equal(page.column('col-in-review').hasAttribute('data-opened'), false);
});

test('a card focused inside a column keeps focus when the column is pushed', () => {
    const page = new Browser('light').open();
    page.column('col-in-review').cards[0].focus();

    page.pushColumn('col-in-review');

    assert.equal(page.focusedLink(), '/reviews/round-1');
    assert.equal(page.column('col-in-review').cards.includes(page.focused()), true);
});

test('a term focused inside a card keeps focus when the column is pushed', () => {
    const page = new Browser('light').open();
    page.column('col-in-review').terms[1].focus();

    page.pushColumn('col-in-review');

    assert.equal(page.focused(), page.column('col-in-review').terms[1]);
});

// assets/board-map.js focuses the column a jump lands on, so a push before the next Tab must not drop the keyboard back at the page start.
test('a column focused by a jump keeps focus when it is pushed', () => {
    const page = new Browser('light').open();
    page.column('col-in-review').focus();

    page.pushColumn('col-in-review');

    assert.equal(page.focused(), page.column('col-in-review'));
});

// Escape folds a column opened from its strip only while the focus is inside that column (assets/column-fold.js), so a push must hand the focus to the pushed column's Hide.
test('Hide focused on an opened Done keeps focus on the pushed Done\'s Hide, which keeps the opened mark', () => {
    const page = new Browser('light').open();
    page.column('col-done').classList.toggle('collapsed', false);
    page.column('col-done').setAttribute('data-opened', '');
    page.column('col-done').querySelector('.col-hide').focus();

    page.pushColumn('col-done');

    assert.equal(page.focused(), page.column('col-done').querySelector('.col-hide'));
    assert.equal(page.column('col-done').hasAttribute('data-opened'), true);
    assert.equal(page.column('col-done').classList.contains('collapsed'), false);
});

test('the strip focused on a folded column keeps focus on the pushed column\'s strip', () => {
    const page = new Browser('light').open();
    page.column('col-done').querySelector('.col-fold').focus();

    page.pushColumn('col-done');

    assert.equal(page.focused(), page.column('col-done').querySelector('.col-fold'));
});

test('a pushed column leaves focus alone when it was outside the column', () => {
    const page = new Browser('light').open();
    page.railToggle.focus();

    page.pushColumn('col-in-review');

    assert.equal(page.focusedLink(), null);
});

test('a pushed column keeps the fold this tab chose', () => {
    const page = new Browser('light').open();
    page.column('col-done').classList.toggle('collapsed', false);

    page.pushColumn('col-done');

    assert.equal(page.column('col-done').classList.contains('collapsed'), false);
});

test('a Done column pushed open onto a tab that folded it is folded again and its strip says so', () => {
    const page = new Browser('light').open();

    page.pushColumn('col-done', false);

    assert.equal(page.column('col-done').classList.contains('collapsed'), true);
    assert.equal(page.column('col-done').querySelector('.col-fold').getAttribute('aria-expanded'), 'false');
});

test('a Done column pushed folded onto a tab that showed it open stays open and its strip says so', () => {
    const page = new Browser('light').open();
    page.column('col-done').classList.toggle('collapsed', false);

    page.pushColumn('col-done', true);

    assert.equal(page.column('col-done').classList.contains('collapsed'), false);
    assert.equal(page.column('col-done').querySelector('.col-fold').getAttribute('aria-expanded'), 'true');
});

test('a pushed column tells the page once its cards are filtered', () => {
    const page = new Browser('light').open();
    const seen = page.listenForShownProjects();

    page.pushColumn('col-in-review');

    assert.equal(seen.length, 1);
});

test('a pushed Working now hides the cards of the projects the filter hides', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');

    page.pushWorkingNow(['alpha', 'beta', 'beta']);

    assert.deepEqual(page.shownWorkingNow(), ['alpha']);
});

test('pushed project cards hide the cards of the projects the filter hides', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');

    page.pushProjectCards(['alpha', 'beta', 'gamma']);

    assert.deepEqual(page.shownProjectCards(), ['alpha']);
});

test('a History row pushed while one project is chosen is hidden when it is of another project', () => {
    const page = new Browser('light', { address: 'http://localhost/history' }).open();
    page.chooseProject('alpha');

    page.pushHistoryRow('beta');

    assert.deepEqual(page.shownRows(), ['alpha']);
});

test('the table that fills an empty History page is hidden when its row is of another project than the chosen one', () => {
    const page = new Browser('light', { address: 'http://localhost/history' }).open();
    page.chooseProject('alpha');
    const seen = page.listenForShownProjects();

    page.pushHistoryRow('beta', 'replace', 'history-empty');

    assert.deepEqual(page.shownRows(), ['alpha']);
    assert.equal(seen.length, 1);
});

test('a History row pushed while one project is chosen shows when it is of that project', () => {
    const page = new Browser('light', { address: 'http://localhost/history' }).open();
    page.chooseProject('alpha');
    const seen = page.listenForShownProjects();

    page.pushHistoryRow('alpha');

    assert.deepEqual(page.shownRows(), ['alpha', 'alpha']);
    assert.deepEqual(seen, [['alpha', 'alpha']]);
});

test('a pushed Meanwhile panel hides the reviews of the projects the filter hides', () => {
    const page = new Browser('light', { address: 'http://localhost/waiting' }).open();
    page.chooseProject('alpha');
    const seen = page.listenForShownProjects();

    page.pushWaitingPanel(['alpha', 'beta', 'beta']);

    assert.deepEqual(page.shownRows(), ['alpha']);
    assert.equal(seen.length, 1);
});

test('a pushed Waiting on you list hides the rows of the projects the filter hides', () => {
    const page = new Browser('light', { address: 'http://localhost/waiting' }).open();
    page.chooseProject('beta');

    page.pushWaitingPanel(['alpha', 'beta'], 'waiting-list');

    assert.deepEqual(page.shownRows(), ['beta']);
});

test('a card focused in Working now keeps focus when Working now is pushed', () => {
    const page = new Browser('light').open();
    page.workingNow().cards[1].focus();

    page.pushWorkingNow();

    assert.equal(page.focusedLink(), '/reviews/round-2');
    assert.equal(page.workingNow().cards.includes(page.focused()), true);
});

test('a pushed Up next shows only the chosen project', () => {
    const page = new Browser('light').open();
    page.chooseProject('alpha');

    page.pushUpNext(['alpha', 'beta', 'beta']);

    assert.deepEqual(page.shownUpNext(), ['alpha']);
});

test('a row focused in Up next keeps focus when Up next is pushed', () => {
    const page = new Browser('light').open();
    page.pushUpNext();
    page.upNext().cards[1].focus();

    page.pushUpNext();

    assert.equal(page.focusedLink(), '/reviews/round-2');
    assert.equal(page.upNext().cards.includes(page.focused()), true);
});

test('a pushed Working now leaves focus alone when it was outside the section', () => {
    const page = new Browser('light').open();
    page.railToggle.focus();

    page.pushWorkingNow();

    assert.equal(page.focused(), page.railToggle);
});

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { FakeElement, root } from './stimulus-controller.mjs';

const { showMoreCards } = await import(new URL('assets/column-more.js', root));

const PHONE = '(max-width: 760px)';
let phone = false;
globalThis.matchMedia = (query) => {
    assert.equal(query, PHONE);

    return { matches: phone };
};

// A card or page link as the board renders it: the scopes whose page holds it, '' being every project.
function paged(name, scopes) {
    const item = new FakeElement(name);
    item.dataset = { scopes: JSON.stringify(scopes) };

    return item;
}

// A page whose board names the scope its request linked to, or a page without a board (null).
class FakePage {
    listeners = new Map();
    // The picker's options as the layout renders them: All projects and each project the install lists.
    filter = { value: '', options: [{ value: '' }, { value: 'busy' }, { value: 'quiet' }] };

    constructor(items, scope = '') {
        this.items = items;
        this.scope = scope;
    }

    addEventListener(type, listener) {
        this.listeners.set(type, listener);
    }

    getElementById(id) {
        assert.equal(id, 'projfilter');

        return this.filter;
    }

    querySelector(selector) {
        assert.equal(selector, '.board[data-scope]');

        return null === this.scope ? null : { dataset: { scope: this.scope } };
    }

    querySelectorAll(selector) {
        if ('.col-cards > [data-page-empty]' === selector) {
            return this.lines ?? [];
        }
        assert.equal(selector, '.col-cards > [data-scopes]');

        return this.items;
    }

    // A column's hidden empty line beside the given cards, as the board renders it in a column with cards.
    emptyLineBeside(cards) {
        const line = new FakeElement('empty line');
        line.hidden = true;
        line.parentElement = {
            querySelectorAll: (selector) => {
                assert.equal(selector, ':scope > article');

                return cards;
            },
        };
        this.lines = [...(this.lines ?? []), line];

        return line;
    }

    showProject(project) {
        this.filter.value = project;
        this.listeners.get('intakt:project-shown')();
    }

    shown() {
        return this.items.filter((item) => !item.hasAttribute('data-off-page')).map((item) => item.textContent);
    }
}

// A busy project's newest card on both first pages, a busy card only on the busy page, the quiet project's newest card only on its own, and each scope's Show more.
function board() {
    phone = false;
    const page = new FakePage([
        paged('busy newest', ['', 'busy']),
        paged('busy older', ['']),
        paged('quiet newest', ['quiet']),
        paged('more of every project', ['']),
        paged('more of busy', ['busy']),
        paged('more of quiet', ['quiet']),
    ]);
    showMoreCards(page);

    return page;
}

// A column whose quiet later page a link opened: quiet's first page stays beside that page, which has a scope of its own, and the column marks it as the quiet choice's.
function quietLaterPage() {
    phone = false;
    const column = { dataset: { pagedScope: 'quiet/2', pagedProject: 'quiet' } };
    const items = [
        paged('busy newest', ['', 'busy']),
        paged('quiet newest', ['quiet']),
        paged('quiet older', ['quiet/2']),
        paged('more of quiet', ['quiet']),
        paged('quiet newest 12', ['quiet/2']),
    ];
    items.forEach((item) => {
        item.parentElement = column;
    });
    const page = new FakePage(items, 'quiet');
    page.filter.value = 'quiet';
    showMoreCards(page);

    return { page, column };
}

test('a later page a link opened shows while its project stays chosen', () => {
    const { page } = quietLaterPage();

    assert.deepEqual(page.shown(), ['quiet older', 'quiet newest 12']);
});

test('a later page of a project the picker does not list shows although the picker holds all projects', () => {
    phone = false;
    const column = { dataset: { pagedScope: 'quiet/2', pagedProject: 'quiet' } };
    const items = [paged('busy newest', ['', 'busy']), paged('quiet older', ['quiet/2']), paged('quiet newest 12', ['quiet/2'])];
    items.forEach((item) => {
        item.parentElement = column;
    });
    const page = new FakePage(items, 'quiet');
    page.filter.options = [{ value: '' }, { value: 'busy' }];
    showMoreCards(page);

    assert.deepEqual(page.shown(), ['quiet older', 'quiet newest 12']);
});

test('choosing another project and back shows that projects first page, not the later one', () => {
    const { page, column } = quietLaterPage();

    // The layout's filter drops the column's later-page marks on a choice (templates/dashboard/base.html.twig).
    column.dataset = {};
    page.scope = '';
    page.showProject('busy');
    page.showProject('quiet');

    assert.deepEqual(page.shown(), ['quiet newest', 'more of quiet']);
});

// The reviewed sequence: a desktop reader leaves a linked later page for another project, then narrows the window; the layout cleared the board's linked scope with the marks, so the phone shows every project's first page, not the page left behind.
test('a window that narrows to a phone after a project choice on a later page shows every projects first page', () => {
    const { page, column } = quietLaterPage();
    page.items = [paged('every project newest', ['', 'busy']), ...page.items];

    column.dataset = {};
    page.scope = '';
    page.showProject('busy');
    phone = true;
    page.showProject('busy');

    assert.deepEqual(page.shown(), ['every project newest', 'busy newest']);
});

test('a column without later-page marks shows the chosen projects first page beside a paged column', () => {
    const { page } = quietLaterPage();
    page.items = [...page.items, paged('quiet in another column', ['', 'quiet'])];

    page.showProject('quiet');

    assert.deepEqual(page.shown(), ['quiet older', 'quiet newest 12', 'quiet in another column']);
});

test('all projects shows the first page over every project and its own show more', () => {
    const page = board();

    assert.deepEqual(page.shown(), ['busy newest', 'busy older', 'more of every project']);
});

test('choosing the quieter project shows its newest card and its own show more without a request', () => {
    const page = board();

    page.showProject('quiet');

    assert.deepEqual(page.shown(), ['quiet newest', 'more of quiet']);
});

test('choosing all projects again shows the page over every project again', () => {
    const page = board();
    page.showProject('busy');

    page.showProject('');

    assert.deepEqual(page.shown(), ['busy newest', 'busy older', 'more of every project']);
});

test('a phone shows the page over every project whatever the filter holds', () => {
    const page = board();
    phone = true;

    page.showProject('quiet');

    assert.deepEqual(page.shown(), ['busy newest', 'busy older', 'more of every project']);
});

test('a page without the project filter shows the page over every project', () => {
    phone = false;
    const page = new FakePage([paged('busy newest', ['', 'busy']), paged('quiet newest', ['quiet'])]);
    page.getElementById = () => null;

    showMoreCards(page);

    assert.deepEqual(page.shown(), ['busy newest']);
});

test('a phone keeps the project scope its page link requested', () => {
    phone = true;
    const page = new FakePage([paged('busy newest', ['', 'busy']), paged('quiet older', ['quiet'])], 'quiet');

    showMoreCards(page);

    assert.deepEqual(page.shown(), ['quiet older']);
});

test('a phone keeps the linked project when a live column replaces the cards', () => {
    phone = true;
    const page = new FakePage([paged('quiet older', ['quiet'])], 'quiet');
    showMoreCards(page);

    page.items = [paged('pushed newest', ['', 'quiet']), paged('pushed other', [''])];
    page.showProject('');

    assert.deepEqual(page.shown(), ['pushed newest']);
});

test('a phone shows every project after a visit from a project page to the whole board', () => {
    phone = true;
    const page = new FakePage([paged('quiet older', ['quiet'])], 'quiet');
    showMoreCards(page);

    page.items = [paged('busy newest', ['', 'busy']), paged('quiet newest', ['', 'quiet'])];
    page.scope = '';
    page.showProject('');

    assert.deepEqual(page.shown(), ['busy newest', 'quiet newest']);
});

test('a phone shows the linked project after a visit from the whole board to a project page', () => {
    phone = true;
    const page = new FakePage([paged('busy newest', ['', 'busy'])]);
    showMoreCards(page);

    page.items = [paged('busy newest', ['', 'busy']), paged('quiet older', ['quiet'])];
    page.scope = 'quiet';
    page.showProject('');

    assert.deepEqual(page.shown(), ['quiet older']);
});

test('a phone shows every project on a page without a board', () => {
    phone = true;
    const page = new FakePage([paged('busy newest', ['', 'busy']), paged('quiet older', ['quiet'])], null);

    showMoreCards(page);

    assert.deepEqual(page.shown(), ['busy newest']);
});

test('a phone column without a card of its linked project shows its empty line', () => {
    phone = true;
    const busy = paged('busy newest', ['', 'busy']);
    const page = new FakePage([busy], 'quiet');
    const line = page.emptyLineBeside([busy]);

    showMoreCards(page);

    assert.deepEqual([page.shown(), line.hidden], [[], false]);
});

test('a column keeps its empty line hidden while one of its cards is shown', () => {
    phone = true;
    const quiet = paged('quiet older', ['quiet']);
    const page = new FakePage([quiet], 'quiet');
    const line = page.emptyLineBeside([quiet]);

    showMoreCards(page);

    assert.equal(line.hidden, true);
});

test('a column whose cards the project filter hid shows its empty line', () => {
    phone = false;
    const busy = paged('busy newest', ['', 'busy']);
    busy.hidden = true;
    const page = new FakePage([busy]);
    const line = page.emptyLineBeside([busy]);

    showMoreCards(page);

    assert.equal(line.hidden, false);
});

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
    filter = { value: '' };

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
        assert.equal(selector, '.col-cards > [data-scopes]');

        return this.items;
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

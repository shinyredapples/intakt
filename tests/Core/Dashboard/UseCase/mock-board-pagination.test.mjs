import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const mock = readFileSync(new URL('../../../../docs/design/mocks/assets/intakt.js', import.meta.url), 'utf8');

// The mock script is one closure that draws the whole page, so the test takes the paging code itself out of it.
function declaration(start) {
    const from = mock.indexOf(start);
    assert.notEqual(from, -1, `the mock declares ${start}`);
    let depth = 0;
    for (let at = mock.indexOf('{', from); at < mock.length; at++) {
        depth += mock[at] === '{' ? 1 : mock[at] === '}' ? -1 : 0;
        if (depth === 0) {
            return mock.slice(from, at + 1);
        }
    }
    throw new Error(`${start} never closes`);
}

const { pageColumn, paginate } = runInNewContext(
    `${mock.match(/const PAGE = \d+;/)[0]}\n${declaration('function paginate(')}\n${declaration('function pageColumn(')}\n({ pageColumn, paginate });`,
);

class FakeCard {
    hidden = false;
    filtered = false;

    constructor(project) {
        this.project = project;
    }

    hasAttribute(name) {
        assert.equal(name, 'data-filtered');

        return this.filtered;
    }
}

// A board column as the mock draws it: its cards, then the list the Show more button is added to.
class FakeColumn {
    dataset = {};
    more = null;

    constructor(projects) {
        this.cards = projects.map((project) => new FakeCard(project));
    }

    querySelectorAll(selector) {
        assert.equal(selector, '.card');

        return this.cards;
    }

    querySelector(selector) {
        if (selector === '.more-btn') {
            return this.more;
        }
        assert.equal(selector, '.col-cards');

        return {
            insertAdjacentHTML: (position, html) => {
                assert.equal(position, 'beforeend');
                assert.match(html, /class="[^"]*more-btn"/);
                this.more = { style: {}, textContent: '', onclick: null };
            },
        };
    }

    shown() {
        return this.cards.filter((card) => !card.hidden).length;
    }

    offersMore() {
        return this.more.style.display !== 'none';
    }

    showProject(project) {
        this.cards.forEach((card) => {
            card.filtered = project !== 'all' && card.project !== project;
            card.hidden = card.filtered;
        });
        paginate(this);
    }
}

// The stress demo's Ready column: 43 cards, 15 of them of field-notes.
function crowdedReady() {
    const column = new FakeColumn(Array.from({ length: 43 }, (unused, index) => (index % 3 === 0 ?'field-notes' : 'acme-shop')));
    pageColumn(column);

    return column;
}

test('a crowded column shows its first twelve cards and offers the other thirty-one', () => {
    const column = crowdedReady();

    assert.equal(column.shown(), 12);
    assert.equal(column.cards.slice(0, 12).every((card) => !card.hidden), true);
    assert.equal(column.more.textContent, 'Show 31 more');
    assert.equal(column.offersMore(), true);
});

test('show more reveals only the next twelve cards and keeps offering the rest', () => {
    const column = crowdedReady();

    column.more.onclick();

    assert.equal(column.shown(), 24);
    assert.equal(column.cards.slice(0, 24).every((card) => !card.hidden), true);
    assert.equal(column.more.textContent, 'Show 19 more');
    assert.equal(column.offersMore(), true);
});

test('each further click reveals one more page until the last partial page hides the button', () => {
    const column = crowdedReady();

    column.more.onclick();
    column.more.onclick();
    assert.equal(column.shown(), 36);
    assert.equal(column.more.textContent, 'Show 7 more');

    column.more.onclick();
    assert.equal(column.shown(), 43);
    assert.equal(column.offersMore(), false);
});

test('a column whose revealed pages hold every card offers no show more', () => {
    const column = new FakeColumn(Array.from({ length: 24 }, () => 'acme-shop'));
    pageColumn(column);

    column.more.onclick();

    assert.equal(column.shown(), 24);
    assert.equal(column.offersMore(), false);
});

test('a chosen project pages only its own cards within the revealed limit', () => {
    const column = crowdedReady();
    column.more.onclick();

    column.showProject('field-notes');

    assert.equal(column.shown(), 15);
    assert.equal(column.cards.filter((card) => card.project === 'acme-shop').every((card) => card.hidden), true);
    assert.equal(column.offersMore(), false);
});

test('choosing all projects again keeps the pages already revealed', () => {
    const column = crowdedReady();
    column.more.onclick();
    column.showProject('field-notes');

    column.showProject('all');

    assert.equal(column.shown(), 24);
    assert.equal(column.more.textContent, 'Show 19 more');
});

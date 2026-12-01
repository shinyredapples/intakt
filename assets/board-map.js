const BOARD = '.board';
const WRAP = '.board-wrap';
// The phone shows the switcher instead of the column heads only on a board that carries it, so a board whose script failed to load keeps its titles (assets/styles/components.css).
const MAPPED = 'data-mapped';
const MAP = '.stagemap';
const SWITCHER = '.colswitch';
const JUMP = '.sm-seg, .colswitch button';
const COLUMN = ':scope > .col';
// What can cover the bottom of the viewport, the lowest first: a phone's rail, and the demo caption, which sits above it there.
const BOTTOM_COVERS = ['.rail-in', '.tour-caption'];
// A column with less than this in view shows no readable first line, so a jump brings it up.
const HEAD = 44;
// The slack assets/board-edge.js allows, so a column within a rounding error of the edge counts as in view.
const SLACK = 4;
// The mock's pause after the last scroll event of a swipe, so the switcher follows where the board settled rather than every frame on the way.
const SETTLE_MS = 80;
// The switcher's own inset, so the pressed button keeps the same room on its left as the first one has.
const SWITCHER_INSET = 16;

// Not a Stimulus controller, for the reason assets/column-fold.js gives. The column map (DESIGN.md, Board edge and stage map) and the phone's switcher (Phone patterns) both jump to a column; a fold (by a click, or by Escape in assets/column-fold.js, which runs first because the layout starts it first), a resize and the layout's project filter change how far the board reaches, so each measures the map again.
export function mapBoardColumns(page, view) {
    let settling = null;
    const measure = () => markMap(page);
    const stopSettling = () => {
        view.clearTimeout(settling);
        settling = null;
    };

    page.addEventListener('click', (event) => {
        const jump = event.target?.closest?.(JUMP);
        if (jump) {
            jumpTo(page, view, jump);
        }
        measure();
    });
    page.addEventListener('keydown', measure);
    // Captured, because a scroll does not bubble from the board to the page.
    page.addEventListener('scroll', (event) => {
        const board = page.querySelector(BOARD);
        if (!board || event.target !== board) {
            return;
        }
        measure();
        stopSettling();
        settling = view.setTimeout(() => {
            settling = null;
            // A visit can replace the board before the swipe settles, and the old board's position says nothing about the new one's switcher.
            if (board.isConnected && page.querySelector(BOARD) === board) {
                pressSettledColumn(page, board);
            }
        }, SETTLE_MS);
    }, { capture: true, passive: true });
    page.addEventListener('turbo:before-render', stopSettling);
    page.addEventListener('intakt:project-shown', measure);
    view.addEventListener('resize', measure);
    // A page Turbo restores from its cache keeps the pressed button it was left with, while its board starts at its first column again, so every render presses the column the board shows.
    const settle = () => {
        measure();
        const board = page.querySelector(BOARD);
        if (board) {
            board.closest(WRAP).toggleAttribute(MAPPED, true);
            pressSettledColumn(page, board);
        }
    };
    page.addEventListener('turbo:render', settle);
    page.addEventListener('turbo:load', settle);
    settle();
}

function columnsOf(board) {
    return [...board.querySelectorAll(COLUMN)];
}

// Measured from the first column, so a phone board's inset, which its snapping keeps, is never scrolled past.
function startOf(column, columns) {
    return column.offsetLeft - columns[0].offsetLeft;
}

// The focus follows the jump, so the next Tab reaches the column's first control (Hide on an open Backlog or Done, a card, or the strip) rather than the first column's; preventScroll leaves the motion to the scrolls.
function jumpTo(page, view, jump) {
    const id = jump.getAttribute('aria-controls');
    const column = id ? page.getElementById(id) : null;
    const board = column?.closest(BOARD);
    if (!board) {
        return;
    }
    const behavior = view.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    board.scrollTo({ left: startOf(column, columnsOf(board)), behavior });
    // The page can stand anywhere: scrolled down a long column under the pinned switcher, or with the map or the switcher at the bottom of the viewport and the columns below it. Either way it moves until the column starts just below the bar, where the bar will be by then.
    const bar = jump.closest(`${MAP}, ${SWITCHER}`);
    if (bar) {
        const top = column.getBoundingClientRect().top;
        const bottom = visibleBottom(page, view, board);
        const landing = landingOf(page, view, bar, top, bottom);
        if (top < landing || top + HEAD > bottom) {
            view.scrollBy({ top: top - landing, behavior });
        }
    }
    column.focus({ preventScroll: true });
}

// The phone's switcher is sticky, so the column is aimed at the bottom of the pinned switcher. The map moves with the page, so the two keep their distance and the map is aimed at the document's scroll padding, which clears the sticky top bar; where that leaves the column no room, as with the demo caption in a short window, the column takes the map's place there.
function landingOf(page, view, bar, top, bottom) {
    const rect = bar.getBoundingClientRect();
    const style = view.getComputedStyle(bar);
    if ('sticky' === style.position) {
        return Number.parseFloat(style.top) + rect.height;
    }
    const clear = Number.parseFloat(view.getComputedStyle(page.documentElement).scrollPaddingTop) || 0;
    const landing = clear + (top - rect.top);

    return landing + HEAD > bottom ? clear : landing;
}

// A wide screen's rail also ends at the viewport's bottom, but stands beside the board and covers none of it; a closed caption has no box.
function visibleBottom(page, view, board) {
    const area = board.getBoundingClientRect();

    return BOTTOM_COVERS.reduce((bottom, selector) => {
        const cover = page.querySelector(selector)?.getBoundingClientRect();
        const covers = cover && cover.left < area.right && cover.right > area.left && cover.bottom >= bottom - SLACK;

        return covers ? Math.min(bottom, cover.top) : bottom;
    }, view.innerHeight);
}

function markMap(page) {
    const board = page.querySelector(BOARD);
    const map = page.querySelector(MAP);
    if (!board || !map) {
        return;
    }
    const wider = board.scrollWidth > board.clientWidth + SLACK;
    map.hidden = !wider;
    if (!wider) {
        return;
    }
    const columns = columnsOf(board);
    const left = board.scrollLeft;
    const right = left + board.clientWidth;
    const shown = columns.map((column) => {
        const start = startOf(column, columns);

        return start >= left - SLACK && start + column.offsetWidth <= right + SLACK;
    });
    map.querySelectorAll('.sm-seg').forEach((segment, i) => segment.classList.toggle('in', shown[i] ?? false));
    const first = shown.indexOf(true) + 1;
    map.querySelector('.sm-text').textContent = first > 0 ? `Columns ${first} to ${shown.lastIndexOf(true) + 1} of ${columns.length}` : '';
}

function pressSettledColumn(page, board) {
    const switcher = page.querySelector(SWITCHER);
    const columns = columnsOf(board);
    if (!switcher || columns.length === 0) {
        return;
    }
    const distances = columns.map((column) => Math.abs(startOf(column, columns) - board.scrollLeft));
    const settled = distances.indexOf(Math.min(...distances));
    const buttons = [...switcher.querySelectorAll('button')];
    buttons.forEach((button, i) => button.setAttribute('aria-pressed', String(i === settled)));
    // A switcher button that holds the keyboard focus keeps the strip where it is, so a swipe never scrolls the focused button out of view (WCAG 2.4.11).
    if (buttons[settled] && !buttons.includes(page.activeElement)) {
        switcher.scrollLeft = Math.max(0, buttons[settled].offsetLeft - SWITCHER_INSET);
    }
}

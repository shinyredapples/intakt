const PAGED = '.col-cards > [data-scopes]';
const SCOPED = '.board[data-scope]';
const OFF_PAGE = 'data-off-page';
const EMPTY = '.col-cards > [data-page-empty]';
const CARD = ':scope > article';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. The server marks each card and page link with the scopes whose page holds it ('' is every project), so a filter change shows the chosen project's page without a request. A phone has no project picker, so it keeps the scope the request linked to, or every project's page when none (#2732).
export function showMoreCards(page) {
    // The layout runs this once, but a Turbo visit swaps in a page linked to another scope, so each run reads it again. The board names it rather than each column, because a live update replaces only columns.
    const show = () => showPages(page, page.querySelector(SCOPED)?.dataset.scope ?? '');
    page.addEventListener('intakt:project-shown', show);
    show();
}

function showPages(page, linked) {
    const filter = page.getElementById('projfilter');
    // The board accepts a project any card carries, but the picker lists only the install's projects until the layout adds the linked one, so a linked project it does not hold keeps its page whatever the picker shows.
    const listed = filter !== null && [...filter.options].some((option) => option.value === linked);
    const chosen = listed && !matchMedia(PHONE).matches ? filter.value : linked;
    page.querySelectorAll(PAGED).forEach((item) => {
        // A column a later page was asked for marks that page's scope and the choice it belongs to; any other choice shows its own first page there.
        const column = item.parentElement?.dataset ?? {};
        const scope = column.pagedProject === chosen ? column.pagedScope : chosen;
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(scope));
    });
    // The layout's filter hid other projects' cards before it told this module, so both ways a card can be gone are settled here.
    page.querySelectorAll(EMPTY).forEach((line) => {
        line.hidden = [...line.parentElement.querySelectorAll(CARD)].some((card) => !card.hidden && !card.hasAttribute(OFF_PAGE));
    });
}

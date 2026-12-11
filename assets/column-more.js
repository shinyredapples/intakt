const PAGED = '.col-cards > [data-scopes]';
const SCOPED = '.col-cards[data-scope]';
const OFF_PAGE = 'data-off-page';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. The server marks each card and page link with the scopes whose page holds it ('' is every project), so a filter change shows the chosen project's page without a request. A phone has no project picker, so it keeps the scope the request linked to, or every project's page when none (#2732).
export function showMoreCards(page) {
    let linked = '';
    const show = () => {
        // The layout runs this once, but a Turbo visit swaps in a page linked to another scope, so each run reads it again; only a board of pushed columns carries none and keeps the last one.
        linked = page.querySelector(SCOPED)?.dataset.scope ?? linked;
        showPages(page, linked);
    };
    page.addEventListener('intakt:project-shown', show);
    show();
}

function showPages(page, linked) {
    const filter = page.getElementById('projfilter');
    const chosen = filter !== null && !matchMedia(PHONE).matches ? filter.value : linked;
    page.querySelectorAll(PAGED).forEach((item) => {
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(chosen));
    });
}

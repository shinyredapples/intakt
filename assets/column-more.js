const PAGED = '.col-cards > [data-scopes]';
const OFF_PAGE = 'data-off-page';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. The server marks each card and page link with the scopes whose page holds it ('' is every project), so a filter change shows the chosen project's page without a request. A phone has no project picker, so it keeps the scope the request linked to, or every project's page when none (#2732).
export function showMoreCards(page) {
    // A pushed column carries no linked scope, so it is read once from the loaded page.
    const linked = page.querySelector('.col-cards[data-scope]:not([data-scope=""])')?.dataset.scope ?? '';
    page.addEventListener('intakt:project-shown', () => showPages(page, linked));
    showPages(page, linked);
}

function showPages(page, linked) {
    const filter = page.getElementById('projfilter');
    const chosen = filter !== null && !matchMedia(PHONE).matches ? filter.value : linked;
    page.querySelectorAll(PAGED).forEach((item) => {
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(chosen));
    });
}

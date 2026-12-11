const PAGED = '.col-cards > [data-scopes]';
const OFF_PAGE = 'data-off-page';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. A phone has no project picker, so it keeps the scope the request linked to, or every project's page when none, instead of a filter value (#2732).
export function showMoreCards(page) {
    // A live column replacement carries no linked project, so the scope is read once from the loaded page.
    const linked = page.querySelector('.col-cards[data-scope]:not([data-scope=""])')?.dataset.scope ?? '';
    page.addEventListener('intakt:project-shown', () => showPages(page, linked));
    showPages(page, linked);
}

function showPages(page, linked) {
    const filter = page.getElementById('projfilter');
    const desktop = filter !== null && !matchMedia(PHONE).matches;
    page.querySelectorAll(PAGED).forEach((item) => {
        const chosen = desktop ? filter.value : linked;
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(chosen));
    });
}

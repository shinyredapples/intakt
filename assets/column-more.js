const PAGED = '.col-cards > [data-scopes]';
const OFF_PAGE = 'data-off-page';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. A phone has no project picker, so it keeps the scope the request linked to, or every project's page when none, instead of a filter value (#2732).
export function showMoreCards(page) {
    page.addEventListener('intakt:project-shown', () => showPages(page));
    showPages(page);
}

function showPages(page) {
    const filter = page.getElementById('projfilter');
    const desktop = filter !== null && !matchMedia(PHONE).matches;
    page.querySelectorAll(PAGED).forEach((item) => {
        const chosen = desktop ? filter.value : (item.closest('.col-cards')?.dataset.scope ?? '');
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(chosen));
    });
}

const PAGED = '.col-cards > [data-scopes]';
const OFF_PAGE = 'data-off-page';
const PHONE = '(max-width: 760px)';

// Not a Stimulus controller, for the reason assets/column-fold.js gives. The board renders each column's first page over every project and the first page of each project, each card and page link naming the scopes whose page holds it ('' is every project); this shows those of the scope the layout's project filter shows and marks the rest off the page. A phone has no filter, so it shows every project's page (#2732).
export function showMoreCards(page) {
    page.addEventListener('intakt:project-shown', () => showPages(page));
    showPages(page);
}

function showPages(page) {
    const filter = page.getElementById('projfilter');
    const chosen = filter !== null && !matchMedia(PHONE).matches ? filter.value : '';
    page.querySelectorAll(PAGED).forEach((item) => {
        item.toggleAttribute(OFF_PAGE, !JSON.parse(item.dataset.scopes).includes(chosen));
    });
}

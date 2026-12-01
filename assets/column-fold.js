const FOLD_BUTTON = '.col-fold, .col-hide';
// Set on a column the reader opened from its strip, so Escape folds only that and leaves a Done the board opened by itself (Board::startsCollapsed) open.
const OPENED = 'data-opened';

// Not a Stimulus controller, because a page the hub cannot reach loads no import map and still shows the board. Listens on the page once, so a board a visit or a live update puts in later is covered too.
export function foldColumns(page) {
    page.addEventListener('click', (event) => {
        const button = event.target?.closest?.(FOLD_BUTTON);
        if (button) {
            fold(button);
        }
    });
    page.addEventListener('keydown', foldOnEscape);
}

// Escape folds back a column the reader opened from its strip (#1460, D6). The focus goes to the strip, so the next Tab goes on from there.
function foldOnEscape(event) {
    // On a glossary term Escape only closes its tip (assets/term-dismiss.js), so the reader keeps their place.
    if (event.key !== 'Escape' || event.target?.closest?.('.term')) {
        return;
    }
    const column = event.target?.closest?.('.col');
    const hide = column?.querySelector('.col-hide');
    // A phone shows no Hide, because its columns never fold (DESIGN.md, Phone patterns).
    if (!hide || !column.hasAttribute(OPENED) || column.classList.contains('collapsed') || hide.getClientRects().length === 0) {
        return;
    }
    event.preventDefault();
    fold(hide);
}

function fold(button) {
    const column = button.closest('.col');
    const open = button.classList.contains('col-fold');

    column.toggleAttribute(OPENED, open);
    column.classList.toggle('collapsed', !open);
    column.querySelector('.col-fold').setAttribute('aria-expanded', String(open));
    // The pressed button disappears with the state it changed, so the focus goes to the one that changes it back.
    column.querySelector(open ? '.col-hide' : '.col-fold').focus();
}

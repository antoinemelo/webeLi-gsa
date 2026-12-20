'use strict';

(() => {
    const toggle = document.querySelector('.menu-button');
    const tools = document.getElementById('tools');
    const create = document.querySelector('.new-doc');
    // Un seul crayon et une seule action, y compris au changement d’orientation.
    const edit = document.querySelector('.edit-toggle');
    const documents = document.querySelector('.project-nav .nav-documents');
    if (edit && documents) {
        const mobile = matchMedia('(max-width: 850px)');
        const position = () => (mobile.matches ? documents : toggle).before(edit);
        position();
        mobile.addEventListener('change', position);
    }
    const isOpen = () => toggle.getAttribute('aria-expanded') === 'true';
    const setOpen = open => toggle.setAttribute('aria-expanded', String(open));
    toggle.addEventListener('click', () => setOpen(!isOpen()));
    function dismiss(event) {
        if (!tools.contains(event.target) && !toggle.contains(event.target)) setOpen(false);
        if (create?.open && !create.contains(event.target)) create.open = false;
    }
    document.addEventListener('click', dismiss);
    document.addEventListener('focusin', dismiss);
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        if (isOpen()) {
            setOpen(false);
            toggle.focus();
        } else if (create?.open) {
            create.open = false;
            create.querySelector('summary').focus();
        }
    });
})();

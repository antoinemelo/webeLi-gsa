'use strict';

(() => {
    // No absolute overlay across table rows. Other controls keep their own touch targets.
    document.addEventListener('click', event => {
        const row = event.target.closest('.doc-line');
        if (!row || event.defaultPrevented || event.target.closest('a, button, summary, input, select')) return;
        row.querySelector('.op-trigger')?.click();
    });
    const selector = document.querySelector('.version-picker select');
    selector?.addEventListener('change', () => selector.form.requestSubmit());
    // Ne répéter le nom dans le détail que si la colonne « Qui » le coupe.
    const names = document.querySelectorAll('.ops-table details .op-name');
    if (names.length && 'ResizeObserver' in window) {
        const observer = new ResizeObserver(entries => {
            for (const {target: name} of entries) {
                const full = name.closest('.document').querySelector('.op-full-name');
                full.hidden = name.scrollWidth <= name.clientWidth;
            }
        });
        names.forEach(name => observer.observe(name));
    }
    // Le menu de création suit le tiers affiché, même avant la prochaine recherche.
    const party = document.querySelector('.doc-filters select[name=party]');
    const menu = document.querySelector('.new-doc');
    if (menu && party) {
        const updateMenu = () => {
            const match = /^([dc])(\d*)$/.exec(party.value);
            for (const group of menu.querySelectorAll('[data-side]')) {
                group.hidden = !!match && group.dataset.side !== match[1];
                for (const link of group.querySelectorAll('[data-param]')) {
                    const url = new URL(link.href);
                    const key = link.dataset.param;
                    if (!group.hidden && match?.[2]) url.searchParams.set(key, match[2]);
                    else url.searchParams.delete(key);
                    link.setAttribute('href', url.search);
                }
            }
        };
        party.addEventListener('change', updateMenu);
        menu.addEventListener('toggle', () => { if (menu.open) updateMenu(); });
    }
    const params = new URLSearchParams(location.search);
    const key = ['msa-row', params.get('p'), params.get('page'), params.get('report')].join(':');
    document.addEventListener('click', event => {
        const link = event.target.closest('a');
        const row = link?.closest('[data-return-row]');
        if (!row || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        try {
            sessionStorage.setItem(key, JSON.stringify({
                id: row.dataset.returnRow, top: row.getBoundingClientRect().top,
                left: row.closest('.table-wrap').scrollLeft
            }));
        } catch { /* Le retour reste possible sans stockage local. */ }
    });
    const id = params.get('row');
    if (!id || !/^\d+$/.test(id)) return;
    const row = document.querySelector('[data-return-row="' + id + '"]');
    if (!row) return;
    let position;
    try { position = JSON.parse(sessionStorage.getItem(key)); } catch {}
    if (position?.id === id && position.top >= 0 && position.top < innerHeight) {
        row.closest('.table-wrap').scrollLeft = position.left;
        window.scrollBy(0, row.getBoundingClientRect().top - position.top);
    } else {
        row.scrollIntoView({block:'nearest'});
    }
})();

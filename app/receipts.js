'use strict';

(() => {
    const dialog = document.querySelector('.debtor-sheet');
    if (!dialog?.showModal || !window.fetch) return;

    const title = dialog.querySelector('h2');
    const content = dialog.querySelector('.entry');
    const feedback = dialog.querySelector('[role=alert]');
    const footer = dialog.querySelector('.sheet-foot');
    const cancel = footer.querySelector('[type=button]');
    const submit = footer.querySelector('[type=submit]');
    const close = dialog.querySelector('.close');
    const status = document.getElementById('debtor-status');
    let source, choices, loading, saving = false, timer;

    function warn(message) {
        feedback.textContent = message;
        feedback.hidden = !message;
        dialog.querySelector('.sheet-content').scrollTop = 0;
    }

    async function retrieve(url, options) {
        const response = await fetch(url, { headers: { 'X-MSA-Panel': 'debitors' }, ...options });
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const error = doc.querySelector('main [role=alert]:not([hidden])');
        if (error) throw new Error(error.textContent);
        if (!response.ok || !doc.querySelector('#payment, .document-form, #debtor-table, .journal')) {
            throw new Error('Rechargez la page et reconnectez-vous si nécessaire.');
        }
        return doc;
    }

    function showChoices() {
        warn('');
        title.textContent = source.getAttribute('aria-label');
        footer.hidden = true;
        content.replaceChildren(choices);
        title.focus({preventScroll:true});
    }

    async function load(link) {
        const request = loading = new AbortController();
        warn('');
        footer.hidden = true;
        title.textContent = source.getAttribute('aria-label');
        content.textContent = 'Chargement…';
        if (!dialog.open) dialog.showModal();
        try {
            const doc = await retrieve(link.href, { signal: request.signal });
            if (request.signal.aborted || !dialog.open) return;
            const list = doc.querySelector('.journal');
            if (list?.querySelector('a.op-trigger')) {
                choices = list;
                showChoices();
                return;
            }
            const invoice = source.dataset.debtorEdit.startsWith('claim-');
            const form = doc.querySelector(invoice ? '.document-form' : '#payment[data-edit]');
            if (!form || form.elements.action.value !== (invoice ? 'claim' : 'receive')) {
                throw new Error('Cette écriture est indisponible. Rechargez la page.');
            }
            form.setAttribute('action', link.href);
            const save = form.querySelector('button[type=submit]');
            submit.textContent = save.textContent;
            save.remove();
            form.id = 'debtor-form';
            content.replaceChildren(form);
            if (invoice) {
                const heading = doc.querySelector('.documents .caption');
                const print = doc.querySelector('.document-heading a');
                if (heading && print) {
                    print.target = '_blank';
                    print.rel = 'noopener';
                    heading.append(print);
                    content.prepend(heading);
                }
                const removal = doc.querySelector('.delete-invoice');
                if (removal) {
                    removal.querySelector('form')?.setAttribute('action', link.href);
                    content.append(removal);
                }
                const counts = doc.querySelector('.document-counts');
                if (counts) content.append(counts);
            } else {
                setupPayment(form);
            }
            form.querySelectorAll('input[type=date]').forEach(setupDateField);
            title.textContent = invoice ? 'Modifier la facture' : 'Modifier l’encaissement';
            cancel.textContent = choices ? '‹ Liste' : 'Annuler';
            footer.hidden = false;
            title.focus({preventScroll:true});
        } catch (error) {
            if (request.signal.aborted) return;
            content.replaceChildren();
            warn(error instanceof TypeError ? 'Chargement impossible. Vérifiez la connexion.' : error.message);
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-debtor-edit], .debtor-sheet a.op-trigger');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (link.hasAttribute('data-debtor-edit')) {
            source = link;
            choices = null;
            status.textContent = '';
        }
        load(link);
    });
    close.addEventListener('click', () => dialog.close());
    cancel.addEventListener('click', () => choices ? showChoices() : dialog.close());
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        loading?.abort();
        content.replaceChildren();
        choices = null;
    });

    dialog.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        const form = event.target;
        const table = document.getElementById('debtor-table');
        const body = new FormData(form);
        const deleting = body.get('action') === 'delete-invoice';
        if (deleting && event.submitter?.name === 'confirm') body.set('confirm', event.submitter.value);
        body.set('q', table.dataset.search);
        body.set('result_page', table.dataset.page);
        body.set('size', table.dataset.size);
        saving = true;
        form.inert = true;
        dialog.querySelectorAll('button').forEach(button => button.disabled = true);
        try {
            const doc = await retrieve(form.getAttribute('action'), { method: 'POST', body });
            const gap = doc.querySelector('.payment-gap');
            if (gap) {
                warn('');
                form.querySelector('.payment-gap')?.remove();
                form.append(gap);
                setupPaymentGap(form);
                return;
            }
            const next = doc.getElementById('debtor-table');
            if (!next) throw new Error('Enregistrement à vérifier. Rechargez le tableau.');
            const position = table.querySelector('.ledger-table')?.scrollLeft || 0;
            const top = window.scrollY;
            table.replaceWith(next);
            const updated = next.querySelector('[data-debtor-edit="' + source.dataset.debtorEdit + '"]');
            if (position) next.querySelector('.ledger-table')?.scrollTo(position, 0);
            dialog.close();
            (updated || [...document.querySelectorAll('.edit-toggle')].find(el => el.offsetWidth))?.focus({ preventScroll: true });
            window.scrollTo(0, top);
            status.textContent = deleting ? 'Facture supprimée' : (form.elements.action.value === 'claim' ? 'Facture modifiée' : 'Encaissement modifié');
            clearTimeout(timer);
            timer = setTimeout(() => status.textContent = '', 2300);
        } catch (error) {
            warn(error instanceof TypeError ? 'Connexion interrompue. Vérifiez le tableau avant de réessayer.' : error.message);
        } finally {
            saving = false;
            form.inert = false;
            dialog.querySelectorAll('button').forEach(button => button.disabled = false);
        }
    });
})();

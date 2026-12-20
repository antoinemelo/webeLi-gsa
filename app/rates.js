'use strict';

// N’envoyer ni le justificatif ni les autres champs du formulaire lors d’une relance.
for (const button of document.querySelectorAll('button[name=refresh_rate]')) {
    const form = button.form;
    if (!form) continue;
    const fields = form.elements;
    const list = fields.action.value === 'refresh-rate';
    const message = list ? document.createElement('p') : document.getElementById('rate-message');
    if (list) {
        message.hidden = true;
        button.before(message);
    }
    const url = form.getAttribute('action') || location.href;
    let request;

    function reset() {
        request?.abort();
        button.disabled = false;
        message.textContent = '';
        message.hidden = true;
    }
    function show(text, role) {
        message.hidden = false;
        message.setAttribute('role', role);
        message.textContent = text;
    }
    async function refresh() {
        reset();
        request = new AbortController();
        const {signal} = request;
        button.disabled = true;
        show('Recherche du cours auprès de l’OFDF…', 'status');
        const body = new URLSearchParams({refresh_rate: button.value});
        for (const key of ['csrf', 'action', 'date', 'currency']) {
            if (fields[key]) body.set(key, fields[key].value);
        }
        try {
            const response = await fetch(url, {method: 'POST', headers: {Accept: 'application/json'}, body, signal});
            const data = await response.json();
            if (signal.aborted) return;
            if (data.notice) {
                show(data.notice, 'status');
                if (list) location.replace(url);
                return;
            }
            show(data.error, 'alert');
            button.disabled = false;
        } catch {
            if (signal.aborted) return;
            show('Mise à jour impossible. Vérifiez votre connexion et votre session GSA.', 'alert');
            button.disabled = false;
        }
    }
    for (const key of ['date', 'currency', 'base']) {
        fields[key]?.addEventListener('input', reset);
        fields[key]?.addEventListener('change', reset);
    }
    form.addEventListener('submit', event => {
        if (event.submitter !== button) return;
        event.preventDefault();
        refresh();
    });
}

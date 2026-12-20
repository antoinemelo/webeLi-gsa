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
    const countdown = document.createElement('small');
    button.after(countdown);
    const url = form.getAttribute('action') || location.href;
    let timer, request;

    function reset() {
        clearInterval(timer);
        request?.abort();
        button.disabled = false;
        countdown.textContent = '';
        message.textContent = '';
        message.hidden = true;
    }
    function show(text, role) {
        message.hidden = false;
        message.setAttribute('role', role);
        message.textContent = text;
    }
    function wait(seconds, retry) {
        const until = Date.now() + seconds * 1000;
        function tick() {
            const left = Math.ceil((until - Date.now()) / 1000);
            if (left > 0) {
                countdown.textContent = (retry ? 'Nouvelle tentative automatique dans ' : 'Vous pourrez réessayer dans ') + left + ' s.';
                return;
            }
            clearInterval(timer);
            countdown.textContent = '';
            if (retry && !document.hidden) refresh(false);
            else button.disabled = false;
        }
        timer = setInterval(tick, 1000);
        tick();
    }
    async function refresh(retry) {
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
            if (data.retryIn) wait(data.retryIn, retry);
            else button.disabled = false;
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
        refresh(true);
    });
}

'use strict';

(() => {
    const panel = document.querySelector('.install-progress');
    const form = panel.closest('main').querySelector('form');
    const button = form.querySelector('button[type=submit]');
    const timer = panel.querySelector('[role=timer]');
    let interval;

    // Laisser le navigateur valider les champs et envoyer le formulaire normalement.
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (!panel.hidden) {
            event.preventDefault();
            return;
        }
        button.disabled = true;
        form.setAttribute('aria-busy', 'true');
        panel.hidden = false;
        panel.scrollIntoView({block:'nearest'});
        const start = performance.now();
        const pad = value => String(value).padStart(2, '0');
        interval = setInterval(() => {
            const elapsed = Math.floor((performance.now() - start) / 1000);
            timer.textContent = pad(Math.floor(elapsed / 60)) + ':' + pad(elapsed % 60);
        }, 1000);
    });

    // Le bouton Retour peut restaurer le formulaire dans son état d’attente.
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        clearInterval(interval);
        panel.hidden = true;
        timer.textContent = '00:00';
        form.removeAttribute('aria-busy');
        button.disabled = false;
    });
})();

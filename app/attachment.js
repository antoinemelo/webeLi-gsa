'use strict';

(() => {
    const input = document.querySelector('.attachment input[type=file]');
    const form = input.form;
    const info = document.getElementById('file-info');
    const hint = info.textContent;
    const save = form.querySelector('button[type=submit]');
    let pending;
    form.addEventListener('submit', event => { if (pending) event.preventDefault(); });
    form.elements.remove_file?.addEventListener('change', event => {
        if (!event.target.checked || !input.files.length) return;
        input.value = '';
        input.dispatchEvent(new Event('change'));
    });
    input.addEventListener('change', async () => {
        pending?.abort();
        pending = null;
        save.disabled = false;
        info.removeAttribute('role');
        info.textContent = hint;
        const file = input.files[0];
        if (!file) return;
        if (form.elements.remove_file) form.elements.remove_file.checked = false;
        const size = file => Math.ceil(file.size / 1000) + ' Ko';
        if (file.size <= Number(input.dataset.limit)) {
            info.textContent = size(file);
            return;
        }
        const task = pending = new AbortController();
        save.disabled = true;
        info.textContent = 'Réduction en cours…';
        try {
            if (file.size > Number(input.dataset.max)) throw new Error('Le fichier d’origine doit faire 25 Mo au maximum.');
            const response = await fetch(location.href, {
                method: 'PUT', body: file, signal: task.signal,
                headers: {'Content-Type':'application/octet-stream', 'X-MSA-CSRF':form.elements.csrf.value}
            });
            if (response.status === 422) throw new Error(await response.text());
            if (!response.ok) throw new Error('Réduction impossible. Rechargez la page ou choisissez un fichier plus petit.');
            const compressed = await response.blob();
            if (!['application/pdf','image/jpeg'].includes(compressed.type) || !compressed.size || compressed.size > Number(input.dataset.limit)) {
                throw new Error('Fichier non réduit. Vérifiez votre connexion.');
            }
            if (task.signal.aborted) return;
            const transfer = new DataTransfer();
            transfer.items.add(new File([compressed], compressed.type === 'image/jpeg' ? 'photo.jpg' : 'justificatif.pdf', {type:compressed.type}));
            input.files = transfer.files;
            info.textContent = size(file) + ' → ' + size(compressed);
        } catch (error) {
            if (task.signal.aborted) return;
            input.value = '';
            info.setAttribute('role','alert');
            info.textContent = error instanceof TypeError ? 'Impossible de réduire ce fichier. Vérifiez la connexion.' : error.message;
        } finally {
            if (!task.signal.aborted) {
                save.disabled = false;
                pending = null;
            }
        }
    });
})();

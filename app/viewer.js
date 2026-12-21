'use strict';

(() => {
    const dialog = document.querySelector('.file-viewer');
    if (!dialog?.showModal) return;
    const version = new URL(document.currentScript.src).searchParams.get('v');
    const area = dialog.querySelector('.viewer-page');
    const pages = dialog.querySelector('[data-pages]');
    const prev = pages.querySelector('[data-prev]');
    const next = pages.querySelector('[data-next]');
    let current, recent, expiry;
    let reader;

    // Préparer le lecteur public pendant que la liste est déjà utilisable.
    function prepareReader() {
        if (!reader) {
            const asset = name => new URL('?asset=' + name + '&v=' + version, location.href).href;
            reader = import(asset('pdfjs-js')).then(async pdfjs => {
                pdfjs.GlobalWorkerOptions.workerSrc = asset('pdf-worker-js');
                const worker = new pdfjs.PDFWorker();
                await worker.promise;
                return {pdfjs, worker};
            }).catch(() => {
                reader = null;
                return null;
            });
        }
        return reader;
    }

    function destroy(file) {
        file?.task?.destroy();
        if (file?.url) URL.revokeObjectURL(file.url);
    }

    function forget() {
        clearTimeout(expiry);
        destroy(recent);
        recent = null;
    }

    function release() {
        if (!current) return;
        current.controller.abort();
        current.render?.cancel();
        if (current.first && current.tag) {
            // Une seule pièce dans cet onglet. La rouvrir exige une nouvelle autorisation.
            forget();
            recent = current;
            expiry = setTimeout(forget, 90000);
        } else destroy(current);
        current = null;
        area.replaceChildren();
        pages.hidden = true;
    }

    function error(file) {
        if (file === current) area.textContent = 'Aperçu indisponible. Vous pouvez télécharger le justificatif.';
    }

    function selectPage(file, number) {
        const pdf = file.pdf;
        file.number = number;
        prev.disabled = number === 1;
        next.disabled = number === pdf.numPages;
        pages.hidden = pdf.numPages === 1;
        pages.querySelector('output').textContent = 'Page ' + number + ' sur ' + pdf.numPages;
    }

    async function render(file, number) {
        const pdf = file.pdf;
        if (!pdf || number < 1 || number > pdf.numPages) return;
        file.render?.cancel();
        selectPage(file, number);
        if (number === 1 && file.first) {
            area.replaceChildren(file.first);
            area.scrollTop = 0;
            return;
        }
        try {
            const page = await pdf.getPage(number);
            if (file !== current || file.number !== number) return;
            const {width, height} = page.getViewport({scale: 1});
            // Sur mobile, la page défile verticalement à la largeur de l'écran.
            const density = Math.min(2, Math.max(1.4, window.devicePixelRatio || 1));
            const fitWidth = matchMedia('(max-width: 850px), (pointer: coarse) and (max-height: 550px)').matches;
            const scale = Math.min(2400 / Math.max(width, height), 1800 / width,
                density * area.clientWidth / width, fitWidth ? Infinity : density * area.clientHeight / height);
            const viewport = page.getViewport({scale});
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            canvas.setAttribute('aria-label', 'Page ' + number);
            const render = file.render = page.render({canvas, viewport});
            await render.promise;
            if (file !== current || render !== file.render) return;
            if (number === 1) file.first = canvas;
            area.replaceChildren(canvas);
            area.scrollTop = 0;
            page.cleanup();
        } catch (reason) {
            if (file.number === number && reason.name !== 'RenderingCancelledException') error(file);
        }
    }

    async function open(link) {
        release();
        const file = current = {controller: new AbortController(), href: link.href};
        if (recent?.href !== file.href) forget();
        dialog.querySelector('[download]').href = link.href;
        dialog.querySelector('strong').textContent = link.closest('.doc-line')?.querySelector('.op-name')?.textContent || link.dataset.title || 'Justificatif';
        area.textContent = 'Chargement…';
        dialog.showModal();
        try {
            history.pushState({justificatif: true}, '');
            file.history = true;
        } catch { /* Le bouton Fermer reste disponible. */ }
        try {
            if (link.type === 'application/pdf') prepareReader();
            const url = new URL(file.href);
            url.searchParams.set('preview', '1');
            const headers = recent ? {'If-None-Match': recent.tag} : {};
            const options = {signal: file.controller.signal, cache: 'no-store'};
            let response = await fetch(url, {...options, headers});
            // Le délai peut expirer pendant une requête lente.
            if (response.status === 304 && !recent) response = await fetch(url, options);
            if (current !== file) return;
            if (response.status === 304 && recent) {
                clearTimeout(expiry);
                const {pdf, task, first, url, tag} = recent;
                recent = null;
                Object.assign(file, {pdf, task, first, url, tag});
                if (pdf) selectPage(file, 1);
                area.replaceChildren(first);
                area.scrollTop = 0;
                return;
            }
            forget();
            if (!response.ok) return error(file);
            file.tag = response.headers.get('ETag');
            const type = response.headers.get('Content-Type')?.split(';')[0];
            if (type === 'application/pdf') {
                const [library, bytes] = await Promise.all([prepareReader(), response.arrayBuffer()]);
                if (current !== file || !library) return error(file);
                const {pdfjs, worker} = library;
                file.task = pdfjs.getDocument({data: bytes, worker, isEvalSupported: false, useWasm: false});
                file.pdf = await file.task.promise;
                if (current === file) await render(file, 1);
            } else if (['image/jpeg', 'image/png', 'image/webp'].includes(type)) {
                const data = await response.blob();
                if (current !== file) return;
                const image = new Image();
                image.alt = 'Justificatif';
                image.src = file.url = URL.createObjectURL(data);
                await image.decode();
                if (current !== file) return;
                file.first = image;
                area.replaceChildren(image);
            } else error(file);
        } catch { error(file); }
    }

    const links = [...document.querySelectorAll('.view-file, [data-view-file]')];
    if (!navigator.connection?.saveData && links.some(link => link.type === 'application/pdf')) {
        if (window.requestIdleCallback) requestIdleCallback(prepareReader, {timeout: 800});
        else setTimeout(prepareReader, 100);
    }
    links.forEach(link => {
        if (link.type === 'application/pdf' && !navigator.connection?.saveData) {
            link.addEventListener('pointerenter', prepareReader, {once: true});
            link.addEventListener('focus', prepareReader, {once: true});
        }
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            open(link);
        });
    });
    prev.addEventListener('click', () => render(current, current.number - 1));
    next.addEventListener('click', () => render(current, current.number + 1));
    dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
    window.addEventListener('pagehide', () => {
        release();
        forget();
        if (dialog.open) dialog.close();
    });
    window.addEventListener('popstate', () => {
        if (!dialog.open) return;
        release();
        dialog.close();
    });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        const back = current?.history && history.state?.justificatif;
        release();
        if (back) history.back();
    });
})();

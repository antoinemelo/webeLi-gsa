'use strict';

(() => {
    const counts = document.querySelector('[data-print-csrf]');
    async function countPrint() {
        const number = counts.querySelector('[data-prints]');
        try {
            const response = await fetch(location.href, {
                method: 'POST', keepalive: true,
                body: new URLSearchParams({action: 'count-print', csrf: counts.dataset.printCsrf}),
            });
            if (!response.ok) throw new Error();
            const {prints} = await response.json();
            number.textContent = Math.max(Number(number.textContent), prints);
        } catch {
            number.parentElement.title = 'Compteur indisponible. Rechargez la fiche.';
        }
    }
    // Le navigateur signale la demande, sans indiquer si elle est confirmée ou annulée.
    if (counts && 'onbeforeprint' in window) window.addEventListener('beforeprint', countPrint);
    document.querySelector('[data-print]').addEventListener('click', () => {
        if (counts && !('onbeforeprint' in window)) countPrint();
        window.print();
    });
})();

'use strict';

for (const trigger of document.querySelectorAll('[aria-haspopup="dialog"][aria-controls]')) {
    const dialog = document.getElementById(trigger.getAttribute('aria-controls'));
    if (!dialog) continue;
    trigger.addEventListener('click', () => dialog.showModal());
    dialog.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', () => {
        if (dialog.classList.contains('sheet')) {
            dialog.querySelector('form').reset();
            dialog.querySelector('.sheet-content').scrollTop = 0;
        }
        trigger.focus();
    });
    if (dialog.hasAttribute('data-open') || dialog.querySelector('[role="alert"]:not([hidden])')) dialog.showModal();
}

for (const tools of document.querySelectorAll('.file-tools')) {
    const editor = document.getElementById(tools.dataset.editor);
    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = '.txt,text/plain';
    picker.hidden = true;
    const load = document.createElement('button');
    const save = document.createElement('button');
    load.type = save.type = 'button';
    load.className = save.className = 'text';
    load.textContent = 'Ouvrir un .txt';
    save.textContent = 'Télécharger';
    load.onclick = () => picker.click();
    picker.onchange = async () => {
        if (picker.files.length) editor.value = await picker.files[0].text();
        picker.value = '';
        editor.focus();
    };
    save.onclick = () => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([editor.value], {type: 'text/plain;charset=utf-8'}));
        a.download = tools.dataset.file + '.txt';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    };
    tools.append(load, save, picker);
}

const form = document.getElementById('type-form');
if (form) {
    const fields = document.getElementById('type-fields');
    const text = document.getElementById('type-text');
    const source = text.querySelector('textarea');
    const alert = text.querySelector('[role=alert]');
    const rows = [...fields.querySelectorAll('.type-setting')].map(row => [...row.querySelectorAll('input,select')]);
    const families = ['actif', 'passif', 'revenu', 'charge', 'hors comptabilité'];
    const tabs = form.querySelectorAll('[data-mode]');
    function switchMode(asText) {
        fields.hidden = asText;
        text.hidden = !asText;
        alert.hidden = true;
        form.noValidate = asText;
        tabs.forEach(tab => tab.setAttribute('aria-pressed', (tab.dataset.mode === 'text') === asText));
    }
    function applyText() {
        const lines = source.value.split(/\r?\n/).map(line => line.trim()).filter(line => line && !line.startsWith('#'));
        const parsed = lines.map(line => line.match(/^([1-9]\d{0,11})\s+-\s+(.+)\s+-\s+(actif|passif|revenu|charge|hors comptabilité)\s+-\s+(oui|non)$/i));
        const invalid = parsed.findIndex(match => !match || match[2].length > 64);
        if (lines.length !== rows.length || invalid >= 0) {
            alert.textContent = invalid >= 0 ? 'Ligne ' + (invalid + 1) + ' invalide. Exemple « 1 - Actifs - actif - oui ».' : 'Conservez les neuf lignes de types.';
            alert.hidden = false;
            return false;
        }
        rows.forEach(([prefix, name, family, negative], index) => {
            const [, number, label, kind, allowed] = parsed[index];
            prefix.value = number;
            name.value = label.trim();
            family.selectedIndex = families.indexOf(kind.toLowerCase());
            negative.checked = allowed.toLowerCase() === 'oui';
        });
        switchMode(false);
        return true;
    }
    tabs[0].onclick = () => { if (!text.hidden) applyText(); };
    tabs[1].onclick = () => {
        if (fields.hidden) return;
        source.value = rows.map(([prefix, name, family, negative]) =>
            [prefix.value, name.value, families[family.selectedIndex], negative.checked ? 'oui' : 'non'].join(' - ')).join('\n');
        switchMode(true);
    };
    form.addEventListener('reset', () => switchMode(false));
    form.addEventListener('submit', event => {
        if (!text.hidden && (!applyText() || !form.reportValidity())) event.preventDefault();
    });
}

const type = document.querySelector('select[name=type_number]');
if (type) {
    const negative = type.form.querySelector('input[type=checkbox][name=negative]');
    const number = type.form.elements.account_number;
    const update = () => {
        if (type.selectedOptions[0].dataset.negative === '0') negative.checked = false;
    };
    type.addEventListener('change', update);
    if (!new URLSearchParams(location.search).has('target')) {
        number.addEventListener('input', () => {
            const match = [...type.options].filter(o => number.value.startsWith(o.dataset.prefix))
                .sort((a, b) => b.dataset.prefix.length - a.dataset.prefix.length)[0];
            if (match) type.value = match.value;
            update();
        });
    }
}

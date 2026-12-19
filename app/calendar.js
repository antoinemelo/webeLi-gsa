'use strict';
const frenchMonth = new Intl.DateTimeFormat('fr-CH', { month: 'long', year: 'numeric' });
const frenchDate = new Intl.DateTimeFormat('fr-CH', { dateStyle: 'full' });
const swissDay = new Intl.DateTimeFormat('fr-CH', { timeZone: 'Europe/Zurich', year: 'numeric', month: 'numeric', day: 'numeric' });
const isoDay = date => [date.getFullYear(), date.getMonth() + 1, date.getDate()].map((n, i) => String(n).padStart(i ? 2 : 4, '0')).join('-');
function calendarToday() {
    const parts = Object.fromEntries(swissDay.formatToParts(new Date()).map(part => [part.type, part.value]));
    return new Date(Number(parts.year), Number(parts.month) - 1, Number(parts.day), 12);
}
function openCalendar(input) {
    const dialog = document.createElement('dialog');
    dialog.className = 'calendar';
    dialog.setAttribute('aria-label', 'Calendrier');
    dialog.lang = 'fr-CH';
    const today = calendarToday();
    const value = frenchToIso(input.value, today);
    const selected = value ? new Date(value + 'T12:00:00') : today;
    let month = new Date(selected.getFullYear(), selected.getMonth(), 1);
    const pick = date => {
        input.value = date ? isoDay(date).split('-').reverse().join('.') : '';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        dialog.close();
    };
    function button(text, handler, title = text) {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = text;
        node.setAttribute('aria-label', title);
        node.addEventListener('click', handler);
        return node;
    }
    function render() {
        const bar = document.createElement('div');
        const heading = document.createElement('strong');
        heading.setAttribute('aria-live', 'polite');
        heading.textContent = frenchMonth.format(month);
        const move = step => { month.setMonth(month.getMonth() + step); render(); barIndex(step); };
        const barIndex = step => dialog.querySelectorAll('button')[step < 0 ? 0 : 1].focus();
        bar.append(button('‹', () => move(-1), 'Mois précédent'), heading, button('›', () => move(1), 'Mois suivant'));
        const days = document.createElement('section');
        for (const day of ['Lu', 'Ma', 'Me', 'Je', 'Ve', 'Sa', 'Di']) {
            const label = document.createElement('span');
            label.textContent = day;
            days.append(label);
        }
        for (let i = 0; i < (month.getDay() + 6) % 7; i++) days.append(document.createElement('span'));
        for (let n = 1; n <= 31; n++) {
            const date = new Date(month.getFullYear(), month.getMonth(), n);
            if (date.getMonth() !== month.getMonth()) break;
            const cell = button(n, () => pick(date), frenchDate.format(date));
            const iso = isoDay(date);
            if (input.max && iso > input.max) cell.disabled = true;
            if (iso === value) cell.setAttribute('aria-pressed', 'true');
            if (iso === isoDay(today)) cell.setAttribute('aria-current', 'date');
            days.append(cell);
        }
        const actions = document.createElement('div');
        actions.append(button('Annuler', () => dialog.close()));
        if (!input.required) actions.append(button('Effacer', () => pick(null)));
        actions.append(button('Aujourd’hui', () => pick(input.max && isoDay(today) > input.max ? new Date(input.max + 'T12:00:00') : today)));
        dialog.replaceChildren(bar, days, actions);
    }
    dialog.addEventListener('close', () => dialog.remove());
    document.body.append(dialog);
    render();
    dialog.showModal();
    dialog.querySelector('[aria-pressed], [aria-current]')?.focus();
}
function frenchToIso(value, today = calendarToday()) {
    value = value.trim();
    if (!value) return '';
    const match = value.match(/^(\d{1,2})(?:[./](\d{1,2})(?:[./](\d{4}))?)?$/);
    if (match) {
        const [, day, month = String(today.getMonth() + 1), year = String(today.getFullYear())] = match;
        value = [year, month.padStart(2, '0'), day.padStart(2, '0')].join('-');
    }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value) || value.startsWith('0000')) return null;
    // Le constructeur Date peut transformer le 31 avril en 1er mai.
    return isoDay(new Date(value + 'T12:00:00')) === value ? value : null;
}
function setupDateField(input) {
    const stored = input.value;
    input.type = 'text';
    input.placeholder = 'jj.mm.aaaa';
    input.maxLength = 10;
    input.value = stored.split('-').reverse().join('.');
    input.defaultValue = input.value;
    function validate(complete) {
        const iso = frenchToIso(input.value);
        input.setCustomValidity(iso === null ? 'Vérifiez le jour, le mois et l’année.'
            : input.max && iso > input.max ? 'Choisissez une date au plus tard aujourd’hui.' : '');
        if (complete && iso !== null) input.value = iso.split('-').reverse().join('.');
    }
    input.addEventListener('input', () => validate(false));
    input.addEventListener('change', () => validate(true));
    input.form.addEventListener('formdata', event => event.formData.set(input.name, frenchToIso(input.value) ?? input.value));
    const label = input.closest('label');
    const wrap = document.createElement('div');
    wrap.className = 'date-field';
    label.before(wrap);
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.setAttribute('aria-label', 'Ouvrir le calendrier');
    trigger.innerHTML = '<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 2v6M16 2v6"/></svg>';
    trigger.addEventListener('click', () => openCalendar(input));
    wrap.append(label, trigger);
}

document.querySelectorAll('input[type=date]').forEach(setupDateField);

const batch = document.getElementById('date-entries');
if (batch) {
    const boxes = [...document.querySelectorAll('.date-entry input')];
    const all = batch.querySelector('[data-all]');
    const submit = batch.querySelector('[type=submit]');
    const update = () => {
        const count = boxes.filter(box => box.checked).length;
        all.checked = count === boxes.length;
        all.indeterminate = count > 0 && count < boxes.length;
        submit.disabled = !count;
        submit.querySelector('span').textContent = ' (' + count + ')';
    };
    all.addEventListener('change', () => {
        boxes.forEach(box => box.checked = all.checked);
        update();
    });
    batch.querySelector('[data-initials]')?.addEventListener('click', () => {
        boxes.forEach(box => box.checked = box.hasAttribute('data-initial'));
        update();
    });
    boxes.forEach(box => box.addEventListener('change', update));
    batch.querySelector('.entry-selection').hidden = false;
    window.addEventListener('pageshow', update);
    update();
}

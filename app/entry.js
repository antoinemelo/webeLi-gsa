'use strict';
const billNames = new Intl.Collator('fr-CH', { sensitivity: 'base', numeric: true });
const foldName = name => name.trim().normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const billAmount = value => value.replace(/\B(?=(\d{3})+(?!\d))/g, "'");

function billFilter(query) {
    const text = query.trim();
    const quoted = /^["“«](.*)["”»]$/.exec(text);
    const value = (quoted ? quoted[1] : text).trim();
    const digits = value.replace(/[\s'’]/g, '').replaceAll(',', '.').replace(/\.-$/, '');
    const range = /^(\d+(?:\.\d{1,2})?)[–-](\d+(?:\.\d{1,2})?)$/.exec(digits);
    if (range) {
        const between = n => n >= Number(range[1]) && n <= Number(range[2]);
        return item => between(item.number) || between(item.amount);
    }
    if (/^\d+(?:\.\d{0,2})?$/.test(digits)) {
        if (quoted) return item => item.number === Number(digits) || item.amount === Number(digits);
        return item => String(item.number).startsWith(digits) || item.amount.toFixed(2).startsWith(digits);
    }
    const prefix = foldName(value);
    return item => item.name.startsWith(prefix);
}

function setupBillPicker(form, bill) {
    const dialog = form.querySelector('.bill-picker');
    const open = form.querySelector('.find-bill');
    const options = bill.querySelectorAll('option[data-number]');
    if (!dialog?.showModal || !options.length) return;

    const search = dialog.querySelector('input');
    const results = dialog.querySelector('.bill-results');
    const count = dialog.querySelector('.bill-count');
    const sorts = dialog.querySelectorAll('[data-sort]');
    const items = Array.from(options, option => ({
        option, name: foldName(option.dataset.name),
        number: Number(option.dataset.number), amount: Number(option.dataset.amount),
    }));
    let order = 'name', descending = false;
    function compare(a, b) {
        const diff = order === 'name' ? billNames.compare(a.name, b.name) : a[order] - b[order];
        return (descending ? -diff : diff) || a.number - b.number;
    }
    function render() {
        const matches = items.filter(billFilter(search.value)).sort(compare);
        const rows = document.createDocumentFragment();
        for (const item of matches) {
            const data = item.option.dataset;
            const row = document.createElement('button');
            row.type = 'button';
            row.value = item.option.value;
            row.className = 'bill-row';
            if (item.option.selected) row.setAttribute('aria-current', 'true');
            const name = document.createElement('span');
            name.textContent = data.name;
            const detail = document.createElement('small');
            detail.textContent = data.label;
            name.append(detail);
            const number = document.createElement('span');
            number.textContent = data.number;
            const amount = document.createElement('span');
            amount.textContent = billAmount(data.amount);
            if (data.due !== data.amount) {
                const left = document.createElement('small');
                left.textContent = 'Reste ' + billAmount(data.due);
                amount.append(left);
            }
            row.append(name, number, amount);
            rows.append(row);
        }
        results.replaceChildren(rows);
        results.scrollTop = 0;
        count.textContent = matches.length === 0 ? 'Aucune facture trouvée'
            : matches.length === 1 ? '1 facture' : matches.length + ' factures';
        for (const button of sorts) {
            const active = button.dataset.sort === order;
            button.setAttribute('aria-pressed', String(active));
            button.dataset.direction = descending ? 'desc' : 'asc';
            button.title = active && !descending ? 'Trier par ordre décroissant' : 'Trier par ordre croissant';
        }
    }
    open.hidden = false;
    open.addEventListener('click', () => {
        search.value = '';
        render();
        dialog.showModal();
        search.focus();
    });
    dialog.querySelector('.close').addEventListener('click', () => dialog.close());
    search.addEventListener('input', render);
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === 'ArrowDown') {
            event.preventDefault();
            results.firstElementChild?.focus();
        }
    });
    for (const button of sorts) {
        button.addEventListener('click', () => {
            descending = order === button.dataset.sort && !descending;
            order = button.dataset.sort;
            render();
        });
    }
    results.addEventListener('click', event => {
        const row = event.target.closest('.bill-row');
        if (!row) return;
        bill.value = row.value;
        bill.dispatchEvent(new Event('change', { bubbles: true }));
        dialog.close();
    });
}

function setupPaymentGap(form) {
    const panel = form.querySelector('.payment-gap');
    if (!panel) return;
    const fields = form.elements;
    const output = panel.querySelector('output');
    const fallback = output.textContent;
    function preview() {
        const final = !!panel.querySelector('[name=partial][value=no]:checked');
        const reduce = final && fields.reduction.value === 'yes';
        for (const option of panel.querySelectorAll('[name=reduction]')) option.required = final;
        fields.discount.required = fields.discount_account.required = reduce;
        const amount = reduce ? fields.discount.value.trim().replace(/['’]/g, '').replace(/\.-$/, '').replace(',', '.') : '0';
        if (!/^\d{1,8}(?:\.\d{1,2})?$/.test(amount)) {
            output.textContent = fallback;
            return;
        }
        const gap = Number(panel.dataset.gap) - Math.round(Number(amount) * 100);
        const shown = (Math.abs(gap) / 100).toFixed(2) + ' ' + panel.dataset.base;
        const gain = (gap > 0) === (fields.action.value === 'spend');
        output.textContent = gap ? 'Variation de change · ' + (gain ? 'gain de ' : 'perte de ') + shown
            : 'Aucune variation de change.';
    }
    panel.addEventListener('input', preview);
    panel.addEventListener('change', event => {
        if (['reduction','discount_account'].includes(event.target.name)) {
            output.scrollIntoView({block:'nearest'});
        }
    });
    preview();
    requestAnimationFrame(() => {
        panel.focus({preventScroll:true});
        panel.scrollIntoView({block:'center'});
    });
}

function setupPayment(form) {
    const fields = form.elements;
    const income = fields.action.value === 'receive';
    const party = income ? fields.target : fields.provider;
    const bill = fields.match;
    const hint = form.querySelector('#allocation');
    const original = hint.textContent;
    function updateHint() {
        const selected = bill.selectedOptions[0];
        hint.textContent = selected.dataset.due ? 'Solde avant ce paiement · ' + selected.dataset.due
            : (bill.value === 'auto' ? 'Affectation historique conservée.' : original);
    }
    function selectBill() {
        form.querySelector('.payment-gap')?.remove();
        const info = bill.selectedOptions[0].dataset;
        if (info.party) {
            if (party.type !== 'hidden') party.value = info.party;
            if (!income) fields.target.value = info.post;
            if (fields.currency.value === fields.base.value && !form.dataset.edit) fields.amount.value = info.due;
            if (!fields.label.value) fields.label.value = info.label.slice(0, 100);
        }
        updateHint();
    }
    bill.addEventListener('change', selectBill);
    setupPaymentGap(form);
    form.addEventListener('input', event => {
        if (['amount','match','currency','date','target','provider'].includes(event.target.name)) {
            form.querySelector('.payment-gap')?.remove();
        }
    });
    setupBillPicker(form, bill);
    party?.addEventListener('change', () => {
        if (bill.selectedOptions[0].dataset.party !== party.value) bill.value = 'none';
        updateHint();
    });
    // La sélection peut avoir changé avant le chargement différé du script.
    if (bill.value !== 'none' && !bill.selectedOptions[0].defaultSelected) selectBill();
    else updateHint();
}

const paymentForm = document.getElementById('payment');
if (paymentForm) setupPayment(paymentForm);

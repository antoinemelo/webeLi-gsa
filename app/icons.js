'use strict';

for (const picker of document.querySelectorAll('[data-icon-picker]')) {
  const choice = picker.querySelector('select[name=icon]');
  const preview = picker.querySelector('[data-icon-preview] .project-glyph');
  const library = picker.querySelector('[data-icon-library]');
  const search = picker.querySelector('[data-icon-search]');
  const results = picker.querySelector('[data-icon-results]');
  const status = picker.querySelector('[data-icon-status]');
  const previous = picker.querySelector('[data-icon-prev]');
  const next = picker.querySelector('[data-icon-next]');
  const suggestions = new Map([...choice.options].filter(option => option.value).map(option => [option.value, option.text]));
  const normalize = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replaceAll('-', ' ');
  const pageSize = 24;
  let entries = [];
  let matches = [];
  let page = 0;
  let loading = false;

  function renderPage() {
    const pages = Math.ceil(matches.length / pageSize);
    results.replaceChildren();
    for (const entry of matches.slice(page * pageSize, (page + 1) * pageSize)) {
      const button = document.createElement('button');
      button.type = 'button';
      button.title = entry.label;
      button.setAttribute('aria-label', entry.label);
      button.setAttribute('aria-pressed', String(choice.value === entry.name));
      button.dataset.icon = entry.name;
      const glyph = document.createElement('span');
      glyph.className = 'project-glyph';
      glyph.setAttribute('aria-hidden', 'true');
      glyph.textContent = String.fromCodePoint(entry.code);
      button.append(glyph);
      button.addEventListener('click', () => {
        let option = [...choice.options].find(item => item.value === entry.name);
        if (!option) {
          option = new Option(entry.label, entry.name);
          option.dataset.glyph = String(entry.code);
          choice.add(option);
        }
        choice.value = entry.name;
        choice.dispatchEvent(new Event('change', {bubbles:true}));
      });
      results.append(button);
    }
    status.textContent = pages ? (page + 1) + ' / ' + pages : status.dataset.empty;
    previous.disabled = page === 0;
    next.disabled = page + 1 >= pages;
  }
  function filter() {
    const words = normalize(search.value).trim().split(/\s+/);
    matches = entries.filter(entry => words.every(word => entry.keywords.includes(word)));
    page = 0;
    renderPage();
  }
  library.hidden = false;
  library.addEventListener('toggle', async () => {
    if (!library.open || loading || entries.length) return;
    loading = true;
    previous.disabled = next.disabled = true;
    try {
      const response = await fetch('?asset=icon-catalog');
      if (!response.ok) throw new Error(String(response.status));
      const catalog = await response.json();
      for (const name of new Set([...suggestions.keys(), ...Object.keys(catalog)])) {
        const [code, tags] = catalog[name];
        const label = suggestions.get(name) || name.replaceAll('-', ' ');
        entries.push({name, code, label, keywords:normalize([name, label, tags].join(' '))});
      }
      filter();
    } catch (_) {
      entries = [];
      status.textContent = status.dataset.error;
    } finally {
      loading = false;
    }
  });
  search.addEventListener('input', filter);
  previous.addEventListener('click', () => { page--; renderPage(); });
  next.addEventListener('click', () => { page++; renderPage(); });
  choice.addEventListener('change', () => {
    preview.textContent = String.fromCodePoint(Number(choice.selectedOptions[0].dataset.glyph));
    for (const button of results.children) button.setAttribute('aria-pressed', String(choice.value === button.dataset.icon));
  });
}

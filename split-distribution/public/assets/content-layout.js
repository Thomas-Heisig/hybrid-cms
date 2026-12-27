(() => {
  for (const root of document.querySelectorAll('[data-content-bibliography]')) {
    if (root.dataset.bibliographyReady === 'true') continue;
    const controls = root.querySelector('[data-bibliography-controls]');
    const input = root.querySelector('[data-bibliography-search]');
    const result = root.querySelector('[data-bibliography-status]');
    if (!controls || !input || !result) continue;
    root.dataset.bibliographyReady = 'true';
    const entries = Array.from(root.querySelectorAll('[data-bibliography-entry]'));
    const groups = Array.from(root.querySelectorAll('[data-bibliography-group]'));
    const normalize = value => String(value).trim().toLocaleLowerCase();
    const filter = () => {
      const term = normalize(input.value);
      let count = 0;
      for (const entry of entries) {
        const match = term === '' || normalize(entry.textContent || '').includes(term);
        entry.hidden = !match;
        if (match) count++;
      }
      for (const group of groups) {
        group.hidden = !Array.from(group.querySelectorAll('[data-bibliography-entry]')).some(entry => !entry.hidden);
      }
      result.textContent = term === '' ? '' : `${count} ${count === 1 ? 'Eintrag gefunden' : 'Einträge gefunden'}`;
    };
    input.addEventListener('input', filter);
    root.querySelector('[data-bibliography-reset]')?.addEventListener('click', () => {
      input.value = '';
      filter();
      input.focus();
    });
    controls.hidden = false;
  }
})();

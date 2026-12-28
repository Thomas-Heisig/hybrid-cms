/* Local reader preferences; no account, cookies, analytics or network requests. */
(() => {
  const panel = document.querySelector('[data-reader-preferences]');
  if (!panel) return;
  const root = document.documentElement;
  const size = panel.querySelector('[name="reader_size"]');
  const contrast = panel.querySelector('[name="reader_contrast"]');
  const reset = panel.querySelector('[data-reader-reset]');
  const status = panel.querySelector('[data-reader-status]');
  if (!size || !contrast || !reset || !status) return;
  const key = 'hybrid-cms-reader-v1:' + panel.dataset.readerSite;
  const defaults = {
    size: ['100', '125', '150'].includes(panel.dataset.readerDefaultSize) ? panel.dataset.readerDefaultSize : '100',
    contrast: ['normal', 'high'].includes(panel.dataset.readerDefaultContrast) ? panel.dataset.readerDefaultContrast : 'normal',
  };
  const normalize = (value) => ({
    size: ['100', '125', '150'].includes(value?.size) ? value.size : defaults.size,
    contrast: ['normal', 'high'].includes(value?.contrast) ? value.contrast : defaults.contrast,
  });
  const read = () => {
    try {
      const raw = localStorage.getItem(key);
      return raw && raw.length <= 128 ? normalize(JSON.parse(raw)) : { ...defaults };
    } catch {
      return { ...defaults };
    }
  };
  const apply = (value) => {
    if (value.size === '100') delete root.dataset.readerSize;
    else root.dataset.readerSize = value.size;
    if (value.contrast === 'normal') delete root.dataset.readerContrast;
    else root.dataset.readerContrast = value.contrast;
    size.value = value.size;
    contrast.value = value.contrast;
  };
  const persist = (value) => {
    try {
      if (value.size === defaults.size && value.contrast === defaults.contrast) {
        localStorage.removeItem(key);
      } else {
        localStorage.setItem(key, JSON.stringify(value));
      }
      return true;
    } catch {
      return false;
    }
  };
  const update = (value) => {
    apply(value);
    status.textContent = persist(value)
      ? 'Lesedarstellung angepasst.'
      : 'Lesedarstellung für diese Seite angepasst; der Browser speichert sie nicht.';
  };
  size.addEventListener('change', () => update(normalize({ size: size.value, contrast: contrast.value })));
  contrast.addEventListener('change', () => update(normalize({ size: size.value, contrast: contrast.value })));
  reset.addEventListener('click', () => update({ ...defaults }));
  apply(read());
  panel.hidden = panel.dataset.readerVisible === 'off';
})();

(() => {
  const params = new URLSearchParams(location.search);
  const keys = ['theme_preview', 'expires', 'signature'];
  if (!keys.every((key) => params.has(key))) return;
  if (params.has('theme_profile')) keys.push('theme_profile');
  const pages = new Set(['', 'index.php', 'suche.php', 'calculator.php', 'contact.php',
    'gallery.php', 'bilderbibliothek.php', 'workshop.php']);
  const mount = location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1);
  const target = (raw) => {
    let url;
    try {
      url = new URL(raw, location.href);
    } catch (error) {
      console.warn('Ungültiger Link in der Theme-Vorschau:', raw);
      return null;
    }
    if (url.origin !== location.origin || !url.pathname.startsWith(mount)
      || !pages.has(url.pathname.slice(mount.length))) return null;
    return url;
  };
  for (const link of document.querySelectorAll('a[href]')) {
    const url = target(link.getAttribute('href'));
    if (!url) continue;
    for (const key of keys) url.searchParams.set(key, params.get(key));
    link.href = url.href;
  }
  for (const form of document.querySelectorAll('form')) {
    const url = target(form.getAttribute('action') || location.pathname + location.search);
    if (!url) continue;
    if (form.method.toLowerCase() === 'get') {
      for (const key of keys) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = key;
        input.value = params.get(key);
        form.append(input);
      }
    } else {
      for (const key of keys) url.searchParams.set(key, params.get(key));
      form.action = url.href;
    }
  }
})();

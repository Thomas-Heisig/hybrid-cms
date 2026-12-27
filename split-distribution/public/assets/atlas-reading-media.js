(() => {
  const article = document.querySelector('.atlas-article');
  if (!article) return;
  const wide = window.matchMedia('(min-width: 1101px)');
  const readingDetails = Array.from(article.querySelectorAll('details[data-atlas-desktop-open]'));
  if (wide.matches) readingDetails.forEach((detail) => { detail.open = true; });
  const reveal = (hash) => {
    if (!['#atlas-abbildungen', '#atlas-inhaltsverzeichnis'].includes(hash)) return;
    const target = document.getElementById(hash.slice(1));
    if (target instanceof HTMLDetailsElement) target.open = true;
  };
  window.addEventListener('hashchange', () => reveal(location.hash));
  article.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[href^="#atlas-"]') : null;
    if (link) reveal(link.getAttribute('href'));
  });
  reveal(location.hash);
})();

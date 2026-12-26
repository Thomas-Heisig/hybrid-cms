/* Progressive enhancement: no JavaScript is needed to read the article or use its anchors. */
function queue(state, update) {
  if (!state.queued) {
    state.queued = true;
    requestAnimationFrame(() => update(state));
  }
}

function update(state) {
  state.queued = false;
  const { targets, links } = state;
  const threshold = Math.min(140, window.innerHeight * 0.25);
  let active = targets[0];
  for (const heading of targets) {
    if (heading.getBoundingClientRect().top <= threshold) active = heading;
  }
  links.forEach(link => {
    if (active && link.hash === '#' + active.id) link.setAttribute('aria-current', 'location');
    else link.removeAttribute('aria-current');
  });
}

(() => {
  for (const article of document.querySelectorAll('.cms-reading-article')) {
    const jumps = article.querySelector('.cms-reading-jumps');
    if (jumps) {
      const sections = [['article-chronology','Chronologie'],['article-places','Orte'],['article-sources','Quellen'],['article-continue','Weitere Inhalte'],['related-heading','Verknüpfte Inhalte']];
      for (const [id,label] of sections) {
        if (!document.getElementById(id)) continue;
        const link = document.createElement('a');
        link.href = '#' + id;
        link.textContent = label;
        jumps.append(link);
      }
      jumps.hidden = !jumps.children.length;
    }
    const details = article.querySelector('.cms-reading-details');
    const links = Array.from(article.querySelectorAll('.cms-reading-toc a[href^="#"]'));
    if (!details || !links.length) continue;
    const narrow = matchMedia('(max-width: 75.999rem)');
    if (narrow.matches && !location.hash) details.open = false;
    const targets = links.map(link => document.getElementById(link.hash.slice(1))).filter(Boolean);
    const state = { queued: false, links, targets };
    const requestUpdate = () => queue(state, update);
    links.forEach(link => link.addEventListener('click', () => { if (narrow.matches) details.open = false; }));
    window.addEventListener('scroll', requestUpdate, {passive: true});
    window.addEventListener('resize', requestUpdate, {passive: true});
    window.addEventListener('hashchange', requestUpdate);
    update(state);
  }
})();

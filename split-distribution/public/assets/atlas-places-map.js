(() => {
  const box = document.getElementById('orte-karte');
  const map = box?.querySelector('[data-atlas-map]');
  if (!map) return;
  const full = map.getAttribute('viewBox').split(/\s+/).map(Number);
  let view = full.slice();
  const setView = () => {
    view[0] = Math.max(0, Math.min(full[2] - view[2], view[0]));
    view[1] = Math.max(0, Math.min(full[3] - view[3], view[1]));
    map.setAttribute('viewBox', view.join(' '));
  };
  const zoom = (factor) => {
    const next = Math.max(full[2] / 8, Math.min(full[2], view[2] * factor));
    const height = next * full[3] / full[2];
    view = [view[0] + (view[2] - next) / 2, view[1] + (view[3] - height) / 2, next, height];
  };
  const tools = box.querySelector('.atlas-map-tools');
  if (tools) {
    tools.hidden = false;
    tools.addEventListener('click', (event) => {
      const action = event.target.closest('button[data-map-action]')?.dataset.mapAction;
      if (!action) return;
      if (action === 'in') zoom(.72);
      if (action === 'out') zoom(1 / .72);
      if (action === 'left') view[0] -= view[2] * .22;
      if (action === 'right') view[0] += view[2] * .22;
      if (action === 'up') view[1] -= view[3] * .22;
      if (action === 'down') view[1] += view[3] * .22;
      if (action === 'reset') view = full.slice();
      setView();
    });
  }
  box.querySelectorAll('input[data-atlas-layer]').forEach((input) => {
    const layer = box.querySelector('[data-map-layer="' + input.dataset.atlasLayer + '"]');
    const sync = () => layer?.toggleAttribute('hidden', !input.checked);
    input.addEventListener('change', sync);
    sync();
  });
})();

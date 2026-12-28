(() => {
  const tabs = document.querySelector('.theme-tabs');
  if (!tabs) return;
  const buttons = [...tabs.querySelectorAll('[role="tab"]')];
  const activate = (button) => {
    for (const tab of buttons) {
      const selected = tab === button;
      tab.setAttribute('aria-selected', String(selected));
      tab.tabIndex = selected ? 0 : -1;
      document.getElementById(tab.getAttribute('aria-controls')).hidden = !selected;
    }
  };
  for (const button of buttons) {
    button.addEventListener('click', () => activate(button));
    button.addEventListener('keydown', (event) => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const index = buttons.indexOf(button);
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
        : (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
      activate(buttons[next]);
      buttons[next].focus();
    });
  }
  if (buttons.length) {
    tabs.hidden = false;
    activate(buttons[0]);
  }
  const configForm = document.querySelector('.theme-config');
  if (configForm && typeof configForm.addEventListener === 'function') {
    const enableOverride = (event) => {
      const match = /^values\[([a-z0-9_]+)\]$/.exec(event.target?.name || '');
      if (!match) return;
      const enabled = configForm.elements.namedItem(`custom[${match[1]}]`);
      if (enabled) enabled.checked = true;
    };
    configForm.addEventListener('input', enableOverride);
    configForm.addEventListener('change', enableOverride);
  }
  const profile = document.querySelector('[data-theme-color-profile]');
  if (profile && typeof profile.addEventListener === 'function') {
    profile.addEventListener('change', () => {
      const option = profile.selectedOptions?.[0];
      const form = profile.closest('form');
      if (!option || !form) return;
      for (const [name, value] of [['accent', option.dataset.accent], ['background', option.dataset.background]]) {
        if (!value) continue;
        const color = form.elements.namedItem(`values[${name}]`);
        const enabled = form.elements.namedItem(`custom[${name}]`);
        if (!color || !enabled) continue;
        color.value = value;
        enabled.checked = true;
        color.dispatchEvent(new Event('input', { bubbles: true }));
        enabled.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
  }
})();

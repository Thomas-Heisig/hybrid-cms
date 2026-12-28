(() => {
  'use strict';
  const box = document.querySelector('[data-compatibility-editor]');
  const body = document.querySelector('#edit-body');
  const fields = box?.querySelector('[data-compatibility-fields]');
  if (!box || !body || !fields) return;
  try {
    const slots = JSON.parse(box.dataset.slotSchema);
    const values = JSON.parse(body.value);
    const keys = Object.keys(slots);
    if (!keys.every(key => typeof values[key] === 'string') || Object.keys(values).length !== keys.length) return;
    const format = document.querySelector('#edit-body-format');
    if (format) { format.value = 'plain'; format.hidden = true; document.querySelector('label[for="edit-body-format"]')?.setAttribute('hidden',''); }
    body.hidden = true;
    document.querySelector('label[for="edit-body"]')?.setAttribute('hidden','');
    const wrapper = box.parentElement;
    wrapper?.querySelectorAll('[data-editor-block-tools], [data-visual-blocks]').forEach(node => { node.remove(); });
    for (let first = 0; first < keys.length; first += 20) {
      const details = document.createElement('details');
      const summary = document.createElement('summary');
      summary.textContent = `Text- und Quellenfelder ${first + 1}–${Math.min(first + 20,keys.length)}`;
      details.append(summary); details.open = first === 0;
      for (const key of keys.slice(first, first+20)) {
        const label = document.createElement('label');
        label.textContent = (slots[key] === 'url' ? 'Quellenadresse ' : 'Textfeld ') + key.slice(1);
        const input = document.createElement('textarea');
        input.rows = slots[key] === 'url' ? 1 : Math.max(2,Math.min(10,Math.ceil(values[key].length/85)));
        input.maxLength = 20000; input.value = values[key];
        input.addEventListener('input', () => {
          values[key] = input.value;
          body.value = JSON.stringify(values,null,2);
          body.dispatchEvent(new Event('input',{bubbles:true}));
        });
        label.append(input); details.append(label);
      }
      fields.append(details);
    }
  } catch { /* Leave canonical JSON textarea available if the visual editor cannot initialize. */ }
})();

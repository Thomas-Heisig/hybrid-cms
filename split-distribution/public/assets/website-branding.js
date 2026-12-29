(() => {
    'use strict';
    for (const row of document.querySelectorAll('[data-website-social-row]')) {
        const control = row.querySelector('[data-social-preset-control]');
        const preset = row.querySelector('[data-social-preset]');
        const label = row.querySelector('[data-social-label]');
        const url = row.querySelector('[data-social-url]');
        if (!control || !preset || !label || !url) continue;
        const updateExample = () => {
            const example = preset.selectedOptions[0]?.dataset.example || '';
            url.placeholder = example || 'HTTPS-Profiladresse';
        };
        // Initialization must not alter any stored label or address.
        control.hidden = false;
        updateExample();
        preset.addEventListener('change', () => {
            if (preset.value) {
                label.value = preset.value;
                label.dispatchEvent(new Event('input', { bubbles: true }));
            }
            updateExample();
        });
        label.addEventListener('input', () => {
            const matching = [...preset.options].find(option => option.value === label.value);
            preset.value = matching ? matching.value : '';
            updateExample();
        });
    }
})();

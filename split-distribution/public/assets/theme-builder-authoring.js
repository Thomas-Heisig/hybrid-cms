(() => {
    'use strict';
    for (const field of document.querySelectorAll('fieldset')) {
        const checkbox = field.querySelector('input[type="checkbox"][name^="include["]');
        const value = field.querySelector('[name^="values["]');
        if (!checkbox || !value) continue;
        const mark = () => { checkbox.checked = true; };
        value.addEventListener('input', mark);
        value.addEventListener('change', mark);
    }
})();

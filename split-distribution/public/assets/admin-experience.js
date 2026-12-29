(() => {
    'use strict';
    const control = document.getElementById('cms-experience');
    if (!control) return;
    const allowed = new Set(['standard', 'guided', 'expert']);
    const key = 'hybrid-admin-experience:' + control.dataset.preferenceKey;
    let mode = 'standard';
    try { const stored = localStorage.getItem(key); if (allowed.has(stored)) mode = stored; } catch (_) { /* no storage needed */ }
    const details = [...document.querySelectorAll('details[data-cms-advanced]')];
    const defaults = details.map(element => element.open);
    function apply(value) {
        mode = allowed.has(value) ? value : 'standard';
        control.value = mode;
        document.body.dataset.cmsExperience = mode;
        document.querySelectorAll('[data-cms-guidance]').forEach(element => { element.hidden = mode !== 'guided'; });
        details.forEach((element, index) => {
            // Details remain manually openable, and core controls stay reachable in every mode.
            element.open = mode === 'expert' || (mode === 'standard' && defaults[index]);
        });
    }
    control.hidden = false;
    control.addEventListener('change', () => {
        apply(control.value);
        try { localStorage.setItem(key, mode); } catch (_) { /* transient preference */ }
    });
    apply(mode);
})();

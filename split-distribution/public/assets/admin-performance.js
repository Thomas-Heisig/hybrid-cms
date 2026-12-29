(() => {
    'use strict';
    const mode = document.getElementById('delivery-mode');
    const value = document.getElementById('delivery-mode-value');
    const cache = document.getElementById('delivery-cache');
    if (!mode || !value || !cache) return;
    const modes = ['Dynamisch (0)', 'Hybrid / Live-Cache (1)', 'Statisches Leserelease bevorzugt (2)'];
    const update = () => {
        value.textContent = modes[Number(mode.value)] || modes[0];
        mode.setAttribute('aria-valuetext', value.textContent);
        cache.disabled = mode.value !== '1' || cache.dataset.hostReady !== '1';
        if (cache.disabled) cache.checked = false;
    };
    mode.addEventListener('input', update);
    update();
})();

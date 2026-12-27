(function () {
    'use strict';
    if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true) return;

    const names = { view: 'public_page', click: 'public_click', conversion: 'public_conversion', experiment: 'public_experiment' };
    function track(type) {
        if (!Object.hasOwn(names, type)) return;
        try {
            fetch('analytics-track.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ type: type, name: names[type], url: window.location.pathname }),
                keepalive: true
            }).catch(function () {});
        } catch (error) {}
    }
    track('view');
    document.addEventListener('click', function (event) {
        if (!(event.target instanceof Element)) return;
        const target = event.target.closest('[data-insights-event]');
        if (target) track(target.dataset.insightsEvent || 'click');
    });
}());

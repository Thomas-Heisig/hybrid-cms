'use strict';

// A recommendation only, never automatic navigation or geolocation.
function preferredWorkshopMap(device) {
    const userAgent = String(device.userAgent || '');
    const platform = String(device.userAgentData?.platform || device.platform || '');
    // iPadOS desktop mode reports MacIntel/Macintosh while still exposing multi-touch.
    if (/iPad|iPhone|iPod/i.test(userAgent + ' ' + platform)
        || (/Mac/i.test(platform + ' ' + userAgent) && Number(device.maxTouchPoints) > 1)) {
        return 'apple';
    }
    if (/Android/i.test(userAgent + ' ' + platform)) return 'google';
    return null;
}

function recommendWorkshopMaps(root, device) {
    const provider = preferredWorkshopMap(device);
    if (provider === null) return;
    for (const choices of root.querySelectorAll('[data-workshop-map-choices]')) {
        const recommended = choices.querySelector(`[data-workshop-map="${provider}"]`);
        if (!recommended || recommended.dataset.preferred === 'true') continue;
        recommended.dataset.preferred = 'true';
        recommended.prepend('Empfohlen · ');
        choices.prepend(recommended);
    }
}

if (typeof document !== 'undefined') recommendWorkshopMaps(document, navigator);
if (typeof module !== 'undefined' && module.exports) {
    module.exports = {preferredWorkshopMap, recommendWorkshopMaps};
}
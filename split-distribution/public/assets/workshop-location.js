'use strict';
for (const fieldset of document.querySelectorAll('[data-workshop-location]')) {
    const consent = fieldset.querySelector('[name="location_consent"]');
    const lat = fieldset.querySelector('[name="latitude"]');
    const lon = fieldset.querySelector('[name="longitude"]');
    const accuracy = fieldset.querySelector('[name="accuracy"]');
    const status = fieldset.querySelector('[data-location-status]');
    let generation = 0;
    function clear(message) {
        generation++;
        lat.value = lon.value = accuracy.value = '';
        status.textContent = message;
    }
    fieldset.querySelector('[data-location-clear]').addEventListener('click', () => {
        clear('Geräte-Standort entfernt. Bei erteilter Einwilligung können noch GPS-Daten des Fotos gelesen werden.');
    });
    consent.addEventListener('change', () => {
        if (!consent.checked) clear('Keine Standortauswertung gestattet.');
    });
    fieldset.querySelector('[data-location-request]').addEventListener('click', () => {
        if (!consent.checked) {
            clear('Bitte zuerst die private Standortverarbeitung erlauben.');
            return;
        }
        if (!navigator.geolocation || !window.isSecureContext) {
            clear('Ortung nicht verfügbar. Bitte den Aufnahmeort im Herkunftsfeld beschreiben.');
            return;
        }
        clear('Standort wird ermittelt …');
        const current = generation;
        navigator.geolocation.getCurrentPosition(({coords}) => {
            if (current !== generation || !consent.checked) return;
            lat.value = coords.latitude.toFixed(7);
            lon.value = coords.longitude.toFixed(7);
            accuracy.value = String(Math.round(coords.accuracy));
            status.textContent = `Standort übernommen: ${lat.value}, ${lon.value} (ca. ${accuracy.value} m Genauigkeit).`;
        }, () => {
            if (current === generation) clear('Ortung nicht möglich oder abgelehnt. Bitte den Aufnahmeort im Herkunftsfeld beschreiben.');
        }, {enableHighAccuracy: true, timeout: 15000, maximumAge: 0});
    });
}
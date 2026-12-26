(() => {
    'use strict';
    const panel = document.querySelector('[data-program-release-preview]');
    if (!panel) return;
    const manifestInput = panel.querySelector('[data-release-manifest]');
    const packageInput = panel.querySelector('[data-release-program]');
    const status = panel.querySelector('[role="status"]');
    if (!manifestInput || !packageInput || !status) return;
    const commit = /^[0-9a-f]{40}$/;
    const hash = /^[0-9a-f]{64}$/;
    const maxManifest = 4 * 1024 * 1024;
    const maxPackage = 100 * 1024 * 1024;
    let generation = 0;

    function comparison(installed, offered, label) {
        if (!commit.test(installed)) return label + ': installierter Stand nicht aufgezeichnet.';
        return label + (installed === offered ? ': gleiche Versionsmarke (installierte Dateien nicht geprüft).' : ': abweichende Versionsmarke.');
    }

    function packageRecord(manifest) {
        if (manifest?.schema !== 1 || manifest.repository !== panel.dataset.repository
            || typeof manifest.commit !== 'string' || !commit.test(manifest.commit)
            || typeof manifest.core !== 'string' || !commit.test(manifest.core)) {
            throw new Error('manifest');
        }
        const item = manifest.packages?.[panel.dataset.packageKey];
        if (!item || item.name !== panel.dataset.packageName || typeof item.sha256 !== 'string'
            || !hash.test(item.sha256) || !Number.isSafeInteger(item.bytes)
            || item.bytes < 1 || item.bytes > maxPackage) {
            throw new Error('manifest');
        }
        return item;
    }

    async function update() {
        const version = ++generation;
        status.textContent = '';
        const manifestFile = manifestInput.files[0];
        const packageFile = packageInput.files[0];
        if (!manifestFile) return;
        try {
            if (manifestFile.size > maxManifest) throw new Error('manifest');
            const manifest = JSON.parse(await manifestFile.text());
            const item = packageRecord(manifest);
            const summary = [
                comparison(panel.dataset.project, manifest.commit, 'Programm'),
                comparison(panel.dataset.core, manifest.core, 'Hybrid-CMS-Kern'),
                'Projekt im Paket: ' + manifest.commit + '. Kern im Paket: ' + manifest.core + '.',
            ].join(' ');
            if (version !== generation) return;
            if (!packageFile) {
                status.textContent = summary + ' Bitte das dazugehörige Programm-ZIP auswählen.';
                return;
            }
            if (packageFile.name !== item.name || packageFile.size !== item.bytes || packageFile.size > maxPackage) {
                throw new Error('zip');
            }
            if (!globalThis.crypto?.subtle) {
                status.textContent = summary + ' SHA-256 im Browser nicht verfügbar (HTTPS erforderlich). Externen Update-Assistenten verwenden.';
                return;
            }
            status.textContent = 'SHA-256 wird geprüft …';
            const bytes = await packageFile.arrayBuffer();
            if (version !== generation) return;
            if (bytes.byteLength !== item.bytes) throw new Error('zip');
            const checksum = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)),
                byte => byte.toString(16).padStart(2, '0')).join('');
            if (version !== generation) return;
            if (checksum !== item.sha256) throw new Error('zip');
            status.textContent = summary + ' SHA-256 stimmt mit dem gewählten Paketnachweis überein. '
                + 'Keine Signaturprüfung und keine Installation. Nur den Nachweis aus dem selbst geöffneten, freigegebenen Release verwenden.';
        } catch (error) {
            if (version === generation) {
                status.textContent = error.message === 'zip'
                    ? 'Programm-ZIP stimmt nicht mit dem Paketnachweis überein. Nicht installieren.'
                    : 'Kein gültiger Paketnachweis oder Datei nicht lesbar.';
            }
        }
    }

    manifestInput.addEventListener('change', update);
    packageInput.addEventListener('change', update);
})();

'use strict';

const control = document.querySelector('[data-backup-upload]');
if (control) {
    const fileInput = control.querySelector('[data-backup-file]');
    const startButton = control.querySelector('[data-backup-start]');
    const cancelButton = control.querySelector('[data-backup-cancel]');
    const progress = control.querySelector('[data-backup-progress]');
    const message = control.querySelector('[data-backup-message]');
    const verify = control.querySelector('[data-backup-verify]');

    async function request(op, body, extraHeaders = {}) {
        const response = await fetch('backup-upload.php?op=' + op, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-CMS-CSRF': control.dataset.csrf, ...extraHeaders},
            body,
        });
        let result;
        try {
            result = await response.json();
        } catch {
            throw new Error('Der Server hat den ZIP-Abschnitt nicht angenommen. Bitte Uploadgrenzen prüfen.');
        }
        if (!response.ok || result.error) {
            throw new Error(result.error || 'ZIP-Upload fehlgeschlagen.');
        }
        return result;
    }

    async function fileKey(file) {
        const sample = 65536;
        const description = new TextEncoder().encode(JSON.stringify([file.name, file.size, file.lastModified]));
        const first = new Uint8Array(await file.slice(0, sample).arrayBuffer());
        const last = new Uint8Array(await file.slice(Math.max(0, file.size - sample)).arrayBuffer());
        const bytes = new Uint8Array(description.length + first.length + last.length);
        bytes.set(description);
        bytes.set(first, description.length);
        bytes.set(last, description.length + first.length);
        const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
        return Array.from(digest, (byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    function show(state) {
        const percent = state.active ? Math.floor(100 * state.offset / state.size) : 0;
        progress.value = percent;
        verify.hidden = !state.complete;
        cancelButton.hidden = !state.active;
        if (state.complete) {
            message.textContent = 'ZIP vollständig übertragen. Jetzt prüfen, bevor Daten wiederhergestellt werden.';
        } else if (state.active) {
            message.textContent = percent + ' % übertragen.';
        } else {
            message.textContent = state.busy
                ? 'In einer anderen Anmeldung wartet bereits ein ZIP-Upload.'
                : 'Kein ZIP-Upload aktiv.';
        }
    }

    startButton.addEventListener('click', async () => {
        const file = fileInput.files[0];
        if (!file || file.size < 1 || !crypto.subtle) {
            message.textContent = 'Bitte eine lokale ZIP-Datei in einer sicheren Browser-Sitzung auswählen.';
            return;
        }
        startButton.disabled = true;
        cancelButton.disabled = true;
        fileInput.disabled = true;
        try {
            const data = new FormData();
            const key = await fileKey(file);
            data.set('key', key);
            data.set('size', String(file.size));
            let state = await request('start', data);
            show(state);
            let attempts = 0;
            while (!state.complete) {
                try {
                    const previousOffset = state.offset;
                    const next = await request('append',
                        file.slice(previousOffset, previousOffset + state.chunk_bytes), {
                            'Content-Type': 'application/octet-stream',
                            'X-Backup-Offset': String(previousOffset),
                            'X-Backup-Key': key,
                        });
                    if (!next.active || next.offset <= previousOffset || next.offset > file.size) {
                        throw new Error('Kein weiterer ZIP-Abschnitt bestätigt.');
                    }
                    state = next;
                    attempts = 0;
                    show(state);
                } catch (error_) {
                    if (++attempts >= 3) { throw error_; }
                    await new Promise((resolve) => setTimeout(resolve, attempts * 500));
                    const saved = await request('status');
                    if (!saved.active || saved.size !== file.size || saved.offset < state.offset) { throw error_; }
                    state = saved;
                    show(state);
                }
            }
        } catch (error_) {
            message.textContent = error_.message + ' Mit derselben Datei kannst du den Upload fortsetzen.';
        } finally {
            startButton.disabled = false;
            cancelButton.disabled = false;
            fileInput.disabled = false;
        }
    });

    cancelButton.addEventListener('click', async () => {
        if (!window.confirm('Nur den unbestätigten ZIP-Upload verwerfen?')) { return; }
        cancelButton.disabled = true;
        startButton.disabled = true;
        try {
            show(await request('cancel'));
        } catch (error_) {
            message.textContent = error_.message;
        } finally {
            cancelButton.disabled = false;
            startButton.disabled = false;
        }
    });

    async function loadStatus() {
        try {
            show(await request('status'));
        } catch (error_) {
            message.textContent = error_.message;
        } finally {
            startButton.disabled = false;
        }
    }

    startButton.disabled = true;
    await loadStatus();
}

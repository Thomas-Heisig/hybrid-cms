'use strict';

const feedback = document.querySelector('[data-admin-focus]');
if (feedback instanceof HTMLElement) {
    feedback.focus();
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    const message = event.submitter?.getAttribute('data-confirm') ?? form.getAttribute('data-confirm');
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

document.querySelectorAll('[data-learning-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const body = form?.querySelector('[name="structured_body"]');
    const type = form?.querySelector('[name="structured_type"]');
    const button = builder.querySelector('[data-insert-learning]');
    const feedback = builder.querySelector('[data-learning-feedback]');
    const fields = Array.from(builder.querySelectorAll('[data-learning-field]'));
    if (!(builder instanceof HTMLElement) || !(body instanceof HTMLTextAreaElement)
        || !(type instanceof HTMLSelectElement) || !(button instanceof HTMLButtonElement)
        || !(feedback instanceof HTMLElement) || !fields.every((field) => field instanceof HTMLInputElement)) {
        return;
    }
    builder.hidden = false;
    button.addEventListener('click', () => {
        if (type.value !== 'chapter') {
            feedback.textContent = 'Bitte zuerst den Typ Kapitel wählen.';
            type.focus();
            return;
        }
        for (const field of fields) {
            if (!field.value.trim()) {
                feedback.textContent = 'Bitte alle Felder des Lernbausteins ausfüllen.';
                field.focus();
                return;
            }
        }
        const duration = fields.find((field) => field.dataset.learningField === 'Dauer');
        if (!duration || !/^[1-9][0-9]{0,3}$/.test(duration.value.trim())) {
            feedback.textContent = 'Die Dauer muss zwischen 1 und 9999 Minuten liegen.';
            duration?.focus();
            return;
        }
        const existing = body.value;
        const marked = /^:::cms10(?:\r\n|\r|\n|$)/.test(existing.trimStart());
        if (!marked && existing.trim() && !window.confirm('Den vorhandenen Text als Lernkapitel formatieren?')) {
            return;
        }
        const text = marked ? existing : `:::cms10\n${existing}`;
        const inFence = text.split(/\r\n|\r|\n/).reduce(
            (open, line) => line.trim().startsWith('```') ? !open : open, false
        );
        if (inFence) {
            feedback.textContent = 'Bitte zuerst den offenen Codeblock im Kapiteltext schließen.';
            body.focus();
            return;
        }
        const lines = fields.map((field) => `${field.dataset.learningField}: ${field.value.trim()}`);
        body.value = `${text}\n\n:::lernbaustein\n${lines.join('\n')}\n:::`;
        fields.forEach((field) => { field.value = ''; });
        feedback.textContent = 'Lernbaustein eingefügt. Bitte das Kapitel speichern.';
        body.focus();
    });
});

document.querySelectorAll('[data-media-select]').forEach((select) => {
    if (!(select instanceof HTMLSelectElement)) {
        return;
    }
    select.addEventListener('change', () => {
        const target = document.querySelector(select.dataset.mediaSelect ?? '');
        if (target instanceof HTMLInputElement && /^media:[1-9][0-9]{0,8}$/.test(select.value)) {
            target.value = select.value;
        }
    });
});

document.querySelectorAll('[data-insert-media]').forEach((button) => {
    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    button.addEventListener('click', () => {
        const select = document.querySelector('#editor-media-select');
        const target = document.querySelector(button.dataset.insertMedia ?? '');
        if (!(select instanceof HTMLSelectElement) || !(target instanceof HTMLTextAreaElement)) {
            return;
        }
        const option = select.selectedOptions[0];
        if (!option || !/^[1-9][0-9]{0,8}$/.test(option.value)) {
            return;
        }
        const syntax = option.dataset.kind === 'image'
            ? `![Bild](media:${option.value})`
            : `[PDF herunterladen](media:${option.value})`;
        const separator = target.value.length > 0 && !target.value.endsWith('\n') ? '\n' : '';
        target.setRangeText(`${separator}${syntax}\n`, target.selectionStart, target.selectionEnd, 'end');
        target.focus();
    });
});

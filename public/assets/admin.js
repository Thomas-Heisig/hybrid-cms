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


document.querySelectorAll('[data-page-block-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const question = builder.querySelector('[data-page-block-question]');
    const answer = builder.querySelector('[data-page-block-answer]');
    const button = builder.querySelector('[data-page-block-insert]');
    const feedback = builder.querySelector('[data-page-block-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(question instanceof HTMLInputElement) || !(answer instanceof HTMLInputElement)
        || !(button instanceof HTMLButtonElement) || !(feedback instanceof HTMLElement)) {
        return;
    }
    button.disabled = false;
    button.addEventListener('click', () => {
        if (format.value !== 'structured') {
            feedback.textContent = 'Bitte zuerst strukturierten Text wählen.';
            format.focus();
            return;
        }
        const frage = question.value.trim();
        const antwort = answer.value.trim();
        if (!frage || !antwort) {
            feedback.textContent = 'Bitte Frage und Antwort eingeben.';
            (!frage ? question : answer).focus();
            return;
        }
        const inCodeFence = target.value.split(/\r\n|\r|\n/).reduce(
            (open, line) => line.trim().startsWith('```') ? !open : open, false
        );
        if (inCodeFence) {
            feedback.textContent = 'Bitte zuerst den offenen Codeblock im Text schließen.';
            target.focus();
            return;
        }
        const block = `:::block faq ${JSON.stringify({ frage, antwort })}`;
        const join = target.value.trim() ? '\n\n' : '';
        const value = target.value + join + block + '\n';
        if (target.maxLength > 0 && value.length > target.maxLength) {
            feedback.textContent = 'Der Text ist zu lang für einen weiteren Baustein.';
            return;
        }
        target.value = value;
        target.setSelectionRange(value.length, value.length);
        question.value = '';
        answer.value = '';
        feedback.textContent = 'Baustein eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});


document.querySelectorAll('[data-hours-block-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const timezone = builder.querySelector('[data-hours-timezone]');
    const button = builder.querySelector('[data-hours-insert]');
    const feedback = builder.querySelector('[data-hours-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(timezone instanceof HTMLInputElement) || !(button instanceof HTMLButtonElement)
        || !(feedback instanceof HTMLElement)) {
        return;
    }
    button.disabled = false;
    button.addEventListener('click', () => {
        if (format.value !== 'structured') {
            feedback.textContent = 'Bitte zuerst strukturierten Text wählen.';
            format.focus();
            return;
        }
        const zone = timezone.value.trim();
        if (!zone) {
            feedback.textContent = 'Bitte die Zeitzone eintragen.';
            timezone.focus();
            return;
        }
        const week = {};
        for (const day of builder.querySelectorAll('[data-hours-day]')) {
            const intervals = [];
            for (const pair of day.querySelectorAll('[data-hours-range]')) {
                const start = pair.querySelector('[data-hours-start]');
                const end = pair.querySelector('[data-hours-end]');
                if (!(start instanceof HTMLInputElement) || !(end instanceof HTMLInputElement)
                    || (!start.value && !end.value)) {
                    continue;
                }
                if (!start.value || !end.value || start.value >= end.value
                    || (intervals.length && start.value < intervals[intervals.length - 1][1])) {
                    feedback.textContent = 'Bitte Beginn und späteres Ende ohne Überschneidung angeben.';
                    (!start.value ? start : end).focus();
                    return;
                }
                intervals.push([start.value, end.value]);
            }
            if (intervals.length) {
                week[day.dataset.hoursDay] = intervals;
            }
        }
        if (!Object.keys(week).length) {
            feedback.textContent = 'Bitte mindestens eine Öffnungszeit eintragen.';
            return;
        }
        if (target.value.split(/\r\n|\r|\n/).reduce(
            (open, line) => line.trim().startsWith('```') ? !open : open, false
        )) {
            feedback.textContent = 'Bitte zuerst den offenen Codeblock im Text schließen.';
            target.focus();
            return;
        }
        const join = target.value.trim() ? '\n\n' : '';
        const value = target.value + join + `:::block opening-hours ${JSON.stringify({ timezone: zone, week })}\n`;
        if (target.maxLength > 0 && value.length > target.maxLength) {
            feedback.textContent = 'Der Text ist zu lang für einen weiteren Baustein.';
            return;
        }
        target.value = value;
        target.setSelectionRange(value.length, value.length);
        feedback.textContent = 'Öffnungszeiten eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});

document.querySelectorAll('[data-tool-link-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const tool = builder.querySelector('[data-tool-link-id]');
    const button = builder.querySelector('[data-tool-link-insert]');
    const feedback = builder.querySelector('[data-tool-link-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(tool instanceof HTMLSelectElement) || !(button instanceof HTMLButtonElement)
        || !(feedback instanceof HTMLElement)) {
        return;
    }
    button.disabled = false;
    button.addEventListener('click', () => {
        if (format.value !== 'structured') {
            feedback.textContent = 'Bitte zuerst strukturierten Text wählen.';
            format.focus();
            return;
        }
        if (!/^[a-z][a-z0-9-]{0,31}$/.test(tool.value)) {
            feedback.textContent = 'Bitte zuerst ein Werkzeug wählen.';
            tool.focus();
            return;
        }
        const inCodeFence = target.value.split(/\r\n|\r|\n/).reduce(
            (open, line) => line.trim().startsWith('```') ? !open : open, false
        );
        if (inCodeFence) {
            feedback.textContent = 'Bitte zuerst den offenen Codeblock im Text schließen.';
            target.focus();
            return;
        }
        const join = target.value.trim() ? '\n\n' : '';
        const value = target.value + join + `:::block tool-link ${JSON.stringify({ id: tool.value })}\n`;
        if (target.maxLength > 0 && value.length > target.maxLength) {
            feedback.textContent = 'Der Text ist zu lang für einen weiteren Baustein.';
            return;
        }
        target.value = value;
        target.setSelectionRange(value.length, value.length);
        feedback.textContent = 'Werkzeuglink eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});

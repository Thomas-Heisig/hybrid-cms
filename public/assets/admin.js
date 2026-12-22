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

const mediaLibrary = document.querySelector('[data-core-media-library]');
if (mediaLibrary instanceof HTMLElement) {
    const grid = mediaLibrary.querySelector('[data-media-grid]');
    const filters = mediaLibrary.querySelector('[data-core-media-filters]');
    const viewField = filters?.querySelector('[name="media_view"]');
    const viewLinks = Array.from(mediaLibrary.querySelectorAll('a[data-media-view]'));
    const search = filters?.querySelector('[name="media_search"]');
    const cards = Array.from(grid?.querySelectorAll('[data-media-search]') ?? []);
    const bulkForm = mediaLibrary.querySelector('#media-bulk');
    const selection = bulkForm?.querySelector('[data-core-media-selection]');
    const toggle = selection?.querySelector('[data-select-visible-media]');
    const readout = selection?.querySelector('[data-media-selection-count]');
    const options = cards.flatMap((card) => Array.from(
        card.querySelectorAll('input[form="media-bulk"][name="media_ids[]"]'),
    ));
    const cap = Number(bulkForm?.dataset.mediaCap ?? 0);

    const setView = (view) => {
        if (!grid || !['grid', 'list'].includes(view)) return;
        grid.dataset.view = view;
        if (viewField instanceof HTMLSelectElement) viewField.value = view;
        viewLinks.forEach((link) => {
            if (link.dataset.mediaView === view) link.setAttribute('aria-current', 'true');
            else link.removeAttribute('aria-current');
        });
    };
    if (grid && !new URL(window.location.href).searchParams.has('media_view')) {
        try { setView(localStorage.getItem('hybrid-cms-media-view')); } catch {}
    }
    viewLinks.forEach((link) => {
        link.addEventListener('click', (event) => {
            if (!grid || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const view = link.dataset.mediaView;
            setView(view);
            window.history.replaceState(window.history.state, '', link.href);
            try { localStorage.setItem('hybrid-cms-media-view', view); } catch {}
        });
    });

    const visible = () => options.filter((option) => !option.closest('[data-media-search]')?.hidden);
    const refreshSelection = () => {
        if (!(toggle instanceof HTMLInputElement) || !readout) return;
        const shown = visible();
        const checked = shown.filter((option) => option.checked).length;
        const total = options.filter((option) => option.checked).length;
        const hidden = total - checked;
        toggle.checked = shown.length > 0 && checked === shown.length;
        toggle.indeterminate = checked > 0 && checked < shown.length;
        toggle.disabled = shown.length === 0 || (!toggle.checked && shown.length + hidden > cap);
        const info = hidden > 0 ? ` (${hidden} außerhalb der aktuellen Ansicht)` : '';
        const limit = toggle.disabled && shown.length > 0 ? ` · höchstens ${cap} je Aktion` : '';
        readout.textContent = `${total} ausgewählt${info}${limit}`;
    };
    if (toggle instanceof HTMLInputElement && selection && options.length > 0) {
        selection.hidden = false;
        toggle.addEventListener('change', () => {
            const shown = visible();
            const hidden = options.filter((option) => option.checked && !shown.includes(option)).length;
            if (!toggle.checked || shown.length + hidden <= cap) {
                shown.forEach((option) => { option.checked = toggle.checked; });
            }
            refreshSelection();
        });
        options.forEach((option) => option.addEventListener('change', refreshSelection));
        refreshSelection();
    }
    if (search instanceof HTMLInputElement) {
        search.addEventListener('input', () => {
            const query = search.value.trim().toLocaleLowerCase('de');
            cards.forEach((card) => {
                card.hidden = query !== '' && !card.dataset.mediaSearch.includes(query);
            });
            refreshSelection();
        });
    }
}

document.querySelectorAll('[data-core-media-copy]').forEach((button) => {
    if (!(button instanceof HTMLButtonElement)) {
        return;
    }
    const group = button.closest('[data-core-media-reference]');
    const code = group?.querySelector('code');
    const status = group?.querySelector('[role="status"]');
    if (!code || !status) {
        return;
    }
    button.hidden = false;
    button.addEventListener('click', async () => {
        const reference = group.dataset.copyReference ?? '';
        if (!/^media:[1-9][0-9]*$/.test(reference)) {
            return;
        }
        try {
            await navigator.clipboard.writeText(reference);
            status.textContent = 'Kopiert.';
        } catch {
            const selection = window.getSelection();
            if (!selection) {
                status.textContent = 'Bitte Referenz manuell kopieren.';
                return;
            }
            const range = document.createRange();
            range.selectNodeContents(code);
            selection.removeAllRanges();
            selection.addRange(range);
            status.textContent = 'Markiert. Bitte manuell kopieren.';
        }
    });
});

document.querySelectorAll('[data-media-inspector]').forEach((inspector) => {
    const load = inspector.querySelector('[data-media-inspect-load]');
    const apply = inspector.querySelector('[data-media-inspect-apply]');
    const status = inspector.querySelector('[data-media-inspect-status]');
    const list = inspector.querySelector('[data-media-inspect-list]');
    if (!(load instanceof HTMLButtonElement) || !(apply instanceof HTMLButtonElement) ||
        !status || !list) return;
    let candidates = {};
    load.hidden = false;
    load.addEventListener('click', async () => {
        load.disabled = true;
        status.textContent = 'Bilddaten werden gelesen …';
        try {
            const url = new URL(inspector.dataset.mediaInspector, window.location.href);
            if (url.origin !== window.location.origin) throw new Error('Unbekannte Quelle.');
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', redirect: 'error'});
            if (!response.ok) throw new Error('Bilddaten nicht abrufbar.');
            const metadata = await response.json();
            list.replaceChildren();
            for (const [label, value] of Object.entries(metadata.technical ?? {})) {
                if (typeof value !== 'string') continue;
                const term = document.createElement('dt');
                const description = document.createElement('dd');
                term.textContent = label;
                description.textContent = value;
                list.append(term, description);
            }
            candidates = Object.fromEntries(['latitude','longitude','captured_at']
                .filter((name) => typeof metadata[name] === 'string').map((name) => [name, metadata[name]]));
            apply.hidden = Object.keys(candidates).length === 0;
            status.textContent = apply.hidden
                ? 'Technische Daten gelesen. Keine weiteren Aufnahmeangaben gefunden.'
                : 'Technische Daten gelesen. Standort und Datum wurden noch nicht übernommen.';
        } catch {
            status.textContent = 'Bilddaten konnten nicht gelesen werden.';
        } finally {
            load.disabled = false;
        }
    });
    apply.addEventListener('click', () => {
        const form = inspector.parentElement?.querySelector('form');
        if (!(form instanceof HTMLFormElement)) return;
        for (const [name, value] of Object.entries(candidates)) {
            const input = form.elements.namedItem(name);
            if (input instanceof HTMLInputElement && input.value === '') input.value = value;
        }
        status.textContent = 'Aufnahmeangaben in leere Felder übernommen. Noch nicht gespeichert.';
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
            : `[Datei herunterladen](media:${option.value})`;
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
    const checkedAt = builder.querySelector('[data-hours-checked-at]');
    const directions = builder.querySelector('[data-hours-directions]');
    const representation = builder.querySelector('[data-hours-representation]');
    const button = builder.querySelector('[data-hours-insert]');
    const feedback = builder.querySelector('[data-hours-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(timezone instanceof HTMLInputElement) || !(checkedAt instanceof HTMLInputElement)
        || !(directions instanceof HTMLTextAreaElement) || !(representation instanceof HTMLTextAreaElement)
        || !(button instanceof HTMLButtonElement) || !(feedback instanceof HTMLElement)) {
        return;
    }

    const setupRows = (kind, limit) => {
        const list = builder.querySelector(`[data-hours-${kind}-list]`);
        const template = builder.querySelector(`template[data-hours-${kind}-template]`);
        const add = builder.querySelector(`[data-hours-add-${kind}]`);
        const removeSelector = `[data-hours-remove-${kind}]`;
        if (!(list instanceof HTMLElement) || !(template instanceof HTMLTemplateElement)
            || !(add instanceof HTMLButtonElement)) {
            return false;
        }
        const refresh = () => {
            const rows = list.querySelectorAll(`[data-hours-${kind}-row]`);
            for (const row of rows) {
                const remove = row.querySelector(removeSelector);
                if (remove instanceof HTMLButtonElement) {
                    remove.disabled = rows.length === 1;
                }
            }
            add.disabled = rows.length >= limit;
        };
        add.addEventListener('click', () => {
            if (list.querySelectorAll(`[data-hours-${kind}-row]`).length < limit) {
                const row = template.content.firstElementChild?.cloneNode(true);
                if (row instanceof HTMLElement) {
                    list.append(row);
                    refresh();
                }
            }
        });
        list.addEventListener('click', (event) => {
            const target = event.target;
            if (!(target instanceof Element) || !target.closest(removeSelector)) {
                return;
            }
            const row = target.closest(`[data-hours-${kind}-row]`);
            if (row instanceof HTMLElement && list.querySelectorAll(`[data-hours-${kind}-row]`).length > 1) {
                row.remove();
                refresh();
            }
        });
        refresh();
        return true;
    };
    if (!setupRows('closure', 366) || !setupRows('notice', 30)) {
        return;
    }

    button.disabled = false;
    button.addEventListener('click', () => {
        const fail = (message, control) => {
            feedback.textContent = message;
            control?.focus();
        };
        if (format.value !== 'structured') {
            fail('Bitte zuerst strukturierten Text wählen.', format);
            return;
        }
        const zone = timezone.value.trim();
        if (!zone) {
            fail('Bitte die Zeitzone eintragen.', timezone);
            return;
        }
        try {
            new Intl.DateTimeFormat('de-DE', { timeZone: zone });
        } catch {
            fail('Bitte eine gültige IANA-Zeitzone eintragen.', timezone);
            return;
        }
        if (!checkedAt.value) {
            fail('Bitte den Stand der letzten Prüfung angeben.', checkedAt);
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
                    fail('Bitte Beginn und späteres Ende ohne Überschneidung angeben.', !start.value ? start : end);
                    return;
                }
                intervals.push([start.value, end.value]);
            }
            if (intervals.length) {
                week[day.dataset.hoursDay] = intervals;
            }
        }
        if (!Object.keys(week).length) {
            fail('Bitte mindestens eine Öffnungszeit eintragen.');
            return;
        }

        const closures = [];
        const closureDates = new Set();
        for (const row of builder.querySelectorAll('[data-hours-closure-row]')) {
            const date = row.querySelector('[data-hours-closure-date]');
            const reason = row.querySelector('[data-hours-closure-reason]');
            if (!(date instanceof HTMLInputElement) || !(reason instanceof HTMLInputElement)) {
                return;
            }
            if (!date.value && !reason.value.trim()) {
                continue;
            }
            if (!date.value) {
                fail('Bitte für jeden Schließtag ein Datum angeben.', date);
                return;
            }
            if (closureDates.has(date.value)) {
                fail('Ein Schließtag wurde doppelt angegeben.', date);
                return;
            }
            closureDates.add(date.value);
            closures.push({ date: date.value, reason: reason.value.trim() });
        }

        const localTimestamp = (local, offset) => {
            if (!(local instanceof HTMLInputElement) || !(offset instanceof HTMLInputElement)
                || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(local.value)
                || !/^(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/.test(offset.value.trim())) {
                return null;
            }
            const [date, time] = local.value.split('T');
            const normalizedTime = time.length === 5 ? `${time}:00` : time;
            const value = `${date}T${normalizedTime}${offset.value.trim()}`;
            const instant = Date.parse(value);
            if (!Number.isFinite(instant)) {
                return null;
            }
            const parts = new Intl.DateTimeFormat('en', {
                timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
            }).formatToParts(new Date(instant));
            const localInZone = Object.fromEntries(parts.map((part) => [part.type, part.value]));
            const represented = `${localInZone.year}-${localInZone.month}-${localInZone.day}`
                + `T${localInZone.hour}:${localInZone.minute}:${localInZone.second}`;
            return represented === `${date}T${normalizedTime}` ? { value, instant } : null;
        };
        const notices = [];
        for (const row of builder.querySelectorAll('[data-hours-notice-row]')) {
            const from = row.querySelector('[data-hours-notice-from]');
            const fromOffset = row.querySelector('[data-hours-notice-from-offset]');
            const until = row.querySelector('[data-hours-notice-until]');
            const untilOffset = row.querySelector('[data-hours-notice-until-offset]');
            const text = row.querySelector('[data-hours-notice-text]');
            if (!(from instanceof HTMLInputElement) || !(fromOffset instanceof HTMLInputElement)
                || !(until instanceof HTMLInputElement) || !(untilOffset instanceof HTMLInputElement)
                || !(text instanceof HTMLTextAreaElement)) {
                return;
            }
            if (!from.value && !fromOffset.value && !until.value && !untilOffset.value && !text.value.trim()) {
                continue;
            }
            const start = localTimestamp(from, fromOffset);
            const end = localTimestamp(until, untilOffset);
            if (start === null) {
                fail('Beginn und UTC-Versatz müssen eine gültige Ortszeit in der gewählten Zeitzone bilden.', from);
                return;
            }
            if (end === null) {
                fail('Ende und UTC-Versatz müssen eine gültige Ortszeit in der gewählten Zeitzone bilden.', until);
                return;
            }
            if (start.instant >= end.instant) {
                fail('Das Hinweisende muss nach dem Beginn liegen.', until);
                return;
            }
            if (!text.value.trim()) {
                fail('Bitte den öffentlichen Hinweistext eintragen.', text);
                return;
            }
            notices.push({ from: start.value, until: end.value, text: text.value.trim() });
        }

        if (target.value.split(/\r\n|\r|\n/).reduce(
            (open, line) => line.trim().startsWith('```') ? !open : open, false
        )) {
            fail('Bitte zuerst den offenen Codeblock im Text schließen.', target);
            return;
        }
        const join = target.value.trim() ? '\n\n' : '';
        const fields = {
            timezone: zone, week, closures, notices, checked_at: checkedAt.value,
            directions: directions.value.trim(), representation: representation.value.trim(),
        };
        const value = target.value + join + `:::block opening-hours ${JSON.stringify(fields)}\n`;
        if (target.maxLength > 0 && value.length > target.maxLength) {
            fail('Der Text ist zu lang für einen weiteren Baustein.');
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

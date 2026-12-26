'use strict';

const feedback = document.querySelector('[data-admin-focus]');
if (feedback instanceof HTMLElement) {
    feedback.focus();
}

/* Progressive navigation: no JS means a normal, visible navigation list. */
const adminMenuToggle = document.querySelector('.admin-menu-toggle');
const adminSidebar = document.querySelector('.admin-sidebar');
const adminFrame = document.querySelector('.admin-frame');
const adminNavSearch = document.querySelector('#admin-workspace-search');
if (adminMenuToggle instanceof HTMLButtonElement && adminSidebar instanceof HTMLElement
    && adminFrame instanceof HTMLElement) {
    const mobile = window.matchMedia('(max-width: 900px)');
    const closeButton = adminSidebar.querySelector('[data-admin-menu-close]');
    const backdrop = document.querySelector('[data-admin-nav-backdrop]');
    const skip = document.querySelector('.admin-skip');
    document.body.classList.add('admin-nav-enhanced');
    const setOpen = (open, restoreFocus = false) => {
        const shown = mobile.matches && open;
        document.body.classList.toggle('admin-nav-open', shown);
        adminMenuToggle.setAttribute('aria-expanded', String(shown));
        adminMenuToggle.querySelector('.admin-sr-only').textContent = shown ? 'Menü schließen' : 'Menü öffnen';
        // Do not leave off-screen links focusable on phones.
        adminSidebar.inert = mobile.matches && !shown;
        adminFrame.inert = shown;
        if (skip instanceof HTMLElement) skip.inert = shown;
        if (backdrop instanceof HTMLElement) backdrop.hidden = !shown;
        if (closeButton instanceof HTMLButtonElement) closeButton.hidden = !shown;
        if (shown) {
            (closeButton ?? adminSidebar.querySelector('a'))?.focus();
        } else if (restoreFocus && mobile.matches) {
            adminMenuToggle.focus();
        }
    };
    const syncViewport = () => {
        adminMenuToggle.hidden = !mobile.matches;
        const focusWasInMenu = adminSidebar.contains(document.activeElement);
        setOpen(false, focusWasInMenu);
    };
    syncViewport();
    mobile.addEventListener('change', syncViewport);
    adminMenuToggle.addEventListener('click', () => setOpen(true));
    closeButton?.addEventListener('click', () => setOpen(false, true));
    backdrop?.addEventListener('click', () => setOpen(false, true));
    // The drawer is a temporary modal on phones; keep keyboard focus inside.
    adminSidebar.addEventListener('keydown', (event) => {
        if (!mobile.matches || !document.body.classList.contains('admin-nav-open') || event.key !== 'Tab') return;
        const stops = Array.from(adminSidebar.querySelectorAll('a[href], button:not([disabled]), input:not([disabled])'))
            .filter((element) => element.getClientRects().length > 0);
        const first = stops[0], last = stops.at(-1);
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault(); last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault(); first?.focus();
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.body.classList.contains('admin-nav-open')) {
            event.preventDefault(); setOpen(false, true);
        }
        if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k'
            && adminNavSearch instanceof HTMLInputElement) {
            event.preventDefault();
            if (mobile.matches) setOpen(true);
            adminNavSearch.focus();
        }
    });
}
if (adminNavSearch instanceof HTMLInputElement) {
    const container = adminNavSearch.closest('[data-admin-nav-search]');
    const groups = Array.from(document.querySelectorAll('[data-admin-nav-group]'));
    const result = container?.querySelector('[data-admin-nav-result]');
    const fold = (text) => text.normalize('NFKD').replace(/\p{M}/gu, '').toLocaleLowerCase('de');
    container.hidden = false;
    adminNavSearch.addEventListener('input', () => {
        const terms = fold(adminNavSearch.value).trim().split(/\s+/).filter(Boolean);
        let matches = 0;
        groups.forEach((group) => {
            let count = 0;
            group.querySelectorAll('[data-admin-nav-entry]').forEach((item) => {
                const haystack = fold(item.dataset.search ?? '');
                item.hidden = !terms.every((term) => haystack.includes(term));
                if (!item.hidden) count++;
            });
            group.hidden = count === 0;
            matches += count;
        });
        if (result instanceof HTMLElement) {
            result.classList.toggle('admin-sr-only', matches !== 0);
            result.textContent = matches === 0 ? 'Kein Arbeitsbereich gefunden.' : matches + ' Arbeitsbereiche gefunden.';
        }
    });
}

/* Quick options use ordinary navigation, never an embedded privileged page. */
const quickDialog = document.querySelector('#admin-quick-dialog');
const quickTitle = quickDialog?.querySelector('#admin-quick-dialog-title');
const quickDescription = quickDialog?.querySelector('#admin-quick-dialog-description');
const quickOpen = quickDialog?.querySelector('#admin-quick-open');
const quickOpenTab = quickDialog?.querySelector('#admin-quick-open-tab');
if (quickDialog instanceof HTMLDialogElement && typeof quickDialog.showModal === 'function'
    && quickTitle instanceof HTMLElement && quickDescription instanceof HTMLElement
    && quickOpen instanceof HTMLAnchorElement && quickOpenTab instanceof HTMLAnchorElement) {
    let source = null;
    document.querySelectorAll('[data-admin-quick-actions]').forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) return;
        const url = new URL(button.dataset.url ?? '', window.location.href);
        if (url.origin !== window.location.origin) return;
        button.hidden = false;
        button.addEventListener('click', () => {
            source = button;
            quickTitle.textContent = button.dataset.label ?? 'Arbeitsbereich';
            quickDescription.textContent = button.dataset.description ?? '';
            quickOpen.href = url.href;
            quickOpenTab.href = url.href;
            quickDialog.showModal();
            quickOpen.focus();
        });
    });
    quickDialog.addEventListener('close', () => source?.focus());
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) {
        return;
    }
    const message = event.submitter?.dataset.confirm ?? form.dataset.confirm;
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
        if (!duration || !/^[1-9]\d{0,3}$/.test(duration.value.trim())) {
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
        if (target instanceof HTMLInputElement && /^media:[1-9]\d{0,8}$/.test(select.value)) {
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
        if (!/^media:[1-9]\d*$/.test(reference)) {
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
        if (!option || !/^[1-9]\d{0,8}$/.test(option.value)) {
            return;
        }
        const syntax = option.dataset.kind === 'image'
            ? `![Bild](media:${option.value})`
            : `[Datei herunterladen](media:${option.value})`;
        const separator = target.value.length > 0 && !target.value.endsWith('\n') ? '\n' : '';
        target.setRangeText(`${separator}${syntax}\n`, target.selectionStart, target.selectionEnd, 'end');
        target.dispatchEvent(new Event('input', { bubbles: true }));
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
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.setSelectionRange(value.length, value.length);
        question.value = '';
        answer.value = '';
        feedback.textContent = 'Baustein eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});

document.querySelectorAll('[data-page-module-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const feedback = builder.querySelector('[data-page-module-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(feedback instanceof HTMLElement)) {
        return;
    }

    builder.querySelectorAll('[data-page-module-insert]').forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) return;
        button.addEventListener('click', () => {
            if (format.value !== 'structured') {
                feedback.textContent = 'Bitte zuerst strukturierten Text wählen.';
                format.focus();
                return;
            }
            const name = button.dataset.pageModuleInsert;
            if (!['chronology-filter', 'content-filter'].includes(name)) {
                feedback.textContent = 'Dieses Filtermodul ist nicht verfügbar.';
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
            const block = `:::block ${name} ${JSON.stringify({ version: '1' })}`;
            const join = target.value.trim() ? '\n\n' : '';
            const value = target.value + join + block + '\n';
            if (target.maxLength > 0 && value.length > target.maxLength) {
                feedback.textContent = 'Der Text ist zu lang für ein weiteres Filtermodul.';
                return;
            }
            target.value = value;
            target.dispatchEvent(new Event('input', { bubbles: true }));
            target.setSelectionRange(value.length, value.length);
            feedback.textContent = 'Filtermodul eingefügt, noch nicht gespeichert.';
            target.focus();
        });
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
    const fail = (message, control) => {
        feedback.textContent = message;
        control?.focus();
    };
    const hasOpenFence = (text) => text.split(/\r\n|\r|\n/).reduce(
        (open, line) => line.trim().startsWith('```') ? !open : open, false
    );
    const collectIntervals = (day) => {
        const intervals = [];
        for (const pair of day.querySelectorAll('[data-hours-range]')) {
            const start = pair.querySelector('[data-hours-start]');
            const end = pair.querySelector('[data-hours-end]');
            if (!(start instanceof HTMLInputElement) || !(end instanceof HTMLInputElement)
                || (!start.value && !end.value)) {
                continue;
            }
            if (!start.value || !end.value || start.value >= end.value
                || (intervals.length && start.value < intervals.at(-1)[1])) {
                fail('Bitte Beginn und späteres Ende ohne Überschneidung angeben.', !start.value ? start : end);
                return null;
            }
            intervals.push([start.value, end.value]);
        }
        return intervals;
    };
    const collectWeek = () => {
        const week = {};
        for (const day of builder.querySelectorAll('[data-hours-day]')) {
            const intervals = collectIntervals(day);
            if (intervals === null) {
                return null;
            }
            if (intervals.length) {
                week[day.dataset.hoursDay] = intervals;
            }
        }
        return week;
    };
    const collectClosures = () => {
        const closures = [];
        const closureDates = new Set();
        for (const row of builder.querySelectorAll('[data-hours-closure-row]')) {
            const date = row.querySelector('[data-hours-closure-date]');
            const reason = row.querySelector('[data-hours-closure-reason]');
            if (!(date instanceof HTMLInputElement) || !(reason instanceof HTMLInputElement)) {
                return null;
            }
            if (!date.value && !reason.value.trim()) {
                continue;
            }
            if (!date.value) {
                fail('Bitte für jeden Schließtag ein Datum angeben.', date);
                return null;
            }
            if (closureDates.has(date.value)) {
                fail('Ein Schließtag wurde doppelt angegeben.', date);
                return null;
            }
            closureDates.add(date.value);
            closures.push({ date: date.value, reason: reason.value.trim() });
        }
        return closures;
    };
    const localTimestamp = (zone, local, offset) => {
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
    const collectNotices = (zone) => {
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
                return null;
            }
            if (!from.value && !fromOffset.value && !until.value && !untilOffset.value && !text.value.trim()) {
                continue;
            }
            const start = localTimestamp(zone, from, fromOffset);
            const end = localTimestamp(zone, until, untilOffset);
            if (start === null) {
                fail('Beginn und UTC-Versatz müssen eine gültige Ortszeit in der gewählten Zeitzone bilden.', from);
                return null;
            }
            if (end === null) {
                fail('Ende und UTC-Versatz müssen eine gültige Ortszeit in der gewählten Zeitzone bilden.', until);
                return null;
            }
            if (start.instant >= end.instant) {
                fail('Das Hinweisende muss nach dem Beginn liegen.', until);
                return null;
            }
            if (!text.value.trim()) {
                fail('Bitte den öffentlichen Hinweistext eintragen.', text);
                return null;
            }
            notices.push({ from: start.value, until: end.value, text: text.value.trim() });
        }
        return notices;
    };

    button.addEventListener('click', () => {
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
        const week = collectWeek();
        if (week === null) {
            return;
        }
        if (!Object.keys(week).length) {
            fail('Bitte mindestens eine Öffnungszeit eintragen.');
            return;
        }
        const closures = collectClosures();
        if (closures === null) {
            return;
        }
        const notices = collectNotices(zone);
        if (notices === null) {
            return;
        }
        if (hasOpenFence(target.value)) {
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
        target.dispatchEvent(new Event('input', { bubbles: true }));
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
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.setSelectionRange(value.length, value.length);
        feedback.textContent = 'Werkzeuglink eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});

const contentEditorDialog = document.querySelector('#content-editor-dialog');
const contentEditorFrame = contentEditorDialog?.querySelector('#content-editor-frame');
if (contentEditorDialog instanceof HTMLDialogElement && contentEditorFrame instanceof HTMLIFrameElement) {
    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[data-content-editor]') : null;
        if (!(link instanceof HTMLAnchorElement) || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
            return;
        }
        event.preventDefault();
        let target;
        try { target = new URL(link.href, window.location.href); } catch { return; }
        // Only the current same-origin administration endpoint is an editor frame.
        // An external URL or another local route must never be embedded as an editor.
        if (target.origin !== window.location.origin || target.pathname !== window.location.pathname
            || target.username || target.password || contentEditorDialog.open) return;
        contentEditorFrame.src = target.href;
        contentEditorDialog.showModal();
    });
    const closeEditor = () => {
        const dirty = contentEditorFrame.contentDocument?.querySelector(
            '[data-admin-dirty-state][data-dirty="1"], [data-popup-secondary-form][data-dirty="1"]'
        );
        if (dirty && !window.confirm('Ungespeicherte Änderungen verwerfen und den Editor schließen?')) return;
        contentEditorDialog.close();
    };
    contentEditorDialog.querySelector('[data-content-editor-close]')?.addEventListener('click', closeEditor);
    contentEditorDialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        closeEditor();
    });
    contentEditorDialog.addEventListener('close', () => {
        contentEditorFrame.src = 'about:blank';
        window.location.reload();
    });
}

const popupTabs = document.querySelector('.admin-popup-tabs');
if (popupTabs instanceof HTMLElement) {
    const tabs = Array.from(popupTabs.querySelectorAll('button[data-popup-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-popup-panel], [data-popup-companion]'));
    const activate = (tab, focus = false) => {
        if (!(tab instanceof HTMLButtonElement)) return;
        const name = tab.dataset.popupTab;
        tabs.forEach((candidate) => {
            candidate.setAttribute('aria-selected', candidate === tab ? 'true' : 'false');
            candidate.tabIndex = candidate === tab ? 0 : -1;
        });
        panels.forEach((panel) => {
            if (!(panel instanceof HTMLElement)) return;
            panel.hidden = (panel.dataset.popupPanel ?? panel.dataset.popupCompanion) !== name;
            if (!panel.hidden && panel instanceof HTMLDetailsElement) panel.open = true;
        });
        document.body.classList.toggle('admin-popup--side-panel', name === 'darstellung' || name === 'status');
        if (focus) tab.focus();
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', (event) => {
            let next = -1;
            if (event.key === 'ArrowRight') {
                next = (index + 1) % tabs.length;
            } else if (event.key === 'ArrowLeft') {
                next = (index + tabs.length - 1) % tabs.length;
            } else if (event.key === 'Home') {
                next = 0;
            } else if (event.key === 'End') {
                next = tabs.length - 1;
            }
            if (next >= 0) {
                event.preventDefault();
                activate(tabs[next], true);
            }
        });
    });
    document.getElementById('content-editor')?.addEventListener('invalid', (event) => {
        const panel = event.target instanceof HTMLElement ? event.target.closest('[data-popup-panel]') : null;
        const tab = tabs.find((candidate) => candidate.dataset.popupTab === panel?.dataset.popupPanel);
        if (tab) activate(tab);
    }, true);
    document.querySelector('a[href="#freigabecheck"]')?.addEventListener('click', () => {
        activate(tabs.find((tab) => tab.dataset.popupTab === 'status'));
    });
    document.body.classList.add('admin-popup--tabs-ready');
    popupTabs.hidden = false;
    let initial = popupTabs.dataset.initialTab;
    if (document.querySelector('.release-results') || new URLSearchParams(location.search).has('version_a')) {
        initial = 'status';
    }
    activate(tabs.find((tab) => tab.dataset.popupTab === initial) ?? tabs[0]);
}

document.querySelectorAll('[data-popup-secondary-form]').forEach((form) => {
    if (!(form instanceof HTMLFormElement)) return;
    const snapshot = () => JSON.stringify(Array.from(new FormData(form).entries()));
    const baseline = snapshot();
    let submitting = false;
    const update = () => { form.dataset.dirty = snapshot() === baseline ? '0' : '1'; };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    form.addEventListener('submit', () => { submitting = true; });
    window.addEventListener('pageshow', () => { submitting = false; update(); });
    window.addEventListener('beforeunload', (event) => {
        if (form.dataset.dirty !== '1' || submitting) return;
        event.preventDefault();
    });
    update();
});

document.querySelectorAll('[data-editor-tab]').forEach((tab) => {
    if (!(tab instanceof HTMLButtonElement)) return;
    tab.addEventListener('click', () => {
        const name = tab.dataset.editorTab;
        document.querySelectorAll('[data-editor-tab]').forEach((candidate) => {
            if (candidate instanceof HTMLButtonElement) {
                candidate.setAttribute('aria-pressed', candidate === tab ? 'true' : 'false');
            }
        });
        document.querySelectorAll('[data-editor-tab-panel]').forEach((panel) => {
            if (!(panel instanceof HTMLElement)) return;
            panel.hidden = panel.dataset.editorTabPanel !== name;
        });
        const first = Array.from(document.querySelectorAll('[data-editor-tab-panel]'))
            .find((panel) => panel.dataset.editorTabPanel === name);
        if (first instanceof HTMLDetailsElement) first.open = true;
    });
});


document.querySelectorAll('[data-visual-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const cards = builder.querySelector('[data-visual-cards]');
    if (!(target instanceof HTMLTextAreaElement) || !(cards instanceof HTMLElement)) {
        return;
    }

    const parse = () => target.value.split(/\n\s*\n/)
        .map((text) => text.trim())
        .filter((text) => text !== '')
        .map((text) => ({
            type: /^#{1,3}\s/.test(text) ? 'heading' : 'paragraph',
            text,
        }));
    let sections = parse();

    const sync = () => {
        target.value = sections.map((section) => section.text.trim()).join('\n\n');
        target.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const render = () => {
        cards.replaceChildren();
        sections.forEach((section, index) => {
            const card = document.createElement('article');
            card.className = 'admin-visual-card';
            const label = document.createElement('label');
            label.className = 'admin-field';
            const name = document.createElement('span');
            name.textContent = section.type === 'heading' ? `Überschrift ${index + 1}` : `Absatz ${index + 1}`;
            const input = document.createElement(section.type === 'heading' ? 'input' : 'textarea');
            input.className = section.type === 'heading' ? 'admin-visual-input' : 'admin-visual-textarea';
            if (input instanceof HTMLTextAreaElement) input.rows = 4;
            input.value = section.text.replace(/^#{1,3}\s*/, '');
            input.addEventListener('input', () => {
                section.text = section.type === 'heading' ? `# ${input.value.trimStart()}` : input.value;
                sync();
            });
            label.append(name, input);
            const actions = document.createElement('div');
            actions.className = 'admin-visual-actions';
            const addMove = (labelText, disabled, onClick) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'admin-button';
                button.textContent = labelText;
                button.disabled = disabled;
                button.addEventListener('click', onClick);
                actions.appendChild(button);
            };
            addMove('Höher', index === 0, () => {
                [sections[index - 1], sections[index]] = [sections[index], sections[index - 1]];
                render();
                sync();
            });
            addMove('Tiefer', index === sections.length - 1, () => {
                [sections[index], sections[index + 1]] = [sections[index + 1], sections[index]];
                render();
                sync();
            });
            addMove('Entfernen', false, () => {
                sections.splice(index, 1);
                render();
                sync();
            });
            card.append(label, actions);
            cards.appendChild(card);
        });
    };
    target.addEventListener('input', () => {
        const next = parse();
        if (next.map((item) => item.text).join('\n') !== sections.map((item) => item.text).join('\n')) {
            sections = next;
            render();
        }
    });
    builder.querySelectorAll('[data-visual-add]').forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) return;
        button.addEventListener('click', () => {
            const type = button.dataset.visualAdd === 'heading' ? 'heading' : 'paragraph';
            sections.push({ type, text: type === 'heading' ? '# Neue Überschrift' : 'Neuer Absatz' });
            render();
            sync();
        });
    });
    render();
});

document.querySelectorAll('[data-reusable-block-builder]').forEach((builder) => {
    const form = builder.closest('form');
    const target = form?.querySelector('#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const select = builder.querySelector('[data-reusable-block-id]');
    const button = builder.querySelector('[data-reusable-block-insert]');
    const feedback = builder.querySelector('[data-reusable-block-feedback]');
    if (!(target instanceof HTMLTextAreaElement) || !(format instanceof HTMLSelectElement)
        || !(select instanceof HTMLSelectElement) || !(button instanceof HTMLButtonElement)
        || !(feedback instanceof HTMLElement)) {
        return;
    }
    button.disabled = false;
    select.addEventListener('change', () => { button.disabled = !/^[a-z][a-z0-9-]{0,63}$/.test(select.value); });
    button.addEventListener('click', () => {
        if (format.value !== 'structured') {
            feedback.textContent = 'Bitte zuerst strukturierten Text wählen.';
            format.focus();
            return;
        }
        if (!/^[a-z][a-z0-9-]{0,63}$/.test(select.value)) {
            feedback.textContent = 'Bitte zuerst einen Baustein wählen.';
            select.focus();
            return;
        }
        const join = target.value.trim() ? '\n\n' : '';
        const value = target.value + join + `:::block reusable ${JSON.stringify({ id: select.value })}\n`;
        if (target.maxLength > 0 && value.length > target.maxLength) {
            feedback.textContent = 'Der Text ist zu lang für einen weiteren Baustein.';
            return;
        }
        target.value = value;
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.setSelectionRange(value.length, value.length);
        feedback.textContent = 'Wiederverwendbarer Baustein eingefügt, noch nicht gespeichert.';
        target.focus();
    });
});

/* Compact editor: accordion controls, live counters, sticky action bar, shortcuts and dirty guard. */
document.querySelectorAll('[data-admin-accordion]').forEach((accordion) => {
    if (!(accordion instanceof HTMLElement)) return;
    const groups = Array.from(accordion.querySelectorAll(':scope > details'));
    if (groups.length === 0) return;
    const expand = accordion.closest('.admin-card')?.querySelector('[data-accordion-expand]')
        ?? document.querySelector('[data-accordion-expand]');
    const collapse = accordion.closest('.admin-card')?.querySelector('[data-accordion-collapse]')
        ?? document.querySelector('[data-accordion-collapse]');
    if (expand instanceof HTMLButtonElement) {
        expand.hidden = false;
        expand.addEventListener('click', () => groups.forEach((group) => { group.open = true; }));
    }
    if (collapse instanceof HTMLButtonElement) {
        collapse.hidden = false;
        collapse.addEventListener('click', () => groups.forEach((group) => { group.open = false; }));
    }
});

document.querySelectorAll('[data-admin-counter]').forEach((output) => {
    if (!(output instanceof HTMLElement)) return;
    const field = document.getElementById(output.dataset.adminCounter ?? '');
    if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLTextAreaElement)) return;
    const max = Number(field.getAttribute('maxlength')) || 0;
    const update = () => {
        const used = field.value.length;
        output.textContent = max > 0 ? `${used} / ${max} Zeichen` : `${used} Zeichen`;
        output.dataset.over = max > 0 && used > max ? '1' : '0';
    };
    field.addEventListener('input', update);
    update();
});

const editorForm = document.getElementById('content-editor');
if (editorForm instanceof HTMLFormElement) {
    const bar = document.querySelector('[data-admin-action-bar]');
    const state = bar?.querySelector('[data-admin-dirty-state]');
    const snapshot = () => JSON.stringify(Array.from(new FormData(editorForm).entries()));
    const baseline = snapshot();
    let leavingForSave = false;
    const dirty = () => snapshot() !== baseline;
    const updateDirtyState = () => {
        if (state instanceof HTMLElement) {
            state.textContent = dirty() ? 'Ungespeicherte Änderungen' : 'Keine ungespeicherten Änderungen';
            state.dataset.dirty = dirty() ? '1' : '0';
        }
    };
    editorForm.addEventListener('input', updateDirtyState);
    editorForm.addEventListener('change', updateDirtyState);
    // Builders may update textarea values programmatically.
    editorForm.addEventListener('click', () => setTimeout(updateDirtyState, 0));
    window.addEventListener('pageshow', () => { leavingForSave = false; updateDirtyState(); });
    document.addEventListener('submit', (event) => {
        if (event.target === editorForm && !event.defaultPrevented && event.submitter?.formTarget !== '_blank') {
            leavingForSave = true;
        }
    });
    // The existing native preview button retains formaction/formtarget/formnovalidate.
    document.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || event.repeat) return;
        const key = event.key.toLowerCase();
        if (key === 's') {
            const save = editorForm.querySelector('button[name="status"][value="draft"]');
            if (save instanceof HTMLButtonElement) {
                event.preventDefault();
                editorForm.requestSubmit(save);
            }
        } else if (key === 'p' && event.shiftKey) {
            const preview = editorForm.querySelector('button[name="preview"][value="inputs"]');
            if (preview instanceof HTMLButtonElement) {
                event.preventDefault();
                editorForm.requestSubmit(preview);
            }
        }
    });
    const openParents = (target) => {
        let detail = target.closest('details');
        while (detail) {
            detail.open = true;
            detail = detail.parentElement?.closest('details');
        }
    };
    editorForm.addEventListener('invalid', (event) => {
        if (event.target instanceof HTMLElement) openParents(event.target);
    }, true);

    window.addEventListener('beforeunload', (event) => {
        if (!dirty() || leavingForSave) return;
        event.preventDefault();
    });
    updateDirtyState();
}

const livePreview = document.querySelector('[data-live-preview]');
if (livePreview instanceof HTMLDetailsElement && editorForm instanceof HTMLFormElement) {
    const viewport = livePreview.querySelector('[data-live-preview-viewport]');
    const frame = livePreview.querySelector('[data-live-preview-frame]');
    const status = livePreview.querySelector('[data-live-preview-status]');
    if (viewport instanceof HTMLElement && frame instanceof HTMLIFrameElement && status instanceof HTMLElement) {
        // srcdoc is untrusted markup for the parent editing document; enforce
        // an opaque, no-scripts sandbox before assigning the preview.
        frame.setAttribute('sandbox', '');
        let timer;
        let pending;
        let sequence = 0;
        const resize = () => viewport.style.setProperty('--live-preview-scale', String(viewport.clientWidth / 1000));
        if ('ResizeObserver' in window) new ResizeObserver(resize).observe(viewport);
        window.addEventListener('resize', resize);
        const refresh = async () => {
            if (!livePreview.open) return;
            const current = ++sequence;
            pending?.abort();
            pending = new AbortController();
            const input = new FormData(editorForm);
            const data = new FormData();
            ['csrf', 'title', 'slug', 'excerpt', 'body', 'body_format', 'editorial_publication_date']
                .forEach((name) => {
                    const value = input.get(name);
                    if (typeof value === 'string') data.append(name, value);
                });
            if (!data.get('csrf')) {
                frame.removeAttribute('srcdoc');
                status.textContent = 'Vorschau konnte nicht geladen werden. Bitte Anmeldung und Eingaben prüfen.';
                return;
            }
            data.set('preview', 'inputs');
            status.textContent = 'Vorschau wird aktualisiert …';
            try {
                const endpoint = new URL('preview.php', window.location.href);
                const response = await fetch(endpoint, {
                    method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', signal: pending.signal,
                });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const html = await response.text();
                if (current !== sequence || !livePreview.open) return;
                frame.setAttribute('sandbox', '');
                frame.srcdoc = html;
                status.textContent = 'Aktuelle Eingaben; nicht gespeichert.';
            } catch (error) {
                if (current !== sequence || error.name === 'AbortError') return;
                frame.removeAttribute('srcdoc');
                status.textContent = 'Vorschau konnte nicht geladen werden. Bitte Anmeldung und Eingaben prüfen.';
            }
        };
        const schedule = () => {
            if (!livePreview.open) return;
            clearTimeout(timer);
            ++sequence;
            pending?.abort();
            status.textContent = 'Änderungen werden übernommen …';
            timer = setTimeout(refresh, 700);
        };
        editorForm.addEventListener('input', schedule);
        editorForm.addEventListener('change', schedule);
        livePreview.addEventListener('toggle', () => {
            if (livePreview.open) {
                resize();
                schedule();
            } else {
                ++sequence;
                clearTimeout(timer);
                pending?.abort();
            }
        });
        livePreview.open = window.matchMedia('(min-width: 1000px)').matches;
    }
}

/* Inline filter and sort for the already rendered content list; the server filter stays intact. */
document.querySelectorAll('[data-content-filter]').forEach((panel) => {
    if (!(panel instanceof HTMLElement)) return;
    const list = panel.querySelector('.admin-content-list');
    const search = panel.querySelector('[data-content-search]');
    const toolbar = panel.querySelector('[data-content-list-toolbar]');
    const empty = panel.querySelector('[data-content-no-match]');
    if (!(list instanceof HTMLElement) || !(search instanceof HTMLInputElement)) return;
    if (toolbar instanceof HTMLElement) toolbar.hidden = false;
    const rows = Array.from(list.children);
    const apply = () => {
        const needle = search.value.trim().toLowerCase();
        let visible = 0;
        rows.forEach((row) => {
            const match = needle === '' || (row.textContent ?? '').toLowerCase().includes(needle);
            row.hidden = !match;
            if (match) visible += 1;
        });
        if (empty instanceof HTMLElement) empty.hidden = visible !== 0 || rows.length === 0;
    };
    search.addEventListener('input', apply);

});


// Native disclosures stay usable without scripting, while jump links open their target.
document.querySelectorAll('.admin-editor-jump a[href^="#"]').forEach((link) => {
    link.addEventListener('click', () => {
        let detail = document.getElementById(link.hash.slice(1))?.closest('details');
        while (detail) {
            detail.open = true;
            detail = detail.parentElement?.closest('details');
        }
    });
});

// Keep all original options and current selections. Filtering is visual only, never a write.
document.querySelectorAll('select').forEach((select) => {
    if (!(select instanceof HTMLSelectElement) || select.options.length <= 10) return;
    if (!select.closest('.admin-main')) return;
    const label = document.createElement('label');
    label.className = 'admin-field admin-option-filter';
    const title = document.createElement('span');
    const original = select.labels?.[0]?.querySelector('span')?.textContent?.trim() || 'Auswahl';
    title.textContent = original + ' durchsuchen';
    const search = document.createElement('input');
    search.type = 'search';
    search.placeholder = 'Suchbegriff';
    const status = document.createElement('span');
    status.className = 'admin-field-help';
    status.setAttribute('role', 'status');
    label.append(title, search, status);
    const anchor = select.closest('label') || select.closest('.admin-inline-media') || select;
    anchor.before(label);
    const update = () => {
        const query = search.value.trim().toLocaleLowerCase('de');
        let matches = 0;
        Array.from(select.options).forEach((option) => {
            const match = option.text.toLocaleLowerCase('de').includes(query);
            option.hidden = query !== '' && !match && !option.selected && option.value !== '';
            if (!option.hidden) matches++;
        });
        status.textContent = query ? matches + ' Einträge sichtbar (gewählte bleiben erhalten).' : '';
    };
    search.addEventListener('input', update);
    select.addEventListener('change', update);
});

document.querySelectorAll('[data-admin-relation-filter]').forEach((group) => {
    const options = Array.from(group.querySelectorAll('.admin-relation-option'));
    if (options.length <= 10) return;
    const list = group.querySelector('.admin-relation-options');
    if (!list) return;
    const label = document.createElement('label');
    label.className = 'admin-field admin-option-filter';
    const title = document.createElement('span');
    title.textContent = 'Beziehungsziele suchen';
    const search = document.createElement('input');
    search.type = 'search';
    search.placeholder = 'Titel oder Typ';
    const status = document.createElement('span');
    status.className = 'admin-field-help';
    status.setAttribute('role', 'status');
    label.append(title, search, status);
    list.before(label);
    const update = () => {
        const query = search.value.trim().toLocaleLowerCase('de');
        let matches = 0;
        let selected = 0;
        options.forEach((option) => {
            const checked = option.querySelector('input')?.checked ?? false;
            if (checked) selected++;
            option.hidden = query !== '' && !checked && !(option.textContent ?? '').toLocaleLowerCase('de').includes(query);
            if (!option.hidden) matches++;
        });
        status.textContent = matches + ' sichtbar · ' + selected + ' gewählt';
    };
    search.addEventListener('input', update);
    list.addEventListener('change', update);
    update();
});


/* Historical article blocks, with no automatic save or publication. */
document.querySelectorAll('[data-reading-block-builder]').forEach(builder => {
    const form = builder.closest('form');
    const structured = builder.closest('[data-reading-structured]');
    const target = form?.querySelector(structured ? '#structured-text' : '#editor-body');
    const format = form?.querySelector('[name="body_format"]');
    const type = form?.querySelector('[name="structured_type"]');
    const inputs = [...builder.querySelectorAll('[data-reading-key]')];
    const button = builder.querySelector('[data-reading-insert]');
    const feedback = builder.querySelector('[data-reading-feedback]');
    const kind = builder.dataset.readingBlockBuilder;
    if (!(target instanceof HTMLTextAreaElement) || (!structured && !(format instanceof HTMLSelectElement))
        || !(button instanceof HTMLButtonElement) || !feedback || !['person','source-note'].includes(kind)) return;
    button.disabled = false;
    button.addEventListener('click', () => {
        const allowed = structured ? (structured.dataset.readingStructured === 'all' || type?.value === 'reference') : format.value === 'structured';
        if (!allowed) {
            feedback.textContent = 'Dieser Inhalt benötigt das strukturierte Textformat.';
            (structured ? type : format)?.focus();
            return;
        }
        const missing = inputs.find(input => !input.value.trim());
        if (missing) { feedback.textContent = 'Bitte alle Angaben ausfüllen.'; missing.focus(); return; }
        if (target.value.split(/\r\n|\r|\n/).reduce((open,line) => line.trim().startsWith('```') ? !open : open, false)) {
            feedback.textContent = 'Bitte zuerst den offenen Codeblock schließen.'; target.focus(); return;
        }
        const fields = Object.fromEntries(inputs.map(input => [input.dataset.readingKey,input.value.trim()]));
        const block = ':::block ' + kind + ' ' + JSON.stringify(fields);
        const value = target.value + (target.value.trim() ? '\n\n' : '') + block + '\n';
        if (new TextEncoder().encode(block).length > 4096 || (target.maxLength > 0 && value.length > target.maxLength)) {
            feedback.textContent = 'Der Baustein oder Beitrag ist zu lang.'; return;
        }
        target.value = value;
        target.dispatchEvent(new Event('input',{bubbles:true}));
        target.setSelectionRange(value.length,value.length);
        feedback.textContent = 'Baustein eingefügt, noch nicht gespeichert.';
        inputs.forEach(input => { input.value = ''; });
        target.focus();
    });
});

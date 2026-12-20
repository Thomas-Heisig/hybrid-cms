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

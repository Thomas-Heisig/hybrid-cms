'use strict';
function installUxInteractions(root, view) {
    // Native details and keyboard order remain authoritative. Animate only deliberate opening.
    const details = root.querySelectorAll('details.atlas-search-disclosure, details.atlas-mobile-menu, details.reader-preferences, .cms-main details');
    for (const disclosure of details) {
        const summary = disclosure.querySelector(':scope > summary');
        if (!summary) continue;
        summary.addEventListener('click', () => {
            // Avoid animating on page load or restoring saved disclosure state.
            if (!disclosure.open) disclosure.setAttribute('data-ux-revealed','');
            if (disclosure.classList.contains('atlas-search-disclosure') && !disclosure.open) {
                view.requestAnimationFrame(() => {
                    if (disclosure.open) disclosure.querySelector('input[type="search"]')?.focus({preventScroll:true});
                });
            }
        });
        disclosure.addEventListener('toggle', () => {
            if (!disclosure.open) disclosure.removeAttribute('data-ux-revealed');
        });
        if (disclosure.classList.contains('atlas-search-disclosure')) {
            disclosure.addEventListener('keydown', event => {
                if (event.key === 'Escape' && disclosure.open) {
                    event.preventDefault(); disclosure.open = false; summary.focus({preventScroll:true});
                }
            });
            const form = disclosure.querySelector('form[role="search"]');
            if (form) {
                const feedback = root.createElement('span'); feedback.dataset.uxSearchState='';
                feedback.setAttribute('role','status'); feedback.setAttribute('aria-live','polite');
                form.after(feedback);
                form.addEventListener('submit', event => {
                    if (event.defaultPrevented) return;
                    form.setAttribute('aria-busy','true'); feedback.textContent='Suche läuft …';
                    // Do not block or postpone the actual request.
                });
                view.addEventListener('pageshow', () => {form.removeAttribute('aria-busy'); feedback.textContent='';});
            }
        }
    }
    // Opt in only harmless momentary controls; not destructive actions or arbitrary links.
    for (const control of root.querySelectorAll('.cms-sidebar-toggle,.atlas-mobile-menu > summary,.atlas-search-disclosure > summary')) {
        control.setAttribute('data-ux-elastic','');
    }
}
if (typeof document !== 'undefined') installUxInteractions(document, window);
if (typeof module !== 'undefined' && module.exports) module.exports={installUxInteractions};
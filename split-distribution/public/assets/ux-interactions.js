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
    // Heimatatlas with an unusually long menu or logo: a single unclipped row
    // or the complete native mobile disclosure. Measure the rendered controls,
    // not a guessed count of links. No content/setting changes are made.
    const header = root.querySelector?.('body.design-heimatatlas > .header');
    const desktop = header?.querySelector('.atlas-desktop-menu');
    const navigation = desktop?.querySelector('.public-nav');
    const mobile = header?.querySelector('.atlas-mobile-menu');
    const brand = header?.querySelector('.brand');
    const actions = header?.querySelector('.public-header-actions');
    if (header && desktop && navigation && mobile && brand && actions) {
        let pending = false;
        const updateNavigation = () => {
            pending = false;
            const wasCompact = header.hasAttribute('data-nav-compact');
            const wasDesktopFocused = desktop.contains(root.activeElement);
            // Temporarily measure in desktop mode. The fixed media/reader
            // fallback still applies; only an automatic collapse is removed.
            header.removeAttribute('data-nav-compact');
            if (view.getComputedStyle(desktop).display === 'none') return;
            const left = brand.getBoundingClientRect().right;
            const right = actions.getBoundingClientRect().left;
            const items = [...navigation.children].map(item => item.getBoundingClientRect());
            const compact = navigation.scrollWidth > navigation.clientWidth + 1
                || items.some(item => item.left < left - 1 || item.right > right + 1)
                || (items.length > 1 && Math.max(...items.map(item => item.top))
                    - Math.min(...items.map(item => item.top)) > 8);
            if (compact) {
                header.setAttribute('data-nav-compact','');
                if (!wasCompact && wasDesktopFocused) mobile.querySelector('summary')?.focus({preventScroll:true});
            } else if (wasCompact && mobile.open) {
                mobile.open = false;
                navigation.querySelector('a')?.focus({preventScroll:true});
            }
        };
        const schedule = () => {
            if (!pending) { pending = true; view.requestAnimationFrame(updateNavigation); }
        };
        view.addEventListener('resize', schedule);
        for (const image of brand.querySelectorAll('img')) image.addEventListener('load', schedule);
        root.fonts?.ready.then(schedule);
        if (typeof view.MutationObserver === 'function') {
            new view.MutationObserver(schedule).observe(root.documentElement,
                {attributes:true,attributeFilter:['data-reader-size']});
        }
        schedule();
    }
    // Opt in only harmless momentary controls; not destructive actions or arbitrary links.
    for (const control of root.querySelectorAll('.cms-sidebar-toggle,.atlas-mobile-menu > summary,.atlas-search-disclosure > summary')) {
        control.setAttribute('data-ux-elastic','');
    }
}
if (typeof document !== 'undefined') installUxInteractions(document, window);
if (typeof module !== 'undefined' && module.exports) module.exports={installUxInteractions};
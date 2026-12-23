(() => {
    'use strict';
    for (const panel of document.querySelectorAll('[data-seo-preview]')) {
        const form = panel.closest('form');
        if (!form) continue;
        const structured = panel.dataset.seoKind === 'structured';
        const prefix = structured ? 'structured_' : '';
        const title = form.elements.namedItem(prefix + 'title');
        const slug = form.elements.namedItem(prefix + 'slug');
        const description = form.elements.namedItem(structured ? 'structured_summary' : 'excerpt');
        const type = form.elements.namedItem(prefix + 'type');
        if (!title || !slug || !description || !type) continue;
        const set = (key, value) => {
            const target = panel.querySelector('[data-seo-' + key + ']');
            if (target) target.textContent = value;
        };
        function hint(value, recommended, missing) {
            const length = Array.from(value.trim()).length;
            if (length === 0) return missing;
            return length + ' Zeichen' + (length > recommended
                ? ' · Kürzung prüfen (Orientierung: ' + recommended + ').' : ' · im Orientierungsbereich.');
        }
        function address() {
            if (slug.value.length > 100 || !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug.value)) {
                return 'Noch keine gültige Adresse.';
            }
            const route = structured ? (type.value === 'topic' ? 'topics.php' : 'structured.php') + '?slug=' : 'index.php?seite=';
            return panel.dataset.seoBase + route + encodeURIComponent(slug.value);
        }
        function refresh() {
            set('title', title.value.trim() || 'Titel fehlt.');
            set('title-hint', hint(title.value, 60, 'Titel ergänzen.'));
            set('description', description.value.trim() || 'Kurzbeschreibung fehlt.');
            set('description-hint', hint(description.value, 160, 'Kurzbeschreibung ergänzen, damit die Beschreibung ausgegeben werden kann.'));
            set('address', address());
        }
        for (const field of [title, slug, description, type]) {
            field.addEventListener('input', refresh);
            field.addEventListener('change', refresh);
        }
        refresh();
    }
})();

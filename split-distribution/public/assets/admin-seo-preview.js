(() => {
    'use strict';
    function hint(value, recommended, missing) {
        const length = Array.from(value.trim()).length;
        if (length === 0) return missing;
        return length + ' Zeichen' + (length > recommended
            ? ' · Kürzung prüfen (Orientierung: ' + recommended + ').' : ' · im Orientierungsbereich.');
    }
    function setText(panel, key, value) {
        const target = panel.querySelector('[data-seo-' + key + ']');
        if (target) target.textContent = value;
    }
    function address(ctx) {
        const { panel, slug, type, structured } = ctx;
        if (slug.value.length > 100 || !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug.value)) {
            return 'Noch keine gültige Adresse.';
        }
        let route = 'index.php?seite=';
        if (structured) {
            const page = type.value === 'topic' ? 'topics.php' : 'structured.php';
            route = page + '?slug=';
        }
        return panel.dataset.seoBase + route + encodeURIComponent(slug.value);
    }
    function refresh(ctx) {
        const { panel, title, description } = ctx;
        setText(panel, 'title', title.value.trim() || 'Titel fehlt.');
        setText(panel, 'title-hint', hint(title.value, 60, 'Titel ergänzen.'));
        setText(panel, 'description', description.value.trim() || 'Kurzbeschreibung fehlt.');
        setText(panel, 'description-hint', hint(description.value, 160, 'Kurzbeschreibung ergänzen, damit die Beschreibung ausgegeben werden kann.'));
        setText(panel, 'address', address(ctx));
    }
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
        const ctx = { panel, structured, title, slug, description, type };
        const update = () => refresh(ctx);
        for (const field of [title, slug, description, type]) {
            field.addEventListener('input', update);
            field.addEventListener('change', update);
        }
        update();
    }
})();

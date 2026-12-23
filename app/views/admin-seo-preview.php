<?php
declare(strict_types=1);
namespace HybridCms\AdminSeo;
?>
<section class="admin-field admin-field--full" id="editor-seo" aria-labelledby="editor-seo-title"
    data-seo-preview data-seo-kind="<?= $structured ? 'structured' : 'classic' ?>" data-seo-base="<?= \h($base ?? '') ?>">
    <h3 id="editor-seo-title">SEO und Suchvorschau</h3>
    <p class="admin-field-help">Titel, Kurztext und Adresse steuern die Suchmetadaten und Open Graph. Keine zusätzliche Datenkopie.
        Suchmaschinen können die Darstellung selbst ändern. Die folgenden Längen sind nur redaktionelle Hinweise.</p>
    <div class="admin-release-preview">
        <h4>Voraussichtliche Arbeitsfassung</h4>
        <p class="admin-field-help">Aktuelle Eingaben, nicht öffentlich. Ohne JavaScript wird der zuletzt geladene Formularstand gezeigt.</p>
        <div><strong data-seo-title><?= \h(trim($title) === '' ? 'Titel fehlt.' : trim($title)) ?></strong>
            <p class="admin-small" data-seo-title-hint><?= \h(lengthHint($title, 60, 'Titel ergänzen.')) ?></p></div>
        <div><span class="admin-muted admin-break" data-seo-address><?= \h($plannedAddress) ?></span></div>
        <div><p data-seo-description><?= \h(trim($description) === '' ? 'Kurzbeschreibung fehlt.' : trim($description)) ?></p>
            <p class="admin-small" data-seo-description-hint><?= \h(lengthHint($description, 160, 'Kurzbeschreibung ergänzen, damit die Beschreibung ausgegeben werden kann.')) ?></p></div>
        <?php if ($base === null): ?>
            <p class="admin-field-help">Keine gültige öffentliche HTTPS-Basisadresse eingerichtet: Canonical, Open Graph und JSON-LD werden nicht ausgegeben. Die Adresse oben ist relativ.</p>
        <?php endif; ?>
    </div>
    <div class="admin-release-preview" data-seo-published>
        <h4>Derzeit veröffentlichte Metadaten</h4>
        <?php if ($published === null): ?>
            <p>Derzeit keine öffentliche Fassung.</p>
        <?php elseif ($publishedMeta === null): ?>
            <p>Eine öffentliche Fassung ist vorhanden, aber Canonical-, Open-Graph- und JSON-LD-Ausgabe sind derzeit nicht verfügbar.</p>
        <?php else: ?>
            <div><strong data-seo-public-title><?= \h($publishedMeta[1]['headline'] ?? $publishedMeta[1]['name'] ?? '') ?></strong></div>
            <div class="admin-muted admin-break" data-seo-public-address><?= \h($publishedMeta[0]) ?></div>
            <p data-seo-public-description><?= \h($publishedMeta[1]['description'] ?? 'Keine Beschreibung ausgegeben.') ?></p>
            <p class="admin-field-help">Schema.org-Typ: <?= \h($publishedMeta[1]['@type']) ?>. Diese Angaben verwenden ausschließlich die veröffentlichte Fassung.</p>
        <?php endif; ?>
    </div>
    <p class="admin-field-help">Speichern erstellt bzw. aktualisiert einen Arbeitsentwurf. Erst die Veröffentlichung ändert öffentliche Metadaten. Eine Website kann projektspezifische öffentliche Metadaten ergänzen.</p>
</section>
<script defer src="assets/admin-seo-preview.js"></script>

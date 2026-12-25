<?php
declare(strict_types=1);

use HybridCms\Content\ContentStatus;
use HybridCms\Content\StructuredType;
use function HybridCms\AdminStructured\compareFields;
use function HybridCms\AdminStructured\editorPath;
use function HybridCms\AdminStructured\relationTargets;
use function HybridCms\AdminStructured\statusLabel;
use function HybridCms\AdminStructured\typeLabel;

/** @var array $structuredView Data prepared for the authenticated admin page. */
$structuredId = $structuredView['id'];
$structuredItems = $structuredView['items'];
$structuredItem = $structuredView['item'];
$structuredHistory = $structuredView['history'];
$structuredPublic = $structuredView['public'];
$structuredConflict = $structuredView['conflict'];
$mediaState = $store->mediaState();
$showPublication = !function_exists('hybridCmsSiteShowStructuredPublicationActions')
    || hybridCmsSiteShowStructuredPublicationActions($store);
$selectableMedia = $mediaState === null ? [] : array_values(array_filter(
    \HybridCms\Media\items($store),
    static fn(array $media): bool => str_starts_with($media['mimeType'], 'image/')
));
?>
<?php
adminPageHeader(
    'Strukturierte Inhalte',
    'Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen mit stabilen ID-Beziehungen.',
    '<a class="admin-button" href="admin.php?bereich=inhalte">Seiten &amp; Beiträge</a>'
        . ($structuredView['ready'] ? ' <a class="admin-button admin-button--primary" href="' . h(editorPath(0)) . '#structured-edit">Neuer Datensatz</a>' : '')
);
?>
<div class="admin-stack">
<section class="admin-card" id="cms03" aria-labelledby="cms03-title">
<header class="admin-card-header"><h2 id="cms03-title">Datensätze finden</h2></header>
<div class="admin-card-body">
<p class="admin-field-help">Bearbeite Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen. Arbeitsentwürfe und Beziehungen werden erst nach ausdrücklicher Veröffentlichung öffentlich.</p>
<?php if (!$structuredView['ready']): ?>
<output class="admin-alert admin-alert--info"><span><?= h(\HybridCms\AdminStructured\MIGRATION_NOTICE) ?> Die bisher veröffentlichten Inhalte bleiben sichtbar.</span></output>
<?php endif; ?>
<details class="admin-details" <?= $structuredId === null || $structuredView['search'] !== '' || $structuredView['listing_type'] !== null || $structuredView['listing_status'] !== null ? 'open' : '' ?>>
<summary>Datensätze (<?= count($structuredView['listing']) ?> von <?= count($structuredItems) ?>)</summary>
<div class="admin-details-body">
<?php if ($structuredItems !== []): ?>
<form method="get" class="admin-form" action="admin.php#cms03">
<input type="hidden" name="bereich" value="struktur">
<?php if ($structuredId !== null): ?><input type="hidden" name="strukturiert" value="<?= $structuredId ?>"><?php endif; ?>
<div class="admin-form-grid">
<label class="admin-field admin-field--full"><span>Titel, Adresse oder Typ suchen</span><input type="search" name="struktur_suche" value="<?= h($structuredView['search']) ?>" maxlength="120"></label>
<label class="admin-field"><span>Datensatztyp</span><select name="struktur_typ"><option value="">Alle Typen</option>
<?php foreach (StructuredType::cases() as $option): ?>
<option value="<?= h($option->value) ?>"<?= $structuredView['listing_type'] === $option ? ' selected' : '' ?>><?= h(typeLabel($option)) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span>Redaktioneller Status</span><select name="struktur_status"><option value="">Alle Status</option>
<?php foreach (['draft'=>'Arbeitsentwurf', 'published'=>'Veröffentlicht', 'withdrawn'=>'Zurückgezogen'] as $value => $label): ?>
<option value="<?= $value ?>"<?= $structuredView['listing_status']?->value === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<div class="admin-form-actions"><button type="submit" class="admin-button">Datensätze filtern</button>
<a class="admin-button" href="<?= h($structuredId === null ? 'admin.php?bereich=struktur' : editorPath($structuredId)) ?>#cms03">Filter zurücksetzen</a></div>
</form>
<?php endif; ?>
<?php if ($structuredItems === []): ?>
<?php adminEmptyState('Noch keine strukturierten Datensätze', 'Lege den ersten Datensatz an, um Beziehungen aufzubauen.'); ?>
<?php elseif ($structuredView['listing'] === []): ?>
<p>Keine Datensätze passen zu den gewählten Filtern.</p>
<?php else: ?>
<ul class="admin-content-list">
<?php foreach ($structuredView['listing'] as $candidate): ?>
<li><a href="<?= h(editorPath($candidate->id)) ?>#cms03"<?= $candidate->id === $structuredId ? ' aria-current="page"' : '' ?>><span class="admin-content-title"><?= h($candidate->title) ?></span></a><span class="admin-small admin-muted">(<?= h(typeLabel($candidate->type)) ?> · <?= h(statusLabel($candidate)) ?>)</span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
</details>
</div>
</section>
<?php if ($structuredId !== null && $structuredId > 0 && $structuredItem === null): ?>
<output class="admin-alert admin-alert--info"><span>Dieser strukturierte Datensatz ist nicht vorhanden.</span></output>
<?php elseif ($structuredId !== null && $structuredView['ready']): ?>
<?php if ($structuredItem !== null): ?>
<section class="admin-card" id="structured-publication" aria-labelledby="structured-publication-title">
<header class="admin-card-header"><h2 id="structured-publication-title">Redaktion und Veröffentlichung</h2></header>
<div class="admin-card-body">
<dl class="admin-status-list">
<div><dt>Redaktioneller Stand</dt><dd>Fassung <?= $structuredItem->version ?> · <?= h(statusLabel($structuredItem)) ?></dd></div>
<div><dt>Öffentlicher Stand</dt><dd>
<?php if ($structuredPublic !== null): ?>
Fassung <?= (int)$structuredPublic['version_number'] ?> ·
<a href="<?= ($structuredPublic['snapshot']['type'] ?? null) === StructuredType::topic->value ? 'topics.php?slug=' : 'structured.php?slug=' ?><?= h(rawurlencode($structuredPublic['snapshot']['slug'])) ?>"><?= h($structuredPublic['snapshot']['title']) ?> öffentlich ansehen</a>
<?php else: ?>
Derzeit ist keine Fassung öffentlich.
<?php endif; ?>
</dd></div>
</dl>
<?php if (!$structuredConflict): ?>
<div class="admin-side-actions admin-mt-1">
<?php if (!$showPublication): ?><p class="admin-field-help">Deine Rolle kann Entwürfe bearbeiten, aber nicht veröffentlichen oder zurückziehen.</p><?php endif; ?>
<?php if ($showPublication): ?>
<?php if ($structuredItem->status !== ContentStatus::published || $structuredPublic === null): ?>
<form method="post" class="admin-form" action="<?= h(editorPath($structuredId)) ?>#cms03">
<?php starter_action('publish-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<p class="admin-field-help">Veröffentlicht wird der gespeicherte Stand. Änderungen im Formular zuerst als Arbeitsentwurf speichern.</p>
<button type="submit" class="admin-button admin-button--primary">Gespeicherten Arbeitsentwurf veröffentlichen</button>
</form>
<?php endif; ?>
<?php if ($structuredPublic !== null): ?>
<form method="post" class="admin-form" action="<?= h(editorPath($structuredId)) ?>#cms03" data-confirm="Die öffentliche Fassung ausblenden und den redaktionellen Stand behalten?">
<?php starter_action('withdraw-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<button type="submit" class="admin-button admin-button--danger">Öffentliche Fassung zurückziehen</button>
</form>
<?php endif; ?>
<?php endif; ?>
</div>
<?php endif; ?>
</div>
</section>
<?php endif; ?>

<section class="admin-card" id="structured-edit" aria-labelledby="structured-edit-title">
<header class="admin-card-header"><h2 id="structured-edit-title"><?= $structuredId > 0 ? 'Arbeitsentwurf bearbeiten' : 'Arbeitsentwurf anlegen' ?></h2></header>
<div class="admin-card-body">
<?php if ($structuredConflict): ?>
<div class="admin-alert admin-alert--error" role="alert"><span>Deine Eingaben können hier geprüft oder kopiert werden. <a href="<?= h(editorPath($structuredId)) ?>#cms03">Aktuellen Arbeitsentwurf öffnen</a>.</span></div>
<?php endif; ?>
<?php $structuredValues = $structuredView['values']; ?>
<nav class="admin-form-actions admin-editor-jump" aria-label="Im strukturierten Editor springen">
<a class="admin-button" href="#structured-basics">Stammdaten</a>
<a class="admin-button" href="#editor-seo">SEO</a>
<a class="admin-button" href="#structured-text">Text</a>
<a class="admin-button" href="#structured-chronology">Chronologie und Quellen</a>
<a class="admin-button" href="#structured-relations">Beziehungen</a>
<?php if ($structuredItem !== null): ?><a class="admin-button" href="#structured-publication">Veröffentlichung</a><?php endif; ?>
<?php if ($structuredHistory !== []): ?><a class="admin-button" href="#struktur-fassungen">Fassungen</a><?php endif; ?>
</nav>
<form method="post" class="admin-form" action="<?= h(editorPath($structuredId)) ?>#cms03" aria-labelledby="structured-edit-title">
<?php starter_action('save-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredView['version'] ?>">
<div class="admin-form-grid" id="structured-basics">
<label class="admin-field admin-field--full"><span>Titel</span><input name="structured_title" value="<?= h($structuredValues['title']) ?>" maxlength="180" required></label>
<label class="admin-field"><span>Adresse</span><input name="structured_slug" value="<?= h($structuredValues['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required <?= $structuredId > 0 ? 'readonly' : '' ?>></label>
<label class="admin-field"><span>Typ</span><select name="structured_type">
<?php foreach (StructuredType::cases() as $option): ?>
<option value="<?= h($option->value) ?>" <?= $structuredValues['type'] === $option->value ? 'selected' : '' ?>><?= h(typeLabel($option)) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field admin-field--full"><span>Kurzbeschreibung</span><textarea name="structured_summary" rows="3" maxlength="1000"><?= h($structuredValues['summary']) ?></textarea></label>
<?php require_once dirname(__DIR__) . '/admin-seo.php';
\HybridCms\AdminSeo\render($structuredValues, $structuredId > 0 ? $store->structuredItem($structuredId, true)?->toArray() : null, true); ?>
<label class="admin-field admin-field--full"><span>Kartenbild (optional)</span><input id="structured-image" name="structured_image" value="<?= h($structuredValues['image'] ?? '') ?>" maxlength="128"><span class="admin-field-help">Bestehende Bildpfade wie <code>assets/images/beispiel.jpg</code> funktionieren weiterhin. Alternativ ein Medium aus der Bibliothek wählen; dort gepflegter Alt-Text und Urheber werden öffentlich verwendet.</span></label>
<?php if ($mediaState !== null): ?>
<label class="admin-field admin-field--full"><span>Bild aus der Medienbibliothek einsetzen</span><select data-media-select="#structured-image"><option value="">Medium wählen</option>
<?php foreach ($selectableMedia as $media): ?>
<option value="media:<?= (int)$media['id'] ?>"><?= h($media['originalName']) ?> · <?= h($media['status']) ?> · #<?= (int)$media['id'] ?></option>
<?php endforeach; ?>
</select></label>
<?php else: ?>
<p class="admin-field-help">Für die Medienauswahl zuerst <code>php bin/migrate-cms09.php</code> ausführen.</p>
<?php endif; ?>
<label class="admin-field admin-field--full"><span>Kartenziel (optional)</span><input name="structured_target" value="<?= h($structuredValues['target'] ?? '') ?>" maxlength="2048"><span class="admin-field-help">Interner Datensatz-Slug oder vollständige http(s)-Adresse. Leer führt zur eigenen Detailseite.</span></label>
<label class="admin-field admin-field--full"><span>Text</span><textarea class="admin-editor-body" id="structured-text" name="structured_body" rows="12" maxlength="65536"><?= h($structuredValues['body']) ?></textarea></label>
<details class="admin-details admin-field admin-field--full" data-reading-structured="reference"><summary>Historische Personen und Quellen</summary>
<div class="admin-details-body"><?php require __DIR__ . '/admin-reading-blocks.php'; ?></div></details>
<details id="structured-chronology" class="admin-details admin-field admin-field--full"<?= array_filter($structuredValues['chronology_form'] ?? []) !== [] ? ' open' : '' ?>>
<summary>Chronologie und Quellen (optional)</summary>
<fieldset class="admin-details-body"><legend class="admin-sr-only">Felder für Chronologie und Quellen</legend>
<p class="admin-field-help">Nur für Datensätze, die in der Chronologie erscheinen sollen. Ein Datum ist keine Aussage darüber, dass ein überliefertes Ereignis bewiesen ist.</p>
<?php $chronology = ($structuredValues['chronology_form'] ?? []) + \HybridCms\Chronology\defaultFields(); ?>
<label class="admin-field"><span>Art des Chronologieeintrags</span><select name="chronology_kind">
<option value="">Kein Chronologieeintrag</option>
<?php foreach (\HybridCms\Chronology\KINDS as $value => $label): ?>
<option value="<?= h($value) ?>"<?= $chronology['kind'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS['verification']) ?></span><select name="chronology_verification">
<?php foreach (\HybridCms\Chronology\VERIFICATION_STATUSES as $value => $label): ?>
<option value="<?= h($value) ?>"<?= $chronology['verification'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select><span class="admin-field-help">„Nicht bestätigt“ heißt nicht widerlegt. Der Status wird nur manuell vergeben; „Redaktionell geprüft am“ setzt ihn nicht automatisch.</span></label>
<label class="admin-field"><span>Inhaltliche Art</span><select name="chronology_subject">
<option value="">Nicht zugeordnet</option>
<?php foreach (\HybridCms\Subject\KINDS as $value => $label): ?>
<?php if ($value === 'unassigned') { continue; } ?>
<option value="<?= h($value) ?>"<?= $chronology['subject'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
<p class="admin-field-help">Ereignisdatum: JJJJ, JJJJ-MM, JJJJ-MM-TT; auch um/ab/nach JJJJ, Frühjahr/Sommer/Herbst JJJJ, 1920er-Jahre, 17. Jahrhundert und Zeiträume wie 1927/28 oder 1618/1648. Bei Jahrhunderten übergreifenden Zeiträumen beide Jahreszahlen ausschreiben. Erfassung: JJJJ, JJJJ-MM oder JJJJ-MM-TT. Prüfdatum: JJJJ-MM-TT. Unbekannte Angaben können leer bleiben.</p>
<?php foreach (['event_date','recorded_date','verified_date','place','source_url','article_slug'] as $name): ?>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS[$name]) ?></span>
<input name="chronology_<?= h($name) ?>" value="<?= h($chronology[$name]) ?>" maxlength="<?= \HybridCms\Chronology\FIELDS[$name] ?>"></label>
<?php endforeach; ?>
<?php foreach (['source','transmission','editorial'] as $name): ?>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS[$name]) ?></span>
<textarea name="chronology_<?= h($name) ?>" rows="3" maxlength="<?= \HybridCms\Chronology\FIELDS[$name] ?>"><?= h($chronology[$name]) ?></textarea></label>
<?php endforeach; ?>
<p class="admin-field-help">Kartenpunkt (nur Art „Ort“): Koordinaten in Dezimalgrad, mit Herkunft, Quellenlink und Datenlizenz. Eine Ortsnamensposition ist keine garantierte Ortsmitte. Der Karten-Prüfstatus bewertet ausschließlich den Punkt, nicht die historische Datierung.</p>
<?php foreach (['map_latitude','map_longitude','map_source_url','map_license','map_verified_date'] as $name): ?>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS[$name]) ?></span>
<input name="chronology_<?= h($name) ?>" value="<?= h($chronology[$name]) ?>" maxlength="<?= \HybridCms\Chronology\FIELDS[$name] ?>"<?= in_array($name, ['map_latitude','map_longitude'], true) ? ' inputmode="decimal"' : '' ?>></label>
<?php endforeach; ?>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS['map_provenance']) ?></span><textarea name="chronology_map_provenance" rows="3" maxlength="<?= \HybridCms\Chronology\FIELDS['map_provenance'] ?>"><?= h($chronology['map_provenance']) ?></textarea></label>
<label class="admin-field"><span><?= h(\HybridCms\Chronology\LABELS['map_verification']) ?></span><select name="chronology_map_verification">
<?php foreach ([''=>'Kein Kartenpunkt','unreviewed'=>'Noch nicht geprüft','verified'=>'Kartenpunkt geprüft'] as $value => $label): ?>
<option value="<?= h($value) ?>"<?= $chronology['map_verification'] === $value ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
<p class="admin-field-help">„Verknüpfte Inhalte“ und „Zitiert Quelle“ unten für Orte, Ereignisse und strukturierte Beiträge nutzen. Optional auch einen klassischen Beitrag über seinen Slug verknüpfen; die Verknüpfung wird erst sichtbar, wenn dieser Beitrag veröffentlicht ist.</p>
</fieldset>
</details>
<details class="admin-details admin-field admin-field--full"<?= array_filter($structuredValues['research_form'] ?? []) !== [] ? ' open' : '' ?>>
<summary>Forschung und Kennzahlen (optional)</summary>
<fieldset class="admin-details-body"><legend class="admin-sr-only">Felder für Forschung und Kennzahlen</legend>
<p class="admin-field-help">Ist-Wert mit Stichtag und Modellprojektion mit Zieldatum getrennt erfassen. Beide Werte verwenden die gleiche Einheit. Ohne Beleg keine Zahl erfinden. Quellen und Kennungen können ohne Kennzahl gepflegt werden. Historische Nachweise trennen belegte Feststellungen, Überlieferung und Interpretation. Fundstelle und tatsächlich erfolgtes Prüfdatum angeben; keine Bildrechte aus Quellen ableiten.</p>
<?php $research = ($structuredValues['research_form'] ?? []) + \HybridCms\Research\defaultFields(); ?>
<?php foreach (\HybridCms\Research\FIELDS as $name => $limit): ?>
<label class="admin-field"><span><?= h(\HybridCms\Research\LABELS[$name]) ?></span>
<?php if (in_array($name, ['method','source','findings','transmission','interpretation'], true)): ?>
<textarea name="research_<?= h($name) ?>" rows="3" maxlength="<?= $limit ?>"><?= h($research[$name]) ?></textarea>
<?php else: ?>
<input name="research_<?= h($name) ?>" value="<?= h($research[$name]) ?>" maxlength="<?= $limit ?>"<?= in_array($name, ['observed','projection'], true) ? ' inputmode="decimal"' : '' ?>>
<?php endif; ?>
</label>
<?php endforeach; ?>
<p class="admin-field-help">Zahl ohne Tausendertrennzeichen. Datum im Format JJJJ-MM-TT. Modellannahmen sind bei Projektionen Pflicht. DOI, ORCID iD und OSF bitte als Kennungen ohne URL; Links zur Quelle und Datei müssen öffentlich und mit HTTPS erreichbar sein.</p>
</fieldset>
</details>

<details class="admin-details admin-field admin-field--full"><summary>Lernkapitel mit Inhaltsverzeichnis und Lernbausteinen</summary>
<div class="admin-details-body">
<p class="admin-field-help">Für den Typ Kapitel einen Lernbaustein einfügen oder das folgende Beispiel in das Textfeld kopieren und ausfüllen. Überschriften beginnen mit # oder ##. Die Dauer ist eine positive Minutenzahl; Quelle und Weiterlink sind HTTPS-Adressen oder interne Kapitel-Links. Weiterlinks können auch auf eine Abschnittsmarke zeigen. Weitere Lernbausteine können angehängt werden. Bestehender Klartext bleibt ohne Formatkennung unverändert.</p>
<div data-learning-builder hidden>
<p class="admin-field-help">Die Felder werden erst nach „Lernbaustein einfügen“ in den Text übernommen. Danach das Kapitel speichern.</p>
<div class="admin-form-grid">
<label class="admin-field"><span>Titel</span><input data-learning-field="Titel" maxlength="2048"></label>
<label class="admin-field"><span>Lernziel</span><input data-learning-field="Lernziel" maxlength="2048"></label>
<label class="admin-field"><span>Dauer in Minuten</span><input data-learning-field="Dauer" inputmode="numeric" maxlength="4"></label>
<label class="admin-field"><span>Mikroaufgabe</span><input data-learning-field="Mikroaufgabe" maxlength="2048"></label>
<label class="admin-field"><span>Quelle</span><input data-learning-field="Quelle" maxlength="2048"></label>
<label class="admin-field"><span>Weiterlink</span><input data-learning-field="Weiterlink" maxlength="2048"></label>
</div>
<button type="button" data-insert-learning>Lernbaustein einfügen</button>
<p role="status" data-learning-feedback></p>
</div>
<pre><?= h(":::cms10\n# Einführung\nKapiteltext\n## Vertiefung\nWeiterer Text\n:::lernbaustein\nTitel: Übung\nLernziel: Das Thema erklären\nDauer: 10\nMikroaufgabe: Ein Beispiel nennen\nQuelle: https://example.org/\nWeiterlink: #abschnitt-2\n:::") ?></pre>
</div>
</details>
</div>
<fieldset id="structured-relations">
<legend>Beziehungen des Arbeitsentwurfs</legend>
<p class="admin-relation-note">Die Verknüpfungen bleiben stabil über Datensatz-IDs. Entwürfe und zurückgezogene Ziele sind nur in der Redaktion sichtbar. Ein Thema kann nicht selbst einem Thema zugeordnet werden.</p>
<div class="admin-relation-list">
<?php foreach (relationTargets() as $relationName => [$relationLabel,$allowedTypes]): ?>
<?php
$chosen = $structuredView['relation_ids'][$relationName] ?? [];
$options = array_filter($structuredItems, static fn($candidate): bool =>
    $candidate->id !== $structuredId &&
    (in_array($candidate->type, $allowedTypes, true) || in_array($candidate->id, $chosen, true)));
?>
<details class="admin-relation" data-admin-relation-filter<?= $chosen !== [] ? ' open' : '' ?>>
<summary><?= h($relationLabel) ?> (<?= count($chosen) ?> ausgewählt)</summary>
<div class="admin-relation-options">
<?php if ($options === []): ?><p class="admin-field-help">Keine passenden Ziele vorhanden.</p><?php endif; ?>
<?php foreach ($options as $option): ?>
<label class="admin-relation-option"><input type="checkbox" name="relations[<?= h($relationName) ?>][]" value="<?= $option->id ?>" <?= in_array($option->id, $chosen, true) ? 'checked' : '' ?>>
<span class="admin-relation-option-copy">
<?= h($option->title) ?> (<?= h(typeLabel($option->type)) ?> · <?= h(statusLabel($option)) ?>)
<?php if ($option->status === ContentStatus::withdrawn): ?>
<strong>Zurückgezogen – bleibt im Editor sichtbar, wird öffentlich ausgefiltert.</strong>
<?php endif; ?>
<?php if (!in_array($option->type, $allowedTypes, true)): ?>
<strong>Der Typ des Ziels wurde geändert. Bitte diese Verbindung prüfen.</strong>
<?php endif; ?>
</span>
</label>
<?php endforeach; ?>
</div>
</details>
<?php endforeach; ?>
</div>
</fieldset>
<div class="admin-form-actions admin-form-actions--sticky"><button type="submit" class="admin-button admin-button--primary"<?= $structuredConflict ? ' disabled' : '' ?>>Als Arbeitsentwurf speichern</button></div>
</form>
</div>
</section>

<?php if ($structuredHistory !== []): ?>
<section class="admin-card" id="struktur-fassungen" aria-labelledby="struktur-fassungen-title">
<header class="admin-card-header"><h2 id="struktur-fassungen-title">Fassungsverlauf</h2></header>
<div class="admin-card-body">
<p class="admin-field-help">Gespeicherte Fassungen sind unveränderlich. Eine Wiederherstellung legt einen neuen Arbeitsentwurf an und ändert nicht, was öffentlich sichtbar ist.</p>
<?php if (count($structuredHistory) > 1): ?>
<form method="get" class="admin-form" action="admin.php#struktur-fassungen">
<input type="hidden" name="strukturiert" value="<?= $structuredId ?>">
<div class="admin-form-grid">
<?php foreach (['a'=>'Fassung A','b'=>'Fassung B'] as $side => $label): ?>
<label class="admin-field"><span><?= h($label) ?></span><select name="struktur_fassung_<?= $side ?>" required>
<option value="">Bitte wählen</option>
<?php foreach ($structuredHistory as $historyItem): ?>
<option value="<?= (int)$historyItem['id'] ?>" <?= (int)($structuredView['compare_' . $side]['id'] ?? 0) === (int)$historyItem['id'] ? 'selected' : '' ?>>
Fassung <?= (int)$historyItem['version_number'] ?> · <?= h($historyItem['created_at']) ?>
</option>
<?php endforeach; ?>
</select></label>
<?php endforeach; ?>
</div>
<div class="admin-form-actions"><button type="submit" class="admin-button">Fassungen vergleichen</button></div>
</form>
<?php endif; ?>
<?php if ($structuredView['compare_a'] !== null && $structuredView['compare_b'] !== null): ?>
<?php $changes = compareFields($structuredView['compare_a']['snapshot'], $structuredView['compare_b']['snapshot']); ?>
<h3>Vergleich der gewählten Fassungen</h3>
<?php if ($changes === []): ?><p>Keine Unterschiede in Inhalt oder Beziehungen.</p><?php endif; ?>
<div class="admin-compare-fields">
<?php foreach ($changes as $field => [$before,$after]): ?>
<details open><summary><?= h($field) ?></summary>
<div class="admin-compare-text"><p><strong>A:</strong> <?= nl2br(h($before)) ?></p>
<p><strong>B:</strong> <?= nl2br(h($after)) ?></p></div></details>
<?php endforeach; ?>
</div>
<?php endif; ?>
<ol class="admin-version-list">
<?php foreach ($structuredHistory as $historyItem): ?>
<li>
<strong>Fassung <?= (int)$historyItem['version_number'] ?></strong>
<div class="admin-version-meta">
· <?= h($historyItem['created_at']) ?> · <?= h($historyItem['updated_by']) ?>
<?php if ($historyItem['published']): ?> · <span class="admin-version-current">Derzeit öffentlich</span><?php endif; ?>
<p><?= h($historyItem['change_summary']) ?></p>
</div>
<?php if (!$structuredConflict): ?>
<form method="post" class="admin-form" data-confirm="Diese gespeicherte Fassung als neuen Arbeitsentwurf übernehmen?">
<?php starter_action('restore-structured-version'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<input type="hidden" name="structured_history_id" value="<?= (int)$historyItem['id'] ?>">
<button type="submit" class="admin-button" aria-label="Fassung <?= (int)$historyItem['version_number'] ?> als Arbeitsentwurf wiederherstellen">Als Arbeitsentwurf wiederherstellen</button>
</form>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ol>
</div>
</section>
<?php endif; ?>
<?php endif; ?>
</div>

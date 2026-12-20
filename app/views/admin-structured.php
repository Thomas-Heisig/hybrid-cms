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
?>
<section class="structured-editor" id="cms03" aria-labelledby="cms03-title">
<h2 id="cms03-title">Strukturierte Inhalte</h2>
<p>Bearbeite Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen. Arbeitsentwürfe und Beziehungen werden erst nach ausdrücklicher Veröffentlichung öffentlich.</p>
<?php if (!$structuredView['ready']): ?>
<p role="status"><?= h(\HybridCms\AdminStructured\MIGRATION_NOTICE) ?> Die bisher veröffentlichten Inhalte bleiben sichtbar.</p>
<?php else: ?>
<p><a href="<?= h(editorPath(0)) ?>#cms03">Neuen strukturierten Datensatz anlegen</a></p>
<?php endif; ?>
<details <?= $structuredId === null || $structuredView['search'] !== '' ? 'open' : '' ?>>
<summary>Datensätze (<?= count($structuredView['listing']) ?> von <?= count($structuredItems) ?>)</summary>
<?php if ($structuredItems !== []): ?>
<form method="get" class="starter-form" action="admin.php#cms03">
<input type="hidden" name="bereich" value="struktur">
<?php if ($structuredId !== null): ?><input type="hidden" name="strukturiert" value="<?= $structuredId ?>"><?php endif; ?>
<label>Titel, Adresse oder Typ suchen<input type="search" name="struktur_suche" value="<?= h($structuredView['search']) ?>" maxlength="120"></label>
<button type="submit">Datensätze filtern</button>
</form>
<?php endif; ?>
<?php if ($structuredItems === []): ?>
<p>Noch keine strukturierten Datensätze angelegt.</p>
<?php elseif ($structuredView['listing'] === []): ?>
<p>Keine Datensätze zur Suche gefunden.</p>
<?php else: ?>
<ul class="starter-list">
<?php foreach ($structuredView['listing'] as $candidate): ?>
<li><a href="<?= h(editorPath($candidate->id)) ?>#cms03"<?= $candidate->id === $structuredId ? ' aria-current="page"' : '' ?>><?= h($candidate->title) ?></a>
(<?= h(typeLabel($candidate->type)) ?> · <?= h(statusLabel($candidate)) ?>)</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</details>
<?php if ($structuredId !== null && $structuredId > 0 && $structuredItem === null): ?>
<p role="status">Dieser strukturierte Datensatz ist nicht vorhanden.</p>
<?php elseif ($structuredId !== null && $structuredView['ready']): ?>
<?php if ($structuredItem !== null): ?>
<section aria-labelledby="structured-publication-title">
<h3 id="structured-publication-title">Redaktion und Veröffentlichung</h3>
<dl>
<dt>Redaktioneller Stand</dt>
<dd>Fassung <?= $structuredItem->version ?> · <?= h(statusLabel($structuredItem)) ?></dd>
<dt>Öffentlicher Stand</dt>
<?php if ($structuredPublic !== null): ?>
<dd>Fassung <?= (int)$structuredPublic['version_number'] ?> ·
<a href="<?= ($structuredPublic['snapshot']['type'] ?? null) === StructuredType::topic->value ? 'topics.php?slug=' : 'structured.php?slug=' ?><?= h(rawurlencode($structuredPublic['snapshot']['slug'])) ?>"><?= h($structuredPublic['snapshot']['title']) ?> öffentlich ansehen</a></dd>
<?php else: ?>
<dd>Derzeit ist keine Fassung öffentlich.</dd>
<?php endif; ?>
</dl>
<?php if (!$structuredConflict): ?>
<?php if ($structuredItem->status !== ContentStatus::published || $structuredPublic === null): ?>
<form method="post" class="starter-form" action="<?= h(editorPath($structuredId)) ?>#cms03">
<?php starter_action('publish-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<p>Veröffentlicht wird der gespeicherte Stand. Änderungen im Formular zuerst als Arbeitsentwurf speichern.</p>
<button type="submit">Gespeicherten Arbeitsentwurf veröffentlichen</button>
</form>
<?php endif; ?>
<?php if ($structuredPublic !== null): ?>
<form method="post" class="starter-form" action="<?= h(editorPath($structuredId)) ?>#cms03" data-confirm="Die öffentliche Fassung ausblenden und den redaktionellen Stand behalten?">
<?php starter_action('withdraw-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<button type="submit">Öffentliche Fassung zurückziehen</button>
</form>
<?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>

<h3 id="structured-edit-title"><?= $structuredId > 0 ? 'Arbeitsentwurf bearbeiten' : 'Arbeitsentwurf anlegen' ?></h3>
<?php if ($structuredConflict): ?>
<p>Deine Eingaben können hier geprüft oder kopiert werden. <a href="<?= h(editorPath($structuredId)) ?>#cms03">Aktuellen Arbeitsentwurf öffnen</a>.</p>
<?php endif; ?>
<?php $structuredValues = $structuredView['values']; ?>
<form method="post" class="starter-form" action="<?= h(editorPath($structuredId)) ?>#cms03" aria-labelledby="structured-edit-title">
<?php starter_action('save-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredView['version'] ?>">
<label>Titel<input name="structured_title" value="<?= h($structuredValues['title']) ?>" maxlength="180" required></label>
<label>Adresse<input name="structured_slug" value="<?= h($structuredValues['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required <?= $structuredId > 0 ? 'readonly' : '' ?>></label>
<label>Kurzbeschreibung<textarea name="structured_summary" maxlength="1000"><?= h($structuredValues['summary']) ?></textarea></label>
<label>Text<textarea name="structured_body" rows="10" maxlength="65536"><?= h($structuredValues['body']) ?></textarea></label>
<label>Typ<select name="structured_type">
<?php foreach (StructuredType::cases() as $option): ?>
<option value="<?= h($option->value) ?>" <?= $structuredValues['type'] === $option->value ? 'selected' : '' ?>><?= h(typeLabel($option)) ?></option>
<?php endforeach; ?>
</select></label>
<fieldset>
<legend>Beziehungen des Arbeitsentwurfs</legend>
<p>Die Verknüpfungen bleiben stabil über Datensatz-IDs. Entwürfe und zurückgezogene Ziele sind nur in der Redaktion sichtbar. Ein Thema kann nicht selbst einem Thema zugeordnet werden.</p>
<?php foreach (relationTargets() as $relationName => [$relationLabel,$allowedTypes]): ?>
<?php
$chosen = $structuredView['relation_ids'][$relationName] ?? [];
$options = array_filter($structuredItems, static fn($candidate): bool =>
    $candidate->id !== $structuredId &&
    (in_array($candidate->type, $allowedTypes, true) || in_array($candidate->id, $chosen, true)));
?>
<details class="relation-picker"<?= $chosen !== [] ? ' open' : '' ?>>
<summary><?= h($relationLabel) ?> (<?= count($chosen) ?> ausgewählt)</summary>
<?php if ($options === []): ?><p>Keine passenden Ziele vorhanden.</p><?php endif; ?>
<?php foreach ($options as $option): ?>
<label class="relation-option"><input type="checkbox" name="relations[<?= h($relationName) ?>][]" value="<?= $option->id ?>" <?= in_array($option->id, $chosen, true) ? 'checked' : '' ?>>
<span class="relation-option-copy">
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
</details>
<?php endforeach; ?>
</fieldset>
<button type="submit"<?= $structuredConflict ? ' disabled' : '' ?>>Als Arbeitsentwurf speichern</button>
</form>

<?php if ($structuredHistory !== []): ?>
<section id="struktur-fassungen" aria-labelledby="struktur-fassungen-title">
<h3 id="struktur-fassungen-title">Fassungsverlauf</h3>
<p>Gespeicherte Fassungen sind unveränderlich. Eine Wiederherstellung legt einen neuen Arbeitsentwurf an und ändert nicht, was öffentlich sichtbar ist.</p>
<?php if (count($structuredHistory) > 1): ?>
<form method="get" class="starter-form" action="admin.php#struktur-fassungen">
<input type="hidden" name="strukturiert" value="<?= $structuredId ?>">
<?php foreach (['a'=>'Fassung A','b'=>'Fassung B'] as $side => $label): ?>
<label><?= h($label) ?><select name="struktur_fassung_<?= $side ?>" required>
<option value="">Bitte wählen</option>
<?php foreach ($structuredHistory as $historyItem): ?>
<option value="<?= (int)$historyItem['id'] ?>" <?= (int)($structuredView['compare_' . $side]['id'] ?? 0) === (int)$historyItem['id'] ? 'selected' : '' ?>>
Fassung <?= (int)$historyItem['version_number'] ?> · <?= h($historyItem['created_at']) ?>
</option>
<?php endforeach; ?>
</select></label>
<?php endforeach; ?>
<button type="submit">Fassungen vergleichen</button>
</form>
<?php endif; ?>
<?php if ($structuredView['compare_a'] !== null && $structuredView['compare_b'] !== null): ?>
<?php $changes = compareFields($structuredView['compare_a']['snapshot'], $structuredView['compare_b']['snapshot']); ?>
<h4>Vergleich der gewählten Fassungen</h4>
<?php if ($changes === []): ?><p>Keine Unterschiede in Inhalt oder Beziehungen.</p><?php endif; ?>
<?php foreach ($changes as $field => [$before,$after]): ?>
<details open><summary><?= h($field) ?></summary>
<div class="version-compare-text"><p><strong>A:</strong> <?= nl2br(h($before)) ?></p>
<p><strong>B:</strong> <?= nl2br(h($after)) ?></p></div></details>
<?php endforeach; ?>
<?php endif; ?>
<ol class="starter-list">
<?php foreach ($structuredHistory as $historyItem): ?>
<li>
<strong>Fassung <?= (int)$historyItem['version_number'] ?></strong>
· <?= h($historyItem['created_at']) ?> · <?= h($historyItem['updated_by']) ?>
<?php if ($historyItem['published']): ?> · <strong>Derzeit öffentlich</strong><?php endif; ?>
<p><?= h($historyItem['change_summary']) ?></p>
<?php if (!$structuredConflict): ?>
<form method="post" class="starter-form" data-confirm="Diese gespeicherte Fassung als neuen Arbeitsentwurf übernehmen?">
<?php starter_action('restore-structured-version'); ?>
<input type="hidden" name="structured_id" value="<?= $structuredId ?>">
<input type="hidden" name="structured_version" value="<?= $structuredItem->version ?>">
<input type="hidden" name="structured_history_id" value="<?= (int)$historyItem['id'] ?>">
<button type="submit" aria-label="Fassung <?= (int)$historyItem['version_number'] ?> als Arbeitsentwurf wiederherstellen">Als Arbeitsentwurf wiederherstellen</button>
</form>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ol>
</section>
<?php endif; ?>
<?php endif; ?>
</section>

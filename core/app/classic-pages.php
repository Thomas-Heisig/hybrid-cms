<?php
declare(strict_types=1);

namespace HybridCms\ClassicPages;

const FIELD = 'classic_parent_pages';

/** Null uses the project default; an empty list explicitly removes all assignments. */
function selection(array $row): ?array
{
    $value = $row[FIELD] ?? null;
    if (!is_array($value) || !array_is_list($value)) { return null; }
    $seen = [];
    foreach ($value as $id) {
        if (!is_int($id) || $id < 1 || isset($seen[$id])) { return null; }
        $seen[$id] = true;
    }
    return $value;
}

function withSelection(array $row, array $snapshot): array
{
    unset($row[FIELD]);
    $pages = selection($snapshot);
    if ($pages !== null) { $row[FIELD] = $pages; }
    return $row;
}

/** @return array<int,string> */
function editorOptions(\StarterStorage $store, int $currentId): array
{
    $options = [];
    foreach ($store->editorContents() as $item) {
        if ($item['type'] !== 'page' || (int)$item['id'] === $currentId) { continue; }
        $options[(int)$item['id']] = $item['title'] . ($item['status'] === 'published' ? '' : ' · Arbeitsentwurf');
    }
    natcasesort($options);
    return $options;
}

function submittedSelection(array $post, array $options, array $previous, string $type): ?array
{
    $mode = $post['classic_pages_mode'] ?? null;
    if ($mode === null && !array_key_exists('classic_pages_mode', $post)) { return selection($previous); }
    if ($mode === 'default') { return null; }
    if ($mode !== 'manual') { throw new \InvalidArgumentException('Ungültige Seitenzuordnung.'); }
    $values = $post['classic_parent_pages'] ?? [];
    if (!is_array($values) || !array_is_list($values)) {
        throw new \InvalidArgumentException('Bitte gültige Seiten auswählen.');
    }
    $ids = [];
    $known = $options + array_fill_keys(selection($previous) ?? [], '');
    foreach ($values as $value) {
        $id = is_string($value) && ctype_digit($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($id === false || !array_key_exists($id, $known) || in_array($id, $ids, true)) {
            throw new \InvalidArgumentException('Bitte gültige Seiten ohne Duplikate auswählen.');
        }
        $ids[] = $id;
    }
    if ($type !== 'post' && $ids !== []) {
        throw new \InvalidArgumentException('Nur Beiträge können Seiten zugeordnet werden.');
    }
    return $ids;
}

function renderEditor(array $item, array $options): void
{
    $selection = selection($item);
    foreach ($selection ?? [] as $id) {
        $options[$id] ??= 'Nicht mehr verfügbare Seite (ID ' . $id . ')';
    }
    echo '<fieldset class="admin-field admin-field--full"><legend>Beitrag auf Seiten anzeigen</legend>';
    echo '<label class="admin-field"><span>Seitenzuordnung</span><select name="classic_pages_mode">';
    echo '<option value="default"' . ($selection === null ? ' selected' : '') . '>Projektvorgabe verwenden</option>';
    echo '<option value="manual"' . ($selection !== null ? ' selected' : '') . '>Seiten manuell auswählen</option></select></label>';
    echo '<label class="admin-field"><span>Zugehörige Seiten (nur für Beiträge)</span>';
    echo '<select name="classic_parent_pages[]" multiple size="8">';
    foreach ($options as $id => $title) {
        echo '<option value="' . (int)$id . '"' . (in_array($id, $selection ?? [], true) ? ' selected' : '') . '>' . \h($title) . '</option>';
    }
    echo '</select></label><p class="admin-field-help">Manuelle Auswahl ohne Seiten entfernt alle Zuordnungen. '
        . 'Änderungen erscheinen erst mit der Veröffentlichung; nicht veröffentlichte Seiten werden öffentlich nicht verlinkt.</p></fieldset>';
}

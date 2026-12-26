<?php
declare(strict_types=1);

namespace HybridCms\ClassicTopics;

require_once __DIR__ . '/classic-pages.php';

use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;

const FIELD = 'classic_topics';
const MAX_SECONDARY = 12;

/** @return array{primary:?string,secondary:list<string>}|null */
function assignment(array $row): ?array
{
    $value = $row[FIELD] ?? null;
    if (!is_array($value) || count($value) !== 2 || !array_key_exists('primary', $value)
        || !is_array($value['secondary'] ?? null) || !array_is_list($value['secondary'])
        || count($value['secondary']) > MAX_SECONDARY) {
        return null;
    }
    $primary = $value['primary'];
    if ($primary !== null && !validKey($primary)) { return null; }
    $seen = $primary === null ? [] : [$primary => true];
    foreach ($value['secondary'] as $key) {
        if (!validKey($key) || isset($seen[$key])) { return null; }
        $seen[$key] = true;
    }
    return ['primary' => $primary, 'secondary' => $value['secondary']];
}

function validKey(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 100
        && preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/D', $value) === 1;
}

/** Preserve the published/working boundary: project only the given revision snapshot. */
function withAssignment(array $row, array $snapshot): array
{
    unset($row[FIELD]);
    $assignment = assignment($snapshot);
    if ($assignment !== null) { $row[FIELD] = $assignment; }
    return \HybridCms\ClassicPages\withSelection($row, $snapshot);
}

/** @return array<string,string> */
function editorOptions(\StarterStorage $store): array
{
    $options = [];
    foreach ($store->structuredItems(false, StructuredType::topic) as $topic) {
        $options[topicKey($topic)] = $topic->title . ' · ' . match ($topic->status->value) {
            'published' => 'veröffentlicht',
            'withdrawn' => 'zurückgezogen',
            default => 'Entwurf',
        };
    }
    natcasesort($options);
    return $options;
}

function topicKey(StructuredItem $topic): string
{
    return 'topic-' . $topic->id;
}

/** Missing form marker preserves the selection for existing callers; default is an explicit reset. */
function submittedAssignment(array $post, array $options, array $previous = []): ?array
{
    $mode = $post['classic_topics_mode'] ?? null;
    if ($mode === null && !array_key_exists('classic_topics_mode', $post)) { return assignment($previous); }
    if ($mode === 'default') { return null; }
    if ($mode !== 'manual') { throw new \InvalidArgumentException('Ungültige Themenzuordnung.'); }
    $primary = $post['classic_primary_topic'] ?? '';
    $secondary = $post['classic_secondary_topics'] ?? [];
    if (!is_string($primary) || !is_array($secondary) || !array_is_list($secondary) || count($secondary) > MAX_SECONDARY + 1) {
        throw new \InvalidArgumentException('Ungültige Themenauswahl.');
    }
    $active = assignment($previous);
    // Keep retired/unavailable keys editable and removable, but never accept a new unknown key.
    $known = $options + array_fill_keys(keys($active), '');
    $selection = assignment([FIELD => [
        'primary' => $primary === '' ? null : $primary,
        'secondary' => array_values(array_filter($secondary, static fn(mixed $key): bool => $key !== $primary)),
    ]]);
    if ($selection === null || array_diff(keys($selection), array_keys($known)) !== []) {
        throw new \InvalidArgumentException('Bitte gültige Themen auswählen. Es sind höchstens zwölf weitere Themen möglich.');
    }
    return $selection;
}

function keys(?array $selection): array
{
    return $selection === null ? [] : [...($selection['primary'] === null ? [] : [$selection['primary']]), ...$selection['secondary']];
}

/** Accessible controls; a manual empty selection intentionally disables project defaults. */
function renderEditor(array $item, array $options): void
{
    $selection = assignment($item);
    $options += array_fill_keys(keys($selection), 'Nicht mehr verfügbares Thema');
    echo '<fieldset class="admin-field admin-field--full"><legend>Themenzuordnung</legend>';
    echo '<label class="admin-field"><span>Zuordnung</span><select name="classic_topics_mode" aria-describedby="classic-topics-help">';
    echo '<option value="default"' . ($selection === null ? ' selected' : '') . '>Projektvorgabe verwenden</option>';
    echo '<option value="manual"' . ($selection !== null ? ' selected' : '') . '>Themen manuell festlegen</option></select></label>';
    echo '<label class="admin-field"><span>Hauptthema</span><select name="classic_primary_topic"><option value="">Kein Hauptthema</option>';
    foreach ($options as $key => $label) {
        echo '<option value="' . \h((string)$key) . '"' . (($selection['primary'] ?? null) === $key ? ' selected' : '') . '>' . \h($label) . '</option>';
    }
    echo '</select></label>';
    echo '<p class="admin-field-help" id="classic-topics-help">Änderungen werden erst mit der Veröffentlichung sichtbar. Für eine Seite ohne Themen die manuelle Zuordnung leer lassen. Ein Hauptthema wird nicht zusätzlich als Nebenthema gespeichert.</p>';
    echo '<details' . ($selection !== null && $selection['secondary'] !== [] ? ' open' : '') . '><summary>Weitere Themen (bis zu zwölf)</summary>';
    if ($options === []) { echo '<p>Keine Themen verfügbar. Themen können unter „Strukturierte Inhalte“ angelegt werden.</p>'; }
    foreach ($options as $key => $label) {
        echo '<label class="admin-checkbox"><input type="checkbox" name="classic_secondary_topics[]" value="' . \h((string)$key) . '"'
            . (in_array($key, $selection['secondary'] ?? [], true) ? ' checked' : '') . '> ' . \h($label) . '</label>';
    }
    echo '</details></fieldset>';
}

function renderPublishedTopics(\StarterStorage $store, array $page): void
{
    $selection = assignment($page);
    $topics = keys($selection);
    if ($topics === []) { return; }
    $published = [];
    foreach ($store->structuredItems(true, StructuredType::topic) as $topic) {
        $published[topicKey($topic)] = $topic;
    }
    $links = [];
    foreach ($topics as $key) {
        $topic = $published[$key] ?? null;
        if ($topic === null) { continue; }
        $links[] = '<li><a href="topics.php?slug=' . rawurlencode($topic->slug) . '">' . \h($topic->title) . '</a>'
            . ($key === $selection['primary'] ? ' <span>· Hauptthema</span>' : '') . '</li>';
    }
    if ($links !== []) {
        echo '<nav aria-label="Themen dieser Seite"><ul>' . implode('', $links) . '</ul></nav>';
    }
}

/** Yield classic members in ID order, from published snapshots only. */
function publicMembers(\StarterStorage $store, string $key): \Generator
{
    $after = 0;
    do {
        $batch = $store->publicContentWindow($after, 51, null);
        foreach ($batch as $page) {
            $after = (int)$page['id'];
            $selection = assignment($page);
            if (in_array($key, keys($selection), true)) {
                yield $page + ['is_primary_topic' => $selection['primary'] === $key];
            }
        }
    } while (count($batch) === 51);
}

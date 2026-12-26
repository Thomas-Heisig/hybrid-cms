<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once $root . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-legacy-merge.php';

$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
for ($version = 1; $version <= 5; $version++) {
    $sql = file_get_contents($root . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'database'
        . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v' . $version . '.sql');
    if ($sql === false) {
        throw new RuntimeException('Schema fehlt.');
    }
    $db->exec($sql);
}
$db->exec('PRAGMA foreign_keys = ON');
$db->exec("INSERT INTO content_items (site_id, content_id, created_at) VALUES "
    . "('test', 'one', '2020'), ('test', 'two', '2020')");
$db->exec("INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, "
    . "title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_at) "
    . "VALUES ('test', 'v1', 'one', 1, 'page', 'default', 'Titel', 'titel', 'Basis', 'de', 'plain', "
    . "'\"Text\"', '{}', 'draft', 1, '2020'), "
    . "('test', 'v2', 'two', 1, 'page', 'default', 'Anderer', 'anderer', 'Gleich', 'de', 'plain', "
    . "'\"Text\"', '{}', 'draft', 1, '2020')");
$db->exec("INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status) "
    . "VALUES ('test', 'v1', 'extra', '\"Wert\"', 'complete')");
$db->exec("INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, rights_status, created_at) "
    . "VALUES ('test', 'media', 'media', 'image', 'image/jpeg', 'unknown', '2020')");
$db->exec("INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, block_id, "
    . "usage_role, sort_order, created_at) VALUES ('test', 'usage', 'media', 'one', 'v1', 'block', 'cover', 7, '2020')");
$insertDraft = $db->prepare(
    'INSERT INTO content_working_drafts (site_id, draft_id, legacy_namespace, legacy_source_id, content_id, '
    . 'base_version_id, snapshot_json, updated_at, resolution_status) '
    . "VALUES ('test', :draft, 'classic', :source, :content, :base, :snapshot, '2020', 'pending-review')"
);
foreach ([
    ['d1', 'one', 'v1', 'Titel', 'titel', 'Alt'],
    ['d2', 'two', 'v2', 'Anderer', 'anderer', 'Gleich'],
] as [$draftId, $contentId, $baseId, $title, $slug, $summary]) {
    $insertDraft->execute([
        'draft' => $draftId, 'source' => $draftId, 'content' => $contentId, 'base' => $baseId,
        'snapshot' => json_encode([
            'title' => $title, 'slug' => $slug, 'excerpt' => $summary, 'body' => 'Text',
            'body_format' => 'plain', 'type' => 'page', 'extra' => ['preserve' => true],
        ], JSON_THROW_ON_ERROR),
    ]);
}

function assertMerge(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assertMerge(splitMergeLegacyDrafts($db, 'test', false) === ['merged' => 2, 'manual_review' => 1],
    'Simulation meldet falsche Ergebnisse.');
assertMerge((int) $db->query('SELECT COUNT(*) FROM content_versions')->fetchColumn() === 2,
    'Simulation änderte Daten.');
$db->exec("UPDATE content_working_drafts SET conflict_marker = 'conflict' WHERE draft_id = 'd2'");
try {
    splitMergeLegacyDrafts($db, 'test', true);
    throw new RuntimeException('Konflikt wurde nicht erkannt.');
} catch (RuntimeException $error) {
    assertMerge(str_contains($error->getMessage(), 'nicht unterstützte Basis'), 'Unerwarteter Fehler beim Konflikttest.');
}
assertMerge((int) $db->query('SELECT COUNT(*) FROM content_versions')->fetchColumn() === 2,
    'Ein Fehler hinterließ teilweise migrierte Fassungen.');
$db->exec("UPDATE content_working_drafts SET conflict_marker = NULL WHERE draft_id = 'd2'");
assertMerge(splitMergeLegacyDrafts($db, 'test', true) === ['merged' => 2, 'manual_review' => 1],
    'Zusammenführung meldet falsche Ergebnisse.');
$versions = $db->query("SELECT version_no, version_id, summary, lifecycle, metadata_json FROM content_versions "
    . "WHERE content_id = 'one' ORDER BY version_no")->fetchAll();
assertMerge(count($versions) === 3 && $versions[0]['summary'] === 'Basis'
    && $versions[1]['summary'] === 'Alt' && $versions[1]['lifecycle'] === 'archived'
    && $versions[2]['summary'] === 'Basis' && $versions[2]['lifecycle'] === 'draft',
    'Originalstände oder zusammengeführte Fassung fehlen.');
assertMerge(json_decode($versions[1]['metadata_json'], true, 64, JSON_THROW_ON_ERROR)['legacy_merge_source']['draft_id'] === 'd1',
    'Herkunft des Altentwurfs fehlt.');
assertMerge($db->query("SELECT resolution_status FROM content_working_drafts WHERE draft_id = 'd1'")->fetchColumn() === 'merge-review'
    && $db->query("SELECT resolution_status FROM content_working_drafts WHERE draft_id = 'd2'")->fetchColumn() === 'recovered',
    'Manueller Abgleich wurde falsch markiert.');
assertMerge((int) $db->query("SELECT COUNT(*) FROM content_field_values WHERE field_key = 'extra'")->fetchColumn() === 3,
    'Strukturierte Felder gingen verloren.');
$usages = $db->query("SELECT block_id, usage_role, sort_order, created_at FROM content_media_usages "
    . "WHERE content_id = 'one'")->fetchAll();
assertMerge(count($usages) === 3 && count(array_unique(array_map('json_encode', $usages))) === 1,
    'Medienzuordnungen wurden nicht vollständig kopiert.');
assertMerge(splitMergeLegacyDrafts($db, 'test', true) === ['merged' => 0, 'manual_review' => 0],
    'Ein zweiter Lauf erzeugte erneut Fassungen.');
fwrite(STDOUT, "Legacy-Zusammenführungstests bestanden.\n");

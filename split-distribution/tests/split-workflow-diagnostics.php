<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-editorial-workflow.php';

function workflowDiagnosticExpect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
function workflowDiagnosticFixture(string $state, int $version, array $missing = []): string
{
    if (!mkdir($state, 0700, true)) {
        throw new RuntimeException('Workflow-Testordner konnte nicht angelegt werden.');
    }
    $content = new PDO('sqlite:' . $state . '/content.sqlite');
    $content->exec('CREATE TABLE content_items (site_id TEXT, content_id TEXT, deleted_at TEXT)');
    $content->exec('CREATE TABLE content_versions (site_id TEXT, content_id TEXT, version_id TEXT, version_no INTEGER, title TEXT, lifecycle TEXT, created_by TEXT)');
    $content = null;
    $path = $state . '/editorial-workflow.sqlite';
    $db = new PDO('sqlite:' . $path);
    foreach (splitWorkflowRequiredSchema(max(1, min(4, $version))) as $table => $columns) {
        if (in_array($table, $missing, true)) {
            continue;
        }
        $columns = array_values(array_filter($columns, static fn(string $column): bool =>
            !in_array($table . '.' . $column, $missing, true)));
        $db->exec('CREATE TABLE ' . $table . ' (' . implode(' TEXT, ', $columns) . ' TEXT)');
    }
    $db->exec('PRAGMA user_version = ' . $version);
    $db = null;
    return $path;
}
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-workflow-diagnostic-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Workflow-Testordner konnte nicht angelegt werden.');
}
$states = [];
try {
    $error = new SplitRuntimeException('Interne Information darf nicht ausgegeben werden.');
    $state = $root . '/missing';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 4);
    unlink($file);
    $missing = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($missing['code'] === 'database-missing' && !file_exists($file),
        'Diagnose einer fehlenden Datenbank darf keine Datei anlegen.');
    $state = $root . '/future';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 7);
    $before = hash_file('sha256', $file);
    $future = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($future['code'] === 'schema-version' && $future['version'] === 7
        && $before === hash_file('sha256', $file), 'Neuere Workflow-Version wurde verändert oder falsch klassifiziert.');
    $state = $root . '/incomplete';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 4, ['dashboard_role_preferences', 'review_requests.assigned_to']);
    $before = hash_file('sha256', $file);
    $incomplete = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($incomplete['code'] === 'schema-incomplete'
        && str_contains($incomplete['message'], 'dashboard_role_preferences')
        && str_contains($incomplete['message'], 'review_requests.assigned_to') && $before === hash_file('sha256', $file),
        'Fehlende Tabellen/Spalten müssen ohne Änderung benannt werden.');
    $state = $root . '/old';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 3);
    $before = hash_file('sha256', $file);
    $old = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($old['code'] === 'migration-pending' && $old['version'] === 3
        && $before === hash_file('sha256', $file), 'Diagnose einer älteren Version darf selbst nicht migrieren.');
    $state = $root . '/unversioned';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 0);
    $unversioned = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($unversioned['code'] === 'schema-unversioned', 'Unbekannter, belegter Datenbestand nicht erkannt.');
    $state = $root . '/valid';
    $states[] = $state;
    $file = workflowDiagnosticFixture($state, 4);
    $before = hash_file('sha256', $file);
    $permission = new PDOException('Inaccessible ' . $file);
    $permission->errorInfo = ['HY000', 8, $file];
    $locked = new PDOException('Locked ' . $file);
    $locked->errorInfo = ['HY000', 5, $file];
    $writeDenied = splitWorkflowDiagnosticAt($state, $permission);
    $busy = splitWorkflowDiagnosticAt($state, $locked);
    $prefs = splitWorkflowDiagnosticAt($state, new JsonException('Private preference value'));
    $unknown = splitWorkflowDiagnosticAt($state, $error);
    workflowDiagnosticExpect($writeDenied['code'] === 'storage-access' && $busy['code'] === 'database-locked'
        && $prefs['code'] === 'preferences-invalid' && $unknown['code'] === 'load-failed'
        && $before === hash_file('sha256', $file), 'Fehlerklassen oder Schreibschutz der Diagnose fehlerhaft.');
    foreach ([$missing, $future, $incomplete, $old, $unversioned, $writeDenied, $busy, $prefs, $unknown] as $diagnostic) {
        $json = json_encode($diagnostic, JSON_THROW_ON_ERROR);
        workflowDiagnosticExpect(!str_contains($json, $root) && !str_contains($json, 'Private preference value')
            && !str_contains($json, 'Interne Information'), 'Diagnose enthält private Daten oder absolute Pfade.');
    }
    echo "Workflow-Diagnose: OK\n";
} finally {
    foreach ($states as $state) {
        foreach (['editorial-workflow.sqlite', 'content.sqlite'] as $name) {
            if (is_file($state . '/' . $name)) {
                unlink($state . '/' . $name);
            }
        }
        if (is_dir($state)) {
            rmdir($state);
        }
    }
    rmdir($root);
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/backup.php';

/** This editor feature is intentionally disabled unless the operator opts in. */
function starterDemoDataEnabled(): bool
{
    return getenv('CMS_ENABLE_DEMO_DATA') === '1';
}

function starterDemoDataIsAvailable(StarterStorage $store): bool
{
    if (!starterDemoDataEnabled()) {
        return false;
    }
    $status = $store->backupStatus();
    $counts = $status['counts'] ?? [];
    foreach (['content', 'structured_content', 'relations', 'versions', 'redirects', 'media'] as $key) {
        if (($counts[$key] ?? null) !== 0) {
            return false;
        }
    }
    $snapshot = $store->exportSnapshot();
    $media = $snapshot['media_state'] ?? [];
    $plugins = $snapshot['plugin_state'][0]['state'] ?? [];
    $calculator = $snapshot['calculator_state'][0]['state'] ?? [];
    return ($snapshot['working_drafts'] ?? []) === [] && ($snapshot['structured_versions'] ?? []) === [] &&
        ($media['items'] ?? []) === [] && ($media['versions'] ?? []) === [] &&
        ($plugins['plugins'] ?? []) === [] && ($calculator['definitions'] ?? []) === [] &&
        ($calculator['revision'] ?? 0) === 0;
}

function starterLoadDemoData(StarterStorage $store): array
{
    if (!starterDemoDataIsAvailable($store)) {
        throw new InvalidArgumentException('Demo-Daten sind nicht freigegeben oder diese Installation ist nicht leer.');
    }
    $records = [
        [
            'title' => 'DEMO · Willkommen in Beispielort',
            'slug' => 'demo-willkommen',
            'excerpt' => 'Ein fiktiver Starttext für eine neue Website.',
            'body' => "Dies ist ein ausdrücklich angelegter Demo-Inhalt. Alle Angaben auf dieser Beispielseite sind fiktiv.\n\nNutze die Redaktion, um Titel, Text und Veröffentlichung an die eigene Website anzupassen.",
            'type' => 'page',
        ],
        [
            'title' => 'DEMO · Gemeinschaftsgarten',
            'slug' => 'demo-gemeinschaftsgarten',
            'excerpt' => 'Ein erfundenes Projekt als Beispiel für die Projektansicht.',
            'body' => "Der Gemeinschaftsgarten in Beispielort ist ein fiktives Projekt.\n\nHier können Ziele, Beteiligungsmöglichkeiten und Projektfortschritte beschrieben werden. Es werden keine echten Orte oder Personen dargestellt.",
            'type' => 'project',
        ],
        [
            'title' => 'DEMO · Ein Spaziergang durch Beispielort',
            'slug' => 'demo-spaziergang',
            'excerpt' => 'Ein kurzer, erfundener Beitrag für die Beispielsite.',
            'body' => "Dieser fiktive Beitrag zeigt, wie ein redaktioneller Text aussehen kann.\n\nEr enthält keine echten Ortsangaben oder historischen Behauptungen und kann als Vorlage ersetzt oder zurückgezogen werden.",
            'type' => 'post',
        ],
    ];
    $timestamp = gmdate('c');
    $content = $versions = [];
    foreach ($records as $index => $record) {
        $id = $index + 1;
        $row = $record + [
            'id' => $id,
            'version' => 1,
            'status' => 'published',
            'published_at' => $timestamp,
            'body_format' => 'plain',
            'published_version_id' => $id,
        ];
        $content[] = $row;
        $versions[] = [
            'id' => $id,
            'content_id' => $id,
            'version_number' => 1,
            'created_at' => $timestamp,
            'change_summary' => 'Demo-Daten angelegt',
            'snapshot' => \HybridCms\Versions\normalizeSnapshot($row),
            'updated_by' => 'admin',
            'published' => true,
        ];
    }

    $backup = [
        'schema_version' => 2,
        'exported_at' => $timestamp,
        'source_storage' => $store->backupStorageName(),
        'scope' => [
            'contents' => true,
            'drafts' => true,
            'versions' => true,
            'relations' => true,
            'redirects' => true,
            'settings' => false,
        ],
        'settings' => ['site_name' => null],
        'data' => [
            'content' => $content,
            'structured_content' => [],
            'structured_relations' => [],
            'versions' => $versions,
            'working_drafts' => [],
            'redirects' => [],
            'structured_versions' => [],
        ],
    ];

    return \HybridCms\Backup\importBackup($store, $backup, ['target_must_be_empty' => true, 'demo_must_be_empty' => true]);
}

/** Demo-only presentation and action classification; absent in real-site program packages. */
function starterDemoWorkspaceAction(mixed $action): bool
{
    return $action === 'load-demo-data';
}

function starterRenderDemoWorkspaceCard(StarterStorage $store): void
{
    ?>
<?php if (starterDemoDataIsAvailable($store)): ?>
<section class="admin-card admin-mt-1">
<header class="admin-card-header"><h2>Optionale Demo-Daten</h2></header>
<div class="admin-card-body">
<p class="admin-note">Für diese leere Testinstallation können drei eindeutig markierte fiktive Beiträge veröffentlicht werden. Nicht für eine echte Website verwenden.</p>
<form method="post" class="admin-form" action="admin.php">
    <?php starter_action('load-demo-data'); ?>
    <label class="admin-checkbox"><input type="checkbox" name="enable_demo_data" value="1" required> Ich möchte die fiktiven Demo-Inhalte jetzt anlegen und veröffentlichen.</label>
    <button class="admin-button admin-button--primary" type="submit">Demo-Daten anlegen</button>
</form>
</div>
</section>
<?php endif; ?>
<?php
}

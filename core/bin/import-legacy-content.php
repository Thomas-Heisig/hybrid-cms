<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$instanceRoot = $argv[1] ?? null;
$backupPath = $argv[2] ?? null;
$mode = $argv[3] ?? null;
if (!is_string($instanceRoot) || $instanceRoot === '' || !is_string($backupPath) || $backupPath === ''
    || !in_array($mode, ['--dry-run', '--apply'], true) || count($argv) !== 4) {
    fwrite(STDERR, "Aufruf: php core/bin/import-legacy-content.php <Instanz-Root> <backup.json> --dry-run|--apply\n");
    exit(2);
}

$root = realpath($instanceRoot);
$backup = realpath($backupPath);
if ($root === false || !is_dir($root) || $backup === false || !is_file($backup) || is_link($backupPath)
    || !str_starts_with(strtolower($backup), strtolower(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))
    || !is_readable($backup)) {
    fwrite(STDERR, "Das Instanz-Root oder die Legacy-Sicherungsdatei ist ungültig.\n");
    exit(2);
}

$previousRoot = getenv('CMS_INSTANCE_ROOT');
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-media-catalog.php';

try {
    $site = splitSiteInstance();
    $backupBytes = file_get_contents($backup);
    if ($backupBytes === false || strlen($backupBytes) > 67108864) {
        throw new RuntimeException('Die Legacy-Sicherung ist nicht lesbar oder überschreitet 64 MiB.');
    }
    $sourceHash = hash('sha256', $backupBytes);
    $backupData = json_decode($backupBytes, true, 512, JSON_THROW_ON_ERROR);
    $records = prepareLegacyContentImport($backupData, $site);
    $database = splitContentDatabase();
    ensureLegacyContentImportEmpty($database, $site['site_id']);
    $counts = [
        'classic_content' => count($records['content']) - count($records['structured_content']),
        'structured_content' => count($records['structured_content']),
        'classic_versions' => count($records['versions']),
        'structured_versions' => count($records['structured_versions']),
        'structured_relations' => count($records['relations']),
        'working_drafts' => count($records['working_drafts']),
        'redirects' => count($records['redirects']),
        'unresolved_media_references' => count($records['media_references']),
        'source_records' => count($records['source_records']),
    ];

    if ($mode === '--apply') {
        if (!hash_equals($sourceHash, hash_file('sha256', $backup) ?: '')) {
            throw new RuntimeException('Die Legacy-Sicherung wurde während der Prüfung geändert.');
        }
        $stateDirectory = splitMediaPath($root, 'private/state');
        $lockPath = $stateDirectory . DIRECTORY_SEPARATOR . '.legacy-content-import.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Die Import-Sperrdatei darf kein symbolischer Link sein.');
        }
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Der Legacy-Inhaltsimport konnte nicht gesperrt werden.');
        }
        try {
            $database->beginTransaction();
            try {
                ensureLegacyContentImportEmpty($database, $site['site_id']);
                insertLegacyContentImport($database, $site['site_id'], $sourceHash, $backupData, $records);
                if ($database->query('PRAGMA foreign_key_check')->fetch() !== false) {
                    throw new RuntimeException('Der Import würde ungültige Fremdschlüssel erzeugen.');
                }
                $database->commit();
            } catch (Throwable $error) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                throw $error;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    fwrite(STDOUT, json_encode([
        'mode' => $mode === '--apply' ? 'applied' : 'dry-run',
        'site_id' => $site['site_id'],
        'source_sha256' => $sourceHash,
    ] + $counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Legacy-Inhaltsimport abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}

function prepareLegacyContentImport(array $backup, array $site): array
{
    if (($backup['schema_version'] ?? null) !== 3 || !is_string($backup['exported_at'] ?? null)
        || !is_array($backup['scope'] ?? null) || !is_array($backup['data'] ?? null)
        || !is_array($backup['counts'] ?? null)) {
        throw new RuntimeException('Die Legacy-Sicherung hat kein unterstütztes Datenformat.');
    }
    foreach (['contents', 'drafts', 'versions', 'relations', 'redirects', 'settings'] as $scope) {
        if (($backup['scope'][$scope] ?? null) !== true) {
            throw new RuntimeException('Die Legacy-Sicherung enthält nicht den vollständigen Umfang: ' . $scope);
        }
    }
    $data = $backup['data'];
    $requiredLists = [
        'content', 'structured_content', 'versions', 'structured_versions',
        'structured_relations', 'working_drafts', 'redirects',
    ];
    foreach ($requiredLists as $name) {
        if (!is_array($data[$name] ?? null) || !array_is_list($data[$name])) {
            throw new RuntimeException('Eine erforderliche Legacy-Datensatzliste fehlt: ' . $name);
        }
    }
    foreach ([
        'content' => 'content',
        'structured_content' => 'structured_content',
        'versions' => 'versions',
        'structured_versions' => 'structured_versions',
        'structured_relations' => 'relations',
        'working_drafts' => 'working_drafts',
        'redirects' => 'redirects',
    ] as $list => $countKey) {
        if (!is_int($backup['counts'][$countKey] ?? null)
            || $backup['counts'][$countKey] !== count($data[$list])) {
            throw new RuntimeException('Die Legacy-Zählung stimmt nicht mit ' . $list . ' überein.');
        }
    }

    $content = [];
    $contentIds = ['classic' => [], 'structured' => []];
    foreach (['content' => 'classic', 'structured_content' => 'structured'] as $list => $namespace) {
        foreach ($data[$list] as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('Ein Legacy-Inhalt ist ungültig.');
            }
            $legacyId = legacyImportId($row['id'] ?? null);
            if (isset($contentIds[$namespace][$legacyId])) {
                throw new RuntimeException('Eine Legacy-Inhalts-ID ist innerhalb ihres Quellraums doppelt.');
            }
            $contentIds[$namespace][$legacyId] = legacyImportDeterministicId($namespace, 'content', $legacyId);
            $content[] = [
                'namespace' => $namespace,
                'legacy_id' => $legacyId,
                'content_id' => $contentIds[$namespace][$legacyId],
                'legacy' => $row,
            ];
        }
    }

    $versionMaps = ['classic' => [], 'structured' => []];
    $versionGroups = ['classic' => [], 'structured' => []];
    $versions = ['classic' => [], 'structured' => []];
    foreach (['versions' => 'classic', 'structured_versions' => 'structured'] as $list => $namespace) {
        foreach ($data[$list] as $row) {
            if (!is_array($row) || !is_array($row['snapshot'] ?? null)) {
                throw new RuntimeException('Ein Legacy-Fassungssnapshot ist ungültig.');
            }
            $legacyVersionId = legacyImportId($row['id'] ?? null);
            $legacyContentId = legacyImportId($row['content_id'] ?? null);
            $versionNo = $row['version_number'] ?? null;
            if (!isset($contentIds[$namespace][$legacyContentId]) || !is_int($versionNo) || $versionNo < 1
                || isset($versionMaps[$namespace][$legacyVersionId])) {
                throw new RuntimeException('Eine Legacy-Fassung hat eine doppelte ID oder keinen gültigen Inhalt.');
            }
            $versionId = legacyImportDeterministicId($namespace, 'version', $legacyVersionId);
            $pair = $legacyContentId . ':' . $versionNo;
            if (isset($versionGroups[$namespace][$pair])) {
                throw new RuntimeException('Eine Legacy-Fassung hat eine doppelte Versionsnummer im Quellraum.');
            }
            $versionMaps[$namespace][$legacyVersionId] = [
                'version_id' => $versionId,
                'content_id' => $contentIds[$namespace][$legacyContentId],
                'legacy_content_id' => $legacyContentId,
                'version_no' => $versionNo,
            ];
            $versionGroups[$namespace][$pair] = $versionNo;
            $versions[$namespace][] = [
                'namespace' => $namespace,
                'legacy_id' => $legacyVersionId,
                'version_id' => $versionId,
                'legacy_content_id' => $legacyContentId,
                'content_id' => $contentIds[$namespace][$legacyContentId],
                'version_no' => $versionNo,
                'legacy' => $row,
            ];
        }
    }

    $latestByContent = [];
    $latestSnapshots = [];
    foreach ($versions as $namespace => $rows) {
        foreach ($rows as $row) {
            $key = $namespace . ':' . $row['legacy_content_id'];
            if ($row['version_no'] > ($latestByContent[$key] ?? 0)) {
                $latestByContent[$key] = $row['version_no'];
                $latestSnapshots[$key] = $row['legacy']['snapshot'];
            }
        }
    }
    foreach ($content as $row) {
        $namespace = $row['namespace'];
        $key = $namespace . ':' . $row['legacy_id'];
        if (!isset($latestByContent[$key])) {
            throw new RuntimeException('Ein Legacy-Inhalt hat keine importierbare Fassung.');
        }
        $snapshot = $latestSnapshots[$key];
        foreach ([
            'title' => 'title',
            'slug' => 'slug',
            'body' => 'body',
            'type' => 'type',
            'status' => 'status',
            'version' => 'version',
            'body_format' => 'body_format',
            'summary' => $namespace === 'classic' ? 'excerpt' : 'summary',
            'image' => 'image',
            'target' => 'target',
        ] as $contentField => $snapshotField) {
            if (array_key_exists($contentField, $row['legacy']) && array_key_exists($snapshotField, $snapshot)
                && $row['legacy'][$contentField] !== $snapshot[$snapshotField]) {
                throw new RuntimeException('Der aktuelle Inhalt weicht von seiner neuesten Legacy-Fassung ab: '
                    . $namespace . '/' . $row['legacy_id'] . '/' . $contentField);
            }
        }
        $currentPublishedVersion = $row['legacy']['published_version_id'] ?? null;
        if ($currentPublishedVersion !== null && $currentPublishedVersion !== 0 && $currentPublishedVersion !== '') {
            $publishedId = legacyImportId($currentPublishedVersion);
            $mapped = $versionMaps[$namespace][$publishedId] ?? null;
            if (!is_array($mapped) || $mapped['legacy_content_id'] !== $row['legacy_id']) {
                throw new RuntimeException('Eine aktuelle Veröffentlichungsreferenz verweist nicht auf eine Fassung desselben Quellinhalts.');
            }
        }
    }

    $relations = [];
    foreach ($data['structured_relations'] as $index => $row) {
        if (!is_array($row)) {
            throw new RuntimeException('Eine strukturierte Legacy-Beziehung ist ungültig.');
        }
        $sourceId = legacyImportId($row['source_id'] ?? null);
        $targetId = legacyImportId($row['target_id'] ?? null);
        $type = legacyImportText($row['relation_type'] ?? null, 'Beziehungstyp', 80, false);
        if (!isset($contentIds['structured'][$sourceId], $contentIds['structured'][$targetId])) {
            throw new RuntimeException('Eine Legacy-Beziehung hat einen nicht zugeordneten Endpunkt.');
        }
        $sourceKey = hash('sha256', json_encode([$index, $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $relations[] = [
            'relation_id' => legacyImportDeterministicId('structured', 'relation', $sourceKey),
            'legacy_id' => $sourceKey,
            'from_content_id' => $contentIds['structured'][$sourceId],
            'to_content_id' => $contentIds['structured'][$targetId],
            'relation_type' => $type,
            'sort_order' => $index,
            'created_at' => $backup['exported_at'],
            'legacy' => $row,
        ];
    }

    $drafts = [];
    foreach ($data['working_drafts'] as $row) {
        if (!is_array($row)) {
            throw new RuntimeException('Ein Legacy-Arbeitsentwurf ist ungültig.');
        }
        $legacyContentId = legacyImportId($row['content_id'] ?? null);
        $baseVersionId = legacyImportId($row['base_version_id'] ?? null);
        if (!isset($contentIds['classic'][$legacyContentId], $versionMaps['classic'][$baseVersionId])
            || $versionMaps['classic'][$baseVersionId]['legacy_content_id'] !== $legacyContentId
            || !is_array($row['snapshot'] ?? null)) {
            throw new RuntimeException('Ein Arbeitsentwurf hat keine gültige Basisfassung oder keinen Inhalt.');
        }
        $draftId = legacyImportDeterministicId('classic', 'working-draft', $legacyContentId);
        $drafts[] = [
            'draft_id' => $draftId,
            'legacy_id' => $legacyContentId,
            'content_id' => $contentIds['classic'][$legacyContentId],
            'base_version_id' => $versionMaps['classic'][$baseVersionId]['version_id'],
            'updated_at' => legacyImportDate($row['updated_at'] ?? null, $backup['exported_at']),
            'updated_by' => is_string($row['updated_by'] ?? null) ? $row['updated_by'] : null,
            'conflict_marker' => is_string($row['conflict_marker'] ?? null) ? $row['conflict_marker'] : null,
            'snapshot_json' => json_encode($row['snapshot'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'legacy' => $row,
        ];
    }

    $redirects = [];
    foreach ($data['redirects'] as $row) {
        if (!is_array($row)) {
            throw new RuntimeException('Eine Legacy-Weiterleitung ist ungültig.');
        }
        $legacyId = legacyImportId($row['id'] ?? null);
        $redirects[] = [
            'redirect_id' => legacyImportDeterministicId('redirect', 'redirect', $legacyId),
            'legacy_id' => $legacyId,
            'old_path' => legacyImportText($row['old_path'] ?? null, 'Alter Redirect-Pfad', 2048, false),
            'new_path' => legacyImportText($row['new_path'] ?? null, 'Neuer Redirect-Pfad', 2048, false),
            'source' => legacyImportText($row['source'] ?? null, 'Redirect-Quelle', 120, false),
            'created_at' => legacyImportDate($row['created_at'] ?? null, $backup['exported_at']),
            'legacy' => $row,
        ];
    }

    $sourceRecords = [];
    foreach ($content as $row) {
        $sourceRecords[] = legacyImportSourceRecord(
            $row['namespace'],
            $row['namespace'] . '_content',
            $row['legacy_id'],
            $row['legacy'],
            $row['content_id'],
            null,
            '/data/' . ($row['namespace'] === 'classic' ? 'content' : 'structured_content') . '/' . $row['legacy_id']
        );
    }
    $mediaReferences = [];
    foreach ($data['structured_content'] as $row) {
        $image = $row['image'] ?? null;
        if (!is_string($image) || trim($image) === '') {
            continue;
        }
        $legacyId = legacyImportId($row['id'] ?? null);
        $mediaReferences[] = [
            'namespace' => 'structured',
            'legacy_id' => $legacyId,
            'content_id' => $contentIds['structured'][$legacyId],
            'image_reference' => $image,
        ];
        $sourceRecords[] = legacyImportSourceRecord(
            'structured',
            'media_reference',
            $legacyId,
            ['image' => $image],
            $contentIds['structured'][$legacyId],
            null,
            '/data/structured_content/' . $legacyId . '/image',
            'unresolved'
        );
    }
    $preparedVersionsByNamespace = ['classic' => [], 'structured' => []];
    foreach ($versions as $namespace => $rows) {
        foreach ($rows as $row) {
            $legacy = $row['legacy'];
            $metadata = [
                'legacy_version_id' => $row['legacy_id'],
                'legacy_version_no' => $row['version_no'],
                'legacy_updated_by' => $legacy['updated_by'] ?? null,
                'legacy_change_summary' => $legacy['change_summary'] ?? null,
                'legacy_published' => $legacy['published'] ?? null,
            ];
            $sourceRecords[] = legacyImportSourceRecord(
                $namespace,
                $namespace . '_version',
                $row['legacy_id'],
                $legacy,
                $row['content_id'],
                $row['version_id'],
                '/data/' . ($namespace === 'classic' ? 'versions' : 'structured_versions') . '/' . $row['legacy_id']
            );
            $snapshotBody = $legacy['snapshot']['body'] ?? null;
            if (!is_string($snapshotBody) || strlen($snapshotBody) > 200000
                || !mb_check_encoding($snapshotBody, 'UTF-8')) {
                throw new RuntimeException('Der Inhalt einer Legacy-Fassung ist ungültig oder zu groß.');
            }
            $preparedVersionsByNamespace[$namespace][] = [
                'site_id' => $site['site_id'],
                'version_id' => $row['version_id'],
                'content_id' => $row['content_id'],
                'version_no' => $row['version_no'],
                'role_key' => legacyRoleKey($legacy['snapshot']['type'] ?? null, $namespace),
                'template_key' => 'default',
                'title' => legacyImportText($legacy['snapshot']['title'] ?? null, 'Fassungstitel', 180, false),
                'slug' => legacyImportText($legacy['snapshot']['slug'] ?? null, 'Fassungspfad', 200, true),
                'summary' => legacyOptionalText(
                    $legacy['snapshot'][$namespace === 'classic' ? 'excerpt' : 'summary'] ?? null,
                    2000
                ),
                'language' => $site['language'],
                'body_format' => legacyImportText($legacy['snapshot']['body_format'] ?? 'plain', 'Inhaltsformat', 40, false),
                'body_json' => json_encode($snapshotBody, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'metadata_json' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'lifecycle' => $row['version_no'] === $latestByContent[$namespace . ':' . $row['legacy_content_id']]
                    ? 'draft' : 'archived',
                'schema_version' => 1,
                'created_by' => null,
                'created_at' => legacyImportDate($legacy['created_at'] ?? null, $backup['exported_at']),
                'source_commit' => null,
                'legacy_namespace' => $namespace,
                'legacy_source_id' => $row['legacy_id'],
            ];
        }
    }

    foreach ($drafts as $row) {
        $sourceRecords[] = legacyImportSourceRecord(
            'classic',
            'working_draft',
            $row['legacy_id'],
            $row['legacy'],
            $row['content_id'],
            null,
            '/data/working_drafts/' . $row['legacy_id']
        );
    }
    foreach ($relations as $row) {
        $sourceRecords[] = legacyImportSourceRecord(
            'structured',
            'structured_relation',
            $row['legacy_id'],
            $row['legacy'],
            $row['from_content_id'],
            null,
            '/data/structured_relations/' . $row['legacy_id']
        );
    }
    foreach ($redirects as $row) {
        $sourceRecords[] = legacyImportSourceRecord(
            'redirect',
            'redirect',
            $row['legacy_id'],
            $row['legacy'],
            null,
            null,
            '/data/redirects/' . $row['legacy_id']
        );
    }

    foreach (['scope', 'settings', 'counts'] as $section) {
        $sourceRecords[] = legacyImportSourceRecord(
            splitLegacyNamespace(),
            'backup_' . $section,
            'collection',
            $backup[$section],
            null,
            null,
            '/' . $section
        );
    }
    foreach (['calculator_state', 'media_state', 'plugin_state'] as $section) {
        if (!array_key_exists($section, $data)) {
            throw new RuntimeException('Ein Legacy-Datenbereich fehlt: ' . $section);
        }
        $sourceRecords[] = legacyImportSourceRecord(
            splitLegacyNamespace(),
            'data_' . $section,
            'collection',
            $data[$section],
            null,
            null,
            '/data/' . $section
        );
    }

    $contentInserts = [];
    foreach ($content as $row) {
        $legacy = $row['legacy'];
        $namespace = $row['namespace'];
        $createdAt = legacyImportDate($legacy['created_at'] ?? null, $backup['exported_at']);
        $contentInserts[] = [
            'site_id' => $site['site_id'],
            'content_id' => $row['content_id'],
            'legacy_id' => splitLegacyNamespace() . ':' . $namespace . ':' . $row['legacy_id'],
            'created_at' => $createdAt,
            'created_by' => null,
            'legacy_namespace' => $namespace,
            'legacy_source_id' => $row['legacy_id'],
        ];
    }

    return [
        'content' => $contentInserts,
        'structured_content' => array_values(array_filter(
            $contentInserts,
            static fn(array $row): bool => $row['legacy_namespace'] === 'structured'
        )),
        'versions' => $preparedVersionsByNamespace['classic'],
        'structured_versions' => $preparedVersionsByNamespace['structured'],
        'relations' => $relations,
        'working_drafts' => $drafts,
        'redirects' => $redirects,
        'media_references' => $mediaReferences,
        'source_records' => $sourceRecords,
        'source_path' => 'content/cms/native/backup.json',
    ];
}

function legacyImportSourceRecord(
    string $namespace,
    string $type,
    string $sourceId,
    mixed $payload,
    ?string $contentId,
    ?string $versionId,
    string $path,
    ?string $status = null
): array {
    return [
        'source_system' => $namespace === splitLegacyNamespace() || $namespace === 'redirect'
            ? $namespace : splitLegacyNamespace() . ':' . $namespace,
        'record_type' => $type,
        'source_id' => $sourceId,
        'source_path' => 'content/cms/native/backup.json#' . $path,
        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'target_content_id' => $contentId,
        'target_version_id' => $versionId,
        'import_status' => $status ?? ($contentId === null ? 'preserved' : 'mapped'),
    ];
}

function insertLegacyContentImport(
    PDO $database,
    string $siteId,
    string $sourceHash,
    array $backup,
    array $records
): void {
    $contentInsert = $database->prepare(
        'INSERT INTO content_items '
        . '(site_id, content_id, legacy_id, created_at, created_by, legacy_namespace, legacy_source_id) '
        . 'VALUES (:site_id, :content_id, :legacy_id, :created_at, :created_by, :legacy_namespace, :legacy_source_id)'
    );
    foreach ($records['content'] as $row) {
        $contentInsert->execute($row);
    }

    $versionInsert = $database->prepare(
        'INSERT INTO content_versions '
        . '(site_id, version_id, content_id, version_no, role_key, template_key, title, slug, summary, language, '
        . 'body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at, source_commit, '
        . 'legacy_namespace, legacy_source_id) '
        . 'VALUES (:site_id, :version_id, :content_id, :version_no, :role_key, :template_key, :title, :slug, :summary, '
        . ':language, :body_format, :body_json, :metadata_json, :lifecycle, :schema_version, :created_by, :created_at, '
        . ':source_commit, :legacy_namespace, :legacy_source_id)'
    );
    foreach (array_merge($records['versions'], $records['structured_versions']) as $row) {
        $versionInsert->execute($row);
    }

    $relationInsert = $database->prepare(
        'INSERT INTO content_relations '
        . '(site_id, relation_id, from_content_id, to_content_id, relation_type, sort_order, created_at, '
        . 'legacy_namespace, legacy_source_id) '
        . 'VALUES (:site_id, :relation_id, :from_content_id, :to_content_id, :relation_type, :sort_order, '
        . ':created_at, :legacy_namespace, :legacy_source_id)'
    );
    foreach ($records['relations'] as $row) {
        $relationInsert->execute([
            'site_id' => $siteId,
            'relation_id' => $row['relation_id'],
            'from_content_id' => $row['from_content_id'],
            'to_content_id' => $row['to_content_id'],
            'relation_type' => $row['relation_type'],
            'sort_order' => $row['sort_order'],
            'created_at' => $row['created_at'],
            'legacy_namespace' => 'structured',
            'legacy_source_id' => $row['legacy_id'],
        ]);
    }

    $draftInsert = $database->prepare(
        'INSERT INTO content_working_drafts '
        . '(site_id, draft_id, legacy_namespace, legacy_source_id, content_id, base_version_id, snapshot_json, '
        . 'updated_at, updated_by, conflict_marker, resolution_status) '
        . 'VALUES (:site_id, :draft_id, :legacy_namespace, :legacy_source_id, :content_id, :base_version_id, '
        . ':snapshot_json, :updated_at, :updated_by, :conflict_marker, :resolution_status)'
    );
    foreach ($records['working_drafts'] as $row) {
        $draftInsert->execute([
            'site_id' => $siteId,
            'draft_id' => $row['draft_id'],
            'legacy_namespace' => 'classic',
            'legacy_source_id' => $row['legacy_id'],
            'content_id' => $row['content_id'],
            'base_version_id' => $row['base_version_id'],
            'snapshot_json' => $row['snapshot_json'],
            'updated_at' => $row['updated_at'],
            'updated_by' => $row['updated_by'],
            'conflict_marker' => $row['conflict_marker'],
            'resolution_status' => 'pending-review',
        ]);
    }

    $redirectInsert = $database->prepare(
        'INSERT INTO content_redirects '
        . '(site_id, redirect_id, legacy_namespace, legacy_source_id, old_path, new_path, source, created_at, '
        . 'target_content_id, resolution_status) '
        . 'VALUES (:site_id, :redirect_id, :legacy_namespace, :legacy_source_id, :old_path, :new_path, :source, '
        . ':created_at, NULL, :resolution_status)'
    );
    foreach ($records['redirects'] as $row) {
        $redirectInsert->execute([
            'site_id' => $siteId,
            'redirect_id' => $row['redirect_id'],
            'legacy_namespace' => 'redirect',
            'legacy_source_id' => $row['legacy_id'],
            'old_path' => $row['old_path'],
            'new_path' => $row['new_path'],
            'source' => $row['source'],
            'created_at' => $row['created_at'],
            'resolution_status' => 'unresolved',
        ]);
    }

    $sourceInsert = $database->prepare(
        'INSERT INTO legacy_import_records '
        . '(site_id, source_system, record_type, source_id, source_path, payload_json, target_content_id, '
        . 'target_version_id, import_status) '
        . 'VALUES (:site_id, :source_system, :record_type, :source_id, :source_path, :payload_json, '
        . ':target_content_id, :target_version_id, :import_status)'
    );
    foreach ($records['source_records'] as $row) {
        $sourceInsert->execute(['site_id' => $siteId] + $row);
    }

    $countJson = json_encode([
        'classic_content' => count($records['content']) - count($records['structured_content']),
        'structured_content' => count($records['structured_content']),
        'classic_versions' => count($records['versions']),
        'structured_versions' => count($records['structured_versions']),
        'structured_relations' => count($records['relations']),
        'working_drafts' => count($records['working_drafts']),
        'redirects' => count($records['redirects']),
        'unresolved_media_references' => count($records['media_references']),
        'source_records' => count($records['source_records']),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $run = $database->prepare(
        'INSERT INTO legacy_import_runs (site_id, source_system, source_sha256, source_path, imported_at, counts_json) '
        . 'VALUES (:site_id, :source_system, :source_sha256, :source_path, :imported_at, :counts_json)'
    );
    $run->execute([
        'site_id' => $siteId,
        'source_system' => splitLegacyNamespace(),
        'source_sha256' => $sourceHash,
        'source_path' => $records['source_path'],
        'imported_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'counts_json' => $countJson,
    ]);
}

function ensureLegacyContentImportEmpty(PDO $database, string $siteId): void
{
    foreach ([
        'content_items',
        'content_versions',
        'content_publications',
        'content_relations',
        'content_working_drafts',
        'content_redirects',
        'legacy_import_records',
        'legacy_import_runs',
    ] as $table) {
        $query = $database->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE site_id = :site_id');
        $query->execute(['site_id' => $siteId]);
        if ((int) $query->fetchColumn() !== 0) {
            throw new RuntimeException('Der Legacy-Inhaltsimport benötigt leere Inhaltstabellen: ' . $table);
        }
    }
}

function legacyImportId(mixed $value): string
{
    if ((!is_int($value) && !is_string($value))
        || preg_match('/\A[1-9][0-9]{0,19}\z/D', (string) $value) !== 1) {
        throw new RuntimeException('Eine Legacy-ID ist ungültig.');
    }
    return (string) $value;
}

function legacyImportText(mixed $value, string $label, int $maxLength, bool $allowEmpty): string
{
    if (!is_string($value) || strlen($value) > $maxLength || !mb_check_encoding($value, 'UTF-8')
        || (!$allowEmpty && trim($value) === '')) {
        throw new RuntimeException($label . ' im Legacy-Datensatz ist ungültig.');
    }
    return trim($value);
}

function legacyOptionalText(mixed $value, int $maxLength): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return legacyImportText($value, 'Zusammenfassung', $maxLength, true);
}

function legacyImportDate(mixed $value, string $fallback): string
{
    if (is_string($value) && $value !== '' && strlen($value) <= 64 && mb_check_encoding($value, 'UTF-8')) {
        return $value;
    }
    if (is_int($value) && $value >= 0) {
        return (string) $value;
    }
    return $fallback;
}

function legacyRoleKey(mixed $value, string $namespace): string
{
    $allowed = $namespace === 'classic'
        ? ['page', 'post']
        : ['source', 'topic', 'chapter', 'reference'];
    return is_string($value) && in_array($value, $allowed, true)
        ? $value
        : 'legacy_' . $namespace;
}

function legacyImportDeterministicId(string $namespace, string $kind, string $sourceId): string
{
    return substr(hash('sha256', splitLegacyNamespace() . ':' . $namespace . ':' . $kind . ':' . $sourceId), 0, 32);
}

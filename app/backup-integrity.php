<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/versions.php';
require_once __DIR__ . '/redirects.php';

const BACKUP_INVALID_RESTORE = 'Ein vollständiges, unverändertes Backup der Quellinstallation verwenden.';
// These native editorial objects are not row lists. They may contain full
// draft/revision material and therefore never belong to a partial export.
const BACKUP_FULL_ONLY_EDITORIAL_OBJECTS = ['editorial_model','unified_content','unified_migration'];

function backupId(mixed $value): ?int
{
    if (!is_int($value) && (!is_string($value) || !ctype_digit($value))) {
        return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>PHP_INT_MAX-1]]);
    return $id === false ? null : $id;
}

function backupFieldsAreStrings(array $row, array $keys): bool
{
    foreach ($keys as $key) {
        if (!is_string($row[$key] ?? null)) {
            return false;
        }
    }
    return true;
}

function backupSnapshot(mixed $input): ?array
{
    $raw = is_string($input) ? json_decode($input, true, 32) : $input;
    if (!is_array($raw) || !backupFieldsAreStrings($raw, ['title','slug','excerpt','body','type','status','body_format'])
        || !validClassicBackupFields($raw)
        || (array_key_exists('classic_topics', $raw) && \HybridCms\ClassicTopics\assignment($raw) === null)
        || (array_key_exists('classic_parent_pages', $raw) && \HybridCms\ClassicPages\selection($raw) === null)
        || (array_key_exists('editorial_publication_date', $raw) && !\HybridCms\ClassicMetadata\validEditorialDate($raw['editorial_publication_date']))) {
        return null;
    }
    return \HybridCms\Versions\normalizeSnapshot($raw);
}

function validClassicBackupFields(array $row): bool
{
    return is_string($row['title'] ?? null) && trim($row['title']) !== ''
        && mb_strlen($row['title']) <= 180
        && is_string($row['slug'] ?? null) && strlen($row['slug']) <= 100
        && preg_match('~\A[a-z0-9]+(?:-[a-z0-9]+)*\z~D', $row['slug']) === 1
        && in_array($row['type'] ?? null, ['project','post','page'], true)
        && in_array($row['status'] ?? null, ['draft','published'], true)
        && in_array($row['body_format'] ?? null, ['plain','structured'], true);
}

function validateBackupHistory(array $content, array $ids, array $versions, array $drafts, array &$problems): void
{
    $byId = [];
    $byRevision = [];
    foreach ($versions as $index => $row) {
        if (!is_array($row)) {
            addBackupProblem($problems, "Fassung $index ist kein Datensatz.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $id = backupId($row['id'] ?? null);
        $contentId = backupId($row['content_id'] ?? null);
        $revision = backupId($row['version_number'] ?? null);
        $published = $row['published'] ?? null;
        $snapshot = backupSnapshot($row['snapshot'] ?? null);
        if ($id === null || !isset($ids[$contentId]) || $revision === null
            || $snapshot === null || !in_array($published, [false,true,0,1,'0','1'], true)
            || ((bool)$published !== ($snapshot['status'] === 'published'))
            || !backupFieldsAreStrings($row, ['created_at','change_summary','updated_by'])
            || isset($byId[$id]) || isset($byRevision[$contentId][$revision])) {
            addBackupProblem($problems, "Fassung $index ist ungültig, doppelt oder verweist auf einen fehlenden Inhalt.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $byRevision[$contentId][$revision] = true;
        $byId[$id] = ['content'=>$contentId, 'published'=>(bool)$published];
    }
    foreach ($content as $row) {
        if (!is_array($row)) {
            continue;
        }
        $pointer = $row['published_version_id'] ?? null;
        $version = $byId[backupId($pointer)] ?? null;
        if ($pointer === null && ($row['status'] ?? null) !== 'published') {
            continue;
        }
        if ($version === null || !$version['published'] || $version['content'] !== backupId($row['id'] ?? null)) {
            addBackupProblem($problems, 'Ein Inhalt verweist auf eine fehlende oder falsche öffentliche Fassung.', BACKUP_INVALID_RESTORE);
        }
    }
    $seen = [];
    foreach ($drafts as $index => $row) {
        $contentId = is_array($row) ? backupId($row['content_id'] ?? null) : null;
        $pointer = is_array($row) ? ($row['base_version_id'] ?? null) : null;
        $base = $byId[backupId($pointer)] ?? null;
        if (!is_array($row) || !isset($ids[$contentId]) || isset($seen[$contentId])
            || ($pointer !== null && ($base === null || $base['content'] !== $contentId))
            || backupSnapshot($row['snapshot'] ?? null) === null
            || !backupFieldsAreStrings($row, ['updated_at','updated_by','conflict_marker'])) {
            addBackupProblem($problems, "Arbeitsentwurf $index ist ungültig, doppelt oder hat einen falschen Fassungsbezug.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $seen[$contentId] = true;
    }
}

/** Canonical portable ordering and scalar representations, without changing content. */
function canonicalBackupData(array $data): array
{
    foreach ($data as $name => &$rows) {
        if (in_array($name, BACKUP_FULL_ONLY_EDITORIAL_OBJECTS, true)) {
            if (is_array($rows)) { ksort($rows); }
            continue;
        }
        if ($name === 'media_state') {
            $rows['items'] = array_values($rows['items'] ?? []);
            usort($rows['items'], static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
            $rows['versions'] = array_values($rows['versions'] ?? []);
            usort($rows['versions'], static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
            foreach ($rows['items'] as &$item) { ksort($item); }
            unset($item);
            foreach ($rows['versions'] as &$version) {
                if (is_array($version['snapshot'] ?? null)) { ksort($version['snapshot']); }
                ksort($version);
            }
            unset($version);
            ksort($rows);
            continue;
        }
        if ($name === 'media_files') {
            foreach ($rows as &$entry) {
                if (is_array($entry['files'] ?? null)) { ksort($entry['files']); }
                ksort($entry);
            }
            unset($entry);
            usort($rows, static fn(array $a, array $b): int => $a['storage_key'] <=> $b['storage_key']);
            continue;
        }
        $rows = array_values($rows);
        foreach ($rows as &$row) {
            foreach (['id','version','content_id','source_id','target_id','version_number','published_version_id','base_version_id'] as $key) {
                if (isset($row[$key])) {
                    $row[$key] = (int)$row[$key];
                }
            }
            if ($name === 'versions') {
                $row['published'] = (bool)$row['published'];
            }
            if ($name === 'versions' || $name === 'working_drafts') {
                $row['snapshot'] = backupSnapshot($row['snapshot']);
            }
            if ($name === 'structured_versions') {
                $row['snapshot'] = backupStructuredSnapshot($row['snapshot']);
            }
            ksort($row);
        }
        unset($row);
        usort($rows, static fn(array $a, array $b): int => match ($name) {
            'working_drafts' => $a['content_id'] <=> $b['content_id'],
            'structured_relations' =>
                [$a['source_id'],$a['relation_type'],$a['target_id']] <=> [$b['source_id'],$b['relation_type'],$b['target_id']],
            default => $a['id'] <=> $b['id'],
        });
    }
    unset($rows);
    ksort($data);
    return $data;
}

/** A full-only native object cannot be smuggled into a partial import. */
function backupEditorialObjectKeys(mixed $data): array
{
    return is_array($data)
        ? array_values(array_intersect(BACKUP_FULL_ONLY_EDITORIAL_OBJECTS, array_keys($data))) : [];
}

function validateFullOnlyEditorialScope(array $backup, array &$problems): void
{
    if (backupEditorialObjectKeys($backup['data'] ?? null) === []) { return; }
    $scope = $backup['scope'] ?? null;
    $full = array_fill_keys(['contents','drafts','versions','relations','redirects','settings'], true);
    if (!is_array($scope) || count($scope) !== count($full) || array_diff_key($full, $scope) !== [] ||
        array_values($scope) !== array_fill(0, count($full), true)) {
        addBackupProblem($problems, 'Vollständige redaktionelle Zusatzdaten in einem Teilbackup sind nicht zulässig.',
            BACKUP_INVALID_RESTORE);
    }
}

function selectBackupData(array $data, array $scope): array
{
    if (in_array(false, $scope, true)) {
        unset($data['plugin_state'], $data['calculator_state']);
        foreach (BACKUP_FULL_ONLY_EDITORIAL_OBJECTS as $name) { unset($data[$name]); }
    }
    if (!$scope['contents']) {
        $data['content'] = $data['versions'] = $data['working_drafts'] = [];
    } elseif (!$scope['drafts']) {
        selectPublicClassicBackup($data);
    } elseif (!$scope['versions']) {
        // Keep the references needed for publish visibility and editor conflict handling.
        $keep = array_fill_keys(
            array_filter([...array_column($data['content'], 'published_version_id'), ...array_column($data['working_drafts'], 'base_version_id')]),
            true
        );
        $data['versions'] = array_values(array_filter($data['versions'], static fn(array $v): bool => isset($keep[$v['id']])));
    }
    if (isset($data['structured_versions'])) {
        selectVersionedStructuredData($data, $scope);
    } elseif (!$scope['relations']) {
        $data['structured_content'] = $data['structured_relations'] = [];
    } elseif (!$scope['drafts']) {
        $data['structured_content'] = array_values(array_filter($data['structured_content'], static fn(array $r): bool => $r['status'] === 'published'));
        $visible = array_fill_keys(array_column($data['structured_content'], 'id'), true);
        $data['structured_relations'] = array_values(array_filter(
            $data['structured_relations'],
            static fn(array $r): bool => isset($visible[$r['source_id']], $visible[$r['target_id']])
        ));
    }
    if (!$scope['redirects']) {
        $data['redirects'] = [];
    } elseif (!$scope['drafts']) {
        $slugs = array_fill_keys(array_column($data['content'], 'slug'), true);
        $data['redirects'] = array_values(array_filter(
            $data['redirects'],
            static fn(array $r): bool => isset($slugs[\HybridCms\Redirects\targetSlug($r['new_path'])])
        ));
    }
    if (isset($data['media_state'])) {
        $visible = array_fill_keys(array_map('intval', array_column($data['media_state']['items'], 'id')), true);
        if (!$scope['drafts']) {
            $published = array_values(array_filter($data['media_state']['items'], static fn(array $item): bool =>
                ($item['status'] ?? null) === 'published' && !($item['deleted'] ?? false)));
            $visible = array_fill_keys(array_map('intval', array_column($published, 'id')), true);
            $data['media_state']['items'] = $published;
            $data['media_state']['versions'] = array_values(array_filter(
                $data['media_state']['versions'],
                static fn(array $version): bool => isset($visible[$version['media_id']]) &&
                    ($version['snapshot']['status'] ?? null) === 'published'
            ));
        } elseif (!$scope['versions']) {
            $latest = [];
            foreach ($data['media_state']['items'] as $item) {
                if (!($item['deleted'] ?? false)) { $latest[$item['id']] = $item['version']; }
            }
            $data['media_state']['versions'] = array_values(array_filter(
                $data['media_state']['versions'],
                static fn(array $version): bool => ($latest[$version['media_id']] ?? null) === $version['version_number']
            ));
        }
        $keys = array_fill_keys(array_map(static fn(array $item): string => $item['storageKey'],
            array_values(array_filter($data['media_state']['items'], static fn(array $item): bool => !($item['deleted'] ?? false)))), true);
        $data['media_files'] = array_values(array_filter(
            $data['media_files'],
            static fn(array $entry): bool => isset($keys[$entry['storage_key']])
        ));
    }
    return $data;
}

function selectPublicClassicBackup(array &$data): void
{
    $versions = array_column($data['versions'], null, 'id');
    $content = [];
    $keep = [];
    foreach ($data['content'] as $row) {
        $version = $versions[$row['published_version_id']] ?? null;
        if ($version !== null) {
            // Use the actually published revision, not the current private editor row.
            $publicFields = array_intersect_key($version['snapshot'], $row);
            $content[] = array_replace($row, $publicFields, ['version'=>$version['version_number']]);
            // A published-only export has no need for the private editorial identity.
            if (!in_array($version['updated_by'] ?? '', ['admin', 'migration'], true)) {
                $version['updated_by'] = 'admin';
            }
            $keep[] = $version;
        }
    }
    $data['content'] = $content;
    $data['versions'] = $keep;
    $data['working_drafts'] = [];
}

/** Parse an actual snapshot without coercing types or carrying opaque properties. */
function backupStructuredSnapshot(mixed $value): ?array
{
    if (is_string($value)) {
        try { $value = json_decode($value, true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { return null; }
    }
    if (!is_array($value) || !is_array($value['relations'] ?? null) || !array_is_list($value['relations']) ||
        !is_int($value['id'] ?? null) || !is_int($value['version'] ?? null) ||
        !backupFieldsAreStrings($value, ['type','status','created_at','updated_at','slug','title','summary','body']) ||
        strlen($value['slug']) > 100 || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $value['slug']) !== 1 ||
        !in_array($value['type'], ['service','reference','project','chapter','source','topic'], true) ||
        !in_array($value['status'], ['draft','published','withdrawn'], true)) {
        return null;
    }
    $relations = [];
    foreach ($value['relations'] as $edge) {
        if (!is_array($edge)) { return null; }
        $source = backupId($edge['source_id'] ?? null);
        $target = backupId($edge['target_id'] ?? null);
        $type = $edge['relation_type'] ?? null;
        if ($source !== $value['id'] || $target === null || $target === $source || !is_string($type) ||
            \HybridCms\Content\RelationType::tryFrom($type) === null || isset($relations[$type][$target])) {
            return null;
        }
        $relations[$type][$target] = ['source_id' => $source, 'relation_type' => $type, 'target_id' => $target];
    }
    $edges = [];
    ksort($relations);
    foreach ($relations as $group) {
        ksort($group, SORT_NUMERIC);
        array_push($edges, ...array_values($group));
    }
    return \HybridCms\Content\structuredSnapshot($value, $edges);
}

function validateStructuredRevisions(array $working, array $relations, array $versions, array &$problems): void
{
    $records = array_column($working, null, 'id');
    $byId = $byNumber = $edgeGroups = [];
    foreach ($relations as $edge) {
        if (is_array($edge) && ($key = backupId($edge['source_id'] ?? null)) !== null) { $edgeGroups[$key][] = $edge; }
    }
    foreach ($versions as $v) {
        $id = is_array($v) ? backupId($v['id'] ?? null) : null;
        $record = is_array($v) ? backupId($v['content_id'] ?? null) : null;
        $number = is_array($v) ? backupId($v['version_number'] ?? null) : null;
        $snapshot = is_array($v) ? backupStructuredSnapshot($v['snapshot'] ?? null) : null;
        if ($id === null || $number === null || !isset($records[$record]) || $snapshot === null ||
            !backupFieldsAreStrings($v, ['created_at','updated_by','change_summary']) ||
            trim($v['created_at']) === '' || strlen($v['created_at']) > 40 ||
            !in_array($v['updated_by'], ['admin','migration'], true) ||
            mb_strlen($v['change_summary']) > 255 ||
            $snapshot['id'] !== $record || $snapshot['version'] !== $number ||
            $number > (int)$records[$record]['version'] ||
            isset($byId[$id]) || isset($byNumber[$record][$number])) {
            addBackupProblem($problems, 'Strukturierte Fassung ist ungültig oder doppelt.', BACKUP_INVALID_RESTORE);
            continue;
        }
        foreach ($snapshot['relations'] as $edge) {
            if (!isset($records[$edge['target_id']])) {
                addBackupProblem($problems, 'Strukturierte Fassung verweist auf einen fehlenden Datensatz.', BACKUP_INVALID_RESTORE);
            }
        }
        $byId[$id] = $byNumber[$record][$number] = $snapshot;
    }
    $publicAddresses = [];
    foreach ($records as $id => $row) {
        $version = (int)($row['version'] ?? 0);
        $expected = $row;
        $expected['id'] = (int)$id;
        $expected['version'] = $version;
        $expected['relations'] = $edgeGroups[$id] ?? [];
        $pointer = $row['published_version_id'] ?? null;
        if (!array_key_exists('published_version_id', $row) ||
            ($pointer !== null && backupId($pointer) === null) ||
            !isset($byNumber[$id][$version]) ||
            $byNumber[$id][$version] !== backupStructuredSnapshot($expected)) {
            addBackupProblem($problems, 'Strukturierte Arbeitsfassung fehlt oder stimmt nicht mit ihrem Verlauf überein.', BACKUP_INVALID_RESTORE);
        }
        $public = $pointer !== null && backupId($pointer) !== null ? ($byId[(int)$pointer] ?? null) : null;
        if ($public !== null && $public['id'] === (int)$id && $public['status'] === 'published') {
            if (isset($publicAddresses[$public['slug']])) {
                addBackupProblem($problems, 'Öffentliche strukturierte Adresse ist mehrfach belegt.', BACKUP_INVALID_RESTORE);
            }
            $publicAddresses[$public['slug']] = true;
        }
        if (($pointer !== null && ($public === null || $public['id'] !== (int)$id || $public['status'] !== 'published')) ||
            ($row['status'] === 'published' && ($public === null || $public['version'] !== $version)) ||
            ($row['status'] === 'withdrawn' && $pointer !== null)) {
            addBackupProblem($problems, 'Öffentliche strukturierte Fassung fehlt oder ist falsch verknüpft.', BACKUP_INVALID_RESTORE);
        }
    }
}

function selectVersionedStructuredData(array &$data, array $scope): void
{
    if (!$scope['relations']) {
        $data['structured_content'] = $data['structured_relations'] = $data['structured_versions'] = [];
        return;
    }
    if (!$scope['drafts']) {
        $byId = array_column($data['structured_versions'], null, 'id');
        $publicRows = $publicVersions = $publicEdges = $visible = [];
        foreach ($data['structured_content'] as $row) {
            $pointer = $row['published_version_id'];
            if ($pointer !== null) { $visible[$row['id']] = $pointer; }
        }
        foreach ($visible as $id => $pointer) {
            $version = $byId[$pointer];
            $row = $version['snapshot'];
            $row['relations'] = array_values(array_filter($row['relations'], static fn(array $edge): bool =>
                isset($visible[$edge['target_id']])));
            array_push($publicEdges, ...$row['relations']);
            $version['snapshot'] = $row;
            unset($row['relations']);
            $publicRows[] = $row + ['published_version_id' => $pointer];
            $publicVersions[] = $version;
        }
        $data['structured_content'] = $publicRows;
        $data['structured_relations'] = $publicEdges;
        $data['structured_versions'] = $publicVersions;
        return;
    }
    if (!$scope['versions']) {
        $public = array_fill_keys(array_filter(array_column($data['structured_content'], 'published_version_id')), true);
        $working = array_column($data['structured_content'], 'version', 'id');
        $data['structured_versions'] = array_values(array_filter($data['structured_versions'], static fn(array $version): bool =>
            isset($public[$version['id']]) || $version['version_number'] === $working[$version['content_id']]));
    }
}

function hydrateLegacyStructuredBackup(array $data): array
{
    $data['structured_versions'] = [];
    $bySource = [];
    foreach ($data['structured_relations'] as $edge) { $bySource[$edge['source_id']][] = $edge; }
    foreach ($data['structured_content'] as $index => $row) {
        $id = count($data['structured_versions']) + 1;
        $snapshot = \HybridCms\Content\structuredSnapshot($row, $bySource[$row['id']] ?? []);
        $data['structured_versions'][] = \HybridCms\Content\structuredRevision(
            $id, $snapshot, 'migration', 'Vorhandenen Datenstand aus älterem Backup übernommen');
        $data['structured_content'][$index]['published_version_id'] = $row['status'] === 'published' ? $id : null;
    }
    return $data;
}

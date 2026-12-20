<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/versions.php';
require_once __DIR__ . '/redirects.php';

const BACKUP_INVALID_RESTORE = 'Ein vollständiges, unverändertes Backup der Quellinstallation verwenden.';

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
        || !validClassicBackupFields($raw)) {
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

function selectBackupData(array $data, array $scope): array
{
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
    if (!$scope['relations']) {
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
            $keep[] = $version;
        }
    }
    $data['content'] = $content;
    $data['versions'] = $keep;
    $data['working_drafts'] = [];
}

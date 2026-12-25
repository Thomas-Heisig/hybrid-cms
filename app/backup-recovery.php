<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/backup.php';

const EDITORIAL_RECOVERY_FORMAT = 'hybrid-cms-editorial-recovery-v1';

/**
 * Read the native editorial snapshot without reading or encoding media files.
 *
 * This is intentionally NOT a portable backup. Keep the native rows (including
 * undecoded revisions and dangling references) for offline comparison, even if
 * the ordinary backup validator refuses restoration. Do not select any account,
 * authentication, inbox, plugin, calculator or other operational state.
 */
function editorialRecoveryInventory(\StarterStorage $store): array
{
    $snapshot = $store->exportSnapshot();
    $native = array_intersect_key($snapshot, array_flip([
        'content', 'structured_content', 'structured_relations', 'versions',
        'working_drafts', 'structured_versions', 'redirects',
    ]));
    // The CMS-09 state contains metadata only. File payloads are exported by a
    // separate media API, which this operation never calls. Do not copy
    // additional top-level media fields from older or extended installations.
    if (isset($snapshot['media_state']) && is_array($snapshot['media_state'])) {
        $native['media_state'] = array_intersect_key($snapshot['media_state'], array_flip([
            'revision', 'next_id', 'next_version_id', 'items', 'versions',
        ]));
    }
    $canonical = null;
    if (isset($snapshot['unified_content']) && is_array($snapshot['unified_content'])) {
        $canonical = array_intersect_key($snapshot['unified_content'], array_flip([
            'schema', 'records', 'relations', 'versions', 'aliases',
        ]));
    }
    $model = null;
    if (isset($snapshot['editorial_model']) && is_array($snapshot['editorial_model'])) {
        $model = array_intersect_key($snapshot['editorial_model'], array_flip([
            'types', 'blocks', 'gone_paths',
        ]));
    }
    return [
        'format' => EDITORIAL_RECOVERY_FORMAT,
        'restore_compatible' => false,
        'validated_for_restore' => false,
        'exported_at' => gmdate('c'),
        'source_storage' => $store->backupStorageName(),
        'site_name' => $store->name(),
        'native_inventory' => $native,
        'canonical_inventory' => $canonical,
        'editorial_model' => $model,
    ];
}

/** Encode the complete document before committing download headers. */
function editorialRecoveryJson(\StarterStorage $store): string
{
    return json_encode(editorialRecoveryInventory($store),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Show a conservative diagnosis to the authenticated editor, without exception
 * messages (they may contain private paths, records or connection details).
 */
function exportFailureMessage(\Throwable $error, bool $recovery = false): string
{
    $reason = match (true) {
        $error instanceof BackupValidationException => 'Die Sicherungsprüfung meldet einen ungültigen oder unvollständigen Datenstand.',
        $error instanceof BackupFileException => 'Die Sicherungsdatei konnte nicht erstellt werden. ZIP-Unterstützung, Dateilimits und privaten Speicher prüfen.',
        $error instanceof \JsonException => 'Die Daten konnten nicht als JSON ausgegeben werden.',
        $error instanceof \PDOException, $error instanceof \StorageException => 'Der Zugriff auf gespeicherte Daten oder Dateien ist fehlgeschlagen.',
        default => 'Die Datenerstellung ist fehlgeschlagen.',
    };
    // Only the classification, not the exception message or a stack trace.
    error_log('CMS-06 ' . ($recovery ? 'Redaktionsdaten-Rettungsinventar' : 'Sicherungsexport') .
        ': ' . get_class($error));
    if ($recovery) {
        return 'Redaktionsdaten-Rettungsinventar konnte nicht erstellt werden. ' . $reason .
            ' Eine separate konsistente Serversicherung bereithalten. Es wurden keine Inhalte geändert.';
    }
    return 'Sicherung konnte nicht erstellt werden. ' . $reason .
        ' Das Redaktionsdaten-Rettungsinventar enthält ausschließlich Daten und Medienmetadaten für den Abgleich, keine wiederherstellbare Vollsicherung. Es wurden keine Inhalte geändert.';
}

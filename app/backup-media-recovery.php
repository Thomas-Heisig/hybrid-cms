<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/backup-zip.php';

const MEDIA_RECOVERY_FORMAT = 'hybrid-cms-media-recovery-v1';
const MEDIA_RECOVERY_MAX_FILES = 50;
const MEDIA_RECOVERY_MAX_BYTES = 134217728; // 128 MiB of staged file bytes.

/** A sorted inventory of current, non-deleted native media paths only. */
function mediaRecoveryPlan(\StarterStorage $store): array
{
    $raw = $store->mediaState();
    $state = is_array($raw) ? \HybridCms\Media\normalizeState($raw) : ['items'=>[],'revision'=>0];
    $paths = [];
    foreach ($state['items'] as $item) {
        if (!$item['deleted']) {
            foreach (\HybridCms\Media\itemFilePaths($item) as $path) {
                $paths[$path] = true;
            }
        }
    }
    $paths = array_keys($paths);
    sort($paths, SORT_STRING);
    return [
        'paths'=>$paths,
        'fingerprint'=>hash('sha256', json_encode([$state['revision'], $paths], JSON_THROW_ON_ERROR)),
    ];
}

/**
 * Resolve an allowlisted, private media path, never a URL or arbitrary input.
 * The native storage layout is shared by JSON, SQLite and MariaDB.
 */
function recoveryMediaPath(string $relative): array
{
    $parts = \HybridCms\Media\mediaFilePathParts($relative);
    $private = realpath(\starterPrivate());
    if ($parts === null || !is_string($private)) {
        return ['status'=>'unsafe'];
    }
    $path = $private;
    foreach (['media', $parts[0], $parts[1]] as $part) {
        $path .= DIRECTORY_SEPARATOR . $part;
        clearstatcache(true, $path);
        if (is_link($path)) { return ['status'=>'unsafe']; }
        if (!file_exists($path)) { return ['status'=>'missing']; }
        if (realpath($path) !== $path) { return ['status'=>'unsafe']; }
    }
    if (!is_file($path)) { return ['status'=>'unsafe']; }
    return ['status'=>'available','file'=>$path];
}

/** Copy one bounded native file to private staging, then hash the staged bytes. */
function stageRecoveryMedia(string $relative, string $spool, int $remaining): array
{
    $resolved = recoveryMediaPath($relative);
    if ($resolved['status'] !== 'available') { return ['status'=>$resolved['status']]; }
    $input = @fopen($resolved['file'], 'rb');
    if ($input === false) { return ['status'=>'unreadable']; }
    try {
        $stat = fstat($input);
        $confirmed = recoveryMediaPath($relative);
        $current = isset($confirmed['file']) ? @lstat($confirmed['file']) : false;
        if (!is_array($stat) || !is_array($current) ||
            ($stat['mode'] & 0170000) !== 0100000 ||
            $stat['ino'] !== $current['ino'] || $stat['dev'] !== $current['dev']) {
            return ['status'=>'unsafe'];
        }
        $size = $stat['size'];
        if (!is_int($size) || $size < 0 || $size > MEDIA_RECOVERY_MAX_BYTES) {
            return ['status'=>'file_limit','size'=>$size];
        }
        if ($size > $remaining) { return ['status'=>'batch_limit','size'=>$size]; }
        return copyRecoveryMedia($input, $spool, $size);
    } finally {
        fclose($input);
    }
}

function copyRecoveryMedia($input, string $spool, int $size): array
{
    $output = @fopen($spool, 'xb');
    if ($output === false) { return ['status'=>'staging_error','size'=>$size]; }
    try {
        $copied = @stream_copy_to_stream($input, $output, $size + 1);
        $after = fstat($input);
        if ($copied !== $size || !is_array($after) || $after['size'] !== $size || !fflush($output)) {
            return ['status'=>'read_error','size'=>$size];
        }
    } finally {
        fclose($output);
    }
    $hash = @hash_file('sha256', $spool);
    if (!is_string($hash)) { return ['status'=>'read_error','size'=>$size]; }
    return ['status'=>'exported','size'=>$size,'sha256'=>$hash];
}

function mediaRecoverySelection(array $post): array
{
    $offset = filter_var($post['media_recovery_offset'] ?? null, FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>0]]);
    $count = filter_var($post['media_recovery_count'] ?? null, FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1,'max_range'=>MEDIA_RECOVERY_MAX_FILES]]);
    $fingerprint = $post['media_recovery_fingerprint'] ?? null;
    if (!is_int($offset) || !is_int($count) || !is_string($fingerprint) ||
        preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) !== 1) {
        throw new \InvalidArgumentException('Ungültiger Rettungsbereich.');
    }
    return [$offset,$count,$fingerprint];
}

/**
 * A private, independent ZIP package. Never valid input for the restore API.
 * No contact, plugin, configuration or credential state is read or included.
 */
function createMediaRecovery(\StarterStorage $store, array $post): string
{
    [$offset,$count,$expected] = mediaRecoverySelection($post);
    $plan = mediaRecoveryPlan($store);
    $total = count($plan['paths']);
    if (!hash_equals($expected, $plan['fingerprint']) || ($total === 0 ? $offset !== 0 : $offset >= $total)) {
        throw new \InvalidArgumentException('Medienbestand wurde geändert oder Abschnitt liegt außerhalb des Bestands.');
    }
    if (!class_exists(\ZipArchive::class)) {
        throw new BackupFileException('ZIP-Unterstützung fehlt.');
    }
    // Reserve only what is required as each file is staged. No full-library read.
    $archive = tempnam(\starterPrivate(), 'cms-media-recovery-');
    if (!is_string($archive) || !zipPathMatches(realpath(dirname($archive)), (string)realpath(\starterPrivate()))) {
        if (is_string($archive) && is_file($archive)) { @unlink($archive); }
        throw new BackupFileException('Privater ZIP-Speicher fehlt.');
    }
    $stage = null;
    $zip = new \ZipArchive();
    $opened = false;
    $complete = false;
    try {
        $stage = createZipStageDirectory();
        if ($zip->open($archive, \ZipArchive::CREATE|\ZipArchive::OVERWRITE) !== true) {
            throw new BackupFileException('Medienrettungs-ZIP konnte nicht geöffnet werden.');
        }
        $opened = true;
        $manifest = writeMediaRecoveryBatch($zip, $stage, $plan, $offset, $count);
        if (!$zip->addFromString('media-recovery-manifest.json', json_encode($manifest,
            JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))) {
            throw new BackupFileException('Rettungsinventar konnte nicht geschrieben werden.');
        }
        $closed = $zip->close();
        $opened = false;
        if (!$closed) { throw new BackupFileException('Medienrettungs-ZIP konnte nicht abgeschlossen werden.'); }
        $complete = true;
        return $archive;
    } finally {
        if ($opened) { $zip->close(); }
        if ($stage !== null) {
            try { removeZipStageDirectory($stage); }
            catch (\Throwable) { error_log('CMS-06 Medienrettung: private Zwischendateien noch vorhanden.'); }
        }
        if (!$complete && is_file($archive) && !@unlink($archive)) {
            error_log('CMS-06 Medienrettung: unvollständiges privates ZIP konnte nicht gelöscht werden.');
        }
    }
}

function writeMediaRecoveryBatch(\ZipArchive $zip, string $stage, array $plan, int $offset, int $count): array
{
    $files = [];
    $bytes = 0;
    $next = $offset;
    foreach (array_slice($plan['paths'], $offset, $count) as $path) {
        $spool = $stage . DIRECTORY_SEPARATOR . 'entry-' . $next;
        // Space for both the staged bytes and the ZIP, plus a small reserve.
        $free = @disk_free_space($stage);
        $remaining = is_float($free) ? min(MEDIA_RECOVERY_MAX_BYTES - $bytes,
            (int)min(MEDIA_RECOVERY_MAX_BYTES, max(0, floor(($free - ZIP_BACKUP_DISK_RESERVE_BYTES - $bytes) / 2)))) : 0;
        $entry = stageRecoveryMedia($path, $spool, $remaining);
        if ($entry['status'] === 'batch_limit' && $next > $offset) { break; }
        if ($entry['status'] === 'batch_limit') { $entry['status'] = 'disk_limit'; }
        if ($entry['status'] === 'exported') {
            if (!$zip->addFile($spool, $path) || !$zip->setCompressionName($path, \ZipArchive::CM_STORE)) {
                throw new BackupFileException('Eine Rettungsdatei konnte nicht zum ZIP hinzugefügt werden.');
            }
            $bytes += $entry['size'];
        }
        $files[] = array_replace(['path'=>$path,'size'=>null,'sha256'=>null], $entry);
        $next++;
    }
    return [
        'format'=>MEDIA_RECOVERY_FORMAT,'restore_compatible'=>false,'validated_for_restore'=>false,
        'exported_at'=>gmdate('c'),'inventory_fingerprint'=>$plan['fingerprint'],
        'total_paths'=>count($plan['paths']),'offset'=>$offset,'requested_count'=>$count,
        'next_offset'=>$next < count($plan['paths']) ? $next : null,
        'exported_bytes'=>$bytes,'files'=>$files,
    ];
}

// Readability probe only: never copy, hash, stage, transmit or modify media bytes.
// A successful first-byte read is NOT evidence that the whole file is intact.
function inspectRecoveryMedia(string $relative): array
{
    $resolved = recoveryMediaPath($relative);
    if ($resolved['status'] !== 'available') { return ['status'=>$resolved['status'], 'size'=>null]; }
    $input = @fopen($resolved['file'], 'rb');
    if ($input === false) { return ['status'=>'unreadable','size'=>null]; }
    try {
        $stat = fstat($input);
        $confirmed = recoveryMediaPath($relative);
        $current = isset($confirmed['file']) ? @lstat($confirmed['file']) : false;
        if (!is_array($stat) || !is_array($current) || ($stat['mode'] & 0170000) !== 0100000
            || $stat['ino'] !== $current['ino'] || $stat['dev'] !== $current['dev']) {
            return ['status'=>'unsafe','size'=>null];
        }
        $size = $stat['size'];
        if (!is_int($size) || $size < 0) { return ['status'=>'read_error','size'=>null]; }
        if ($size > 0) {
            $probe = @fread($input, 1);
            if (!is_string($probe) || strlen($probe) !== 1) { return ['status'=>'read_error','size'=>$size]; }
        }
        $after = fstat($input);
        if (!is_array($after) || $after['size'] !== $size || $after['mtime'] !== $stat['mtime']
            || $after['ctime'] !== $stat['ctime']) {
            return ['status'=>'changed_during_probe','size'=>null];
        }
        return ['status'=>'probe_ok','size'=>$size];
    } finally { fclose($input); }
}

/** Fixed-plan, owner-only diagnostics without ZIP, staging, or a full media read. */
function mediaInspectionJson(\StarterStorage $store, array $post): string
{
    [$offset,$count,$expected] = mediaRecoverySelection($post);
    $plan = mediaRecoveryPlan($store);
    $total = count($plan['paths']);
    if (!hash_equals($expected, $plan['fingerprint']) || ($total === 0 ? $offset !== 0 : $offset >= $total)) {
        throw new \InvalidArgumentException('Medienbestand wurde geändert oder Abschnitt liegt außerhalb des Bestands.');
    }
    $files = [];
    foreach (array_slice($plan['paths'], $offset, $count) as $path) {
        $files[] = ['path'=>$path] + inspectRecoveryMedia($path);
    }
    if (!hash_equals($expected, mediaRecoveryPlan($store)['fingerprint'])) {
        throw new \InvalidArgumentException('Medienbestand wurde inzwischen geändert.');
    }
    $next = $offset + count($files);
    return json_encode([
        'format'=>'hybrid-cms-media-inspection-v1','restore_compatible'=>false,'validated_for_restore'=>false,
        'full_bytes_verified'=>false,'exported_at'=>gmdate('c'),'inventory_fingerprint'=>$expected,
        'total_paths'=>$total,'offset'=>$offset,'requested_count'=>$count,
        'next_offset'=>$next < $total ? $next : null,'files'=>$files,
    ], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}

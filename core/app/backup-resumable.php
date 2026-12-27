<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/backup-zip.php';

const RESUMABLE_DEFAULT_CHUNK_BYTES = 1_048_576;
const RESUMABLE_MAX_CHUNK_BYTES = 4_194_304;
const RESUMABLE_TTL_SECONDS = 7200;

function resumableChunkBytes(): int
{
    $configured = getenv('CMS_BACKUP_CHUNK_BYTES');
    if (!is_string($configured) || !preg_match('/\A[0-9]{5,7}\z/D', $configured)) {
        return RESUMABLE_DEFAULT_CHUNK_BYTES;
    }
    return max(65536, min(RESUMABLE_MAX_CHUNK_BYTES, (int)$configured));
}

/** The one installation-wide slot bounds the pending upload disk usage. */
function withResumableLock(callable $operation): mixed
{
    $lock = \starterPrivateFile('backup-reception.lock');
    $mask = umask(0077);
    try { $handle = fopen($lock, 'c+b'); } finally { umask($mask); }
    if ($handle === false) { throw new BackupFileException('Die private Upload-Sperre ist nicht verfügbar.'); }
    try {
        if (!flock($handle, LOCK_EX)) { throw new BackupFileException('Die private Upload-Sperre ist belegt.'); }
        return $operation();
    } finally { fclose($handle); }
}

function resumableState(): ?array
{
    $statePath = \starterPrivateFile('.backup-reception.json');
    $part = \starterPrivateFile('.backup-reception.part');
    if (!is_file($statePath)) {
        if (is_file($part)) { discardResumable(); }
        return null;
    }
    $state = \starterReadJson($statePath, 2048);
    if (!is_array($state) || !is_string($state['owner'] ?? null) || !is_string($state['key'] ?? null) ||
        !is_int($state['size'] ?? null) || !is_int($state['touched'] ?? null)) {
        throw new BackupFileException('Die private Upload-Zwischenablage ist ungültig.');
    }
    if ($state['touched'] < time() - RESUMABLE_TTL_SECONDS) {
        discardResumable();
        return null;
    }
    clearstatcache(true, $part);
    $offset = is_file($part) ? filesize($part) : false;
    if (!is_int($offset) || $offset < 0 || $offset > $state['size']) {
        throw new BackupFileException('Ein gespeicherter Upload ist unvollständig. Bitte im Wartungsfenster prüfen.');
    }
    return $state + ['offset'=>$offset];
}

function saveResumableState(array $state): void
{
    unset($state['offset']);
    $state['touched'] = time();
    \starterAtomicJson(\starterPrivateFile('.backup-reception.json'), $state);
}

function discardResumable(): void
{
    foreach (['.backup-reception.part', '.backup-reception.json'] as $name) {
        $path = \starterPrivateFile($name);
        if (is_file($path) && !unlink($path)) {
            throw new BackupFileException('Die private Upload-Zwischenablage konnte nicht entfernt werden.');
        }
    }
}

function authorizeResumable(?array $state, string $owner): array
{
    if ($state === null || !hash_equals($state['owner'], $owner)) {
        throw new BackupFileException('Dieser Upload gehört nicht zur aktuellen Anmeldung.');
    }
    return $state;
}

function resumableStatus(string $owner): array
{
    return withResumableLock(static function () use ($owner): array {
        $state = resumableState();
        if ($state === null || !hash_equals($state['owner'], $owner)) {
            return ['active'=>false, 'busy'=>$state !== null];
        }
        return resumableProgress($state);
    });
}

function resumableProgress(array $state): array
{
    return [
        'active'=>true, 'offset'=>$state['offset'], 'size'=>$state['size'],
        'complete'=>$state['offset'] === $state['size'], 'chunk_bytes'=>resumableChunkBytes(),
    ];
}

function startResumable(string $owner, string $key, int $size): array
{
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $key) || $size < 1 || $size > zipBackupTotalLimit()) {
        throw new BackupFileException('ZIP-Dateigröße oder Dateikennung ungültig. Bitte Speicherprofil und Dateigröße prüfen.');
    }
    return withResumableLock(static function () use ($owner, $key, $size): array {
        $state = resumableState();
        if ($state !== null) {
            $state = authorizeResumable($state, $owner);
            if ($state['size'] !== $size || !hash_equals($state['key'], $key)) {
                throw new BackupFileException('Bitte dieselbe ZIP-Datei wählen oder den laufenden Upload verwerfen.');
            }
            ensureZipDiskSpace($size - $state['offset']);
            saveResumableState($state);
            return resumableProgress($state);
        }
        ensureZipDiskSpace($size);
        $mask = umask(0077);
        try { $file = fopen(\starterPrivateFile('.backup-reception.part'), 'xb'); } finally { umask($mask); }
        if ($file === false) { throw new BackupFileException('Die private ZIP-Zwischendatei konnte nicht angelegt werden.'); }
        fclose($file);
        $state = ['owner'=>$owner, 'key'=>$key, 'size'=>$size, 'offset'=>0];
        try { saveResumableState($state); }
        catch (\Throwable $error) { discardResumable(); throw $error; }
        return resumableProgress($state);
    });
}

/** Read one bounded raw request directly to disk, not into a PHP string. */
function appendResumable(string $owner, string $key, int $offset, int $length, $input): array
{
    if ($offset < 0 || $length < 1 || $length > resumableChunkBytes() || !is_resource($input)) {
        throw new BackupFileException('Ungültiger ZIP-Abschnitt.');
    }
    return withResumableLock(static function () use ($owner, $key, $offset, $length, $input): array {
        $state = authorizeResumable(resumableState(), $owner);
        if (!hash_equals($state['key'], $key)) { throw new BackupFileException('Die Datei gehört nicht zum aktuellen ZIP-Upload.'); }
        if ($offset !== $state['offset']) {
            return resumableProgress($state); // Lost response: authoritative offset allows safe retry.
        }
        if ($length > $state['size'] - $offset) { throw new BackupFileException('ZIP-Abschnitt überschreitet die angekündigte Größe.'); }
        ensureZipDiskSpace($length);
        $path = \starterPrivateFile('.backup-reception.part');
        $output = fopen($path, 'r+b');
        if ($output === false) { throw new BackupFileException('Die private ZIP-Zwischenablage ist nicht schreibbar.'); }
        try {
            if (fseek($output, $offset) !== 0) { throw new BackupFileException('ZIP-Abschnitt kann nicht positioniert werden.'); }
            if (stream_copy_to_stream($input, $output, $length) !== $length ||
                fread($input, 1) !== '' || !fflush($output)) {
                if (!ftruncate($output, $offset) || !fflush($output)) {
                    throw new BackupFileException('Unvollständiger ZIP-Abschnitt konnte nicht zurückgenommen werden.');
                }
                throw new BackupFileException('ZIP-Abschnitt unvollständig. Bitte Upload fortsetzen.');
            }
        } finally { fclose($output); }
        $state['offset'] += $length;
        saveResumableState($state);
        return resumableProgress($state);
    });
}

function cancelResumable(string $owner): array
{
    return withResumableLock(static function () use ($owner): array {
        $state = resumableState();
        if ($state !== null) { authorizeResumable($state, $owner); discardResumable(); }
        return ['active'=>false, 'busy'=>false];
    });
}

/** Promote exactly the bytes accepted; the normal ZIP verifier still approves or rejects the archive. */
function sealResumable(string $owner): array
{
    return withResumableLock(static function () use ($owner): array {
        $state = authorizeResumable(resumableState(), $owner);
        if ($state['offset'] !== $state['size'] || $state['size'] > zipBackupTotalLimit()) {
            throw new BackupFileException('Zuerst die ZIP-Datei vollständig hochladen.');
        }
        $part = \starterPrivateFile('.backup-reception.part');
        $handle = fopen($part, 'r+b');
        if ($handle === false) { throw new BackupFileException('ZIP-Zwischendatei fehlt.'); }
        try {
            if (!fsync($handle)) { throw new BackupFileException('ZIP-Zwischendatei konnte nicht gesichert werden.'); }
        } finally { fclose($handle); }
        $hash = hash_file('sha256', $part);
        if (!is_string($hash)) { throw new BackupFileException('ZIP-Integrität konnte nicht ermittelt werden.'); }
        $path = \starterPrivateFile('cms-backup-upload-' . bin2hex(random_bytes(16)) . '.zip');
        if (!rename($part, $path)) { throw new BackupFileException('ZIP konnte nicht zur Prüfung bereitgestellt werden.'); }
        try { discardResumable(); }
        catch (\Throwable $error) {
            if (!rename($path, $part)) { error_log('CMS-06: versiegelte ZIP-Datei verblieb privat.'); }
            throw $error;
        }
        return ['path'=>$path, 'size'=>$state['size'], 'sha256'=>$hash];
    });
}


function resumableSessionOwner(): string
{
    if (!is_string($_SESSION['cms06_resume_owner'] ?? null)) {
        $_SESSION['cms06_resume_owner'] = bin2hex(random_bytes(32));
    }
    return hash('sha256', $_SESSION['cms06_resume_owner']);
}

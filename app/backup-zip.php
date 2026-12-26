<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/backup.php';

const ZIP_BACKUP_FORMAT = 'hybrid-cms-complete-backup';
const ZIP_BACKUP_VERSION = 1;
const ZIP_BACKUP_MAX_ARCHIVE_BYTES = 268435456;
const ZIP_BACKUP_MAX_UNCOMPRESSED_BYTES = 268435456;
const ZIP_BACKUP_MAX_BACKUP_JSON_BYTES = 67108864;
const ZIP_BACKUP_MAX_MANIFEST_BYTES = 8388608;
const ZIP_BACKUP_MAX_ENTRY_BYTES = 33554432;
const ZIP_BACKUP_MAX_ENTRIES = 10002;
const ZIP_BACKUP_ARCHIVE_MAX_ARCHIVE_BYTES = 1_200_000_000;
const ZIP_BACKUP_LARGE_MAX_ARCHIVE_BYTES = 2_100_000_000;
const ZIP_BACKUP_DISK_RESERVE_BYTES = 16_777_216;
const ZIP_BACKUP_FULL_SCOPE = [
    'contents'=>true,'drafts'=>true,'versions'=>true,'relations'=>true,'redirects'=>true,'settings'=>true,
];

function zipBackupTotalLimit(): int
{
    return match (\HybridCms\Media\libraryLimit()) {
        \HybridCms\Media\MAX_ARCHIVE_LIBRARY_BYTES => ZIP_BACKUP_ARCHIVE_MAX_ARCHIVE_BYTES,
        \HybridCms\Media\MAX_LARGE_ARCHIVE_LIBRARY_BYTES => ZIP_BACKUP_LARGE_MAX_ARCHIVE_BYTES,
        default => ZIP_BACKUP_MAX_ARCHIVE_BYTES,
    };
}

function zipBackupEntryLimit(): int
{
    // The current core exposes profile-aware upload limits. A legacy site
    // media implementation retains its existing bound, not an unbounded
    // compatibility default. Aggregate ZIP/library quotas still apply.
    $mediaLimit = function_exists('HybridCms\\Media\\uploadLimit')
        ? \HybridCms\Media\uploadLimit() : \HybridCms\Media\MAX_UPLOAD_BYTES;
    return max(ZIP_BACKUP_MAX_ENTRY_BYTES, $mediaLimit);
}

function assertZipMediaReadBudget(int $bytes): void
{
    // Do not read an oversized file into memory before checking its length.
    // The newer media core owns the large-transfer policy; for older sites
    // use the same finite memory budget, never a permissive fallback.
    if ($bytes <= 8 * 1024 * 1024) { return; }
    if (function_exists('HybridCms\\Media\\assertLargeTransferMemory')) {
        \HybridCms\Media\assertLargeTransferMemory($bytes);
        return;
    }
    $limit = \HybridCms\Media\configuredMemoryLimit();
    if ($limit === null || $limit < 512 * 1024 * 1024 ||
        $limit - memory_get_usage(true) < 2 * $bytes + 64 * 1024 * 1024) {
        throw new BackupFileException('Für große Mediendateien ist ein endliches PHP-memory_limit von mindestens 512 MiB und genügend freier Arbeitsspeicher erforderlich.');
    }
}

function ensureZipDiskSpace(int $bytes): void
{
    $available = disk_free_space(\starterPrivate());
    if (!is_float($available) || $available < $bytes + ZIP_BACKUP_DISK_RESERVE_BYTES) {
        throw new BackupFileException('Nicht genügend freier privater Speicherplatz für die ZIP-Sicherung.');
    }
}

function createZipBackup(\StarterStorage $store): string
{
    if (!class_exists(\ZipArchive::class)) {
        throw new BackupFileException('Die PHP-Erweiterung ZIP ist nicht aktiviert.');
    }
    $snapshot = canonicalBackupData($store->exportSnapshot());
    if (($snapshot['plugin_state'] ?? []) === [] && is_file(\HybridCms\Plugins\stateFile())) {
        throw new BackupValidationException('Bitte vor der vollständigen Sicherung bin/migrate-plugins.php ausführen.');
    }
    $backup = [
        'schema_version'=>isset($snapshot['media_state']) ? SCHEMA_VERSION : (isset($snapshot['structured_versions']) ? 2 : 1),
        'exported_at'=>gmdate('c'),
        'source_storage'=>$store->backupStorageName(),
        'scope'=>ZIP_BACKUP_FULL_SCOPE,
        'settings'=>['site_name'=>$store->name()],
        'data'=>$snapshot,
    ];
    $backup['counts'] = assertValidBackup($backup, true)['counts'];
    $backupJson = json_encode($backup, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    if (strlen($backupJson) > ZIP_BACKUP_MAX_BACKUP_JSON_BYTES) {
        throw new BackupFileException('Die CMS-Metadaten überschreiten das ZIP-Backup-Limit.');
    }

    $temporary = tempnam(\starterPrivate(), 'cms-backup-');
    if (!is_string($temporary) || realpath(dirname($temporary)) !== realpath(\starterPrivate())) {
        if (is_string($temporary) && is_file($temporary)) { unlink($temporary); }
        throw new BackupFileException('Eine private ZIP-Sicherungsdatei konnte nicht angelegt werden.');
    }
    $zip = new \ZipArchive();
    $opened = false;
    $stage = null;
    try {
        $status = $zip->open($temporary, \ZipArchive::OVERWRITE|\ZipArchive::CREATE);
        if ($status !== true) { throw new BackupFileException('Die ZIP-Sicherung konnte nicht geöffnet werden.'); }
        $opened = true;
        if (!$zip->addFromString('backup.json', $backupJson)) {
            throw new BackupFileException('CMS-Metadaten konnten nicht in das ZIP geschrieben werden.');
        }
        $files = [];
        $totalBytes = 0;
        if (isset($snapshot['media_state'])) {
            $mediaState = \HybridCms\Media\normalizeState($snapshot['media_state']);
            $libraryBytes = \HybridCms\Media\currentLibraryBytes($store, $mediaState);
            ensureZipDiskSpace($libraryBytes * 2 + strlen($backupJson) * 2);
            $stage = createZipStageDirectory();
            foreach ($mediaState['items'] as $item) {
                if ($item['deleted']) { continue; }
                foreach (\HybridCms\Media\itemFilePaths($item) as $path) {
                    if (count($files) >= ZIP_BACKUP_MAX_ENTRIES - 2) {
                        throw new BackupFileException('Die Medienbibliothek enthält zu viele einzelne ZIP-Dateien.');
                    }
                    $size = $store->mediaFileSize($path);
                    if ($size < 1 || $size > zipBackupEntryLimit()) {
                        throw new BackupFileException('Eine Mediendatei überschreitet das ZIP-Einzeldateilimit.');
                    }
                    if ($totalBytes > \HybridCms\Media\libraryLimit() - $size ||
                        $totalBytes + $size + strlen($backupJson) > zipBackupTotalLimit()) {
                        throw new BackupFileException('CMS-09-Dateien überschreiten das ZIP-Backup-Limit.');
                    }
                    assertZipMediaReadBudget($size);
                    $bytes = $store->readMediaFile($path);
                    if (strlen($bytes) !== $size) {
                        throw new BackupFileException('CMS-09-Dateien überschreiten das ZIP-Backup-Limit.');
                    }
                    // ZipArchive holds addFromString payloads until close; spool each bounded file to disk instead.
                    $spool = $stage . DIRECTORY_SEPARATOR . 'entry-' . count($files);
                    if (file_put_contents($spool, $bytes, LOCK_EX) !== $size || !$zip->addFile($spool, $path)) {
                        throw new BackupFileException('Eine CMS-09-Datei konnte nicht in das ZIP geschrieben werden.');
                    }
                    $files[] = ['path'=>$path,'size'=>$size,'sha256'=>hash('sha256', $bytes)];
                    $totalBytes += $size;
                    unset($bytes);
                }
            }
        }
        $manifest = [
            'format'=>ZIP_BACKUP_FORMAT,
            'version'=>ZIP_BACKUP_VERSION,
            'file_count'=>count($files),
            'total_bytes'=>$totalBytes,
            'files'=>$files,
        ];
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if (strlen($manifestJson) > ZIP_BACKUP_MAX_MANIFEST_BYTES ||
            !$zip->addFromString('manifest.json', $manifestJson)) {
            throw new BackupFileException('Das ZIP-Dateiverzeichnis konnte nicht geschrieben werden.');
        }
        if (!$zip->close()) {
            $opened = false;
            throw new BackupFileException('Die ZIP-Sicherung konnte nicht abgeschlossen werden.');
        }
        $opened = false;
        if (!is_file($temporary) || filesize($temporary) === false ||
            filesize($temporary) > zipBackupTotalLimit()) {
            throw new BackupFileException('Die fertige ZIP-Sicherung überschreitet das Dateilimit.');
        }
        if ($stage !== null) { removeZipStageDirectory($stage); }
        return $temporary;
    } catch (\Throwable $error) {
        if ($opened) { $zip->close(); }
        if ($stage !== null) {
            try { removeZipStageDirectory($stage); }
            catch (\Throwable) { error_log('CMS-06 ZIP-Sicherung: private Zwischendateien noch vorhanden.'); }
        }
        if (is_file($temporary) && !unlink($temporary)) {
            error_log('Unvollständige CMS-06-ZIP-Sicherung konnte nicht entfernt werden.');
        }
        throw $error;
    }
}

function importZipBackup(\StarterStorage $store, string $archivePath, bool $replaceExisting = false, ?string $expectedTarget = null, bool $preserveMediaIdentity = false): array
{
    $staged = stageZipBackup($archivePath);
    $result = null;
    $failure = null;
    try {
        $result = importBackup($store, $staged['backup'], [
            'replace_existing'=>$replaceExisting,
            'external_media_directory'=>$staged['media_directory'],
            'expected_target'=>$expectedTarget,
            'preserve_media_identity'=>$preserveMediaIdentity,
        ]);
    } catch (\Throwable $error) {
        $failure = $error;
    }
    try {
        removeZipStageDirectory($staged['stage_directory']);
    } catch (\Throwable $cleanupError) {
        error_log('CMS-06-ZIP-Zwischenspeicher konnte nicht bereinigt werden: ' .
            get_class($cleanupError) . ': ' . $cleanupError->getMessage());
        if ($failure === null && is_array($result)) {
            $result['cleanup_warnings'][] = 'Der private ZIP-Zwischenspeicher konnte nicht vollständig bereinigt werden.';
        }
    }
    if ($failure !== null) { throw $failure; }
    if (!is_array($result)) { throw new BackupFileException('Die ZIP-Wiederherstellung lieferte kein Ergebnis.'); }
    return $result;
}

function stageZipBackup(string $archivePath): array
{
    if (!class_exists(\ZipArchive::class)) {
        throw new BackupFileException('Die PHP-Erweiterung ZIP ist nicht aktiviert.');
    }
    $archiveSize = is_file($archivePath) ? filesize($archivePath) : false;
    if (!is_int($archiveSize) || $archiveSize < 1 || $archiveSize > zipBackupTotalLimit()) {
        throw new BackupFileException('Die ZIP-Datei fehlt, ist leer oder überschreitet das Dateilimit.');
    }
    $zip = new \ZipArchive();
    $status = $zip->open($archivePath, \ZipArchive::RDONLY);
    if ($status !== true) { throw new BackupFileException('Die Datei ist kein lesbares CMS-Vollbackup-ZIP.'); }
    $stageDirectory = null;
    try {
        if ($zip->numFiles < 2 || $zip->numFiles > ZIP_BACKUP_MAX_ENTRIES) {
            throw new BackupFileException('Das ZIP enthält eine ungültige Anzahl Dateien.');
        }
        $entries = [];
        $totalUncompressed = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
            $name = is_array($stat) ? ($stat['name'] ?? null) : null;
            $size = is_array($stat) ? ($stat['size'] ?? null) : null;
            if (!is_string($name) || !is_int($size) || $size < 0 ||
                str_contains($name, '\\') || str_starts_with($name, '/') || str_ends_with($name, '/') ||
                isset($entries[$name])) {
                throw new BackupFileException('Das ZIP enthält einen ungültigen oder doppelten Pfad.');
            }
            if (!in_array($name, ['backup.json','manifest.json'], true) &&
                \HybridCms\Media\mediaFilePathParts($name) === null) {
                throw new BackupFileException('Das ZIP enthält einen nicht zugelassenen Dateipfad.');
            }
            if ($name === 'backup.json' && $size > ZIP_BACKUP_MAX_BACKUP_JSON_BYTES) {
                throw new BackupFileException('Die CMS-Metadaten im ZIP sind zu groß.');
            }
            if ($name === 'manifest.json' && ($size < 1 || $size > ZIP_BACKUP_MAX_MANIFEST_BYTES)) {
                throw new BackupFileException('Das ZIP-Dateiverzeichnis ist ungültig oder zu groß.');
            }
            if (str_starts_with($name, 'media/') && ($size < 1 || $size > zipBackupEntryLimit())) {
                throw new BackupFileException('Eine CMS-09-Datei im ZIP ist leer oder zu groß.');
            }
            $totalUncompressed += $size;
            if ($totalUncompressed > zipBackupTotalLimit()) {
                throw new BackupFileException('Das entpackte ZIP überschreitet das Größenlimit.');
            }
            if (method_exists($zip, 'getExternalAttributesIndex')) {
                $operatingSystem = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($index, $operatingSystem, $attributes) &&
                    $operatingSystem === \ZipArchive::OPSYS_UNIX &&
                    (($attributes >> 16) & 0170000) === 0120000) {
                    throw new BackupFileException('Das ZIP darf keine symbolischen Links enthalten.');
                }
            }
            $entries[$name] = $stat;
        }
        if (!isset($entries['backup.json'], $entries['manifest.json'])) {
            throw new BackupFileException('CMS-Metadaten oder ZIP-Dateiverzeichnis fehlen.');
        }
        $backupJson = readZipEntryBounded($zip, 'backup.json', $entries['backup.json']['size']);
        $manifestJson = readZipEntryBounded($zip, 'manifest.json', $entries['manifest.json']['size']);
        assertArchiveJsonSize($backupJson);
        try {
            $backup = json_decode($backupJson, true, 64, JSON_THROW_ON_ERROR);
            $manifest = json_decode($manifestJson, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new BackupFileException('CMS-Metadaten oder ZIP-Dateiverzeichnis enthalten ungültiges JSON.', 0, $error);
        }
        if (!is_array($backup) || !is_array($manifest) ||
            ($manifest['format'] ?? null) !== ZIP_BACKUP_FORMAT ||
            ($manifest['version'] ?? null) !== ZIP_BACKUP_VERSION ||
            !is_int($manifest['file_count'] ?? null) || !is_int($manifest['total_bytes'] ?? null) ||
            !is_array($manifest['files'] ?? null) || !array_is_list($manifest['files']) ||
            array_diff(array_keys($manifest), ['format','version','file_count','total_bytes','files']) !== []) {
            throw new BackupFileException('Das ZIP-Dateiverzeichnis hat ein unbekanntes Format.');
        }
        if (!is_array($backup['scope'] ?? null) ||
            count($backup['scope']) !== count(ZIP_BACKUP_FULL_SCOPE) ||
            array_diff_key(ZIP_BACKUP_FULL_SCOPE, $backup['scope']) !== [] ||
            count(array_filter($backup['scope'], static fn ($value): bool => $value === true)) !== count(ZIP_BACKUP_FULL_SCOPE)) {
            throw new BackupValidationException('ZIP-Wiederherstellung benötigt eine vollständige CMS-Sicherung.');
        }
        assertValidBackup($backup, true);
        $expectedPaths = [];
        $mediaState = $backup['data']['media_state'] ?? null;
        if (is_array($mediaState)) {
            foreach (\HybridCms\Media\normalizeState($mediaState)['items'] as $item) {
                if ($item['deleted']) { continue; }
                foreach (\HybridCms\Media\itemFilePaths($item) as $path) {
                    $expectedPaths[$path] = true;
                }
            }
        }
        if (count($manifest['files']) !== count($expectedPaths) ||
            $manifest['file_count'] !== count($manifest['files'])) {
            throw new BackupFileException('Das ZIP enthält nicht alle CMS-09-Dateien.');
        }
        $fileMetadata = [];
        $mediaBytes = 0;
        foreach ($manifest['files'] as $file) {
            if (!is_array($file) || array_diff(array_keys($file), ['path','size','sha256']) !== [] ||
                count($file) !== 3 || !is_string($file['path'] ?? null) ||
                !isset($expectedPaths[$file['path']]) || isset($fileMetadata[$file['path']]) ||
                !is_int($file['size'] ?? null) || $file['size'] < 1 ||
                $file['size'] > zipBackupEntryLimit() ||
                !is_string($file['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256'])) {
                throw new BackupFileException('Das ZIP-Dateiverzeichnis enthält einen ungültigen Eintrag.');
            }
            $stat = $entries[$file['path']] ?? null;
            if (!is_array($stat) || $stat['size'] !== $file['size']) {
                throw new BackupFileException('Eine CMS-09-Datei fehlt oder hat eine unerwartete Größe.');
            }
            $mediaBytes += $file['size'];
            if ($mediaBytes > \HybridCms\Media\libraryLimit()) {
                throw new BackupFileException('Das ZIP überschreitet das konfigurierte CMS-09-Medienlimit.');
            }
            $fileMetadata[$file['path']] = $file;
        }
        if (array_diff_key($expectedPaths, $fileMetadata) !== [] ||
            array_diff_key($fileMetadata, $expectedPaths) !== [] ||
            $manifest['total_bytes'] !== $mediaBytes ||
            count($entries) !== count($fileMetadata) + 2) {
            throw new BackupFileException('Das ZIP-Dateiverzeichnis passt nicht zum Sicherungsbestand.');
        }

        // Staging plus native restore's new private media files may coexist until commit.
        ensureZipDiskSpace($mediaBytes * 2);
        $stageDirectory = createZipStageDirectory();
        $stageMediaDirectory = $stageDirectory . DIRECTORY_SEPARATOR . 'media';
        if (!mkdir($stageMediaDirectory, 0700) || is_link($stageMediaDirectory)) {
            throw new BackupFileException('Der private ZIP-Zwischenspeicher konnte nicht angelegt werden.');
        }
        foreach ($fileMetadata as $path => $metadata) {
            [$unused, $storageKey, $filename] = explode('/', $path, 3);
            $destinationDirectory = $stageMediaDirectory . DIRECTORY_SEPARATOR . $storageKey;
            if (!is_dir($destinationDirectory) &&
                (!mkdir($destinationDirectory, 0700) || is_link($destinationDirectory))) {
                throw new BackupFileException('Ein privater ZIP-Medienordner konnte nicht angelegt werden.');
            }
            if (realpath($destinationDirectory) !== $destinationDirectory) {
                throw new BackupFileException('Ein privater ZIP-Medienordner ist unsicher.');
            }
            $destination = $destinationDirectory . DIRECTORY_SEPARATOR . $filename;
            extractZipEntry($zip, $path, $destination, $metadata);
        }
        if (!$zip->close()) { throw new BackupFileException('Das ZIP konnte nicht vollständig gelesen werden.'); }
        return [
            'backup'=>$backup,
            'stage_directory'=>$stageDirectory,
            'media_directory'=>$stageMediaDirectory,
        ];
    } catch (\Throwable $error) {
        $zip->close();
        if (is_string($stageDirectory)) { removeZipStageDirectory($stageDirectory); }
        throw $error;
    }
}

function createZipStageDirectory(): string
{
    $private = realpath(\starterPrivate());
    if (!is_string($private)) { throw new BackupFileException('Privater Datenspeicher fehlt.'); }
    $path = $private . DIRECTORY_SEPARATOR . '.cms-backup-stage-' . bin2hex(random_bytes(16));
    $mask = umask(0077);
    try { $created = mkdir($path, 0700); } finally { umask($mask); }
    if (!$created || is_link($path) || realpath($path) !== $path) {
        throw new BackupFileException('Der private ZIP-Zwischenspeicher konnte nicht angelegt werden.');
    }
    return $path;
}

function extractZipEntry(\ZipArchive $zip, string $entryName, string $destination, array $metadata): void
{
    $input = $zip->getStream($entryName);
    if (!is_resource($input)) { throw new BackupFileException('Eine CMS-09-Datei konnte nicht aus dem ZIP gelesen werden.'); }
    $mask = umask(0077);
    try { $output = fopen($destination, 'xb'); } finally { umask($mask); }
    if ($output === false) {
        fclose($input);
        throw new BackupFileException('Eine CMS-09-Datei konnte nicht privat zwischengespeichert werden.');
    }
    $hash = hash_init('sha256');
    $total = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            if ($chunk === false || ($chunk === '' && !feof($input))) {
                throw new BackupFileException('Eine CMS-09-Datei im ZIP ist nicht lesbar.');
            }
            if ($chunk === '') { break; }
            $total += strlen($chunk);
            if ($total > $metadata['size']) { throw new BackupFileException('Eine CMS-09-Datei im ZIP ist zu groß.'); }
            hash_update($hash, $chunk);
            $offset = 0;
            while ($offset < strlen($chunk)) {
                $written = fwrite($output, substr($chunk, $offset));
                if ($written === false || $written === 0) {
                    throw new BackupFileException('Eine CMS-09-Datei konnte nicht vollständig zwischengespeichert werden.');
                }
                $offset += $written;
            }
        }
        if ($total !== $metadata['size'] || !hash_equals($metadata['sha256'], hash_final($hash)) ||
            !fflush($output) || !fsync($output)) {
            throw new BackupFileException('Eine CMS-09-Datei im ZIP ist beschädigt oder verändert.');
        }
    } catch (\Throwable $error) {
        fclose($input);
        fclose($output);
        if (is_file($destination) && !unlink($destination)) {
            error_log('Beschädigte CMS-09-ZIP-Zwischendatei konnte nicht entfernt werden.');
        }
        throw $error;
    }
    fclose($input);
    fclose($output);
}

function removeZipStageDirectory(string $directory): void
{
    if (is_link($directory) || !is_dir($directory)) { return; }
    $private = realpath(\starterPrivate());
    $real = realpath($directory);
    if (!is_string($private) || !is_string($real) || dirname($real) !== $private ||
        !str_starts_with(basename($real), '.cms-backup-stage-')) {
        throw new BackupFileException('Unsicherer ZIP-Zwischenspeicher konnte nicht bereinigt werden.');
    }
    removeZipStageContents($real);
    if (!rmdir($real)) { throw new BackupFileException('ZIP-Zwischenspeicher konnte nicht entfernt werden.'); }
}

function removeZipStageContents(string $directory): void
{
    $entries = scandir($directory);
    if ($entries === false) { throw new BackupFileException('ZIP-Zwischenspeicher konnte nicht gelesen werden.'); }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') { continue; }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) { throw new BackupFileException('ZIP-Zwischendatei konnte nicht entfernt werden.'); }
        } elseif (is_dir($path)) {
            removeZipStageContents($path);
            if (!rmdir($path)) { throw new BackupFileException('ZIP-Zwischenordner konnte nicht entfernt werden.'); }
        } else {
            throw new BackupFileException('Unbekannter Eintrag im ZIP-Zwischenspeicher.');
        }
    }
}

function readZipEntryBounded(\ZipArchive $zip, string $name, int $expectedSize): string
{
    $stream = $zip->getStream($name);
    if (!is_resource($stream)) { throw new BackupFileException('CMS-Metadaten im ZIP sind unvollständig.'); }
    $raw = '';
    try {
        while (!feof($stream)) {
            $chunk = fread($stream, min(65536, $expectedSize + 1 - strlen($raw)));
            if ($chunk === false || ($chunk === '' && !feof($stream))) {
                throw new BackupFileException('CMS-Metadaten im ZIP sind nicht lesbar.');
            }
            if ($chunk === '') { break; }
            $raw .= $chunk;
            if (strlen($raw) > $expectedSize) {
                throw new BackupFileException('CMS-Metadaten im ZIP überschreiten ihre angegebene Größe.');
            }
        }
    } finally {
        fclose($stream);
    }
    if (strlen($raw) !== $expectedSize) {
        throw new BackupFileException('CMS-Metadaten im ZIP sind unvollständig.');
    }
    return $raw;
}

function saveUploadedZip(string $uploadedPath): array
{
    if (!is_uploaded_file($uploadedPath)) {
        throw new BackupFileException('Der ZIP-Upload wurde vom Server nicht angenommen.');
    }
    $private = realpath(\starterPrivate());
    if (!is_string($private)) { throw new BackupFileException('Privater Datenspeicher fehlt.'); }
    $path = $private . DIRECTORY_SEPARATOR . 'cms-backup-upload-' . bin2hex(random_bytes(16)) . '.zip';
    $mask = umask(0077);
    try { $reserved = fopen($path, 'xb'); } finally { umask($mask); }
    if ($reserved === false || !zipPathMatches(realpath(dirname($path)), $private)) {
        if (is_resource($reserved)) { fclose($reserved); }
        if (is_file($path) && !unlink($path)) { error_log('Ungenutzter privater CMS-06-ZIP-Pfad konnte nicht entfernt werden.'); }
        throw new BackupFileException('Der private ZIP-Uploadspeicher konnte nicht angelegt werden.');
    }
    fclose($reserved);
    if (!move_uploaded_file($uploadedPath, $path)) {
        unlink($path);
        throw new BackupFileException('Die ZIP-Datei konnte nicht privat gespeichert werden.');
    }
    $size = filesize($path);
    $hash = hash_file('sha256', $path);
    if (!is_int($size) || $size < 1 || $size > zipBackupTotalLimit() ||
        !is_string($hash) || !chmod($path, 0600)) {
        if (!unlink($path)) { error_log('Ungültiger CMS-06-ZIP-Upload konnte nicht entfernt werden.'); }
        throw new BackupFileException('Die ZIP-Datei ist leer, zu groß oder konnte nicht sicher gespeichert werden.');
    }
    return ['path'=>$path,'size'=>$size,'sha256'=>$hash];
}

function validateStoredZipBackup(array $reference): array
{
    $path = resolveStoredZipBackup($reference, true);
    $staged = stageZipBackup($path);
    try {
        return [
            'backup'=>$staged['backup'],
            'counts'=>assertValidBackup($staged['backup'], true)['counts'],
        ];
    } finally {
        removeZipStageDirectory($staged['stage_directory']);
    }
}

function importStoredZipBackup(\StarterStorage $store, array $reference, bool $replaceExisting = false, ?string $expectedTarget = null): array
{
    return importZipBackup($store, resolveStoredZipBackup($reference, true), $replaceExisting, $expectedTarget);
}

function removeStoredZipBackup(array $reference): void
{
    $path = resolveStoredZipBackup($reference, false);
    if ($path !== null && is_file($path) && !unlink($path)) {
        throw new BackupFileException('Die gespeicherte ZIP-Datei konnte nicht entfernt werden.');
    }
}

function resolveStoredZipBackup(array $reference, bool $verifyContents): ?string
{
    $private = realpath(\starterPrivate());
    $path = $reference['path'] ?? null;
    if (!is_string($private) || !is_string($path)) {
        throw new BackupFileException('Die gespeicherte ZIP-Sicherung ist nicht verfügbar.');
    }
    if (is_link($path) || !str_starts_with(basename($path), 'cms-backup-upload-')) {
        throw new BackupFileException('Die gespeicherte ZIP-Sicherung hat einen ungültigen Dateinamen.');
    }
    if (!zipPathMatches(realpath(dirname($path)), $private)) {
        throw new BackupFileException('Die gespeicherte ZIP-Sicherung liegt nicht im privaten Datenspeicher.');
    }
    if (!is_file($path) || !zipPathMatches(realpath($path), $path)) {
        throw new BackupFileException('Die gespeicherte ZIP-Sicherungsdatei fehlt.');
    }
    if ($verifyContents) {
        $size = filesize($path);
        $hash = hash_file('sha256', $path);
        if (!is_int($reference['size'] ?? null) || $size !== $reference['size'] ||
            !is_string($reference['sha256'] ?? null) || !is_string($hash) ||
            !hash_equals($reference['sha256'], $hash)) {
            throw new BackupFileException('Die gespeicherte ZIP-Sicherung wurde verändert oder ist beschädigt.');
        }
    }
    return $path;
}

function zipPathMatches(string|false $actual, string $expected): bool
{
    if (!is_string($actual)) { return false; }
    if (DIRECTORY_SEPARATOR === '\\') {
        return strcasecmp(str_replace('/', '\\', $actual), str_replace('/', '\\', $expected)) === 0;
    }
    return $actual === $expected;
}


function rollbackZipPath(): string
{
    return \starterPrivateFile('backup-vor-ersetzung.zip');
}

/** Keep the latest recoverable pre-replacement ZIP outside the web root. */
function importZipWithRollback(\StarterStorage $store, array $reference): array
{
    resolveStoredZipBackup($reference, true);
    $lock = \starterPrivateFile('backup-replacement.lock');
    $mask = umask(0077);
    try { $handle = fopen($lock, 'c+b'); } finally { umask($mask); }
    if ($handle === false) { throw new BackupFileException('Private Wiederherstellungssperre nicht verfügbar.'); }
    try {
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            throw new BackupFileException('Eine andere Wiederherstellung läuft bereits.');
        }
        $snapshot = createZipBackup($store);
        try {
            // Never begin replacement without a retained snapshot that also passes the native verifier.
            $proof = stageZipBackup($snapshot);
            try {
                $expectedTarget = restoreTargetFingerprint($proof['backup']['settings']['site_name'], $proof['backup']['data']);
            } finally { removeZipStageDirectory($proof['stage_directory']); }
            unset($proof);
            if (!rename($snapshot, rollbackZipPath())) {
                throw new BackupFileException('Die Sicherung des bisherigen Datenstands konnte nicht aufbewahrt werden.');
            }
        } finally {
            if (is_file($snapshot) && !unlink($snapshot)) {
                error_log('CMS-06: nicht verwendete private Sicherungsdatei konnte nicht entfernt werden.');
            }
        }
        return importStoredZipBackup($store, $reference, true, $expectedTarget);
    } finally { fclose($handle); }
}

<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-workshop.php';

const SPLIT_WORKSHOP_FILE_LIMIT = 10485760;
const SPLIT_WORKSHOP_TOTAL_LIMIT = 536870912;
const SPLIT_WORKSHOP_ENTRY_LIMIT = 250;
const SPLIT_WORKSHOP_HOURLY_LIMIT = 30;

final class SplitWorkshopLimitException extends RuntimeException {}

function splitWorkshopInbox(bool $create): ?PDO
{
    $siteId = splitSiteConfig()['site_id'];
    $state = splitMediaPath(splitRuntimeRoot(), 'private/state');
    $path = $state . DIRECTORY_SEPARATOR . 'workshop-inbox.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Der private Werkstatteingang ist nicht verfügbar.');
    }
    if (!file_exists($path)) {
        $check = splitCmsDatabase()->prepare(
            "SELECT 1 FROM cms_audit_events WHERE site_id = :site AND action = 'workshop.inbox.settings_requested' LIMIT 1"
        );
        $check->execute(['site' => $siteId]);
        if ($check->fetchColumn() !== false) {
            throw new SplitRuntimeException('Der zuvor eingerichtete Werkstatteingang fehlt.');
        }
        if (!$create) {
            return null;
        }
    }
    $mask = umask(0077);
    try {
        $database = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $database->exec('PRAGMA busy_timeout = 5000');
        if (!$create) {
            if ((int) $database->query('PRAGMA user_version')->fetchColumn() !== 1) {
                throw new SplitRuntimeException('Die Werkstatteingangsversion wird nicht unterstützt.');
            }
            return $database;
        }
        $database->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $database->query('PRAGMA user_version')->fetchColumn();
            if ($version === 0) {
                if ((int) $database->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn() !== 0) {
                    throw new SplitRuntimeException('Der Werkstatteingang ist ungültig.');
                }
                $database->exec('CREATE TABLE workshop_settings (site_id TEXT PRIMARY KEY NOT NULL, enabled INTEGER NOT NULL CHECK (enabled IN (0, 1))) WITHOUT ROWID');
                $database->exec('CREATE TABLE workshop_entries (site_id TEXT NOT NULL, entry_id TEXT NOT NULL, task_id TEXT NOT NULL, '
                    . 'task_json TEXT NOT NULL, received_at TEXT NOT NULL, name TEXT NOT NULL, email TEXT NOT NULL, '
                    . 'message TEXT NOT NULL, source TEXT NOT NULL, rights TEXT NOT NULL, processed INTEGER NOT NULL CHECK (processed IN (0, 1)), '
                    . 'file_name TEXT, file_mime TEXT, file_size INTEGER, file_checksum TEXT, PRIMARY KEY (site_id, entry_id)) WITHOUT ROWID');
                $database->exec('CREATE TABLE workshop_submissions (site_id TEXT NOT NULL, submitted_at INTEGER NOT NULL)');
                $database->exec('CREATE INDEX workshop_submissions_site_time ON workshop_submissions (site_id, submitted_at)');
                $database->prepare('INSERT INTO workshop_settings (site_id, enabled) VALUES (:site, 0)')->execute(['site' => $siteId]);
                $database->exec('PRAGMA user_version = 1');
            } elseif ($version !== 1) {
                throw new SplitRuntimeException('Die Werkstatteingangsversion wird nicht unterstützt.');
            }
            $database->exec('COMMIT');
        } catch (Throwable $error) {
            $database->exec('ROLLBACK');
            throw $error;
        }
        return $database;
    } finally {
        umask($mask);
    }
}

function splitWorkshopInboxEnabled(?PDO $database, string $siteId): bool
{
    if ($database === null) {
        return false;
    }
    $query = $database->prepare('SELECT enabled FROM workshop_settings WHERE site_id = :site');
    $query->execute(['site' => $siteId]);
    $value = $query->fetchColumn();
    if (!in_array($value, [0, 1, '0', '1'], true)) {
        throw new SplitRuntimeException('Die Werkstatteinstellung ist ungültig.');
    }
    return (int) $value === 1;
}

function splitWorkshopInboxSetEnabled(bool $enabled, bool $expected, string $actorId): void
{
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database = splitWorkshopInbox(true);
    if ($database === null) {
        throw new SplitRuntimeException('Der Werkstatteingang ist nicht verfügbar.');
    }
    $database->exec('BEGIN IMMEDIATE');
    try {
        if (splitWorkshopInboxEnabled($database, $siteId) !== $expected) {
            throw new InvalidArgumentException('Die Werkstatteinstellung wurde geändert. Bitte neu laden.');
        }
        splitRecordAudit($cms, $siteId, $actorId, 'workshop.inbox.settings_requested', 'workshop_inbox',
            'settings', ['enabled' => $enabled], gmdate('Y-m-d\TH:i:s\Z'));
        $database->prepare('UPDATE workshop_settings SET enabled = :enabled WHERE site_id = :site')
            ->execute(['enabled' => (int) $enabled, 'site' => $siteId]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $actorId, 'workshop.inbox.settings_changed', 'workshop_inbox',
        'settings', ['enabled' => $enabled], gmdate('Y-m-d\TH:i:s\Z'));
}

function splitWorkshopInput(mixed $value, int $maxBytes, int $maxCharacters): string
{
    if (!is_string($value) || strlen($value) > $maxBytes || !mb_check_encoding($value, 'UTF-8')
        || mb_strlen($value, 'UTF-8') > $maxCharacters
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException('Eine Eingabe ist ungültig oder zu lang.');
    }
    return trim($value);
}

function splitWorkshopAttachment(mixed $upload): ?array
{
    if ($upload === null || (is_array($upload) && ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE)) {
        return null;
    }
    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
        || !is_string($upload['name'] ?? null)) {
        throw new InvalidArgumentException('Die Datei konnte nicht vollständig hochgeladen werden.');
    }
    $name = splitWorkshopInput(basename(str_replace('\\', '/', $upload['name'])), 512, 255);
    $path = $upload['tmp_name'];
    $size = filesize($path);
    if ($name === '' || !is_int($size) || $size < 1 || $size > SPLIT_WORKSHOP_FILE_LIMIT) {
        throw new InvalidArgumentException('Die Datei ist leer oder größer als 10 MiB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!is_string($mime) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'text/plain'], true)) {
        throw new InvalidArgumentException('Erlaubt sind JPEG, PNG, WebP, PDF und Textdateien.');
    }
    if (str_starts_with($mime, 'image/')) {
        $info = @getimagesize($path);
        if (!is_array($info) || ($info['mime'] ?? null) !== $mime || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1
            || $info[0] > 8000 || $info[1] > 8000 || $info[0] * $info[1] > 20000000) {
            throw new InvalidArgumentException('Das Bildformat oder die Abmessungen sind ungültig.');
        }
    }
    $checksum = hash_file('sha256', $path);
    if (!is_string($checksum)) {
        throw new SplitRuntimeException('Die Datei konnte nicht geprüft werden.');
    }
    return ['path' => $path, 'name' => $name, 'mime' => $mime, 'size' => $size, 'checksum' => $checksum];
}

function splitWorkshopSubmissionPolicy(array $input, string $rights, int $now): array
{
    $creditPreference = $input['credit_preference'] ?? 'undecided';
    $creditName = splitWorkshopInput($input['credit_name'] ?? '', 320, 80);
    $permission = $input['publication_permission'] ?? '0';
    if (!in_array($creditPreference, ['named', 'anonymous', 'undecided'], true)
        || !in_array($permission, ['0', '1'], true)
        || ($creditPreference === 'named' && $creditName === '')
        || ($permission === '1' && ($rights === 'unknown' || $creditPreference === 'undecided'))) {
        throw new InvalidArgumentException('Bitte die Urhebernennung und die Nutzungsfreigabe vollständig und passend angeben.');
    }
    // Store the exact submission policy in its task snapshot, without changing old records.
    return [
        'version' => 1,
        'credit_preference' => $creditPreference,
        'credit_name' => $creditPreference === 'named' ? $creditName : '',
        'publication_permission' => $permission === '1',
        'accepted_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
    ];
}

/** GPS coordinates are private intake metadata, never a public map position. */
function splitWorkshopCoordinate(mixed $value, float $limit): ?float
{
    if ((!is_string($value) && !is_int($value) && !is_float($value)) || !is_numeric($value)) {
        return null;
    }
    $number = (float) $value;
    return is_finite($number) && abs($number) <= $limit ? round($number, 7) : null;
}

function splitWorkshopExifCoordinate(mixed $values, mixed $ref, string $positive, string $negative, float $limit): ?float
{
    if (!is_array($values) || count($values) !== 3 || !in_array($ref, [$positive, $negative], true)) {
        return null;
    }
    $parts = [];
    foreach (array_values($values) as $value) {
        if (!is_string($value) || preg_match('/\A(\d{1,12})(?:\/(\d{1,12}))?\z/D', $value, $match) !== 1) {
            return null;
        }
        $denominator = (float) ($match[2] ?? 1);
        if ($denominator <= 0) {
            return null;
        }
        $parts[] = (float) $match[1] / $denominator;
    }
    if ($parts[1] >= 60 || $parts[2] >= 60) {
        return null;
    }
    $number = $parts[0] + $parts[1] / 60 + $parts[2] / 3600;
    return splitWorkshopCoordinate($ref === $negative ? -$number : $number, $limit);
}

function splitWorkshopPhotoLocation(array $input, ?array $file, int $now): ?array
{
    if (($input['location_consent'] ?? null) !== '1') {
        return null;
    }
    $location = ['version' => 1, 'accepted_at' => gmdate('Y-m-d\TH:i:s\Z', $now)];
    $latitude = splitWorkshopCoordinate($input['latitude'] ?? null, 90);
    $longitude = splitWorkshopCoordinate($input['longitude'] ?? null, 180);
    $accuracy = splitWorkshopCoordinate($input['accuracy'] ?? null, 10000000);
    if ($latitude !== null && $longitude !== null) {
        $location['browser'] = ['latitude' => $latitude, 'longitude' => $longitude,
            'accuracy_m' => $accuracy !== null && $accuracy >= 0 ? $accuracy : null];
    }
    // EXIF support varies by PHP installation. Never reject a valid photo simply because GPS is unavailable.
    if (($file['mime'] ?? null) === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file['path'], 'GPS', true, false);
        $gps = is_array($exif) ? ($exif['GPS'] ?? []) : [];
        $lat = splitWorkshopExifCoordinate($gps['GPSLatitude'] ?? null, $gps['GPSLatitudeRef'] ?? null, 'N', 'S', 90);
        $lon = splitWorkshopExifCoordinate($gps['GPSLongitude'] ?? null, $gps['GPSLongitudeRef'] ?? null, 'E', 'W', 180);
        if ($lat !== null && $lon !== null) {
            $location['exif'] = ['latitude' => $lat, 'longitude' => $lon];
        }
    }
    return $location;
}
function splitWorkshopSubmit(PDO $database, string $siteId, string $taskId, array $input, mixed $upload, int $now): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || !splitWorkshopKey($taskId) || $now < 0
        || ($input['consent'] ?? null) !== '1') {
        throw new InvalidArgumentException('Die Einsendung ist ungültig oder nicht bestätigt.');
    }
    $message = splitWorkshopInput($input['message'] ?? '', 12000, 3000);
    $name = splitWorkshopInput($input['name'] ?? '', 320, 80);
    $email = splitWorkshopInput($input['email'] ?? '', 254, 254);
    $source = splitWorkshopInput($input['source'] ?? '', 2000, 500);
    $rights = $input['rights'] ?? null;
    if (!is_string($rights) || !in_array($rights, ['own', 'licensed', 'unknown'], true)
        || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        throw new InvalidArgumentException('E-Mail oder Rechteangabe ist ungültig.');
    }
    $submissionPolicy = splitWorkshopSubmissionPolicy($input, $rights, $now);
    $file = splitWorkshopAttachment($upload);
    $photoLocation = splitWorkshopPhotoLocation($input, $file, $now);
    if (($message === '' && $file === null) || ($file !== null && $source === '')) {
        throw new InvalidArgumentException('Bitte einen Hinweis oder eine Datei mit Herkunftsangabe übermitteln.');
    }
    $stateDirectory = splitMediaPath(splitRuntimeRoot(), 'private/state');
    $lockPath = $stateDirectory . DIRECTORY_SEPARATOR . '.workshop-status.lock';
    if (is_link($lockPath)) {
        throw new SplitRuntimeException('Die Werkstattsperre ist ungültig.');
    }
    $lock = fopen($lockPath, 'c+b');
    if ($lock === false || !flock($lock, LOCK_SH)) {
        throw new SplitRuntimeException('Die Werkstatt konnte nicht gesperrt werden.');
    }
    try {
        $catalog = splitWorkshopCatalog();
        $state = splitWorkshopState($siteId);
        if ($catalog === null || !isset($catalog['tasks'][$taskId])
            || count(splitPublishedPages($catalog['page_slug'])) !== 1
            || ($state['statuses'][$taskId] ?? 'open') === 'done') {
            throw new InvalidArgumentException('Für diese Aufgabe sind Einsendungen geschlossen.');
        }
        $database->exec('BEGIN IMMEDIATE');
        try {
            if (!splitWorkshopInboxEnabled($database, $siteId)) {
                throw new InvalidArgumentException('Der Werkstatteingang ist nicht aktiviert.');
            }
            $database->prepare('DELETE FROM workshop_submissions WHERE site_id = :site AND submitted_at <= :cutoff')
                ->execute(['site' => $siteId, 'cutoff' => $now - 3600]);
            $rate = $database->prepare('SELECT COUNT(*) FROM workshop_submissions WHERE site_id = :site');
            $rate->execute(['site' => $siteId]);
            $count = $database->prepare('SELECT COUNT(*) AS count, COALESCE(SUM(file_size), 0) AS bytes FROM workshop_entries WHERE site_id = :site');
            $count->execute(['site' => $siteId]);
            $totals = $count->fetch();
            $recentCount = (int) $rate->fetchColumn();
            $rate->closeCursor();
            $count->closeCursor();
            if ($recentCount >= SPLIT_WORKSHOP_HOURLY_LIMIT || !is_array($totals)
                || (int) $totals['count'] >= SPLIT_WORKSHOP_ENTRY_LIMIT
                || (int) $totals['bytes'] + ($file['size'] ?? 0) > SPLIT_WORKSHOP_TOTAL_LIMIT) {
                throw new SplitWorkshopLimitException('Der Werkstatteingang ist vorübergehend ausgelastet.');
            }
            $id = bin2hex(random_bytes(16));
            $database->prepare(
                'INSERT INTO workshop_entries (site_id, entry_id, task_id, task_json, received_at, name, email, message, source, rights, processed, file_name, file_mime, file_size, file_checksum) '
                . 'VALUES (:site, :id, :task, :task_json, :received, :name, :email, :message, :source, :rights, 0, :file_name, :file_mime, :file_size, :file_checksum)'
            )->execute([
                'site' => $siteId, 'id' => $id, 'task' => $taskId,
                'task_json' => json_encode(array_merge($catalog['tasks'][$taskId], ['submission_policy' => $submissionPolicy, 'photo_location' => $photoLocation]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'received' => gmdate('Y-m-d\TH:i:s\Z', $now), 'name' => $name, 'email' => $email,
                'message' => $message, 'source' => $source, 'rights' => $rights,
                'file_name' => $file['name'] ?? null, 'file_mime' => $file['mime'] ?? null,
                'file_size' => $file['size'] ?? null, 'file_checksum' => $file['checksum'] ?? null,
            ]);
            if ($file !== null) {
                $directory = $stateDirectory . DIRECTORY_SEPARATOR . 'workshop-uploads';
                $mask = umask(0077);
                try {
                    if (!file_exists($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
                        throw new SplitRuntimeException('Das Quarantäneverzeichnis konnte nicht erstellt werden.');
                    }
                    $directory = splitMediaPath(splitRuntimeRoot(), 'private/state/workshop-uploads');
                    $entryDirectory = $directory . DIRECTORY_SEPARATOR . $id;
                    if (!mkdir($entryDirectory, 0700) || !move_uploaded_file($file['path'], $entryDirectory . DIRECTORY_SEPARATOR . 'original')) {
                        throw new SplitRuntimeException('Die Quarantänedatei konnte nicht gespeichert werden.');
                    }
                } finally {
                    umask($mask);
                }
                $stored = splitMediaPath(splitRuntimeRoot(), 'private/state/workshop-uploads/' . $id . '/original');
                if (filesize($stored) !== $file['size'] || !hash_equals($file['checksum'], hash_file('sha256', $stored) ?: '')) {
                    throw new SplitRuntimeException('Die Quarantänedatei konnte nicht verifiziert werden.');
                }
            }
            $database->prepare('INSERT INTO workshop_submissions (site_id, submitted_at) VALUES (:site, :time)')
                ->execute(['site' => $siteId, 'time' => $now]);
            $database->exec('COMMIT');
        } catch (Throwable $error) {
            $database->exec('ROLLBACK');
            throw $error;
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function splitWorkshopEntries(PDO $database, string $siteId, string $actorId): array
{
    if ($siteId !== splitSiteConfig()['site_id']) {
        throw new InvalidArgumentException('Die Website ist ungültig.');
    }
    splitAssertAdminActor(splitCmsDatabase(), $siteId, $actorId);
    $query = $database->prepare('SELECT * FROM workshop_entries WHERE site_id = :site ORDER BY received_at DESC, entry_id DESC');
    $query->execute(['site' => $siteId]);
    return $query->fetchAll();
}

function splitWorkshopSetProcessed(PDO $database, string $siteId, string $entryId, bool $processed, bool $expected, string $actorId): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $entryId) !== 1) {
        throw new InvalidArgumentException('Die Einsendungskennung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database->exec('BEGIN IMMEDIATE');
    try {
        $check = $database->prepare('SELECT processed FROM workshop_entries WHERE site_id = :site AND entry_id = :id');
        $check->execute(['site' => $siteId, 'id' => $entryId]);
        $current = $check->fetchColumn();
        $check->closeCursor();
        if ($current === false || (int) $current !== (int) $expected) {
            throw new InvalidArgumentException('Die Einsendung wurde geändert oder fehlt.');
        }
        splitRecordAudit($cms, $siteId, $actorId, 'workshop.entry.process_requested', 'workshop_entry', $entryId,
            ['processed' => $processed], gmdate('Y-m-d\TH:i:s\Z'));
        $database->prepare('UPDATE workshop_entries SET processed = :processed WHERE site_id = :site AND entry_id = :id')
            ->execute(['processed' => (int) $processed, 'site' => $siteId, 'id' => $entryId]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $actorId, 'workshop.entry.processed', 'workshop_entry', $entryId,
        ['processed' => $processed], gmdate('Y-m-d\TH:i:s\Z'));
}

function splitWorkshopAttachmentBytes(PDO $database, string $siteId, string $entryId, string $actorId): string
{
    if ($siteId !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $entryId) !== 1) {
        throw new InvalidArgumentException('Die Einsendungskennung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $query = $database->prepare('SELECT file_size, file_checksum FROM workshop_entries WHERE site_id = :site AND entry_id = :id');
    $query->execute(['site' => $siteId, 'id' => $entryId]);
    $entry = $query->fetch();
    $query->closeCursor();
    if (!is_array($entry) || !is_int($entry['file_size']) || $entry['file_size'] < 1
        || $entry['file_size'] > SPLIT_WORKSHOP_FILE_LIMIT || !is_string($entry['file_checksum'])
        || preg_match('/\A[a-f0-9]{64}\z/D', $entry['file_checksum']) !== 1) {
        throw new InvalidArgumentException('Die Quarantänedatei wurde nicht gefunden.');
    }
    $path = splitMediaPath(splitRuntimeRoot(), 'private/state/workshop-uploads/' . $entryId . '/original');
    $bytes = file_get_contents($path, false, null, 0, SPLIT_WORKSHOP_FILE_LIMIT + 1);
    if ($bytes === false || strlen($bytes) !== $entry['file_size'] || !hash_equals($entry['file_checksum'], hash('sha256', $bytes))) {
        throw new SplitRuntimeException('Die Quarantänedatei stimmt nicht mit ihrem Prüfstand überein.');
    }
    splitRecordAudit($cms, $siteId, $actorId, 'workshop.entry.attachment_downloaded', 'workshop_entry', $entryId,
        [], gmdate('Y-m-d\TH:i:s\Z'));
    return $bytes;
}

function splitWorkshopDelete(PDO $database, string $siteId, string $entryId, string $actorId): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $entryId) !== 1) {
        throw new InvalidArgumentException('Die Einsendungskennung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database->exec('BEGIN IMMEDIATE');
    try {
        $query = $database->prepare('SELECT file_name FROM workshop_entries WHERE site_id = :site AND entry_id = :id');
        $query->execute(['site' => $siteId, 'id' => $entryId]);
        $row = $query->fetch();
        $query->closeCursor();
        if (!is_array($row)) {
            throw new InvalidArgumentException('Die Einsendung wurde nicht gefunden.');
        }
        $path = $row['file_name'] === null ? null
            : splitMediaPath(splitRuntimeRoot(), 'private/state/workshop-uploads/' . $entryId . '/original');
        splitRecordAudit($cms, $siteId, $actorId, 'workshop.entry.delete_requested', 'workshop_entry', $entryId,
            [], gmdate('Y-m-d\TH:i:s\Z'));
        $database->prepare('DELETE FROM workshop_entries WHERE site_id = :site AND entry_id = :id')
            ->execute(['site' => $siteId, 'id' => $entryId]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    if ($path !== null && (!unlink($path) || !rmdir(dirname($path)))) {
        throw new SplitRuntimeException('Die Einsendung wurde entfernt, aber die Quarantänedatei muss geprüft werden.');
    }
    splitRecordAudit($cms, $siteId, $actorId, 'workshop.entry.deleted', 'workshop_entry', $entryId,
        [], gmdate('Y-m-d\TH:i:s\Z'));
}

function splitWorkshopOrphanCount(?PDO $database, string $siteId): int
{
    $root = splitRuntimeRoot();
    $directory = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'workshop-uploads';
    if (!file_exists($directory) && !is_link($directory)) {
        return 0;
    }
    $directory = splitMediaPath($root, 'private/state/workshop-uploads');
    $known = [];
    if ($database !== null) {
        $query = $database->prepare('SELECT entry_id FROM workshop_entries WHERE site_id = :site AND file_name IS NOT NULL');
        $query->execute(['site' => $siteId]);
        $known = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        $query->closeCursor();
    }
    $orphans = 0;
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        $id = $entry->getFilename();
        if (preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1 || $entry->isLink() || !$entry->isDir()) {
            throw new SplitRuntimeException('Das Werkstatt-Quarantäneverzeichnis enthält einen ungültigen Eintrag.');
        }
        if (!isset($known[$id])) {
            $orphans++;
        }
    }
    return $orphans;
}

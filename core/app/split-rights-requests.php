<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-runtime.php';

const SPLIT_RIGHTS_STATUSES = ['pending', 'requested', 'confirmed', 'denied', 'not_needed'];
const SPLIT_RIGHTS_MAX_BYTES = 8388608;
const SPLIT_RIGHTS_MAX_MEDIA = 1000;

function splitRightsPath(): string
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    if (is_link($state) || !is_dir($state)) {
        throw new SplitRuntimeException('Das private Laufzeitverzeichnis ist nicht verfügbar.');
    }
    return $state . DIRECTORY_SEPARATOR . 'rights-requests.json';
}

function splitRightsDecode(string $bytes): array
{
    if (strlen($bytes) > SPLIT_RIGHTS_MAX_BYTES) {
        throw new SplitRuntimeException('Der Rechtebestand ist zu groß.');
    }
    $state = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($state) || ($state['schema'] ?? null) !== 1 || !is_int($state['next_id'] ?? null)
        || $state['next_id'] < 1 || !is_array($state['requests'] ?? null)
        || !array_is_list($state['requests'])) {
        throw new SplitRuntimeException('Der Rechtebestand ist ungültig.');
    }
    $seen = [];
    foreach ($state['requests'] as $entry) {
        if (!is_array($entry) || !is_int($entry['id'] ?? null) || $entry['id'] < 1
            || $entry['id'] >= $state['next_id'] || isset($seen[$entry['id']])
            || !is_int($entry['media_id'] ?? null) || $entry['media_id'] < 0
            || !in_array($entry['status'] ?? null, SPLIT_RIGHTS_STATUSES, true)) {
            throw new SplitRuntimeException('Eine Rechteanfrage ist ungültig.');
        }
        $seen[$entry['id']] = true;
        foreach (['created_at', 'updated_at', 'subject', 'owner', 'request_type', 'source_url',
            'article_slug', 'confirmation', 'confirmation_date', 'scope', 'notes'] as $field) {
            if (!is_string($entry[$field] ?? null) || strlen($entry[$field]) > 16000
                || !mb_check_encoding($entry[$field], 'UTF-8')) {
                throw new SplitRuntimeException('Eine Rechteanfrage enthält ungültige Textfelder.');
            }
        }
        foreach (['contact_reference', 'request_draft', 'request_subject', 'thanks_subject', 'thanks_draft', 'request_sent_date', 'followup_date', 'response_date'] as $field) {
            if (array_key_exists($field, $entry) && (!is_string($entry[$field]) || strlen($entry[$field]) > 16000
                || !mb_check_encoding($entry[$field], 'UTF-8'))) {
                throw new SplitRuntimeException('Ungültige Kontaktdaten oder Termine der Rechteanfrage.');
            }
        }
        foreach (['linked_content_id', 'linked_media_id'] as $field) {
            if (array_key_exists($field, $entry) && (!is_string($entry[$field])
                || ($entry[$field] !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $entry[$field]) !== 1))) {
                throw new SplitRuntimeException('Eine Zuordnung der Rechteanfrage ist ungültig.');
            }
        }
        try {
            if (array_key_exists('email_address', $entry)) splitRightsEmail($entry['email_address']);
            if (array_key_exists('linked_media_ids', $entry)) {
                $ids = splitRightsNormalizeMediaIds($entry['linked_media_ids']);
                if ($ids !== $entry['linked_media_ids']) throw new InvalidArgumentException('Doppelte Medienzuordnung.');
                if (($entry['linked_media_id'] ?? '') !== '' && !in_array($entry['linked_media_id'], $ids, true)) {
                    throw new InvalidArgumentException('Hauptmedium fehlt in der Gruppe.');
                }
            }
            if (array_key_exists('import_key', $entry) && (!is_string($entry['import_key'])
                || preg_match('/\A[a-f0-9]{64}\z/D', $entry['import_key']) !== 1)) {
                throw new InvalidArgumentException('Ungültiger Importschlüssel.');
            }
        } catch (InvalidArgumentException $exception) {
            throw new SplitRuntimeException('Ungültige Kontaktdaten oder Mediengruppe der Rechteanfrage.', 0, $exception);
        }
    }
    return $state;
}

function splitRightsRead(): ?array
{
    $path = splitRightsPath();
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Der private Rechtebestand ist nicht lesbar.');
    }
    $bytes = file_get_contents($path, false, null, 0, SPLIT_RIGHTS_MAX_BYTES + 1);
    if ($bytes === false) {
        throw new SplitRuntimeException('Der private Rechtebestand konnte nicht gelesen werden.');
    }
    return splitRightsDecode($bytes);
}

function splitRightsRevision(array $entry): string
{
    return hash('sha256', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitRightsAtomicUpdate(callable $makeJson, callable $afterCommit): void
{
    $previousMask = umask(0077);
    try {
        splitAtomicSiteConfigUpdate(splitRightsPath(), 'rights-requests', $makeJson, $afterCommit);
    } finally {
        umask($previousMask);
    }
}

function splitImportRights(string $source): int
{
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Der Rechteimport ist nur über die Kommandozeile verfügbar.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    if (is_link($source) || !is_file($source) || !is_readable($source)) {
        throw new InvalidArgumentException('Die Quelldatei ist nicht lesbar.');
    }
    $bytes = file_get_contents($source, false, null, 0, SPLIT_RIGHTS_MAX_BYTES + 1);
    if ($bytes === false) {
        throw new RuntimeException('Die Quelldatei konnte nicht gelesen werden.');
    }
    $state = splitRightsDecode($bytes);
    $path = splitRightsPath();
    $count = count($state['requests']);
    splitRightsAtomicUpdate(static function () use (
        $path, $bytes, $cms, $siteId, $count
    ): string {
        if (file_exists($path) || is_link($path)) {
            throw new InvalidArgumentException('Ein Rechtebestand existiert bereits; er wird nicht überschrieben.');
        }
        splitRecordAudit($cms, $siteId, null, 'rights.import_requested', 'rights_requests', 'legacy',
            ['count' => $count, 'origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
        return $bytes;
    }, static function () use ($cms, $siteId, $count): void {
        splitRecordAudit($cms, $siteId, null, 'rights.imported', 'rights_requests', 'legacy',
            ['count' => $count, 'origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
    });
    return $count;
}

function splitUpdateRightsRequest(int $id, string $revision, array $input, string $actorId): void
{
    if ($id < 1 || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1
        || !is_string($input['status'] ?? null) || !in_array($input['status'], SPLIT_RIGHTS_STATUSES, true)) {
        throw new InvalidArgumentException('Rechteanfrage oder Status ist ungültig.');
    }
    $fields = ['status' => $input['status']] + splitRightsWorkflowFields($input);
    foreach (['confirmation', 'confirmation_date', 'scope', 'notes'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || strlen($value) > 16000 || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > 4000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Ein Feld der Rechteanfrage ist ungültig.');
        }
        $fields[$key] = trim(str_replace(["\r\n", "\r"], "\n", $value));
    }
    foreach (['linked_content_id', 'linked_media_id'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || ($value !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $value) !== 1)) {
            throw new InvalidArgumentException('Eine Inhalts- oder Medienzuordnung ist ungültig.');
        }
        $fields[$key] = $value;
    }
    if (array_key_exists('linked_media_ids', $input)) {
        $fields['linked_media_ids'] = splitRightsNormalizeMediaIds($input['linked_media_ids']);
        if ($fields['linked_media_id'] !== '' && !in_array($fields['linked_media_id'], $fields['linked_media_ids'], true)) {
            throw new InvalidArgumentException('Hauptmedium muss Teil der Mediengruppe sein.');
        }
        if ($fields['linked_media_id'] === '') $fields['linked_media_id'] = $fields['linked_media_ids'][0] ?? '';
    }
    if ($fields['confirmation_date'] !== '') {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $fields['confirmation_date'], $date) !== 1
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new InvalidArgumentException('Das Bestätigungsdatum ist ungültig.');
        }
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database = splitContentDatabase();
    splitRightsValidateLinks($fields, $database, $siteId);
    splitRightsAtomicUpdate(static function () use (
        $id, $revision, $fields, $siteId, $cms, $actorId
    ): string {
        $state = splitRightsRead();
        if ($state === null) {
            throw new InvalidArgumentException('Es ist kein Rechtebestand importiert.');
        }
        foreach ($state['requests'] as &$entry) {
            if ($entry['id'] !== $id) {
                continue;
            }
            if (!hash_equals(splitRightsRevision($entry), $revision)) {
                throw new InvalidArgumentException('Die Rechteanfrage wurde geändert. Bitte neu laden.');
            }
            if (array_key_exists('request_draft', $fields) && $fields['status'] === 'confirmed'
                && ($fields['confirmation'] === '' || $fields['confirmation_date'] === '' || $fields['scope'] === '')) {
                throw new InvalidArgumentException('Für eine Bestätigung bitte Nachweis, Datum und Nutzungsumfang eintragen.');
            }
            splitRecordAudit($cms, $siteId, $actorId, 'rights.update_requested', 'rights_request', (string) $id,
                ['status' => $fields['status']], gmdate('Y-m-d\TH:i:s\Z'));
            // Old forms omit the group; preserve its existing references and representative.
            if (!array_key_exists('linked_media_ids', $fields) && array_key_exists('linked_media_ids', $entry)) {
                $fields['linked_media_ids'] = splitRightsNormalizeMediaIds(array_values(array_unique(array_filter([
                    ...$entry['linked_media_ids'], $fields['linked_media_id'],
                ]))));
                if ($fields['linked_media_id'] === '') $fields['linked_media_id'] = $fields['linked_media_ids'][0] ?? '';
            }
            foreach ($fields as $key => $value) {
                $entry[$key] = $value;
            }
            $entry['updated_at'] = gmdate('c');
            unset($entry);
            $bytes = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            if (strlen($bytes) > SPLIT_RIGHTS_MAX_BYTES) {
                throw new SplitRuntimeException('Der Rechtebestand ist zu groß.');
            }
            return $bytes;
        }
        unset($entry);
        throw new InvalidArgumentException('Die Rechteanfrage wurde nicht gefunden.');
    }, static function () use ($cms, $siteId, $actorId, $id, $fields): void {
        splitRecordAudit($cms, $siteId, $actorId, 'rights.updated', 'rights_request', (string) $id,
            ['status' => $fields['status']], gmdate('Y-m-d\TH:i:s\Z'));
    });
}

/** Optional workflow fields preserve backwards compatibility with imported schema-1 records. */
function splitRightsWorkflowFields(array $input): array
{
    $fields = [];
    foreach (['subject', 'owner', 'request_type', 'source_url', 'contact_reference', 'request_draft', 'request_subject', 'thanks_subject', 'thanks_draft',
        'request_sent_date', 'followup_date', 'response_date', 'scope', 'notes'] as $name) {
        if (!array_key_exists($name, $input)) {
            continue;
        }
        $value = $input[$name];
        if (!is_string($value) || strlen($value) > 16000 || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > 4000 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Ein Feld der Rechteanfrage ist ungültig.');
        }
        $fields[$name] = trim(str_replace(["\r\n", "\r"], "\n", $value));
    }
    foreach (['subject', 'owner', 'request_type', 'source_url', 'contact_reference', 'request_subject', 'thanks_subject'] as $name) {
        if (isset($fields[$name]) && (mb_strlen($fields[$name], 'UTF-8') > 500 || str_contains($fields[$name], "\n"))) {
            throw new InvalidArgumentException('Eine Kurzangabe der Rechteanfrage ist zu lang oder mehrzeilig.');
        }
    }
    if (isset($fields['subject']) && $fields['subject'] === '') {
        throw new InvalidArgumentException('Bitte einen Gegenstand der Rechteanfrage angeben.');
    }
    if (isset($fields['source_url']) && $fields['source_url'] !== ''
        && (filter_var($fields['source_url'], FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($fields['source_url'], PHP_URL_SCHEME)), ['http', 'https'], true)
            || parse_url($fields['source_url'], PHP_URL_USER) !== null)) {
        throw new InvalidArgumentException('Die Quellenadresse muss eine HTTP- oder HTTPS-Adresse sein.');
    }
    foreach (['request_sent_date', 'followup_date', 'response_date'] as $name) {
        if (!empty($fields[$name]) && (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $fields[$name], $date) !== 1
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1]))) {
            throw new InvalidArgumentException('Ein Datum der Rechteanfrage ist ungültig.');
        }
    }
    if (array_key_exists('email_address', $input)) $fields['email_address'] = splitRightsEmail($input['email_address']);
    return $fields;
}

function splitRightsSummary(?array $state, ?string $today = null): array
{
    $today ??= gmdate('Y-m-d');
    $counts = array_fill_keys(SPLIT_RIGHTS_STATUSES, 0) + ['total' => 0, 'due' => 0];
    foreach ($state['requests'] ?? [] as $entry) {
        ++$counts['total'];
        ++$counts[$entry['status']];
        if (splitRightsDue($entry, $today)) {
            ++$counts['due'];
        }
    }
    return $counts;
}

function splitRightsDue(array $entry, string $today): bool
{
    return in_array($entry['status'], ['pending', 'requested'], true)
        && ($entry['followup_date'] ?? '') !== '' && $entry['followup_date'] <= $today;
}

function splitRightsValidateLinks(array $fields, PDO $database, string $siteId): void
{
    foreach ([
        'linked_content_id' => 'SELECT 1 FROM content_items WHERE site_id = :site AND content_id = :id AND deleted_at IS NULL',
        'linked_media_id' => 'SELECT 1 FROM media_assets WHERE site_id = :site AND media_id = :id AND deleted = 0',
    ] as $key => $sql) {
        $value = $fields[$key] ?? '';
        if (!is_string($value) || ($value !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $value) !== 1)) {
            throw new InvalidArgumentException('Eine Inhalts- oder Medienzuordnung ist ungültig.');
        }
        if ($value === '') {
            continue;
        }
        $query = $database->prepare($sql);
        $query->execute(['site' => $siteId, 'id' => $value]);
        if ($query->fetchColumn() === false) {
            throw new InvalidArgumentException('Das zugeordnete Objekt wurde nicht gefunden oder ist gelöscht.');
        }
    }
    $ids = splitRightsNormalizeMediaIds($fields['linked_media_ids'] ?? []);
    foreach (array_chunk($ids, 100) as $chunk) {
        $q = $database->prepare('SELECT COUNT(*) FROM media_assets WHERE site_id = ? AND deleted=0 AND media_id IN ('
            . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $q->execute([$siteId, ...$chunk]);
        if ((int)$q->fetchColumn() !== count($chunk)) throw new InvalidArgumentException('Ein Gruppenmedium fehlt oder wurde gelöscht.');
    }
}
/** Create a private, initially pending request. It never sends mail or approves assets. */
function splitCreateRightsRequest(array $input, string $actorId): int
{
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $fields = splitRightsWorkflowFields($input);
    if (!isset($fields['subject'])) {
        throw new InvalidArgumentException('Bitte einen Gegenstand der Rechteanfrage angeben.');
    }
    $links = ['linked_content_id' => $input['linked_content_id'] ?? '', 'linked_media_id' => $input['linked_media_id'] ?? ''];
    if (array_key_exists('linked_media_ids', $input)) {
        $links['linked_media_ids'] = splitRightsNormalizeMediaIds($input['linked_media_ids']);
        if ($links['linked_media_id'] === '') $links['linked_media_id'] = $links['linked_media_ids'][0] ?? '';
        if ($links['linked_media_id'] !== '' && !in_array($links['linked_media_id'], $links['linked_media_ids'], true)) {
            throw new InvalidArgumentException('Hauptmedium muss Teil der Mediengruppe sein.');
        }
    }
    if (array_key_exists('import_key', $input)) {
        if (!is_string($input['import_key']) || preg_match('/\A[a-f0-9]{64}\z/D', $input['import_key']) !== 1) {
            throw new InvalidArgumentException('Ungültiger Importschlüssel.');
        }
        $fields['import_key'] = $input['import_key'];
    }
    splitRightsValidateLinks($links, splitContentDatabase(), $siteId);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $entry = array_replace([
        'media_id' => 0, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
        'subject' => '', 'owner' => '', 'request_type' => '', 'source_url' => '', 'article_slug' => '',
        'confirmation' => '', 'confirmation_date' => '', 'scope' => '', 'notes' => '',
        'contact_reference' => '', 'request_draft' => '', 'request_sent_date' => '',
        'followup_date' => '', 'response_date' => '',
    ], $fields, $links);
    // New requests are pending until an administrator records actual external contact.
    $entry['request_sent_date'] = '';
    $entry['response_date'] = '';
    $id = 0;
    $created = false;
    splitRightsAtomicUpdate(static function () use ($entry, $cms, $siteId, $actorId, &$id, &$created): string {
        $state = splitRightsRead() ?? ['schema' => 1, 'next_id' => 1, 'requests' => []];
        if (isset($entry['import_key'])) {
            foreach ($state['requests'] as $existing) {
                if (($existing['import_key'] ?? '') === $entry['import_key']) {
                    $id = $existing['id'];
                    return json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
                }
            }
        }
        $id = $state['next_id'];
        if ($id === PHP_INT_MAX) {
            throw new SplitRuntimeException('Der Rechtebestand hat seine Kennungsgrenze erreicht.');
        }
        $state['next_id']++;
        $state['requests'][] = ['id' => $id] + $entry;
        $created = true;
        $bytes = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        splitRightsDecode($bytes);
        splitRecordAudit($cms, $siteId, $actorId, 'rights.create_requested', 'rights_request', (string) $id,
            ['status' => 'pending'], gmdate('Y-m-d\TH:i:s\Z'));
        return $bytes;
    }, static function () use ($cms, $siteId, $actorId, &$id, &$created): void {
        if (!$created) return;
        splitRecordAudit($cms, $siteId, $actorId, 'rights.created', 'rights_request', (string) $id,
            ['status' => 'pending'], gmdate('Y-m-d\TH:i:s\Z'));
    });
    return $id;
}

/** Validate one direct mail recipient; display labels, commas and header injection are rejected. */
function splitRightsEmail(mixed $value): string
{
    if (!is_string($value)) throw new InvalidArgumentException('Eine E-Mail-Adresse ist ungültig.');
    $value = trim($value);
    if ($value !== '' && (strlen($value) > 254 || preg_match('/[\r\n\x00]/', $value)
        || filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
        throw new InvalidArgumentException('Bitte genau eine gültige E-Mail-Adresse angeben.');
    }
    return $value;
}

/** Legacy fallback is deliberately limited to a syntactically valid single address. */
function splitRightsRecipient(array $entry): string
{
    if (array_key_exists('email_address', $entry)) return splitRightsEmail($entry['email_address']);
    try { return splitRightsEmail($entry['contact_reference'] ?? ''); }
    catch (InvalidArgumentException) { return ''; }
}

function splitRightsNormalizeMediaIds(mixed $value): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > SPLIT_RIGHTS_MAX_MEDIA) {
        throw new InvalidArgumentException('Die Mediengruppe muss eine Liste von höchstens 1000 Medien sein.');
    }
    $ids = [];
    foreach ($value as $id) {
        if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
            throw new InvalidArgumentException('Medienkennung ist ungültig.');
        }
        $ids[$id] = $id;
    }
    return array_values($ids);
}

function splitRightsMediaIds(array $entry): array
{
    $ids = $entry['linked_media_ids'] ?? [];
    if (($entry['linked_media_id'] ?? '') !== '' && !in_array($entry['linked_media_id'], $ids, true)) {
        $ids[] = $entry['linked_media_id'];
    }
    return splitRightsNormalizeMediaIds($ids);
}

/** Resolve group metadata from current site only. File bytes and storage keys never leave this lookup. */
function splitRightsMediaDetails(PDO $database, string $siteId, array $items): array
{
    $ids = [];
    foreach ($items as $item) foreach (splitRightsMediaIds($item) as $id) $ids[$id] = $id;
    $states = [];
    foreach (array_chunk(array_values($ids), 100) as $chunk) {
        $query = $database->prepare('SELECT media_id, title, media_type, mime_type, creator, license, source_url, rights_status, status, deleted FROM media_assets '
            . 'WHERE site_id = ? AND media_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $query->execute([$siteId, ...$chunk]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) $states[$row['media_id']] = $row;
    }
    return $states;
}

/** Compatibility with existing one-medium UI; now covers every linked asset. */
function splitRightsLinkedMediaStates(PDO $database, string $siteId, array $items): array
{
    return splitRightsMediaDetails($database, $siteId, $items);
}
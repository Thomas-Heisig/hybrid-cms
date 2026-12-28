<?php
declare(strict_types=1);

const SPLIT_WORKFLOW_SCHEMA_VERSION = 4;

/** Diagnostic probes never create, migrate or write a database. */
function splitWorkflowReadSchema(string $path): array
{
    if (!defined('PDO::SQLITE_ATTR_OPEN_FLAGS') || !defined('PDO::SQLITE_OPEN_READONLY')) {
        throw new RuntimeException('Read-only schema inspection unavailable.');
    }
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
    ]);
    $db->exec('PRAGMA busy_timeout = 1000');
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")
        ->fetchAll(PDO::FETCH_COLUMN);
    $columns = [];
    foreach (['review_requests', 'workflow_notifications', 'dashboard_preferences',
        'dashboard_role_preferences', 'content_items', 'content_versions'] as $name) {
        if (in_array($name, $tables, true)) {
            $columns[$name] = array_column($db->query('PRAGMA table_info(' . $name . ')')->fetchAll(), 'name');
        }
    }
    return ['version' => $version, 'table_count' => count($tables), 'columns' => $columns];
}

function splitWorkflowRequiredSchema(int $version): array
{
    $required = [
        'review_requests' => ['site_id', 'review_id', 'content_id', 'version_id', 'requested_by',
            'requested_at', 'status', 'decided_by', 'decided_at', 'comment'],
        'workflow_notifications' => ['site_id', 'notification_id', 'user_id', 'review_id', 'kind', 'created_at', 'read_at'],
        'dashboard_preferences' => ['site_id', 'user_id', 'cards_json'],
    ];
    if ($version >= 2) {
        $required['dashboard_role_preferences'] = ['site_id', 'role_key', 'cards_json'];
    }
    if ($version >= 3) {
        $required['review_requests'][] = 'request_order';
    }
    if ($version >= 4) {
        $required['review_requests'][] = 'assigned_to';
    }
    return $required;
}

function splitWorkflowMissingSchema(array $actual, array $required): array
{
    $missing = [];
    foreach ($required as $table => $columns) {
        if (!isset($actual[$table])) {
            $missing[] = $table;
            continue;
        }
        foreach (array_diff($columns, $actual[$table]) as $column) {
            $missing[] = $table . '.' . $column;
        }
    }
    return $missing;
}

function splitWorkflowIssue(string $code, ?int $version, string $message, string $action): array
{
    return ['code' => $code, 'version' => $version, 'expected' => SPLIT_WORKFLOW_SCHEMA_VERSION,
        'message' => $message, 'action' => $action];
}

function splitWorkflowSqliteError(Throwable $error, ?int $version = null): ?array
{
    if (!$error instanceof PDOException || !is_numeric($error->errorInfo[1] ?? null)) {
        return null;
    }
    $code = ((int) $error->errorInfo[1]) & 255;
    return match ($code) {
        5, 6 => splitWorkflowIssue('database-locked', $version, 'Die redaktionelle Datenbank ist belegt.',
            'Kurz warten, laufende Speicherung beenden und erneut laden. Keine Datenbankdatei entfernen.'),
        3, 8, 10, 14 => splitWorkflowIssue('storage-access', $version, 'SQLite konnte auf die redaktionelle Datenbank nicht ordnungsgemäß zugreifen.',
            'Lese- und Schreibrechte der Datei und ihres Laufzeitverzeichnisses prüfen; danach erneut laden.'),
        23 => splitWorkflowIssue('database-authorization', $version, 'Die SQLite-Verbindung wurde durch PHP oder die Hosting-Richtlinie abgewiesen.',
            'Core aktualisieren und die erlaubten Instanzpfade prüfen. Die Datenbankdateien unverändert lassen.'),
        11, 26 => splitWorkflowIssue('database-damaged', $version, 'SQLite meldet eine beschädigte oder falsche Datenbankdatei.',
            'Vor weiteren Eingriffen den bestehenden Datenbestand sichern und die Wiederherstellung kontrolliert prüfen.'),
        default => null,
    };
}

/** Only trusted fixed table/column names and numeric schema versions reach the administrator. */
function splitWorkflowDiagnosticAt(string $state, Throwable $error): array
{
    $path = $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite';
    $content = $state . DIRECTORY_SEPARATOR . 'content.sqlite';
    foreach ([$state, $path, $content] as $entry) {
        clearstatcache(true, $entry);
    }
    if (is_link($state) || !is_dir($state) || is_link($path) || (file_exists($path) && !is_file($path))) {
        return splitWorkflowIssue('storage-unavailable', null, 'Das vorgesehene Laufzeitverzeichnis oder die Workflow-Datei ist nicht verfügbar.',
            'Verzeichnisstruktur und sichere Dateipfade des CMS prüfen. Keine Dateien löschen oder überschreiben.');
    }
    if (!is_readable($state)) {
        return splitWorkflowIssue('storage-access', null, 'Das Laufzeitverzeichnis kann von PHP nicht gelesen werden.',
            'Verzeichnisrechte prüfen und erneut laden.');
    }
    if (is_link($content) || !is_file($content) || !is_readable($content)) {
        return splitWorkflowIssue('content-unavailable', null, 'Die benötigte Inhaltsdatenbank ist nicht lesbar oder fehlt.',
            'Den vorhandenen Inhaltsbestand sichern und die Instanzkonfiguration prüfen; keine leere Datenbank einsetzen.');
    }
    if (!file_exists($path)) {
        return splitWorkflowIssue('database-missing', null, 'Die separate Workflow-Datenbank fehlt.',
            is_writable($state)
                ? 'Das CMS versucht beim erneuten Laden die reguläre Initialisierung. Eine vorhandene Datenbank wird dabei nicht ersetzt.'
                : 'Das Laufzeitverzeichnis muss für PHP beschreibbar sein; erst danach erneut laden.');
    }
    if (!is_readable($path)) {
        return splitWorkflowIssue('storage-access', null, 'Die Workflow-Datenbank kann nicht gelesen werden.',
            'Datei- und Verzeichnisrechte für PHP prüfen und erneut laden.');
    }
    try {
        $schema = splitWorkflowReadSchema($path);
    } catch (Throwable $probeError) {
        return splitWorkflowSqliteError($probeError) ?? splitWorkflowIssue('inspection-unavailable', null,
            'Die Workflow-Datenbank konnte nicht schreibgeschützt untersucht werden.',
            'Dateizugriff und SQLite-Unterstützung prüfen; das Serverprotokoll gibt weitere Hinweise.');
    }
    $version = $schema['version'];
    if ($version < 0 || $version > SPLIT_WORKFLOW_SCHEMA_VERSION) {
        return splitWorkflowIssue('schema-version', $version, 'Die Datenbankschema-Version wird vom installierten Core nicht unterstützt.',
            'Den passenden oder neueren Core bereitstellen und danach erneut laden. Die vorhandene Workflow-Datenbank nicht zurückstufen oder löschen.');
    }
    if ($version === 0 && $schema['table_count'] !== 0) {
        return splitWorkflowIssue('schema-unversioned', $version, 'Eine nicht versionierte Workflow-Datenbank enthält bereits Tabellen.',
            'Diese Datei zuerst sichern und ihre Herkunft prüfen. Das CMS überschreibt einen unbekannten Datenbestand bewusst nicht.');
    }
    if ($version > 0) {
        $missing = splitWorkflowMissingSchema($schema['columns'], splitWorkflowRequiredSchema($version));
        if ($missing !== []) {
            return splitWorkflowIssue('schema-incomplete', $version, 'Erforderliche Tabellen oder Spalten fehlen: ' . implode(', ', $missing) . '.',
                'Bestehende Datei sichern und eine kompatible Wiederherstellung oder gezielte Schemareparatur prüfen. Nicht neu initialisieren.');
        }
    }
    if (!is_writable($path) || !is_writable($state)) {
        return splitWorkflowIssue('storage-access', $version, 'Die Workflow-Datei oder ihr Laufzeitverzeichnis ist für PHP nicht beschreibbar.',
            'Schreibrechte für SQLite und seine Transaktionsdateien herstellen; anschließend erneut laden.');
    }
    if (($sqlite = splitWorkflowSqliteError($error, $version)) !== null) {
        return $sqlite;
    }
    if ($version < SPLIT_WORKFLOW_SCHEMA_VERSION) {
        return splitWorkflowIssue('migration-pending', $version, 'Die automatische Schemamigration wurde noch nicht erfolgreich abgeschlossen.',
            'Erneut laden, um die bereits vorgesehene transaktionale Migration erneut zu versuchen. Bei wiederholtem Fehler Serverprotokoll prüfen.');
    }
    try {
        $contentSchema = splitWorkflowReadSchema($content);
        $missing = splitWorkflowMissingSchema($contentSchema['columns'], [
            'content_items' => ['site_id', 'content_id', 'deleted_at'],
            'content_versions' => ['site_id', 'content_id', 'version_id', 'version_no', 'title', 'lifecycle', 'created_by'],
        ]);
        if ($missing !== []) {
            return splitWorkflowIssue('content-schema', $version, 'In der Inhaltsdatenbank fehlen benötigte Tabellen oder Spalten: ' . implode(', ', $missing) . '.',
                'Core- und Inhalts-Schemaversion abgleichen; keine Inhaltsdatei überschreiben.');
        }
    } catch (Throwable $probeError) {
        return splitWorkflowSqliteError($probeError, $version) ?? splitWorkflowIssue('content-inspection', $version,
            'Die Inhaltsdatenbank konnte für die Prüfliste nicht untersucht werden.',
            'Zugriffsrechte, SQLite und Serverprotokoll prüfen.');
    }
    if ($error instanceof JsonException || ($error instanceof SplitRuntimeException
        && $error->getMessage() === 'Die Dashboard-Einstellungen sind ungültig.')) {
        return splitWorkflowIssue('preferences-invalid', $version, 'Gespeicherte Dashboard-Einstellungen konnten nicht gelesen werden.',
            'Serverprotokoll prüfen, Einstellungen sichern und kontrolliert korrigieren. Prüfanfragen und Inhalte bleiben unverändert.');
    }
    return splitWorkflowIssue('load-failed', $version, 'Das Workflow-Schema ist vorhanden; beim Laden trat ein anderer Fehler auf.',
        'Erneut laden. Bei wiederholtem Fehler Serverprotokoll oder Betriebsdiagnose prüfen; keine Datenbankdatei löschen.');
}

function splitWorkflowDiagnostic(Throwable $error): array
{
    return splitWorkflowDiagnosticAt(splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state', $error);
}

function splitWorkflowDatabase(): PDO
{
    static $database = null;
    if ($database instanceof PDO) {
        return $database;
    }
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    if (is_link($state) || !is_dir($state)) {
        throw new SplitRuntimeException('Das Laufzeitverzeichnis für die Redaktion ist nicht verfügbar.');
    }
    $path = $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite';
    $content = $state . DIRECTORY_SEPARATOR . 'content.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path)) || is_link($content) || !is_file($content)) {
        throw new SplitRuntimeException('Die Datenbank für den Redaktionsablauf ist nicht verfügbar.');
    }
    $mask = umask(0077);
    try {
        $connection = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } finally {
        umask($mask);
    }
    $connection->exec('PRAGMA busy_timeout = 5000');
    $version = (int) $connection->query('PRAGMA user_version')->fetchColumn();
    if ($version !== SPLIT_WORKFLOW_SCHEMA_VERSION) {
        $connection->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $connection->query('PRAGMA user_version')->fetchColumn();
            if ($version === 0) {
                $tables = (int) $connection->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn();
                if ($tables !== 0) {
                    throw new SplitRuntimeException('Die Datenbank für den Redaktionsablauf ist ungültig.');
                }
                $connection->exec(
                    "CREATE TABLE review_requests (site_id TEXT NOT NULL, review_id TEXT NOT NULL, "
                    . "content_id TEXT NOT NULL, version_id TEXT NOT NULL, requested_by TEXT NOT NULL, "
                    . "requested_at TEXT NOT NULL, status TEXT NOT NULL CHECK (status IN "
                    . "('pending', 'approved', 'changes_requested', 'withdrawn')), decided_by TEXT, "
                    . "decided_at TEXT, comment TEXT NOT NULL DEFAULT '', PRIMARY KEY (site_id, review_id)); "
                    . "CREATE UNIQUE INDEX review_one_pending ON review_requests(site_id, content_id) WHERE status = 'pending'; "
                    . "CREATE INDEX review_queue ON review_requests(site_id, status, requested_at); "
                    . "CREATE TABLE workflow_notifications (site_id TEXT NOT NULL, notification_id TEXT NOT NULL, "
                    . "user_id TEXT NOT NULL, review_id TEXT NOT NULL, kind TEXT NOT NULL, created_at TEXT NOT NULL, "
                    . "read_at TEXT, PRIMARY KEY (site_id, notification_id)); "
                    . "CREATE INDEX workflow_notifications_recipient ON workflow_notifications(site_id, user_id, read_at, created_at); "
                    . "CREATE TABLE dashboard_preferences (site_id TEXT NOT NULL, user_id TEXT NOT NULL, "
                    . "cards_json TEXT NOT NULL, PRIMARY KEY (site_id, user_id)); "
                    . 'PRAGMA user_version = 1'
                );
                $version = 1;
            }
            if ($version === 1) {
                $connection->exec('CREATE TABLE dashboard_role_preferences (site_id TEXT NOT NULL, '
                    . 'role_key TEXT NOT NULL, cards_json TEXT NOT NULL, PRIMARY KEY (site_id, role_key)); '
                    . 'PRAGMA user_version = 2');
                $version = 2;
            }
            if ($version === 2) {
                $connection->exec('ALTER TABLE review_requests ADD COLUMN request_order INTEGER; '
                    . 'UPDATE review_requests SET request_order = rowid; '
                    . 'CREATE UNIQUE INDEX review_request_order ON review_requests(request_order); '
                    . 'CREATE TRIGGER review_request_set_order AFTER INSERT ON review_requests '
                    . 'WHEN NEW.request_order IS NULL BEGIN '
                    . 'UPDATE review_requests SET request_order = '
                    . '(SELECT COALESCE(MAX(request_order), 0) + 1 FROM review_requests) WHERE rowid = NEW.rowid; END; '
                    . 'PRAGMA user_version = 3');
                $version = 3;
            }
            if ($version === 3) {
                $connection->exec('ALTER TABLE review_requests ADD COLUMN assigned_to TEXT; '
                    . 'CREATE INDEX review_assignee ON review_requests(site_id, status, assigned_to, requested_at); '
                    . 'PRAGMA user_version = 4');
                $version = 4;
            }
            if ($version !== SPLIT_WORKFLOW_SCHEMA_VERSION) {
                throw new SplitRuntimeException('Die Version des Redaktionsablaufs wird nicht unterstützt. Gefunden: '
                    . $version . ', erwartet: ' . SPLIT_WORKFLOW_SCHEMA_VERSION . '.');
            }
            $connection->exec('COMMIT');
        } catch (Throwable $error) {
            $connection->exec('ROLLBACK');
            throw $error;
        }
    }
    splitAttachStateDatabase($connection, 'content_db');
    $database = $connection;
    return $database;
}

function splitWorkflowAttachForPublication(PDO $database): void
{
    static $attached = false;
    if ($attached) {
        return;
    }
    splitWorkflowDatabase();
    $path = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite';
    if (is_link($path) || !is_file($path)) {
        throw new SplitRuntimeException('Die Datenbank für den Redaktionsablauf ist nicht verfügbar.');
    }
    splitAttachStateDatabase($database, 'editorial_workflow');
    $attached = true;
}

function splitWorkflowId(string $id): bool
{
    return preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1;
}

function splitWorkflowWait(string $requestedAt): string
{
    $timestamp = strtotime($requestedAt);
    $age = $timestamp === false ? 0 : max(0, time() - $timestamp);
    $severity = $age >= 72 * 3600 ? 'critical' : ($age >= 24 * 3600 ? 'warning' : 'normal');
    return '<span class="cms-review-wait cms-review-wait--' . $severity . '">Angefragt '
        . splitOverviewTime($requestedAt) . '</span>';
}

function splitWorkflowActionForms(array $review, array $user, bool $stale, bool $includeWithdraw = true): string
{
    $html = '';
    $token = h(csrfToken());
    $id = h($review['review_id']);
    if ($user['role_key'] === 'admin' && !$stale) {
        $separateReviewer = splitSiteConfig()['require_separate_reviewer'];
        $canApprove = !$separateReviewer || (is_string($review['created_by']) && $review['created_by'] !== ''
            && $user['user_id'] !== $review['created_by'] && $user['user_id'] !== $review['requested_by']);
        if (!$canApprove) {
            $html .= '<p>Die Freigabe muss durch eine andere Person als Erstellung und Prüfanfrage erfolgen.</p>';
        }
        $html .= '<form method="post" action="admin-workflow.php">'
            . '<input type="hidden" name="csrf" value="' . $token . '">'
            . '<input type="hidden" name="review" value="' . $id . '">'
            . '<label>Kommentar (für Änderungswünsche erforderlich)'
            . '<textarea name="comment" maxlength="4000"></textarea></label>'
            . '<p>Mit @benutzername können aktive Admins und Redaktionskonten erwähnt werden. '
            . 'Sie werden benachrichtigt und erhalten Leserechte für diese Prüfanfrage. '
            . 'Unbekannte oder nicht berechtigte Namen werden zurückgewiesen.</p>'
            . ($canApprove ? '<button name="action" value="approved">Fassung freigeben</button>' : '')
            . '<button name="action" value="changes_requested">Änderungen anfordern</button></form>';
    }
    if ($includeWithdraw && ($user['role_key'] === 'admin' || $review['requested_by'] === $user['user_id'])) {
        $html .= '<form method="post" action="admin-workflow.php">'
            . '<input type="hidden" name="csrf" value="' . $token . '">'
            . '<input type="hidden" name="review" value="' . $id . '">'
            . '<button name="action" value="withdrawn">Anfrage zurückziehen</button></form>';
    }
    return $html;
}

function splitWorkflowNotify(PDO $db, string $site, string $user, string $review, string $kind, string $now): void
{
    $query = $db->prepare('INSERT INTO workflow_notifications '
        . '(site_id, notification_id, user_id, review_id, kind, created_at) '
        . 'VALUES (:site, :id, :user, :review, :kind, :created)');
    $query->execute(['site' => $site, 'id' => bin2hex(random_bytes(16)), 'user' => $user,
        'review' => $review, 'kind' => $kind, 'created' => $now]);
}

function splitWorkflowMentionRecipients(PDO $cms, string $site, string $comment, string $actor): array
{
    preg_match_all('/(?<![a-zA-Z0-9._@-])@([a-zA-Z0-9._-]+)/', $comment, $matches);
    $names = array_values(array_unique(array_map('strtolower', $matches[1])));
    if (count($names) > 20) {
        throw new InvalidArgumentException('Ein Kommentar darf höchstens 20 Personen erwähnen.');
    }
    $query = $cms->prepare("SELECT DISTINCT u.user_id FROM cms_users u JOIN cms_user_roles r "
        . "ON r.site_id = u.site_id AND r.user_id = u.user_id WHERE u.site_id = :site "
        . "AND u.login_name = :name AND u.status = 'active' AND r.role_key IN ('admin', 'editor')");
    $recipients = [];
    foreach ($names as $name) {
        if (strlen($name) > 64) {
            throw new InvalidArgumentException('Ein erwähnter Benutzername ist zu lang.');
        }
        $query->execute(['site' => $site, 'name' => $name]);
        $id = $query->fetchColumn();
        $query->closeCursor();
        if (!is_string($id)) {
            throw new InvalidArgumentException('Erwähnung nicht verfügbar: @' . $name);
        }
        if ($id !== $actor) {
            $recipients[] = $id;
        }
    }
    return $recipients;
}

function splitWorkflowRequest(string $site, string $contentId, string $versionId, string $actor, ?string $assignee = null): void
{
    if ($site !== splitSiteConfig()['site_id'] || !splitWorkflowId($contentId)
        || !splitWorkflowId($versionId) || !splitWorkflowId($actor)) {
        throw new InvalidArgumentException('Inhalt oder Fassung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $site, $actor);
    $admins = $cms->prepare("SELECT DISTINCT u.user_id FROM cms_users u JOIN cms_user_roles r "
        . "ON r.site_id = u.site_id AND r.user_id = u.user_id WHERE u.site_id = :site "
        . "AND u.status = 'active' AND r.role_key = 'admin'");
    $admins->execute(['site' => $site]);
    $recipients = $admins->fetchAll(PDO::FETCH_COLUMN);
    if ($recipients === []) {
        throw new InvalidArgumentException('Es ist kein aktives Administrationskonto für die Prüfung vorhanden.');
    }
    if ($assignee !== null && (!splitWorkflowId($assignee) || !in_array($assignee, $recipients, true))) {
        throw new InvalidArgumentException('Die zugewiesene Person ist kein aktives Administrationskonto.');
    }
    $db = splitWorkflowDatabase();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $latest = $db->prepare('SELECT v.version_id, v.lifecycle, v.created_by FROM content_db.content_versions v '
            . 'JOIN content_db.content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
            . 'WHERE v.site_id = :site AND v.content_id = :content AND i.deleted_at IS NULL '
            . 'ORDER BY v.version_no DESC LIMIT 1');
        $latest->execute(['site' => $site, 'content' => $contentId]);
        $version = $latest->fetch();
        if (!is_array($version) || $version['version_id'] !== $versionId || $version['lifecycle'] !== 'draft') {
            throw new InvalidArgumentException('Nur die aktuelle gespeicherte Entwurfsfassung kann zur Prüfung angefragt werden.');
        }
        if ($assignee !== null && splitSiteConfig()['require_separate_reviewer']
            && (!is_string($version['created_by']) || $version['created_by'] === ''
                || $assignee === $actor || $assignee === $version['created_by'])) {
            throw new InvalidArgumentException('Die zugewiesene Person muss von Erstellung und Prüfanfrage verschieden sein.');
        }
        $existing = $db->prepare("SELECT 1 FROM review_requests WHERE site_id = :site AND content_id = :content AND status = 'pending'");
        $existing->execute(['site' => $site, 'content' => $contentId]);
        if ($existing->fetchColumn() !== false) {
            throw new InvalidArgumentException('Für diesen Inhalt ist bereits eine Prüfung offen.');
        }
        $id = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $insert = $db->prepare("INSERT INTO review_requests "
            . "(site_id, review_id, content_id, version_id, requested_by, requested_at, status, assigned_to) "
            . "VALUES (:site, :id, :content, :version, :actor, :created, 'pending', :assignee)");
        $insert->execute(['site' => $site, 'id' => $id, 'content' => $contentId, 'version' => $versionId,
            'actor' => $actor, 'created' => $now, 'assignee' => $assignee]);
        foreach ($recipients as $recipient) {
            splitWorkflowNotify($db, $site, $recipient, $id, $recipient === $assignee ? 'assigned' : 'requested', $now);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function splitWorkflowDecide(string $site, string $id, string $action, string $comment, array $user): void
{
    if ($site !== splitSiteConfig()['site_id'] || !splitWorkflowId($id)
        || !in_array($action, ['approved', 'changes_requested', 'withdrawn'], true)
        || strlen($comment) > 4000 || !mb_check_encoding($comment, 'UTF-8')
        || ($action === 'changes_requested' && trim($comment) === '')) {
        throw new InvalidArgumentException('Prüfentscheidung oder Kommentar ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $site, $user['user_id']);
    if ($action !== 'withdrawn') {
        splitAssertAdminActor($cms, $site, $user['user_id']);
    }
    $mentions = $action === 'withdrawn' ? [] : splitWorkflowMentionRecipients($cms, $site, $comment, $user['user_id']);
    $db = splitWorkflowDatabase();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT r.*, i.deleted_at, v.version_id AS latest_id, v.lifecycle AS latest_lifecycle, '
            . 'v.created_by AS latest_created_by '
            . 'FROM review_requests r LEFT JOIN content_db.content_items i '
            . 'ON i.site_id = r.site_id AND i.content_id = r.content_id '
            . 'LEFT JOIN content_db.content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
            . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_db.content_versions v2 '
            . 'WHERE v2.site_id = i.site_id AND v2.content_id = i.content_id) '
            . 'WHERE r.site_id = :site AND r.review_id = :id');
        $query->execute(['site' => $site, 'id' => $id]);
        $review = $query->fetch();
        if (!is_array($review) || $review['status'] !== 'pending') {
            throw new InvalidArgumentException('Die Prüfanfrage ist nicht mehr offen.');
        }
        if ($action === 'withdrawn') {
            if ($user['role_key'] !== 'admin' && $review['requested_by'] !== $user['user_id']) {
                throw new InvalidArgumentException('Nur die anfragende Person oder Admins dürfen diese Anfrage zurückziehen.');
            }
        } elseif ($review['deleted_at'] !== null || $review['latest_id'] !== $review['version_id']
            || $review['latest_lifecycle'] !== 'draft') {
            throw new InvalidArgumentException('Die angefragte Fassung ist nicht mehr aktuell. Bitte die Anfrage zurückziehen.');
        }
        if ($action === 'approved' && splitSiteConfig()['require_separate_reviewer']
            && (!is_string($review['latest_created_by']) || $review['latest_created_by'] === ''
                || $user['user_id'] === $review['latest_created_by'] || $user['user_id'] === $review['requested_by'])) {
            throw new InvalidArgumentException('Die Freigabe muss durch eine andere Person als Erstellung und Prüfanfrage erfolgen.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $update = $db->prepare("UPDATE review_requests SET status = :status, decided_by = :actor, "
            . "decided_at = :now, comment = :comment WHERE site_id = :site AND review_id = :id AND status = 'pending'");
        $update->execute(['status' => $action, 'actor' => $user['user_id'], 'now' => $now,
            'comment' => trim($comment), 'site' => $site, 'id' => $id]);
        if ($update->rowCount() !== 1) {
            throw new InvalidArgumentException('Die Prüfanfrage wurde zwischenzeitlich geändert.');
        }
        if ($review['requested_by'] !== $user['user_id']) {
            splitWorkflowNotify($db, $site, $review['requested_by'], $id, $action, $now);
        }
        if ($review['assigned_to'] !== null && $review['assigned_to'] !== $user['user_id']
            && $review['assigned_to'] !== $review['requested_by']) {
            splitWorkflowNotify($db, $site, $review['assigned_to'], $id, $action, $now);
        }
        foreach ($mentions as $recipient) {
            splitWorkflowNotify($db, $site, $recipient, $id, 'mentioned', $now);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function splitWorkflowQueue(string $site, array $user, int $limit = 50, int $offset = 0, bool $onlyAssigned = false): array
{
    if (!in_array($user['role_key'], ['admin', 'editor', 'reviewer'], true)
        || ($onlyAssigned && $user['role_key'] !== 'admin')
        || $limit < 1 || $limit > 100 || $offset < 0 || $offset > 5000000) {
        throw new InvalidArgumentException('Der Zugriff auf die Prüfliste ist ungültig.');
    }
    $db = splitWorkflowDatabase();
    $sql = 'SELECT r.*, v.title, v.version_no, v.lifecycle, v.created_by, i.deleted_at, '
        . '(SELECT v2.version_id FROM content_db.content_versions v2 WHERE v2.site_id = r.site_id '
        . 'AND v2.content_id = r.content_id ORDER BY v2.version_no DESC LIMIT 1) AS latest_id '
        . 'FROM review_requests r LEFT JOIN content_db.content_items i '
        . 'ON i.site_id = r.site_id AND i.content_id = r.content_id AND i.deleted_at IS NULL '
        . 'LEFT JOIN content_db.content_versions v ON v.site_id = i.site_id '
        . 'AND v.content_id = i.content_id AND v.version_id = r.version_id '
        . "WHERE r.site_id = :site AND r.status = 'pending' "
        . ($user['role_key'] === 'editor' ? 'AND r.requested_by = :actor ' : '')
        . ($onlyAssigned ? 'AND r.assigned_to = :assignee ' : '')
        . 'ORDER BY r.requested_at, r.review_id LIMIT :limit OFFSET :offset';
    $query = $db->prepare($sql);
    $query->bindValue(':site', $site);
    if ($user['role_key'] === 'editor') {
        $query->bindValue(':actor', $user['user_id']);
    }
    if ($onlyAssigned) {
        $query->bindValue(':assignee', $user['user_id']);
    }
    $query->bindValue(':limit', $limit, PDO::PARAM_INT);
    $query->bindValue(':offset', $offset, PDO::PARAM_INT);
    $query->execute();
    return $query->fetchAll();
}

function splitWorkflowQueueCount(string $site, array $user, bool $onlyAssigned = false): int
{
    if ($onlyAssigned && $user['role_key'] !== 'admin') {
        throw new InvalidArgumentException('Der Zugriff auf zugewiesene Prüfungen ist ungültig.');
    }
    $query = splitWorkflowDatabase()->prepare("SELECT COUNT(*) FROM review_requests "
        . "WHERE site_id = :site AND status = 'pending' "
        . ($user['role_key'] === 'editor' ? 'AND requested_by = :actor ' : '')
        . ($onlyAssigned ? 'AND assigned_to = :assignee' : ''));
    $params = ['site' => $site];
    if ($user['role_key'] === 'editor') {
        $params['actor'] = $user['user_id'];
    }
    if ($onlyAssigned) {
        $params['assignee'] = $user['user_id'];
    }
    $query->execute($params);
    return (int) $query->fetchColumn();
}

function splitWorkflowHistory(string $site, array $user, int $offset = 0): array
{
    if ($offset < 0 || $offset > 5000000) {
        throw new InvalidArgumentException('Die Verlaufsseite ist ungültig.');
    }
    $query = splitWorkflowDatabase()->prepare('SELECT r.*, v.title FROM review_requests r '
        . 'LEFT JOIN content_db.content_items i ON i.site_id = r.site_id AND i.content_id = r.content_id AND i.deleted_at IS NULL '
        . 'LEFT JOIN content_db.content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . "AND v.version_id = r.version_id WHERE r.site_id = :site AND r.status <> 'pending' "
        . ($user['role_key'] === 'admin' ? '' : 'AND r.requested_by = :actor ')
        . 'ORDER BY r.decided_at DESC, r.review_id DESC LIMIT 50 OFFSET :offset');
    $params = ['site' => $site];
    if ($user['role_key'] !== 'admin') {
        $params['actor'] = $user['user_id'];
    }
    foreach ($params as $key => $value) {
        $query->bindValue(':' . $key, $value);
    }
    $query->bindValue(':offset', $offset, PDO::PARAM_INT);
    $query->execute();
    return $query->fetchAll();
}

function splitWorkflowHistoryCount(string $site, array $user): int
{
    $query = splitWorkflowDatabase()->prepare("SELECT COUNT(*) FROM review_requests "
        . "WHERE site_id = :site AND status <> 'pending' "
        . ($user['role_key'] === 'admin' ? '' : 'AND requested_by = :actor'));
    $params = ['site' => $site];
    if ($user['role_key'] !== 'admin') {
        $params['actor'] = $user['user_id'];
    }
    $query->execute($params);
    return (int) $query->fetchColumn();
}

function splitWorkflowReview(string $site, array $user, string $id): ?array
{
    if (!splitWorkflowId($id)) {
        throw new InvalidArgumentException('Die Prüfanfrage ist ungültig.');
    }
    $query = splitWorkflowDatabase()->prepare(
        'SELECT r.*, v.title, v.version_no, v.lifecycle, v.created_by, (SELECT v2.version_id FROM content_db.content_versions v2 '
        . 'WHERE v2.site_id = r.site_id AND v2.content_id = r.content_id ORDER BY v2.version_no DESC LIMIT 1) AS latest_id '
        . 'FROM review_requests r '
        . 'LEFT JOIN content_db.content_items i ON i.site_id = r.site_id AND i.content_id = r.content_id AND i.deleted_at IS NULL '
        . 'LEFT JOIN content_db.content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_id = r.version_id WHERE r.site_id = :site AND r.review_id = :id '
        . ($user['role_key'] === 'admin' ? '' : 'AND (r.requested_by = :actor OR EXISTS '
            . "(SELECT 1 FROM workflow_notifications n WHERE n.site_id = r.site_id AND n.review_id = r.review_id "
            . "AND n.user_id = :mentioned_actor AND n.kind = 'mentioned'))")
    );
    $params = ['site' => $site, 'id' => $id];
    if ($user['role_key'] !== 'admin') {
        $params['actor'] = $user['user_id'];
        $params['mentioned_actor'] = $user['user_id'];
    }
    $query->execute($params);
    $review = $query->fetch();
    return is_array($review) ? $review : null;
}

function splitWorkflowNotifications(string $site, array $user, int $limit = 5, int $offset = 0): array
{
    if ($limit < 1 || $limit > 100 || $offset < 0 || $offset > 5000000) {
        throw new InvalidArgumentException('Die Benachrichtigungsseite ist ungültig.');
    }
    $query = splitWorkflowDatabase()->prepare(
        'SELECT n.*, r.content_id, r.version_id, v.title FROM workflow_notifications n '
        . 'JOIN review_requests r ON r.site_id = n.site_id AND r.review_id = n.review_id '
        . 'LEFT JOIN content_db.content_items i ON i.site_id = r.site_id AND i.content_id = r.content_id AND i.deleted_at IS NULL '
        . 'LEFT JOIN content_db.content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_id = r.version_id WHERE n.site_id = :site AND n.user_id = :user '
        . ($user['role_key'] === 'admin' ? '' : "AND n.kind <> 'requested' ")
        . 'ORDER BY n.created_at DESC, n.notification_id DESC LIMIT :limit OFFSET :offset'
    );
    $query->bindValue(':site', $site);
    $query->bindValue(':user', $user['user_id']);
    $query->bindValue(':limit', $limit, PDO::PARAM_INT);
    $query->bindValue(':offset', $offset, PDO::PARAM_INT);
    $query->execute();
    return $query->fetchAll();
}

function splitWorkflowNotificationCount(string $site, array $user, bool $unread = false): int
{
    $query = splitWorkflowDatabase()->prepare(
        'SELECT COUNT(*) FROM workflow_notifications WHERE site_id = :site AND user_id = :user '
        . ($user['role_key'] === 'admin' ? '' : "AND kind <> 'requested' ")
        . ($unread ? 'AND read_at IS NULL' : '')
    );
    $query->execute(['site' => $site, 'user' => $user['user_id']]);
    return (int) $query->fetchColumn();
}

function splitWorkflowMarkRead(string $site, array $user, string $id): void
{
    if (!splitWorkflowId($id)) {
        throw new InvalidArgumentException('Die Benachrichtigung ist ungültig.');
    }
    $query = splitWorkflowDatabase()->prepare('UPDATE workflow_notifications SET read_at = :now '
        . 'WHERE site_id = :site AND user_id = :user AND notification_id = :id AND read_at IS NULL '
        . ($user['role_key'] === 'admin' ? '' : "AND kind <> 'requested'"));
    $query->execute(['now' => gmdate('Y-m-d\TH:i:s\Z'), 'site' => $site, 'user' => $user['user_id'], 'id' => $id]);
    if ($query->rowCount() !== 1) {
        throw new InvalidArgumentException('Die Benachrichtigung wurde nicht gefunden oder bereits gelesen.');
    }
}

function splitDashboardCards(string $role): array
{
    return $role === 'admin'
        ? ['tasks' => 'Meine Feldaufgaben', 'queue' => 'Freigabe-Queue', 'recent' => 'Zuletzt bearbeitet',
            'schedule' => 'Termine', 'status' => 'Fassungsstatus', 'activity' => 'Aktivität', 'quick' => 'Schnellzugriff', 'metrics' => 'Seitenaufrufe']
        : ['queue' => 'Meine Prüfanfragen', 'recent' => 'Zuletzt bearbeitet', 'schedule' => 'Termine',
            'status' => 'Fassungsstatus', 'quick' => 'Schnellzugriff'];
}

function splitDashboardPreferences(string $site, string $user, string $role, array $allowed): array
{
    $keys = array_keys($allowed);
    $query = splitWorkflowDatabase()->prepare(
        'SELECT cards_json FROM dashboard_preferences WHERE site_id = :site AND user_id = :user'
    );
    $query->execute(['site' => $site, 'user' => $user]);
    $stored = $query->fetchColumn();
    if ($stored === false) {
        return splitDashboardRolePreferences($site, $role, $allowed);
    }
    return splitDashboardDecodePreferences($stored, $allowed);
}

function splitDashboardRolePreferences(string $site, string $role, array $allowed): array
{
    $keys = array_keys($allowed);
    $query = splitWorkflowDatabase()->prepare(
        'SELECT cards_json FROM dashboard_role_preferences WHERE site_id = :site AND role_key = :role'
    );
    $query->execute(['site' => $site, 'role' => $role]);
    $stored = $query->fetchColumn();
    return $stored === false ? ['order' => $keys, 'visible' => $keys] : splitDashboardDecodePreferences($stored, $allowed);
}

function splitDashboardDecodePreferences(string $stored, array $allowed): array
{
    $keys = array_keys($allowed);
    $data = json_decode($stored, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !is_array($data['order'] ?? null) || !is_array($data['visible'] ?? null)
        || !array_is_list($data['order']) || !array_is_list($data['visible'])) {
        throw new SplitRuntimeException('Die Dashboard-Einstellungen sind ungültig.');
    }
    foreach (array_merge($data['order'], $data['visible']) as $key) {
        if (!is_string($key) || !preg_match('/\A[a-z_]{1,32}\z/D', $key)) {
            throw new SplitRuntimeException('Die Dashboard-Einstellungen sind ungültig.');
        }
    }
    $order = array_values(array_unique(array_intersect($data['order'], $keys)));
    $new = array_values(array_diff($keys, $data['order']));
    return ['order' => array_merge($order, $new),
        'visible' => array_values(array_unique(array_merge(array_intersect($data['visible'], $keys), $new)))];
}

function splitDashboardEncodePreferences(array $allowed, mixed $positions, mixed $visible): string
{
    if (!is_array($positions) || !is_array($visible) || count($positions) !== count($allowed)) {
        throw new InvalidArgumentException('Die Dashboard-Einstellungen sind ungültig.');
    }
    $ordered = [];
    foreach ($allowed as $key => $_label) {
        $position = $positions[$key] ?? null;
        if (!is_string($position) || preg_match('/\A[1-9][0-9]?\z/D', $position) !== 1
            || (int) $position > count($allowed) || isset($ordered[(int) $position])) {
            throw new InvalidArgumentException('Bitte jeder Kachel eine eindeutige Position zuweisen.');
        }
        $ordered[(int) $position] = $key;
    }
    foreach ($visible as $key) {
        if (!is_string($key) || !array_key_exists($key, $allowed)) {
            throw new InvalidArgumentException('Die Dashboard-Einstellungen enthalten eine unzulässige Kachel.');
        }
    }
    if (count($visible) !== count(array_unique($visible))) {
        throw new InvalidArgumentException('Die Dashboard-Einstellungen enthalten doppelte Kacheln.');
    }
    ksort($ordered);
    return json_encode(['order' => array_values($ordered), 'visible' => array_values($visible)], JSON_THROW_ON_ERROR);
}

function splitDashboardSavePreferences(string $site, string $user, array $allowed, mixed $positions, mixed $visible): void
{
    $cards = splitDashboardEncodePreferences($allowed, $positions, $visible);
    $query = splitWorkflowDatabase()->prepare('INSERT INTO dashboard_preferences (site_id, user_id, cards_json) '
        . 'VALUES (:site, :user, :cards) ON CONFLICT(site_id, user_id) DO UPDATE SET cards_json = excluded.cards_json');
    $query->execute(['site' => $site, 'user' => $user, 'cards' => $cards]);
}

function splitDashboardResetPreferences(string $site, string $user): void
{
    $query = splitWorkflowDatabase()->prepare(
        'DELETE FROM dashboard_preferences WHERE site_id = :site AND user_id = :user'
    );
    $query->execute(['site' => $site, 'user' => $user]);
}

function splitDashboardSaveRolePreferences(string $site, string $actor, string $role, mixed $positions, mixed $visible): void
{
    if ($site !== splitSiteConfig()['site_id'] || !in_array($role, ['admin', 'editor'], true)) {
        throw new InvalidArgumentException('Die Rolle für die Dashboard-Vorgabe ist ungültig.');
    }
    splitAssertAdminActor(splitCmsDatabase(), $site, $actor);
    $cards = splitDashboardEncodePreferences(splitDashboardCards($role), $positions, $visible);
    $query = splitWorkflowDatabase()->prepare('INSERT INTO dashboard_role_preferences (site_id, role_key, cards_json) '
        . 'VALUES (:site, :role, :cards) ON CONFLICT(site_id, role_key) DO UPDATE SET cards_json = excluded.cards_json');
    $query->execute(['site' => $site, 'role' => $role, 'cards' => $cards]);
}

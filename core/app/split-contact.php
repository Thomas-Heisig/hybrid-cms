<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'contact-inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-public-legal.php';

const SPLIT_CONTACT_MESSAGE_LIMIT = 500;
const SPLIT_CONTACT_SITE_LIMIT = 60;
const SPLIT_CONTACT_WINDOW = 3600;

final class SplitContactLimitException extends RuntimeException {}

function splitContactDatabase(bool $create): ?PDO
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    if (is_link($state) || !is_dir($state)) {
        throw new SplitRuntimeException('Das private Laufzeitverzeichnis ist nicht verfügbar.');
    }
    $path = $state . DIRECTORY_SEPARATOR . 'contact.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Der private Kontakteingang ist nicht verfügbar.');
    }
    if (!file_exists($path)) {
        $query = splitCmsDatabase()->prepare(
            "SELECT 1 FROM cms_audit_events WHERE site_id = :site AND action = 'contact.settings_requested' LIMIT 1"
        );
        $query->execute(['site' => splitSiteConfig()['site_id']]);
        if ($query->fetchColumn() !== false) {
            throw new SplitRuntimeException('Der zuvor eingerichtete private Kontakteingang fehlt.');
        }
        if (!$create) {
            return null;
        }
    }
    $previousMask = umask(0077);
    try {
        $database = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $database->exec('PRAGMA busy_timeout = 5000');
        if (!$create) {
            if ((int) $database->query('PRAGMA user_version')->fetchColumn() !== 1) {
                throw new SplitRuntimeException('Die Kontakteingangsversion wird nicht unterstützt.');
            }
            return $database;
        }
        $database->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $database->query('PRAGMA user_version')->fetchColumn();
            if ($version === 0 && $create) {
                $tables = (int) $database->query(
                    "SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'"
                )->fetchColumn();
                if ($tables !== 0) {
                    throw new SplitRuntimeException('Der Kontakteingang ist ungültig.');
                }
                $database->exec(
                    'CREATE TABLE contact_settings (site_id TEXT PRIMARY KEY NOT NULL, enabled INTEGER NOT NULL '
                    . 'CHECK (enabled IN (0, 1))) WITHOUT ROWID'
                );
                $database->exec(
                    'CREATE TABLE contact_messages (site_id TEXT NOT NULL, message_id TEXT NOT NULL, '
                    . 'received_at TEXT NOT NULL, name TEXT NOT NULL, email TEXT NOT NULL, message TEXT NOT NULL, '
                    . 'PRIMARY KEY (site_id, message_id)) WITHOUT ROWID'
                );
                $database->exec('CREATE TABLE contact_submissions (site_id TEXT NOT NULL, submitted_at INTEGER NOT NULL)');
                $database->exec('CREATE INDEX contact_submissions_site_time ON contact_submissions (site_id, submitted_at)');
                $insert = $database->prepare('INSERT INTO contact_settings (site_id, enabled) VALUES (:site, 0)');
                $insert->execute(['site' => splitSiteConfig()['site_id']]);
                $database->exec('PRAGMA user_version = 1');
            } elseif ($version !== 1) {
                throw new SplitRuntimeException('Die Kontakteingangsversion wird nicht unterstützt.');
            }
            $database->exec('COMMIT');
        } catch (Throwable $error) {
            $database->exec('ROLLBACK');
            throw $error;
        }
        return $database;
    } finally {
        umask($previousMask);
    }
}

function splitContactEnabled(?PDO $database, string $siteId): bool
{
    if ($database === null) {
        return false;
    }
    $query = $database->prepare('SELECT enabled FROM contact_settings WHERE site_id = :site');
    $query->execute(['site' => $siteId]);
    $value = $query->fetchColumn();
    if ($value !== 0 && $value !== 1 && $value !== '0' && $value !== '1') {
        throw new SplitRuntimeException('Die Kontakteinstellung ist ungültig.');
    }
    return (int) $value === 1;
}

/** Public access fails closed for submission but permits a published contact-information fallback. */
function splitContactPublicDatabase(string $siteId): ?PDO
{
    try {
        $database = splitContactDatabase(false);
        return splitContactEnabled($database, $siteId) ? $database : null;
    } catch (SplitRuntimeException | PDOException $error) {
        error_log('Contact form unavailable: ' . $error->getMessage());
        return null;
    }
}

function splitContactPublicLinkAvailable(string $siteId): bool
{
    return splitContactPublicDatabase($siteId) !== null || splitPublicLegalHref('contact') !== null;
}

function splitContactSetEnabled(bool $enabled, bool $expected, string $actorId): void
{
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database = splitContactDatabase(true);
    if ($database === null) {
        throw new SplitRuntimeException('Der Kontakteingang ist nicht verfügbar.');
    }
    $database->exec('BEGIN IMMEDIATE');
    try {
        if (splitContactEnabled($database, $siteId) !== $expected) {
            throw new InvalidArgumentException('Die Kontakteinstellung wurde geändert. Bitte neu laden.');
        }
        splitRecordAudit($cms, $siteId, $actorId, 'contact.settings_requested', 'contact', 'settings',
            ['enabled' => $enabled], gmdate('Y-m-d\TH:i:s\Z'));
        $update = $database->prepare('UPDATE contact_settings SET enabled = :enabled WHERE site_id = :site');
        $update->execute(['enabled' => (int) $enabled, 'site' => $siteId]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $actorId, 'contact.settings_changed', 'contact', 'settings',
        ['enabled' => $enabled], gmdate('Y-m-d\TH:i:s\Z'));
}

function splitContactSubmit(PDO $database, string $siteId, array $input, int $now): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || $now < 0) {
        throw new InvalidArgumentException('Die Kontaktanfrage ist ungültig.');
    }
    $submission = \HybridCms\ContactInbox\normalizeSubmission($input);
    $database->exec('BEGIN IMMEDIATE');
    try {
        if (!splitContactEnabled($database, $siteId)) {
            throw new InvalidArgumentException('Das Kontaktformular ist nicht aktiviert.');
        }
        $delete = $database->prepare('DELETE FROM contact_submissions WHERE submitted_at <= :cutoff');
        $delete->execute(['cutoff' => $now - SPLIT_CONTACT_WINDOW]);
        $count = $database->prepare('SELECT COUNT(*) FROM contact_submissions WHERE site_id = :site');
        $count->execute(['site' => $siteId]);
        $messageCount = $database->prepare('SELECT COUNT(*) FROM contact_messages WHERE site_id = :site');
        $messageCount->execute(['site' => $siteId]);
        if ((int) $count->fetchColumn() >= SPLIT_CONTACT_SITE_LIMIT
            || (int) $messageCount->fetchColumn() >= SPLIT_CONTACT_MESSAGE_LIMIT) {
            throw new SplitContactLimitException('Der Kontakteingang ist vorübergehend ausgelastet.');
        }
        $insert = $database->prepare(
            'INSERT INTO contact_messages (site_id, message_id, received_at, name, email, message) '
            . 'VALUES (:site, :id, :received, :name, :email, :message)'
        );
        $insert->execute([
            'site' => $siteId, 'id' => bin2hex(random_bytes(16)), 'received' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'name' => $submission['name'], 'email' => $submission['email'], 'message' => $submission['message'],
        ]);
        $rate = $database->prepare('INSERT INTO contact_submissions (site_id, submitted_at) VALUES (:site, :time)');
        $rate->execute(['site' => $siteId, 'time' => $now]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
}

function splitContactMessages(PDO $database, string $siteId, string $actorId): array
{
    if ($siteId !== splitSiteConfig()['site_id']) {
        throw new InvalidArgumentException('Die Website ist ungültig.');
    }
    splitAssertAdminActor(splitCmsDatabase(), $siteId, $actorId);
    $query = $database->prepare(
        'SELECT message_id, received_at, name, email, message FROM contact_messages '
        . 'WHERE site_id = :site ORDER BY received_at DESC, message_id DESC'
    );
    $query->execute(['site' => $siteId]);
    return $query->fetchAll();
}

function splitContactDelete(PDO $database, string $siteId, string $messageId, string $actorId): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $messageId) !== 1 || $siteId !== splitSiteConfig()['site_id']) {
        throw new InvalidArgumentException('Die Nachrichtenkennung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database->exec('BEGIN IMMEDIATE');
    try {
        $query = $database->prepare('SELECT 1 FROM contact_messages WHERE site_id = :site AND message_id = :id');
        $query->execute(['site' => $siteId, 'id' => $messageId]);
        if ($query->fetchColumn() === false) {
            throw new InvalidArgumentException('Die Nachricht wurde nicht gefunden.');
        }
        splitRecordAudit($cms, $siteId, $actorId, 'contact.delete_requested', 'contact_message', $messageId,
            [], gmdate('Y-m-d\TH:i:s\Z'));
        $delete = $database->prepare('DELETE FROM contact_messages WHERE site_id = :site AND message_id = :id');
        $delete->execute(['site' => $siteId, 'id' => $messageId]);
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $siteId, $actorId, 'contact.deleted', 'contact_message', $messageId,
        [], gmdate('Y-m-d\TH:i:s\Z'));
}

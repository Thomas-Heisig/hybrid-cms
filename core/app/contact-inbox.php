<?php
declare(strict_types=1);

namespace HybridCms\ContactInbox;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/article-feedback.php';

const SETTINGS_FILE = 'contact-settings.json';
const INBOX_FILE = 'contact-inbox.json';
const LOCK_FILE = 'contact-inbox.lock';
const RATE_FILE = 'contact-rate.json';
const MAX_MESSAGES = 500;
const MAX_STATE_BYTES = 8_000_000;
const MAX_NAME_LENGTH = 80;
const MAX_MESSAGE_LENGTH = 3000;
const MAX_MESSAGE_BYTES = 10000;
const SESSION_LIMIT = 5;
const SITE_LIMIT = 60;
const WINDOW_SECONDS = 3600;

final class ContactInboxException extends RuntimeException {}
final class ContactLimitException extends RuntimeException {}

/** A trusted site adapter may retain its existing private filenames. No request parameter or URL can override them. */
function filenames(): array
{
    $defaults = ['settings'=>SETTINGS_FILE, 'inbox'=>INBOX_FILE, 'lock'=>LOCK_FILE];
    $names = function_exists('hybridCmsSiteContactFileNames') ? \hybridCmsSiteContactFileNames() : $defaults;
    if (!is_array($names) || array_diff_key($defaults, $names) || array_diff_key($names, $defaults)) {
        throw new ContactInboxException('Kontakt-Dateinamen sind nicht korrekt konfiguriert.');
    }
    foreach ($names as $key => $name) {
        $suffix = match ($key) {
            'settings' => '(?:contact-settings|kontakt-einstellungen)\.json',
            'inbox' => '(?:contact-inbox|kontakt)\.json',
            'lock' => '(?:contact-inbox|contact|kontakt)\.lock',
        };
        if (!is_string($name) || strlen($name) > 90 || !preg_match('/\A(?:[a-z0-9]+(?:-[a-z0-9]+)*-)?' . $suffix . '\z/D', $name)) {
            throw new ContactInboxException('Kontakt-Dateinamen sind nicht korrekt konfiguriert.');
        }
    }
    if (count(array_unique($names)) !== 3) {
        throw new ContactInboxException('Kontakt-Dateinamen müssen unterschiedlich sein.');
    }
    // Never let an adapter replace a generic CMS storage/configuration file.
    $reserved = ['storage.json','content.json','update.json','media.json','design.json','plugins.json'];
    if (array_intersect($names, $reserved)) {
        throw new ContactInboxException('Kontakt-Dateiname ist reserviert.');
    }
    return $names;
}

function readSettings(): array
{
    $names = filenames();
    $path = \starterPrivateFile($names['settings']);
    if (!is_file($path)) {
        // Existing site adapters may still carry the enable flag in their old inbox.
        return ['schema'=>1, 'enabled'=>$names['inbox'] !== INBOX_FILE && (readInboxState()['enabled'] ?? false)];
    }
    $settings = \starterReadJson($path, 4096);
    if (array_diff(array_keys($settings), ['schema','enabled']) !== []
        || ($settings['schema'] ?? null) !== 1 || !is_bool($settings['enabled'] ?? null)) {
        throw new ContactInboxException('Kontaktformular-Einstellung ist ungültig.');
    }
    return $settings;
}

function isEnabled(): bool
{
    return readSettings()['enabled'];
}

/** Fail closed without disabling the rest of the public website if contact configuration is damaged. */
function available(): bool
{
    try {
        return isEnabled() && (!function_exists('hybridCmsSiteRouteVisible')
            || \hybridCmsSiteRouteVisible('contact', \starterStorage()));
    } catch (Throwable $problem) {
        error_log('CMS contact settings unavailable: ' . get_class($problem));
        return false;
    }
}

function requireAdministrator(): void
{
    if (!\starterAuthenticated()) {
        throw new ContactInboxException('Der Kontakt-Eingang ist nur für das Haupt-Admin-Konto verfügbar.');
    }
}

function readInboxState(): array
{
    $path = \starterPrivateFile(filenames()['inbox']);
    if (!is_file($path)) {
        return ['schema'=>1, 'messages'=>[]];
    }
    $state = \starterReadJson($path, MAX_STATE_BYTES);
    if (array_diff(array_keys($state), ['schema','enabled','messages']) !== []
        || ($state['schema'] ?? null) !== 1
        || (array_key_exists('enabled', $state) && !is_bool($state['enabled']))
        || !is_array($state['messages'] ?? null) || !array_is_list($state['messages'])
        || count($state['messages']) > MAX_MESSAGES) {
        throw new ContactInboxException('Kontakt-Eingang ist ungültig.');
    }
    $seen = [];
    foreach ($state['messages'] as $entry) {
        validateEntry($entry);
        if (isset($seen[$entry['id']])) {
            throw new ContactInboxException('Doppelte Nachrichtenkennung.');
        }
        $seen[$entry['id']] = true;
    }
    return $state;
}

function validateEntry(mixed $entry): void
{
    if (!is_array($entry) || array_diff(array_keys($entry), ['id','received_at','name','email','message','article']) !== []
        || array_diff(['id','received_at','name','email','message'], array_keys($entry)) !== []
        || !is_string($entry['id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $entry['id'])
        || !is_string($entry['received_at'] ?? null) || strlen($entry['received_at']) > 40
        || strtotime($entry['received_at']) === false) {
        throw new ContactInboxException('Eine Nachricht besitzt ungültige Metadaten.');
    }
    try {
        if (array_key_exists('article', $entry)) {
            \HybridCms\ArticleFeedback\validateContext($entry['article']);
        }
        normalizeSubmission($entry, isset($entry['article']));
    } catch (InvalidArgumentException $problem) {
        throw new ContactInboxException('Eine gespeicherte Nachricht ist ungültig.', 0, $problem);
    }
}

function normalizeSubmission(array $input, bool $isFeedback = false): array
{
    $name = cleanText($input['name'] ?? ($isFeedback ? '' : null), MAX_NAME_LENGTH * 4);
    $email = cleanText($input['email'] ?? ($isFeedback ? '' : null), 254);
    $message = cleanText($input['message'] ?? null, MAX_MESSAGE_BYTES);
    if ((!$isFeedback && $name === '') || mb_strlen($name) > MAX_NAME_LENGTH || preg_match('/[\x00-\x1f\x7f]/u', $name)) {
        throw new InvalidArgumentException('Bitte einen Namen mit höchstens 80 Zeichen angeben.');
    }
    if ((!$isFeedback || $email !== '') && (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\x00-\x20\x7f]/', $email))) {
        throw new InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben.');
    }
    $message = str_replace(["\r\n", "\r"], "\n", $message);
    if ($message === '' || mb_strlen($message) > MAX_MESSAGE_LENGTH
        || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $message)) {
        throw new InvalidArgumentException('Bitte eine Nachricht mit höchstens 3000 Zeichen angeben.');
    }
    return ['name'=>$name, 'email'=>$email, 'message'=>$message];
}

function cleanText(mixed $value, int $maxBytes): string
{
    if (!is_string($value) || strlen($value) > $maxBytes || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Bitte die vorgesehenen Kontaktfelder vollständig ausfüllen.');
    }
    return trim($value);
}

/** Only timestamps, not visitor IPs, cookies or identities, enter the global abuse budget. */
function recentTimestamps(mixed $timestamps, int $now): array
{
    if (!is_array($timestamps)) {
        return [];
    }
    return array_values(array_filter($timestamps, static fn(mixed $stamp): bool =>
        is_int($stamp) && $stamp > $now - WINDOW_SECONDS && $stamp <= $now));
}

function readRateState(): array
{
    $path = \starterPrivateFile(RATE_FILE);
    if (!is_file($path)) {
        return [];
    }
    $state = \starterReadJson($path, 4096);
    if (!is_array($state['recent'] ?? null) || !array_is_list($state['recent'])
        || count($state['recent']) > SITE_LIMIT || array_keys($state) !== ['schema','recent']
        || ($state['schema'] ?? null) !== 1) {
        throw new ContactInboxException('Kontakt-Ratenlimit ist ungültig.');
    }
    foreach ($state['recent'] as $timestamp) {
        if (!is_int($timestamp) || $timestamp < 0) {
            throw new ContactInboxException('Kontakt-Ratenlimit ist ungültig.');
        }
    }
    return $state['recent'];
}

function submit(array $input, ?array $article = null): string
{
    $message = normalizeSubmission($input, $article !== null);
    if ($article !== null) {
        $article['reason'] = $input['reason'] ?? 'note';
        \HybridCms\ArticleFeedback\validateContext($article);
        $message['article'] = $article;
    }
    $id = bin2hex(random_bytes(16));
    $names = filenames();
    \starterLocked($names['lock'], LOCK_EX, static function () use ($names, $message, $id): void {
        $settings = readSettings();
        if (!$settings['enabled'] || !available()) {
            throw new ContactInboxException('Der Kontakt-Eingang ist deaktiviert.');
        }
        $state = readInboxState();
        $now = time();
        $recent = recentTimestamps(readRateState(), $now);
        if (count($recent) >= SITE_LIMIT || count($state['messages']) >= MAX_MESSAGES) {
            throw new ContactLimitException('Der Kontakt-Eingang ist momentan ausgelastet.');
        }
        $recent[] = $now;
        // Reserve budget before persisting the message; if storage fails the submission fails
        // closed, and the original inbox file remains compatible with its predecessor.
        \starterAtomicJson(\starterPrivateFile(RATE_FILE), ['schema'=>1,'recent'=>$recent]);
        $state['messages'][] = ['id'=>$id, 'received_at'=>gmdate('c', $now)] + $message;
        \starterAtomicJson(\starterPrivateFile($names['inbox']), $state);
    });
    return $id;
}

function setEnabled(bool $enabled): void
{
    requireAdministrator();
    $names = filenames();
    \starterLocked($names['lock'], LOCK_EX, static function () use ($enabled, $names): void {
        readSettings();
        \starterAtomicJson(\starterPrivateFile($names['settings']), ['schema'=>1, 'enabled'=>$enabled]);
    });
}

function deleteMessage(string $id): void
{
    requireAdministrator();
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
        throw new InvalidArgumentException('Nachrichtenkennung ist ungültig.');
    }
    $names = filenames();
    \starterLocked($names['lock'], LOCK_EX, static function () use ($names, $id): void {
        $state = readInboxState();
        $remaining = array_values(array_filter($state['messages'],
            static fn(array $entry): bool => !hash_equals($entry['id'], $id)));
        if (count($remaining) === count($state['messages'])) {
            throw new InvalidArgumentException('Die Nachricht wurde nicht gefunden.');
        }
        $state['messages'] = $remaining;
        \starterAtomicJson(\starterPrivateFile($names['inbox']), $state);
    });
}

function adminState(): array
{
    requireAdministrator();
    return \starterLocked(filenames()['lock'], LOCK_SH, static function (): array {
        $messages = readInboxState()['messages'];
        usort($messages, static fn(array $a, array $b): int =>
            strcmp($b['received_at'], $a['received_at']) ?: strcmp($b['id'], $a['id']));
        return ['settings'=>readSettings(), 'messages'=>$messages];
    });
}

/** Does not expose validation/storage faults, nor reflect visitor-submitted HTML. */
function handlePublicSubmission(array $post, ?array $article = null): string
{
    \checkCsrf();
    unset($_SESSION['contact_inbox_success']);
    if (($_SERVER['CONTENT_LENGTH'] ?? 0) > 40_000 || isset($_FILES) && $_FILES !== []) {
        http_response_code(413);
        return 'Die Nachricht ist zu groß. Anhänge sind nicht zugelassen.';
    }
    $trap = $post['website'] ?? '';
    if (!is_string($trap) || $trap !== '') {
        $_SESSION['contact_inbox_success'] = true;
        return 'sent';
    }
    $recent = recentTimestamps($_SESSION['contact_inbox_submissions'] ?? [], time());
    if (count($recent) >= SESSION_LIMIT) {
        http_response_code(429);
        return 'Zu viele Nachrichten. Bitte später erneut versuchen.';
    }
    try {
        submit($post, $article);
    } catch (ContactLimitException) {
        http_response_code(429);
        return 'Der Kontakt-Eingang ist momentan ausgelastet. Bitte später erneut versuchen.';
    } catch (InvalidArgumentException $problem) {
        http_response_code(422);
        return $problem->getMessage();
    } catch (Throwable $problem) {
        error_log('CMS contact inbox submission failed: ' . get_class($problem));
        http_response_code(503);
        return 'Die Nachricht konnte nicht gespeichert werden. Bitte später erneut versuchen.';
    }
    $recent[] = time();
    $_SESSION['contact_inbox_submissions'] = $recent;
    $_SESSION['contact_inbox_success'] = true;
    return 'sent';
}

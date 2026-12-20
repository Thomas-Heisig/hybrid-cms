<?php
declare(strict_types=1);

const ROOT = __DIR__ . '/..';
define('DB_FILE', getenv('SITE_DB_PATH') ?: ROOT . '/var/site.sqlite');

class MissingDatabaseException extends RuntimeException {}

function db(): PDO
{
    static $db;
    if ($db instanceof PDO) {
        return $db;
    }
    if (!is_file(DB_FILE)) {
        throw new MissingDatabaseException('Die Datenbank fehlt. Bitte zuerst die Einrichtung auf der Kommandozeile ausführen.');
    }
    $db = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    return $db;
}

function h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function startSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $localDevelopment = PHP_SAPI === 'cli-server' &&
        in_array($_SERVER['SERVER_ADDR'] ?? '', ['127.0.0.1', '::1'], true) &&
        in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$secure && !$localDevelopment) {
        http_response_code(403);
        exit('Die Redaktion benötigt eine HTTPS-Verbindung.');
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $secure,
        'samesite' => 'Strict',
        'path' => '/',
    ]);
    session_start();
}

function csrfToken(): string
{
    startSession();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function checkCsrf(): void
{
    if (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals(csrfToken(), $_POST['csrf'])) {
        http_response_code(403);
        exit('Ungültige Anfrage. Bitte die Seite neu laden.');
    }
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function imageUrl(string $url): bool
{
    return $url === '' || (filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https');
}

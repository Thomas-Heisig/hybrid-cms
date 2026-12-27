<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));
define('DB_FILE', getenv('SITE_DB_PATH') ?: ROOT . '/private/state/site.sqlite');

class DatabaseMissingException extends RuntimeException {}

function db(): PDO
{
    static $db;
    if ($db instanceof PDO) {
        return $db;
    }
    if (!is_file(DB_FILE)) {
        throw new DatabaseMissingException('Die Datenbank fehlt. Bitte zuerst die Einrichtung auf der Kommandozeile ausführen.');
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
    // Use the web server's TLS flag. Client forwarding headers cannot grant editor access.
    $https = $_SERVER['HTTPS'] ?? '';
    $secure = is_string($https) && in_array(strtolower($https), ['on','1'], true);
    $localDevelopment = PHP_SAPI === 'cli-server'
        && in_array($_SERVER['SERVER_NAME'] ?? '', ['127.0.0.1','::1'], true)
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true);
    if (!$secure && !$localDevelopment) {
        http_response_code(403);
        exit('Die Redaktion benötigt eine HTTPS-Verbindung.');
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        if ($secure && !session_get_cookie_params()['secure']) {
            throw new RuntimeException('HTTPS-Sitzung wurde ohne sichere Cookie-Einstellungen gestartet.');
        }
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $cookies = ['httponly' => true, 'samesite' => 'Strict', 'path' => '/'];
    // Plain HTTP sessions are allowed only for a PHP development server bound to loopback.
    $configured = $secure
        ? session_set_cookie_params(['secure' => true] + $cookies)
        : session_set_cookie_params(['secure' => false] + $cookies);
    if (!$configured || !session_start()) {
        throw new RuntimeException('Die Redaktionssitzung konnte nicht gestartet werden.');
    }
}

/**
 * End the server-side session and expire its matching browser cookie.
 * Invoke only after an authenticated POST and CSRF validation.
 */
function endSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Es ist keine aktive Redaktionssitzung vorhanden.');
    }
    $name = session_name();
    $params = session_get_cookie_params();
    $_SESSION = [];
    if (!session_destroy()) {
        throw new RuntimeException('Die Redaktionssitzung konnte nicht beendet werden.');
    }
    if (!setcookie($name, '', [
        'expires' => time() - 3600,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
    ])) {
        throw new RuntimeException('Das Redaktionscookie konnte nicht entfernt werden.');
    }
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

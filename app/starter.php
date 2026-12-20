<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/format.php';

function starter_authenticated(): bool
{
    start_session();
    if (empty($_SESSION['admin'])) { return false; }
    $version = starter_storage()->passwordVersion();
    $valid = $version !== '' && (int)($_SESSION['last_activity'] ?? 0) >= time()-3600 &&
        is_string($_SESSION['password_version'] ?? null) && hash_equals($version,$_SESSION['password_version']);
    if (!$valid) {
        unset($_SESSION['admin'],$_SESSION['password_version'],$_SESSION['last_activity']);
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

function starter_headers(bool $admin = false): void
{
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store');
    if ($admin) {
        header('X-Robots-Tag: noindex, nofollow');
    }
}

function starter_page(string $title): void
{
    $name = starter_storage()->name(); ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title . ' · ' . $name) ?></title>
<link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="assets/cms.css">
<link rel="stylesheet" href="assets/starter.css">
</head>
<body class="theme-stone starter">
<a class="skip" href="#inhalt">Zum Inhalt springen</a>
<header class="header"><a class="brand" href="index.php"><?= h($name) ?></a></header>
<main id="inhalt" class="starter-main" tabindex="-1">
<?php
}

function starter_end(): void
{
    echo '</main><footer class="starter-footer"><a href="index.php">Startseite</a> · <a href="admin.php">Redaktion</a></footer></body></html>';
}

function starter_text(array $input, string $key, int $max): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Eingabe nicht gültig: ' . $key);
    }
    return trim($value);
}

function starter_error(Throwable $error): never
{
    // Do not disclose database paths or exception contents to public visitors.
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Die Website ist vorübergehend nicht verfügbar.');
}

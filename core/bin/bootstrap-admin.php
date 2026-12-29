<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

require_once __DIR__ . '/../app/split-sqlite-capabilities.php';
splitAssertSqliteRuntime();

$loginName = $argv[1] ?? '';
$displayName = $argv[2] ?? '';
$password = getenv('CMS_BOOTSTRAP_PASSWORD');
if (!is_string($loginName) || preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D', $loginName) !== 1
    || !is_string($displayName) || trim($displayName) === '' || strlen($displayName) > 120
    || !mb_check_encoding($displayName, 'UTF-8')
    || !is_string($password) || strlen($password) > 72 || str_contains($password, "\0")
    || !mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 16) {
    fwrite(STDERR, "Aufruf: CMS_BOOTSTRAP_PASSWORD=<mindestens 16 Zeichen, höchstens 72 Bytes> php core/bin/bootstrap-admin.php <Login> <Anzeigename>\n");
    exit(2);
}

require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

$site = splitSiteInstance();
$cms = splitCmsDatabase();
$userId = bin2hex(random_bytes(16));
$passwordHash = password_hash($password, PASSWORD_DEFAULT);
if (!is_string($passwordHash)) {
    throw new RuntimeException('Das Administratorkennwort konnte nicht sicher gehasht werden.');
}
$cms->exec('BEGIN IMMEDIATE');
try {
    // Serialize the existing CLI bootstrap with the optional first-owner web path.
    $existingAdmin = $cms->prepare(
        "SELECT 1 FROM cms_user_roles ur JOIN cms_users u "
        . 'ON u.site_id = ur.site_id AND u.user_id = ur.user_id '
        . "WHERE ur.site_id = :site_id AND ur.role_key = 'admin' AND u.status = 'active' LIMIT 1"
    );
    $existingAdmin->execute(['site_id' => $site['site_id']]);
    $activeAdmin = $existingAdmin->fetchColumn() !== false;
    $existingAdmin->closeCursor();
    if ($activeAdmin) {
        throw new RuntimeException('Ein aktives Administratorkonto ist bereits vorhanden.');
    }
    $insertUser = $cms->prepare(
        'INSERT INTO cms_users '
        . '(site_id, user_id, login_name, display_name, password_hash, status, created_at, updated_at) '
        . 'VALUES (:site_id, :user_id, :login_name, :display_name, :password_hash, :status, :created_at, :updated_at)'
    );
    $insertUser->execute([
        'site_id' => $site['site_id'],
        'user_id' => $userId,
        'login_name' => $loginName,
        'display_name' => trim($displayName),
        'password_hash' => $passwordHash,
        'status' => 'active',
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    $grant = $cms->prepare(
        "INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_by, granted_at) "
        . "VALUES (:site_id, :user_id, 'admin', NULL, :granted_at)"
    );
    $grant->execute([
        'site_id' => $site['site_id'],
        'user_id' => $userId,
        'granted_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    $cms->exec('COMMIT');
} catch (Throwable $exception) {
    try { $cms->exec('ROLLBACK'); } catch (Throwable) {}
    throw $exception;
}

fwrite(STDOUT, "Administratorkonto eingerichtet.\n");

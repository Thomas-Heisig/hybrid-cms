<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-login-throttle.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-login-identity.php';

try {
    $site = splitSiteInstance();
    $cms = splitCmsDatabase();
    startSession();
    $error = '';
    $activeUsers = $cms->prepare(
        "SELECT COUNT(*) FROM cms_users WHERE site_id = :site_id AND status = 'active'"
    );
    $activeUsers->execute(['site_id' => $site['site_id']]);
    $needsAdmin = (int) $activeUsers->fetchColumn() === 0;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$needsAdmin) {
        checkCsrf();
        $address = $_SERVER['REMOTE_ADDR'] ?? null;
        if (!is_string($address)) {
            throw new SplitRuntimeException('Die Anmeldeadresse ist nicht verfügbar.');
        }
        $identity = splitLoginIdentity($_POST['login_name'] ?? null);
        // Throttle is site/IP scoped, shared by every spelling and malformed name.
        $retryAfter = splitLoginThrottle($site['site_id'], $address, time());
        if ($retryAfter > 0) {
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
            $error = 'Zu viele Anmeldeversuche. Bitte später erneut versuchen.';
        } else {
            $password = $_POST['password'] ?? null;
            $user = null;
            if ($identity === null || !is_string($password) || strlen($password) > 4096) {
                $error = 'Anmeldung fehlgeschlagen.';
            } else {
                $user = splitFindLoginUser($cms, $site['site_id'], $identity);
                $roles = $cms->prepare(
                    "SELECT role_key FROM cms_user_roles WHERE site_id = :site_id AND user_id = :user_id "
                    . "AND role_key IN ('admin', 'editor', 'reviewer') ORDER BY role_key LIMIT 1"
                );
                if (is_array($user) && password_verify($password, $user['password_hash'])) {
                    $roles->execute(['site_id' => $site['site_id'], 'user_id' => $user['user_id']]);
                    $role = $roles->fetchColumn();
                    if (is_string($role)) {
                        if (!session_regenerate_id(true)) {
                            throw new RuntimeException('Die Anmeldesitzung konnte nicht erneuert werden.');
                        }
                        $now = gmdate('Y-m-d\TH:i:s\Z');
                        $cms->beginTransaction();
                        try {
                            $update = $cms->prepare(
                                'UPDATE cms_users SET last_login_at = :last_login_at '
                                . 'WHERE site_id = :site_id AND user_id = :user_id'
                            );
                            $update->execute([
                                'last_login_at' => $now, 'site_id' => $site['site_id'],
                                'user_id' => $user['user_id'],
                            ]);
                            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'auth.login_verified',
                                'user', $user['user_id'], ['remote_address' => $address], $now);
                            $cms->commit();
                        } catch (Throwable $exception) {
                            if ($cms->inTransaction()) {
                                $cms->rollBack();
                            }
                            throw $exception;
                        }
                        $_SESSION['split_admin_user_id'] = $user['user_id'];
                        $_SESSION['split_password_version'] = hash('sha256', $user['password_hash']);
                        $_SESSION['split_last_activity'] = time();
                        if (!session_write_close()) {
                            throw new RuntimeException('Die Anmeldesitzung konnte nicht gespeichert werden.');
                        }
                        redirect($role === 'reviewer' ? 'admin-review.php' : 'admin-dashboard.php');
                    }
                }
                $error = 'Anmeldung fehlgeschlagen.';
            }
            $actorId = is_array($user) && is_string($user['user_id'] ?? null) ? $user['user_id'] : null;
            splitRecordAudit($cms, $site['site_id'], $actorId, 'auth.login_failed', 'authentication',
                $actorId ?? '', ['remote_address' => $address], gmdate('Y-m-d\TH:i:s\Z'));
            usleep(250000);
        }
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
    }

    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Anmelden', true, true);
    echo '<h1>Redaktionsanmeldung</h1>';
    if (($_GET['password'] ?? null) === 'changed') {
        echo '<p role="status">Das Kennwort wurde geändert. Bitte melden Sie sich erneut an.</p>';
    }
    if (!$needsAdmin && ($_GET['setup'] ?? null) === 'complete') {
        echo '<p role="status">Die neue Website ist eingerichtet. Melden Sie sich mit Ihrem Eigentümerkonto an. '
            . 'Optionale E-Mail-Einstellungen stehen anschließend im Administrationsbereich bereit.</p>';
    }
    if ($needsAdmin) {
        echo '<p>Es ist noch kein Administratorkonto eingerichtet.</p>'
            . '<p>Richten Sie es einmalig über die Kommandozeile ein: '
            . '<code>php core/bin/bootstrap-admin.php &lt;Login&gt; &lt;Anzeigename&gt;</code>. '
            . 'Ersetzen Sie die Platzhalter einschließlich der spitzen Klammern durch die gewünschten Angaben. '
            . 'Das Kennwort wird über die Umgebungsvariable <code>CMS_BOOTSTRAP_PASSWORD</code> übergeben.</p>';
    } else {
        if ($error !== '') {
            echo '<p role="alert">' . h($error) . '</p>';
        }
        echo '<form method="post" action="login.php">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<label for="login_name">Login</label><input id="login_name" name="login_name" required maxlength="64" autocomplete="username">'
            . '<label for="password">Kennwort</label><input id="password" name="password" type="password" required autocomplete="current-password">'
            . '<button type="submit">Anmelden</button></form>';
    }
    splitHtmlEnd('', true, true);
} catch (Throwable $error) {
    splitHttpError($error);
}

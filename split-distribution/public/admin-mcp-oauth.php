<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-mcp-oauth.php';
require_once dirname(__DIR__) . '/core/app/split-admin-layout.php';

try {
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $admin = splitCurrentUser();
    if ($admin === null) {
        redirect('login.php');
    }
    if ($admin['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen OAuth-Verbindungen verwalten.');
    }
    $config = cmsMcpOAuthConfig();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET','POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    if ($method === 'POST') {
        checkCsrf();
        $nonce = $_POST['nonce'] ?? null;
        $expected = $_SESSION['mcp_oauth_admin_nonce'] ?? null;
        unset($_SESSION['mcp_oauth_admin_nonce']);
        if (!is_string($nonce) || !is_string($expected) || !hash_equals($expected, $nonce)
            || ($_POST['confirm'] ?? null) !== '1') {
            throw new InvalidArgumentException('Ungültige Bestätigung.');
        }
        if (($_POST['action'] ?? '') === 'prepare' && $config === null) {
            $issuer = $_POST['issuer'] ?? null;
            $redirect = $_POST['redirect'] ?? null;
            $actor = $_POST['actor'] ?? null;
            $scopes = $_POST['scopes'] ?? null;
            if (!is_string($issuer) || !is_string($redirect) || !is_string($actor) || !is_array($scopes)) {
                throw new InvalidArgumentException('Invalid OAuth setup.');
            }
            cmsMcpOAuthPrepareLocal($issuer, $redirect, $actor, $scopes, $admin);
            splitRecordAudit(splitCmsDatabase(), $site['site_id'], $admin['user_id'], 'mcp.oauth_config_prepared',
                'mcp_oauth', 'config', [], gmdate('Y-m-d\TH:i:s\Z'));
        } elseif ($config === null) {
            throw new InvalidArgumentException('OAuth setup required.');
        } elseif (($_POST['action'] ?? '') === 'init') {
            if (cmsMcpEditorPasswordVersion($site['site_id'], $config['actor']) === null) {
                throw new InvalidArgumentException('Das konfigurierte Redaktionskonto ist nicht aktiv.');
            }
            cmsMcpOAuthDatabase($config, true);
            splitRecordAudit(splitCmsDatabase(), $site['site_id'], $admin['user_id'], 'mcp.oauth_store_initialized',
                'mcp_oauth', 'store', [], gmdate('Y-m-d\TH:i:s\Z'));
        } elseif (($_POST['action'] ?? '') === 'revoke' && is_string($_POST['grant'] ?? null)) {
            cmsMcpOAuthRevokeAdmin($config, $admin['user_id'], $_POST['grant']);
        } else {
            throw new InvalidArgumentException('Ungültige Aktion.');
        }
        redirect('admin-mcp-oauth.php');
    }
    $_SESSION['mcp_oauth_admin_nonce'] = bin2hex(random_bytes(32));
    $hidden = '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="nonce" value="'
        . h($_SESSION['mcp_oauth_admin_nonce']) . '">';
    splitAdminHtmlStart($site, 'OAuth-Verbindungen', $admin);
    echo '<h1>OAuth-Verbindungen</h1><p><a href="admin-mcp.php">Zurück zum MCP-Zugang</a></p>'
        . '<p>Browser-Freigaben für ChatGPT-kompatible MCP-Clients. Nur ein separates Redaktionskonto, kein Adminzugriff.</p>';
    if ($config === null) {
        echo '<p>OAuth ist nicht konfiguriert. Richtet das Hosting keinen privaten Speicher ein, '
            . 'kannst du ihn hier ausdruecklich ausserhalb der Installation vorbereiten. '
            . 'Dies erstellt keine Zugangsberechtigung. Der Server muss einen externen privaten Ordner erlauben.</p>';
        $query = splitCmsDatabase()->prepare(
            "SELECT u.user_id, u.display_name, u.login_name FROM cms_users u "
            . "JOIN cms_user_roles r ON r.site_id=u.site_id AND r.user_id=u.user_id "
            . "WHERE u.site_id=:site AND u.status='active' AND r.role_key='editor' "
            . "AND NOT EXISTS (SELECT 1 FROM cms_user_roles a WHERE a.site_id=u.site_id AND a.user_id=u.user_id AND a.role_key='admin') "
            . "ORDER BY u.display_name"
        );
        $query->execute(['site' => $site['site_id']]);
        $editors = $query->fetchAll();
        if ($editors === []) {
            echo '<p>Zuerst in der Benutzerverwaltung ein separates aktives Redaktionskonto anlegen.</p>';
        } else {
            echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="prepare">'
                . '<p><label>Kanonische HTTPS-Adresse <input type="url" name="issuer" placeholder="https://www.example.org" required></label></p>'
                . '<p><label>Exakte ChatGPT-Ruecksprungadresse <input type="url" name="redirect" '
                . 'placeholder="https://chatgpt.com/connector_platform_oauth_redirect" required></label></p>'
                . '<p><label>Separates Redaktionskonto <select name="actor" required><option value="">Bitte waehlen</option>';
            foreach ($editors as $editor) {
                echo '<option value="' . h($editor['user_id']) . '">' . h($editor['display_name'] . ' (' . $editor['login_name'] . ')') . '</option>';
            }
            echo '</select></label></p><fieldset><legend>Maximal erlaubte Rechte</legend>';
            foreach (cmsMcpScopes() as $scope) {
                if ($scope === 'content:publish') {
                    continue;
                }
                echo '<label><input type="checkbox" name="scopes[]" value="' . h($scope) . '"'
                    . (in_array($scope, ['content:read', 'maintenance:read'], true) ? ' checked' : '') . '> ' . h($scope) . '</label>';
            }
            echo '</fieldset><p><label><input type="checkbox" name="confirm" value="1" required> '
                . 'Explizite Konfiguration ausserhalb der Instanz vorbereiten (noch kein Zugriff).</label></p>'
                . '<button>OAuth-Konfiguration vorbereiten</button></form>';
        }
    } elseif (!file_exists($config['path']) && !is_link($config['path'])) {
        echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="init">'
            . '<label><input type="checkbox" name="confirm" value="1" required> Privaten OAuth-Speicher ausdrücklich einrichten.</label>'
            . '<button>OAuth-Speicher anlegen</button></form>';
    } else {
        $db = cmsMcpOAuthDatabase($config);
        echo '<p>Ressource: <code>' . h($config['resource']) . '</code></p><p>Maximale Berechtigungen: '
            . h(implode(', ', $config['scopes'])) . '</p>';
        $query = $db->prepare('SELECT g.grant_id,g.scope_json,g.expires,g.revoked,c.name FROM oauth_grants g '
            . 'JOIN oauth_clients c ON c.client_id=g.client_id WHERE g.site_id=? ORDER BY g.created DESC LIMIT 100');
        $query->execute([$site['site_id']]);
        $rows = $query->fetchAll();
        if ($rows === []) {
            echo '<p>Noch keine freigegebene Verbindung.</p>';
        }
        foreach ($rows as $row) {
            echo '<article><h2>' . h($row['name']) . '</h2><p>' . h(implode(', ', cmsMcpOAuthStoredScopes($row['scope_json'])))
                . '</p><p>' . ($row['revoked'] !== null ? 'Widerrufen' : ((int) $row['expires'] <= time()
                    ? 'Abgelaufen' : 'Freigegeben bis ' . h(gmdate('Y-m-d H:i', (int) $row['expires'])) . ' UTC')) . '</p>';
            if ($row['revoked'] === null && (int) $row['expires'] > time()) {
                echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="revoke">'
                    . '<input type="hidden" name="grant" value="' . h($row['grant_id']) . '">'
                    . '<label><input type="checkbox" name="confirm" value="1" required> Diese Verbindung widerrufen.</label>'
                    . '<button>Widerrufen</button></form>';
            }
            echo '</article>';
        }
    }
    splitHtmlEnd('', true);
} catch (InvalidArgumentException) {
    http_response_code(400);
    exit('Ungültige OAuth-Verwaltungsanfrage. Seite neu laden.');
} catch (Throwable $error) {
    error_log('MCP OAuth admin failed: ' . get_class($error));
    http_response_code(503);
    exit('OAuth-Verwaltung nicht verfügbar. Private Konfiguration prüfen.');
}

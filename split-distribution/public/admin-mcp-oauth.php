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
        if ($config === null || !is_string($nonce) || !is_string($expected) || !hash_equals($expected, $nonce)
            || ($_POST['confirm'] ?? null) !== '1') {
            throw new InvalidArgumentException('Ungültige Bestätigung.');
        }
        if (($_POST['action'] ?? '') === 'init') {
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
        echo '<p>OAuth ist nicht konfiguriert. Erst die privaten Hosting-Einstellungen für Issuer, exakte '
            . 'ChatGPT-Rücksprungadresse, getrenntes Konto und externen OAuth-Speicher setzen.</p>';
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

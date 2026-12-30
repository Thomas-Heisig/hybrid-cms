<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-mcp-grant.php';
require_once dirname(__DIR__) . '/core/app/split-admin-layout.php';

try {
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen den MCP-Zugang verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        http_response_code(405);
        exit;
    }
    $pathConfigured = cmsMcpGrantPath() !== null;
    $token = null;
    $notice = '';
    if ($method === 'POST') {
        checkCsrf();
        $nonce = $_POST['nonce'] ?? null;
        $expected = $_SESSION['mcp_setup_nonce'] ?? null;
        unset($_SESSION['mcp_setup_nonce']);
        if (!$pathConfigured || !is_string($nonce) || !is_string($expected) || !hash_equals($expected, $nonce)
            || ($_POST['confirm'] ?? null) !== '1') {
            http_response_code(400);
            exit('Bestätige die Aktion erneut in der MCP-Verwaltung.');
        }
        $action = $_POST['action'] ?? null;
        $cms = splitCmsDatabase();
        $now = gmdate('Y-m-d\TH:i:s\Z');
        if ($action === 'issue') {
            $actor = $_POST['actor'] ?? null;
            $days = $_POST['days'] ?? null;
            $scopes = $_POST['scopes'] ?? null;
            if (!is_string($actor) || preg_match('/\A[a-f0-9]{32}\z/D', $actor) !== 1 || !is_string($days) || preg_match('/\A[1-9][0-9]?\z/D', $days) !== 1
                || !is_array($scopes)) {
                throw new InvalidArgumentException('Ungültige Zugangsdaten-Einstellungen.');
            }
            cmsMcpValidateScopes($scopes);
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'mcp.grant_issue_requested',
                'cms_user', $actor, ['scopes' => $scopes, 'days' => (int) $days], $now);
            $token = cmsMcpIssueGrant($actor, (int) $days, $scopes);
            $notice = 'Zugang ersetzt. Der vorherige Schlüssel ist nicht mehr gültig.';
            try {
                splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'mcp.grant_issued',
                    'cms_user', $actor, ['scopes' => $scopes], $now);
            } catch (Throwable $error) {
                error_log('MCP grant issuance completion audit failed: ' . get_class($error));
                $notice .= ' Der Abschluss konnte nicht protokolliert werden.';
            }
        } elseif ($action === 'revoke') {
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'mcp.grant_revoke_requested',
                'mcp_access', 'current', [], $now);
            cmsMcpRevokeGrant();
            try {
                splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'mcp.grant_revoked',
                    'mcp_access', 'current', [], $now);
            } catch (Throwable $error) {
                error_log('MCP grant revocation completion audit failed: ' . get_class($error));
            }
            redirect('admin-mcp.php');
        } else {
            throw new InvalidArgumentException('Ungültige Aktion.');
        }
    }
    $grant = $pathConfigured ? cmsMcpReadGrant() : null;
    $query = splitCmsDatabase()->prepare(
        "SELECT u.user_id, u.display_name, u.login_name FROM cms_users u "
        . "JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id "
        . "WHERE u.site_id = :site AND u.status = 'active' AND r.role_key = 'editor' "
        . "AND NOT EXISTS (SELECT 1 FROM cms_user_roles a WHERE a.site_id = u.site_id AND a.user_id = u.user_id AND a.role_key = 'admin') "
        . "ORDER BY u.display_name"
    );
    $query->execute(['site' => $site['site_id']]);
    $editors = $query->fetchAll();
    $_SESSION['mcp_setup_nonce'] = bin2hex(random_bytes(32));
    $hidden = '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="nonce" value="'
        . h($_SESSION['mcp_setup_nonce']) . '">';
    splitAdminHtmlStart($site, 'MCP-Zugang', $user);
    echo '<h1>MCP-Zugang</h1><p>Begrenzter, widerrufbarer Zugang zur Redaktion und Betriebsprüfung. '
        . 'Kein Administrator-, Datei- oder Datenbankzugang.</p><p>Endpunkt: <code>mcp.php</code> (HTTPS, JSON-RPC).</p>'
        . '<section><h2>OAuth-Verbindungen</h2><p>Mehrere Clients getrennt einrichten, Freigaben prüfen, Rechte reduzieren oder widerrufen. Neue oder erweiterte Rechte erfordern eine erneute ausdrückliche Autorisierung.</p><p><a href="admin-mcp-oauth.php">OAuth-Verbindungen verwalten (auch gesonderter E-Mail-Lesezugriff)</a></p></section><h2>Separater statischer API-Schlüssel</h2><p>Dieser ältere Zugangsweg unterstützt genau einen Schlüssel pro Installation. Für mehrere unabhängige Zugänge OAuth verwenden.</p>';
    if (!$pathConfigured) {
        echo '<p role="status">Nicht aktiviert. Der Hosting-Betreiber muss zuerst einen privaten, '
            . 'außerhalb der Instanz liegenden Speicher für <code>CMS_MCP_GRANT_FILE</code> konfigurieren.</p>';
    } else {
        $version = $grant !== null ? cmsMcpEditorPasswordVersion($site['site_id'], $grant['actor']) : null;
        $valid = $grant !== null && $grant['site_id'] === $site['site_id'] && $grant['expires'] > time()
            && $version !== null && hash_equals($grant['password_version'], $version);
        echo '<p role="status">Status: ' . ($grant === null ? '✗ Kein Zugang eingerichtet' : ($grant['expires'] <= time()
            ? '✗ Abgelaufen' : ($valid ? '✓ Aktiv bis ' . h(gmdate('Y-m-d H:i', $grant['expires'])) . ' UTC' : '! Gesperrt – Redaktionskonto oder Passwort geändert')))
            . '</p>';
        if ($grant !== null) {
            echo '<p>Berechtigungen: ' . h(implode(', ', $grant['scopes'])) . '</p>';
        }
        if ($token !== null) {
            echo '<p role="status">' . h($notice) . '</p><label for="mcp-new-token">Schlüssel (nur jetzt sichtbar)</label>'
                . '<input id="mcp-new-token" type="text" readonly autocomplete="off" spellcheck="false" value="' . h($token) . '">'
                . '<p>Nur im geschützten MCP-Client hinterlegen. Nicht in Git, Chat oder E-Mail kopieren.</p>';
        }
        echo '<h2>Zugang einrichten oder ersetzen</h2>';
        if ($editors === []) {
            echo '<p>Lege zunächst ein separates Redaktionskonto ohne Admin-Rolle in der Benutzerverwaltung an.</p>';
        } else {
            echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="issue">'
                . '<label for="mcp-actor">Separates Redaktionskonto</label><select id="mcp-actor" name="actor" required>';
            foreach ($editors as $editor) {
                echo '<option value="' . h($editor['user_id']) . '">' . h($editor['display_name'] . ' (' . $editor['login_name'] . ')') . '</option>';
            }
            echo '</select><label for="mcp-days">Gültigkeit in Tagen</label><input id="mcp-days" type="number" name="days" min="1" max="90" value="30" required>'
                . '<fieldset><legend>Berechtigungen</legend>';
            foreach (cmsMcpScopes() as $scope) {
                if($scope==='mail:read')continue;
                echo '<label><input type="checkbox" name="scopes[]" value="' . h($scope) . '"'
                    . (in_array($scope, ['content:read', 'maintenance:read'], true) ? ' checked' : '') . '> ' . h($scope) . '</label>';
            }
            echo '</fieldset><p>Veröffentlichung nur bei gesonderter Berechtigung und unverändertem CMS-Freigabecheck.</p>'
                . '<label><input type="checkbox" name="confirm" value="1" required> Zugang einrichten bzw. bisherigen Schlüssel ersetzen.</label>'
                . '<button>Neuen Schlüssel erstellen</button></form>';
        }
        echo '<h2>Zugang widerrufen</h2><form method="post">' . $hidden . '<input type="hidden" name="action" value="revoke">'
            . '<label><input type="checkbox" name="confirm" value="1" required> Schlüssel sofort ungültig machen.</label>'
            . '<button>Zugang widerrufen</button></form>';
    }
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit('Die eingegebenen Einstellungen sind ungültig. Bitte die MCP-Verwaltung erneut öffnen.');
} catch (Throwable $error) {
    error_log('MCP administration failed: ' . get_class($error));
    http_response_code(503);
    exit('MCP-Verwaltung vorübergehend nicht verfügbar. Prüfe den privaten Speicher.');
}

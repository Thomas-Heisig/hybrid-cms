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
        } elseif (in_array($_POST['action']??'', ['mail_enable','mail_disable'],true)) {
            cmsMcpOAuthSetMailPolicy($config,$admin['user_id'],$_POST['action']==='mail_enable');
        } elseif (($_POST['action'] ?? '') === 'restrict' && is_string($_POST['grant'] ?? null) && is_array($_POST['scopes'] ?? null)) {
            cmsMcpOAuthRestrictAdmin($config, $admin['user_id'], $_POST['grant'], $_POST['scopes']);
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
            $configuredBase = splitSiteConfig()['public_base_url'] ?? '';
            $issuerSuggestion = is_string($configuredBase) && preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?/?\z~D', $configuredBase) === 1
                ? rtrim($configuredBase, '/') : '';
            if ($issuerSuggestion !== '' && !cmsMcpOAuthRequestHostMatches(['issuer' => $issuerSuggestion])) {
                $issuerSuggestion = '';
            }
            echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="prepare">'
                . '<p><label>Kanonische HTTPS-Adresse <input type="url" name="issuer" value="' . h($issuerSuggestion) . '" placeholder="https://www.example.org" required></label> '
                . 'Genau die aktuell aufgerufene HTTPS-Domain, mit oder ohne abschließenden Schrägstrich, ohne weiteren Pfad.</p>'
                . '<p><label>Exakte ChatGPT-Ruecksprungadresse <input type="url" name="redirect" '
                . 'value="https://chatgpt.com/connector_platform_oauth_redirect" required></label> '
                . 'Nur ändern, wenn ChatGPT eine abweichende exakte Rücksprungadresse anzeigt.</p>'
                . '<p><label>Separates Redaktionskonto <select name="actor" required><option value="">Bitte waehlen</option>';
            foreach ($editors as $editor) {
                echo '<option value="' . h($editor['user_id']) . '">' . h($editor['display_name'] . ' (' . $editor['login_name'] . ')') . '</option>';
            }
            echo '</select></label></p><fieldset><legend>Maximal erlaubte Rechte</legend>';
            foreach (cmsMcpScopes() as $scope) {
                if (in_array($scope,['content:publish',CMS_MCP_MAIL_SCOPE],true)) {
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
        echo '<section><h2>E-Mail-Lesezugriff</h2><p>Standardmäßig kein E-Mail-Zugriff über MCP. Nur eine neue ausdrückliche OAuth-Freigabe mit einzelnen Postfächern erlaubt das Lesen lokal gespeicherter Nachrichten im Posteingang und Archiv. Der MCP-Client muss mail:read ausdrücklich anfragen; bestehende Verbindungen müssen erneut autorisiert oder bei Bedarf mit diesem Scope neu eingerichtet werden. Die Verbindung erhält keine Passwörter, Rohmails, Dateien, externen Bilder oder Versandrechte. E-Mails können private Informationen enthalten: nur erforderliche Postfächer freigeben. Papierkorb bleibt ausgeschlossen.</p>';
        $mailOffered=in_array(CMS_MCP_MAIL_SCOPE,$config['scopes'],true);
        echo '<p role="status">'.($mailOffered?'E-Mail-Lesen kann bei neuer Autorisierung angefragt werden. Bestehende Freigaben erhalten dadurch keine Rechte.':'E-Mail-Lesen nicht angeboten.').'</p>';
        if(!cmsMcpOAuthEnvironmentPresent()){
            echo '<form method="post">'.$hidden.'<input type="hidden" name="action" value="'.($mailOffered?'mail_disable':'mail_enable').'"><label><input type="checkbox" name="confirm" value="1" required> '.($mailOffered?'E-Mail-Lesen für alle Verbindungen sperren (redaktionelle Rechte bleiben erhalten).':'Zusätzliches E-Mail-Leserecht für neu zu autorisierende Verbindungen anbieten.').'</label><button>'.($mailOffered?'E-Mail-Zugriff sperren':'E-Mail-Leserecht anbieten').'</button></form>';
        }else echo '<p>Die maximale Berechtigung wird hier durch die geschützte Hosting-Konfiguration vorgegeben.</p>';
        echo '</section>';
        $query = $db->prepare('SELECT g.*,c.name FROM oauth_grants g '
            . 'JOIN oauth_clients c ON c.client_id=g.client_id WHERE g.site_id=? ORDER BY g.created DESC LIMIT 100');
        $query->execute([$site['site_id']]);
        $rows = $query->fetchAll();
        $active = count(array_filter($rows, static fn(array $row): bool => cmsMcpOAuthGrantValid($config, $row)));
        echo '<h2>Verbindungen verwalten</h2><p role="status">' . $active . ' gültige Freigaben unter den letzten ' . count($rows) . ' Einträgen. Der Status zeigt die Freigabe, nicht die Erreichbarkeit eines Clients.</p>'
            . '<details><summary>Weitere Verbindung anlegen oder Berechtigungen erweitern</summary><p>Im gewünschten MCP-Client einen neuen Connector mit der oben angegebenen Ressource einrichten. Eine neue Autorisierung mit Administrator-Anmeldung und ausdrücklicher Auswahl der Rechte ist erforderlich. Bestehende Freigaben anderer Clients bleiben erhalten. Zum Erweitern eines bereits verbundenen Clients diesen erneut autorisieren; es gilt die konfigurierte Rechteobergrenze.</p></details>';
        if ($rows === []) {
            echo '<p>Noch keine freigegebene Verbindung.</p>';
        }
        foreach ($rows as $row) {
            $valid = cmsMcpOAuthGrantValid($config, $row);
            $scopes = cmsMcpOAuthStoredScopes($row['scope_json']);
            $state = $row['revoked'] !== null ? '✗ Widerrufen' : ((int) $row['expires'] <= time()
                ? '✗ Abgelaufen' : ($valid ? '✓ Aktiv' : '! Gesperrt – Konto oder Konfiguration geändert'));
            echo '<article><h2>' . h($row['name']) . '</h2><p><strong>' . h($state) . '</strong> · Gültig bis ' . h(gmdate('Y-m-d H:i', (int)$row['expires'])) . ' UTC</p><p>Berechtigungen: ' . h(implode(', ', $scopes)) . '</p>';
            if(in_array(CMS_MCP_MAIL_SCOPE,$scopes,true)){
                $mailAccounts=cmsMcpMailGrantAccounts($db,$row['grant_id']);
                $available=cmsMcpMailAccountIdentities($site['site_id']);$labels=[];
                foreach($mailAccounts as $id=>$identity)if(isset($available[$id])&&hash_equals($available[$id]['identity'],$identity))$labels[]=$available[$id]['label'];
                echo '<p>E-Mail-Postfächer: '.h($labels===[]?'Keine nutzbare Freigabe':implode(', ',$labels)).'. Zum Ändern der Postfachauswahl erneut autorisieren; Entfernen von mail:read sperrt alle Postfächer dieser Verbindung.</p>';
            }
            if ($valid) {
                echo '<details><summary>Berechtigungen einschränken</summary><form method="post">' . $hidden . '<input type="hidden" name="action" value="restrict">'
                    . '<input type="hidden" name="grant" value="' . h($row['grant_id']) . '"><fieldset><legend>Verbleibende Berechtigungen</legend>';
                foreach ($scopes as $scope) echo '<label><input type="checkbox" name="scopes[]" value="' . h($scope) . '" checked> ' . h($scope) . '</label>';
                echo '</fieldset><p>Abgewählte Rechte entfallen sofort. Für zusätzliche Rechte ist eine erneute Autorisierung nötig. Für eine vollständige Sperre widerrufen.</p><label><input type="checkbox" name="confirm" value="1" required> Rechte dieser Verbindung reduzieren.</label><button>Berechtigungen speichern</button></form></details>';
            }
            if ($row['revoked'] === null) {
                echo '<form method="post">' . $hidden . '<input type="hidden" name="action" value="revoke">'
                    . '<input type="hidden" name="grant" value="' . h($row['grant_id']) . '">'
                    . '<label><input type="checkbox" name="confirm" value="1" required> Diese Verbindung widerrufen.</label>'
                    . '<button>Verbindung sperren / widerrufen</button></form>';
            }
            echo '</article>';
        }
    }
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    // Only fixed, reviewed messages; never reflect submitted data, paths or arbitrary exceptions.
    $message = match ($error->getMessage()) {
        'Ungültige Bestätigung.' => 'Das Formular ist abgelaufen oder die Bestätigung fehlt. Bitte neu öffnen und ausdrücklich bestätigen.',
        'Invalid canonical HTTPS issuer.' => 'Die HTTPS-Adresse stimmt nicht mit der aktuell aufgerufenen Domain überein. Bitte nur die Domain angeben (kein Pfad, keine Abfrage).',
        'Invalid ChatGPT callback.' => 'Die ChatGPT-Rücksprungadresse ist ungültig. Bitte die genaue in ChatGPT angezeigte Adresse verwenden.',
        'OAuth setup not permitted.', 'Das konfigurierte Redaktionskonto ist nicht aktiv.' => 'Bitte ein separates aktives Redaktionskonto ohne Adminrolle auswählen. Bei einer vorhandenen Hostkonfiguration muss der Betreiber diese prüfen.',
        'Invalid MCP scope list.', 'Publishing scope is not available in local setup.' => 'Bitte zulässige Berechtigungen auswählen. Für eine vollständige Sperre Verbindung widerrufen.',
        'OAuth scope expansion requires renewed consent.' => 'Diese Verbindung ist nicht mehr gültig oder es wurden zusätzliche Rechte ausgewählt. Zusätzliche Rechte benötigen eine neue OAuth-Autorisierung.',
        'OAuth configuration already exists.', 'OAuth setup required.', 'Ungültige Aktion.' => 'Der Einrichtungsstand hat sich geändert. Bitte neu öffnen und den aktuellen Schritt wählen.',
        default => 'Ungültige OAuth-Verwaltungsanfrage. Bitte Angaben prüfen.',
    };
    if (isset($site, $admin) && is_array($admin)) {
        splitAdminHtmlStart($site, 'OAuth-Verbindungen', $admin);
        echo '<h1>OAuth-Verbindungen</h1><p role="alert">' . h($message) . '</p><p><a href="admin-mcp-oauth.php">Einrichtung neu öffnen</a></p>';
        splitHtmlEnd('', true);
        exit;
    }
    exit('Ungültige OAuth-Verwaltungsanfrage. Seite neu laden.');
} catch (Throwable $error) {
    error_log('MCP OAuth admin failed: ' . get_class($error));
    http_response_code(503);
    exit('OAuth-Verwaltung nicht verfügbar. Private Konfiguration prüfen.');
}

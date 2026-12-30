<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-mcp-oauth.php';
require_once dirname(__DIR__) . '/core/app/split-admin-layout.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

function cmsOauthJson(int $status, array $response = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode((object) $response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function cmsOauthForm(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!is_string($type) || preg_match('~\Aapplication/x-www-form-urlencoded(?:\s*;.*)?\z~iD', $type) !== 1) {
        throw new CmsMcpOAuthError('invalid_request');
    }
    $bytes = file_get_contents('php://input', false, null, 0, 16385);
    if (!is_string($bytes) || strlen($bytes) > 16384) {
        throw new CmsMcpOAuthError('invalid_request', 413);
    }
    $result = [];
    foreach (explode('&', $bytes) as $pair) {
        $parts = explode('=', $pair, 2);
        $key = urldecode($parts[0]);
        if (count($parts) !== 2 || isset($result[$key]) || count($result) >= 20
            || preg_match('/\A[a-z_]{1,48}\z/D', $key) !== 1) {
            throw new CmsMcpOAuthError('invalid_request');
        }
        $result[$key] = urldecode($parts[1]);
    }
    return $result;
}

function cmsOauthConsentPage(array $site, string $title): void
{
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    splitAdminHtmlStart($site, $title, null);
    echo '<h1>' . h($title) . '</h1>';
}

function cmsOauthAuthorize(array $config, string $method): never
{
    $site = splitSiteInstance();
    if ($method === 'GET') {
        $request = cmsMcpOAuthAuthorizeRequest($config, $_GET);
        $entry = 'mcp-oauth.php?' . http_build_query(['action' => 'authorize'] + array_intersect_key($_GET, array_flip(
            ['client_id','redirect_uri','response_type','code_challenge','code_challenge_method','resource','state','scope'])),
            '', '&', PHP_QUERY_RFC3986);
        // Same-site click is required for the CMS's Strict session cookie on the first external navigation.
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site' && !isset($_COOKIE[session_name()])) {
            cmsOauthConsentPage($site, 'MCP-Verbindung fortsetzen');
            echo '<p>Eine externe Anwendung bittet um Verbindung. Prüfe anschließend die angefragten Rechte.</p>'
                . '<p><a href="' . h($entry) . '">Weiter zur Freigabe</a></p>';
            splitHtmlEnd('', true, true);
            exit;
        }
        $admin = splitCurrentUser();
        if ($admin === null || $admin['role_key'] !== 'admin') {
            cmsOauthConsentPage($site, 'Admin-Anmeldung erforderlich');
            echo '<p>Öffne die CMS-Anmeldung. Kehre danach hierher zurück.</p><a href="login.php" target="_blank" rel="noopener">Anmelden</a>'
                . ' <a href="' . h($entry) . '">Nach Anmeldung weiter zur Freigabe</a>';
            splitHtmlEnd('', true, true);
            exit;
        }
        // Keep only one live consent request per browser session, not an unbounded queue.
        $nonce = bin2hex(random_bytes(32));
        $availableMail=in_array(CMS_MCP_MAIL_SCOPE,$request['scopes'],true)?cmsMcpMailAccountIdentities($site['site_id']):[];
        $_SESSION['mcp_oauth_pending'] = ['nonce' => $nonce, 'request' => $request,
            'admin' => $admin['user_id'], 'expires' => time() + 600,'mail_available'=>$availableMail];
        cmsOauthConsentPage($site, 'MCP-Verbindung freigeben');
        echo '<p>Externe Anwendung: <strong>' . h($request['client_name']) . '</strong></p>'
            . '<p>Rücksprungadresse: <code>' . h($request['redirect_uri']) . '</code></p>'
            . '<p>Die Verbindung nutzt das getrennte Redaktionskonto. Kein Adminzugriff. Gültigkeit höchstens 90 Tage.</p>'
            . '<form method="post" action="mcp-oauth.php?action=authorize"><input type="hidden" name="csrf" value="' . h(csrfToken())
            . '"><input type="hidden" name="nonce" value="' . h($nonce) . '"><fieldset><legend>Erlaubte Rechte</legend>';
        foreach ($request['scopes'] as $scope) {
            echo '<label><input type="checkbox" name="scopes[]" value="' . h($scope) . '"'
                . (!in_array($scope,['content:publish',CMS_MCP_MAIL_SCOPE],true) ? ' checked' : '') . '> ' . h($scope) . '</label>';
        }
        echo '</fieldset>';
        if(in_array(CMS_MCP_MAIL_SCOPE,$request['scopes'],true)){
            echo '<fieldset><legend>E-Mail-Lesen gesondert freigeben</legend><p>Nur wenn oben mail:read ausdrücklich ausgewählt wird: Mailtexte und Anlagenmetadaten können an den externen Client übertragen werden. Keine Downloads oder Versand. Wähle ausschließlich benötigte Postfächer; keine Auswahl ist voreingestellt.</p>';
            foreach($availableMail as $id=>$item)echo '<label><input type="checkbox" name="mail_accounts[]" value="'.h($id).'"> '.h($item['label']).'</label>';
            if($availableMail===[])echo '<p>Kein eingerichtetes Postfach verfügbar.</p>';
            echo '<label><input type="checkbox" name="mail_confirm" value="1"> Ich erlaube ausdrücklich das Lesen lokaler E-Mails in den gewählten Postfächern durch diese externe Verbindung.</label></fieldset>';
        }
        echo '<button name="decision" value="allow">Verbindung ausdrücklich erlauben</button> '
            . '<button name="decision" value="deny">Ablehnen</button></form>';
        splitHtmlEnd('', true, true);
        exit;
    }
    if ($method !== 'POST') {
        throw new CmsMcpOAuthError('invalid_request', 405);
    }
    $admin = splitCurrentUser();
    if ($admin === null || $admin['role_key'] !== 'admin') {
        throw new CmsMcpOAuthError('access_denied', 403);
    }
    checkCsrf();
    $pending = $_SESSION['mcp_oauth_pending'] ?? null;
    $nonce = $_POST['nonce'] ?? null;
    unset($_SESSION['mcp_oauth_pending']);
    if (!is_array($pending) || !is_string($nonce) || !hash_equals($pending['nonce'], $nonce)
        || $pending['expires'] <= time() || $pending['admin'] !== $admin['user_id']) {
        throw new CmsMcpOAuthError('invalid_request');
    }
    $request = $pending['request'];
    // Revalidate the exact registered callback/issuer/resource and scopes after the browser round trip.
    $validated = cmsMcpOAuthAuthorizeRequest($config, ['client_id' => $request['client_id'],
        'redirect_uri' => $request['redirect_uri'], 'response_type' => 'code',
        'code_challenge' => $request['challenge'], 'code_challenge_method' => 'S256',
        'resource' => $request['resource'], 'state' => $request['state'], 'scope' => implode(' ', $request['scopes'])]);
    $selected = null;$mailSelected=[];$mailIdentities=[];
    if (($_POST['decision'] ?? '') === 'allow') {
        $selected = $_POST['scopes'] ?? null;
        if (!is_array($selected)) {
            throw new CmsMcpOAuthError('invalid_scope');
        }
        cmsMcpOAuthValidateSelection($config, $validated, $selected);
        $mailSelected=$_POST['mail_accounts']??[];
        if(!is_array($mailSelected))throw new CmsMcpOAuthError('invalid_scope');
        if(in_array(CMS_MCP_MAIL_SCOPE,$selected,true)){
            if(($_POST['mail_confirm']??null)!=='1')throw new CmsMcpOAuthError('invalid_scope');
            try{$mailIdentities=cmsMcpMailValidateAccounts($site['site_id'],$mailSelected);}catch(InvalidArgumentException){throw new CmsMcpOAuthError('invalid_scope');}
            foreach($mailIdentities as $id=>$identity)if(!hash_equals($pending['mail_available'][$id]['identity']??'', $identity))throw new CmsMcpOAuthError('invalid_scope');
        }elseif($mailSelected!==[]||isset($_POST['mail_confirm']))throw new CmsMcpOAuthError('invalid_scope');
    } elseif (($_POST['decision'] ?? '') !== 'deny') {
        throw new CmsMcpOAuthError('invalid_request');
    }
    // A user follows a same-origin GET before the external 303. CSP form-action stays self.
    // Keep only approval metadata in the session; the one-time authorization code is issued
    // during the final GET and never persisted raw in session files or the OAuth database.
    $continuation = bin2hex(random_bytes(32));
    $_SESSION['mcp_oauth_return'] = ['nonce' => $continuation, 'admin' => $admin['user_id'],
        'base' => $config['redirect'], 'issuer' => $config['issuer'], 'request' => $validated,
        'selected' => $selected, 'expires' => time() + 120,'mail_selected'=>$mailSelected,'mail_identities'=>$mailIdentities];
    cmsOauthConsentPage($site, $selected !== null ? 'Verbindung freigegeben' : 'Verbindung abgelehnt');
    echo '<a href="mcp-oauth.php?action=complete&amp;nonce=' . h($continuation) . '">Zurück zur Anwendung</a>';
    splitHtmlEnd('', true, true);
    exit;
}

function cmsOauthComplete(array $config, string $method): never
{
    $admin = splitCurrentUser();
    $return = $_SESSION['mcp_oauth_return'] ?? null;
    $nonce = $_GET['nonce'] ?? null;
    if ($method !== 'GET' || $admin === null || $admin['role_key'] !== 'admin' || !is_array($return)
        || !is_string($nonce) || !hash_equals($return['nonce'], $nonce) || $return['expires'] <= time()
        || $return['admin'] !== $admin['user_id'] || $return['base'] !== $config['redirect']
        || $return['issuer'] !== $config['issuer']) {
        throw new CmsMcpOAuthError('invalid_request');
    }
    unset($_SESSION['mcp_oauth_return']);
    $request = $return['request'];
    $response = ['state' => $request['state'], 'iss' => $config['issuer']];
    if ($return['selected'] === null) {
        $response['error'] = 'access_denied';
    } else {
        $response['code'] = cmsMcpOAuthConsent($config, $request, $return['selected'], $admin['user_id'],$return['mail_selected']??[],$return['mail_identities']??[]);
    }
    header('Location: ' . $config['redirect'] . '?' . http_build_query($response, '', '&', PHP_QUERY_RFC3986), true, 303);
    exit;
}

$action = $_GET['action'] ?? '';
$browser = in_array($action, ['authorize', 'complete'], true);
try {
    $tls = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
        || (PHP_SAPI === 'cli-server' && ($_SERVER['SERVER_NAME'] ?? '') === '127.0.0.1'
            && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1');
    $config = cmsMcpOAuthConfig();
    if (!$tls || $config === null || !cmsMcpOAuthRequestHostMatches($config)) {
        throw new CmsMcpOAuthError('access_denied', 403);
    }
    // Validate the host-local database even for discovery, to avoid advertising unavailable OAuth.
    cmsMcpOAuthDatabase($config);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!$browser && array_key_exists('HTTP_ORIGIN', $_SERVER)) {
        throw new CmsMcpOAuthError('access_denied', 403);
    }
    if ($action === 'metadata' || $action === 'resource') {
        if ($method !== 'GET') {
            throw new CmsMcpOAuthError('invalid_request', 405);
        }
        cmsOauthJson(200, cmsMcpOAuthMetadata($config, $action === 'resource'));
    }
    if ($action === 'authorize') {
        cmsOauthAuthorize($config, $method);
    }
    if ($action === 'complete') {
        cmsOauthComplete($config, $method);
    }
    if ($method !== 'POST' || isset($_SERVER['HTTP_AUTHORIZATION'])) {
        throw new CmsMcpOAuthError('invalid_request', 405);
    }
    if ($action === 'register') {
        if (preg_match('~\Aapplication/json(?:\s*;.*)?\z~iD', (string) ($_SERVER['CONTENT_TYPE'] ?? '')) !== 1) {
            throw new CmsMcpOAuthError('invalid_client_metadata');
        }
        $bytes = file_get_contents('php://input', false, null, 0, 16385);
        if (!is_string($bytes) || strlen($bytes) > 16384) {
            throw new CmsMcpOAuthError('invalid_client_metadata', 413);
        }
        $data = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new CmsMcpOAuthError('invalid_client_metadata');
        }
        cmsOauthJson(201, cmsMcpOAuthRegister($config, $data));
    }
    if ($action === 'token') {
        $input = cmsOauthForm();
        if (array_diff(array_keys($input), ['grant_type','client_id','resource','code','code_verifier','redirect_uri','refresh_token','scope']) !== []) {
            throw new CmsMcpOAuthError('invalid_request');
        }
        cmsOauthJson(200, cmsMcpOAuthExchange($config, $input));
    }
    if ($action === 'revoke') {
        $input = cmsOauthForm();
        cmsMcpOAuthRevoke($config, $input['client_id'] ?? '', $input['token'] ?? '');
        cmsOauthJson(200);
    }
    throw new CmsMcpOAuthError('invalid_request', 404);
} catch (CmsMcpOAuthError $error) {
    if (!$browser) {
        cmsOauthJson($error->httpStatus, ['error' => $error->oauthError]);
    }
    http_response_code($error->httpStatus);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('OAuth-Anfrage abgelehnt. Bitte Verbindung neu starten.');
} catch (JsonException) {
    cmsOauthJson(400, ['error' => 'invalid_request']);
} catch (Throwable $error) {
    error_log('MCP OAuth failed: ' . get_class($error));
    if (!$browser) {
        cmsOauthJson(503, ['error' => 'server_error']);
    }
    http_response_code(503);
    exit('MCP-Verbindung vorübergehend nicht verfügbar.');
}

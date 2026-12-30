<?php
declare(strict_types=1);

require_once __DIR__ . '/split-mcp-grant.php';
require_once __DIR__ . '/split-mcp-mail.php';

final class CmsMcpOAuthError extends RuntimeException
{
    public function __construct(public readonly string $oauthError, public readonly int $httpStatus = 400)
    {
        parent::__construct($oauthError);
    }
}

/** Any explicit host environment configuration takes precedence; partial values never fall back. */
function cmsMcpOAuthEnvironmentPresent(): bool
{
    foreach (['CMS_MCP_OAUTH_ISSUER', 'CMS_MCP_OAUTH_DB', 'CMS_MCP_OAUTH_REDIRECT_URI',
        'CMS_MCP_OAUTH_EDITOR', 'CMS_MCP_OAUTH_SCOPES'] as $key) {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return true;
        }
    }
    return false;
}

/** Fixed private sibling, never inferred from an HTTP Host or writable by a path supplied by a user. */
function cmsMcpOAuthLocalDirectory(): string
{
    $root = splitRuntimeRoot();
    $parent = dirname($root);
    if ($root === $parent) {
        throw new RuntimeException('No external private directory available.');
    }
    return $parent . DIRECTORY_SEPARATOR . '.hybrid-cms-mcp-' . substr(hash('sha256', $root), 0, 24);
}

function cmsMcpOAuthLocalDirectorySecure(string $dir): bool
{
    // Windows production requires administrator-managed ACLs and explicit host configuration.
    if (PHP_OS_FAMILY === 'Windows' && !(in_array(PHP_SAPI, ['cli', 'cli-server'], true)
        && getenv('CMS_MCP_OAUTH_TEST_LOOPBACK') === '1')) {
        return false;
    }
    $resolved = @realpath($dir);
    $parentMode = PHP_OS_FAMILY === 'Windows' ? 0 : @fileperms(dirname($dir));
    if ($resolved === false || $resolved !== $dir || @is_link($dir) || !@is_dir($dir)
        || (PHP_OS_FAMILY !== 'Windows' && ((@fileperms($dir) & 0777) !== 0700
            || !is_int($parentMode) || ($parentMode & 0022) !== 0))) {
        return false;
    }
    if (PHP_SAPI !== 'cli') {
        $docroot = @realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        if ($docroot === false) {
            return false;
        }
        $norm = static fn(string $p): string => PHP_OS_FAMILY === 'Windows'
            ? strtolower(str_replace('/', '\\', rtrim($p, '/\\'))) : rtrim($p, '/');
        if ($norm($dir) === $norm($docroot)
            || str_starts_with($norm($dir), $norm($docroot) . DIRECTORY_SEPARATOR)) {
            return false;
        }
    }
    return true;
}

/** Read-only public requests never initialize an OAuth store or create a directory. */
function cmsMcpOAuthConfig(): ?array
{
    if (cmsMcpOAuthEnvironmentPresent()) {
        $issuer = getenv('CMS_MCP_OAUTH_ISSUER');
        $path = getenv('CMS_MCP_OAUTH_DB');
        $redirect = getenv('CMS_MCP_OAUTH_REDIRECT_URI');
        $actor = getenv('CMS_MCP_OAUTH_EDITOR');
        if (!$issuer || !$path || !$redirect || !$actor) {
            throw new RuntimeException('OAuth host configuration is incomplete.');
        }
        $scope = getenv('CMS_MCP_OAUTH_SCOPES');
        return cmsMcpOAuthConfigValues($issuer, $path, $redirect, $actor,
            $scope === false || $scope === '' ? ['content:read', 'content:draft', 'content:review', 'maintenance:read']
                : explode(' ', trim($scope)));
    }
    $dir = cmsMcpOAuthLocalDirectory();
    $file = $dir . DIRECTORY_SEPARATOR . '.env.cms-mcp-oauth.json';
    if (!@file_exists($file) && !@is_link($file)) {
        return null;
    }
    if (!cmsMcpOAuthLocalDirectorySecure($dir) || @is_link($file) || !@is_file($file)
        || (PHP_OS_FAMILY !== 'Windows' && (@fileperms($file) & 0777) !== 0600)) {
        throw new RuntimeException('OAuth configuration is not private.');
    }
    $bytes = file_get_contents($file, false, null, 0, 8193);
    if (!is_string($bytes) || strlen($bytes) > 8192) {
        throw new RuntimeException('OAuth configuration is not readable.');
    }
    $config = json_decode($bytes, true, 6, JSON_THROW_ON_ERROR);
    if (!is_array($config) || array_keys($config) !== ['schema', 'site_id', 'issuer', 'redirect', 'actor', 'scopes']
        || $config['schema'] !== 1 || $config['site_id'] !== splitSiteConfig()['site_id']
        || !is_string($config['issuer']) || !is_string($config['redirect']) || !is_string($config['actor'])
        || !is_array($config['scopes'])) {
        throw new RuntimeException('OAuth configuration is invalid.');
    }
    // For browser-managed local setup, a separate mail policy always governs availability.
    $localScopes=array_values(array_diff($config['scopes'],[CMS_MCP_MAIL_SCOPE]));
    $result=cmsMcpOAuthConfigValues($config['issuer'], $dir . DIRECTORY_SEPARATOR . '.env.cms-mcp-oauth.sqlite',
        $config['redirect'], $config['actor'], $localScopes);
    // Mail scope is never enabled by a Core update. A local admin explicitly enables offering it.
    if(!in_array(CMS_MCP_MAIL_SCOPE,$result['scopes'],true)&&is_file($result['path'])&&!is_link($result['path'])
        &&cmsMcpMailPolicy(cmsMcpOAuthDatabase($result),splitSiteConfig()['site_id']))$result['scopes'][]=CMS_MCP_MAIL_SCOPE;
    return $result;
}

function cmsMcpOAuthConfigValues(string $issuer, string $path, string $redirect, string $actor, array $allowed): array
{
    $local = in_array(PHP_SAPI, ['cli', 'cli-server'], true) && getenv('CMS_MCP_OAUTH_TEST_LOOPBACK') === '1'
        && preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $issuer) === 1;
    if ((!$local && preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z~D', $issuer) !== 1)
        || preg_match('~\Ahttps://chatgpt\.com/(?:connector_platform_oauth_redirect|connector/oauth/[a-zA-Z0-9_-]{1,200})\z~D', $redirect) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $actor) !== 1) {
        throw new RuntimeException('Invalid OAuth host configuration.');
    }
    $dir = dirname($path);
    $resolved = realpath($dir);
    $root = splitRuntimeRoot();
    $norm = static fn(string $value): string => PHP_OS_FAMILY === 'Windows'
        ? strtolower(str_replace('/', '\\', rtrim($value, '/\\'))) : rtrim($value, '/');
    if ($resolved === false || !is_dir($resolved) || is_link($dir) || $norm($resolved) !== $norm($dir)
        || basename($path) !== '.env.cms-mcp-oauth.sqlite' || $norm($resolved) === $norm($root)
        || str_starts_with($norm($resolved), $norm($root) . DIRECTORY_SEPARATOR)
        || (PHP_OS_FAMILY !== 'Windows' && (fileperms($resolved) & 0077) !== 0)) {
        throw new RuntimeException('OAuth store must be private and outside the instance.');
    }
    cmsMcpValidateScopes($allowed);
    return ['issuer' => $issuer, 'resource' => $issuer . '/mcp.php', 'redirect' => $redirect, 'actor' => $actor,
        'scopes' => $allowed, 'path' => $resolved . DIRECTORY_SEPARATOR . basename($path)];
}

/**
 * Admin-only setup after explicit configuration confirmation. Does not initialize the
 * OAuth database, create a client or authorize any user. Existing config is immutable in this UI.
 */
function cmsMcpOAuthPrepareLocal(string $issuer, string $redirect, string $actor, array $scopes, array $admin): void
{
    // A copied root URL may have one trailing slash. Remove only that slash; paths,
    // queries, fragments, other hosts and callbacks remain strictly rejected.
    if (preg_match('~\A(?:https://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|http://127\.0\.0\.1:[1-9][0-9]{0,4})/\z~D', $issuer) === 1) {
        $issuer = substr($issuer, 0, -1);
    }
    $site = splitSiteConfig()['site_id'];
    if (($admin['role_key'] ?? '') !== 'admin' || cmsMcpOAuthEnvironmentPresent()
        || cmsMcpEditorPasswordVersion($site, $actor) === null) {
        throw new InvalidArgumentException('OAuth setup not permitted.');
    }
    cmsMcpValidateScopes($scopes);
    // Initial setup cannot declare publishing access; host administrator may configure it explicitly.
    if (in_array('content:publish', $scopes, true)||in_array(CMS_MCP_MAIL_SCOPE,$scopes,true)) {
        throw new InvalidArgumentException('Publishing scope is not available in local setup.');
    }
    $local = PHP_SAPI === 'cli-server' && getenv('CMS_MCP_OAUTH_TEST_LOOPBACK') === '1'
        && preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', $issuer) === 1
        && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
    $tls = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on','1'], true);
    if ((!$tls && !$local) || (!$local && preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z~D', $issuer) !== 1)
        || !cmsMcpOAuthRequestHostMatches(['issuer' => $issuer])) {
        throw new InvalidArgumentException('Invalid canonical HTTPS issuer.');
    }
    if (preg_match('~\Ahttps://chatgpt\.com/(?:connector_platform_oauth_redirect|connector/oauth/[a-zA-Z0-9_-]{1,200})\z~D', $redirect) !== 1) {
        throw new InvalidArgumentException('Invalid ChatGPT callback.');
    }
    $dir = cmsMcpOAuthLocalDirectory();
    $path = $dir . DIRECTORY_SEPARATOR . '.env.cms-mcp-oauth.json';
    if (@file_exists($path) || @is_link($path)) {
        throw new InvalidArgumentException('OAuth configuration already exists.');
    }
    if (PHP_OS_FAMILY === 'Windows' && !$local) {
        throw new RuntimeException('Use explicit host configuration with secure Windows ACLs.');
    }
    // Never create a directory inside the actual website document root.
    $docroot = @realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $parent = dirname($dir);
    $parentMode = PHP_OS_FAMILY === 'Windows' ? 0 : @fileperms($parent);
    if ((!is_int($parentMode) || ($parentMode & 0022) !== 0)
        || $docroot === false || $parent === $docroot || str_starts_with($parent, rtrim($docroot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('External directory is not available.');
    }
    $mask = umask(0077);
    try {
        if (!@is_dir($dir) && !@mkdir($dir, 0700)) {
            throw new RuntimeException('External directory cannot be created.');
        }
        if (!cmsMcpOAuthLocalDirectorySecure($dir)) {
            throw new RuntimeException('External directory not private.');
        }
        cmsMcpOAuthConfigValues($issuer, $dir . DIRECTORY_SEPARATOR . '.env.cms-mcp-oauth.sqlite', $redirect, $actor, $scopes);
        $bytes = json_encode(['schema' => 1, 'site_id' => $site, 'issuer' => $issuer, 'redirect' => $redirect,
            'actor' => $actor, 'scopes' => $scopes], JSON_THROW_ON_ERROR);
        // exclusive create prevents overwriting an existing file or following a symlink.
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('Private OAuth configuration cannot be created.');
        }
        try {
            if (!chmod($path, 0600) || fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                throw new RuntimeException('Private OAuth configuration cannot be stored.');
            }
        } catch (Throwable $error) {
            fclose($file);
            @unlink($path);
            throw $error;
        }
        fclose($file);
    } finally {
        umask($mask);
    }
}

/** Validate the actual HTTP Host against the explicit issuer, never infer authority from a header. */
function cmsMcpOAuthRequestHostMatches(array $config): bool
{
    $parts = parse_url($config['issuer']);
    if (!is_array($parts) || !isset($parts['host'])) {
        return false;
    }
    $expected = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $actual = $_SERVER['HTTP_HOST'] ?? '';
    return is_string($actual) && $actual === $expected;
}

/** Initialization is explicit, never triggered by a public request. */
function cmsMcpOAuthDatabase(array $config, bool $initialize = false): PDO
{
    $path = $config['path'];
    if (is_link($path) || (file_exists($path) && (!is_file($path)
        || (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0077) !== 0)))) {
        throw new RuntimeException('OAuth store is not private.');
    }
    $isNew = !file_exists($path);
    if ($isNew && !$initialize) {
        throw new RuntimeException('OAuth store has not been initialized.');
    }
    $mask = umask(0077);
    try {
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA foreign_keys=ON');
        $db->exec('PRAGMA busy_timeout=5000');
        if ($isNew) {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('OAuth store cannot be secured.');
            }
            $db->beginTransaction();
            $db->exec('CREATE TABLE oauth_clients (client_id TEXT PRIMARY KEY, name TEXT NOT NULL, redirect_uri TEXT NOT NULL, '
                . 'scope_json TEXT NOT NULL, created INTEGER NOT NULL)');
            $db->exec('CREATE TABLE oauth_grants (grant_id TEXT PRIMARY KEY, client_id TEXT NOT NULL REFERENCES oauth_clients(client_id), '
                . 'site_id TEXT NOT NULL, actor TEXT NOT NULL, password_version TEXT NOT NULL, issuer TEXT NOT NULL, resource TEXT NOT NULL, '
                . 'redirect_uri TEXT NOT NULL, scope_json TEXT NOT NULL, created INTEGER NOT NULL, expires INTEGER NOT NULL, revoked INTEGER)');
            $db->exec('CREATE TABLE oauth_codes (digest TEXT PRIMARY KEY, grant_id TEXT NOT NULL REFERENCES oauth_grants(grant_id), '
                . 'challenge TEXT NOT NULL, expires INTEGER NOT NULL, used INTEGER)');
            $db->exec('CREATE TABLE oauth_access (digest TEXT PRIMARY KEY, grant_id TEXT NOT NULL REFERENCES oauth_grants(grant_id), expires INTEGER NOT NULL)');
            $db->exec('CREATE TABLE oauth_refresh (digest TEXT PRIMARY KEY, grant_id TEXT NOT NULL REFERENCES oauth_grants(grant_id), expires INTEGER NOT NULL, spent INTEGER)');
            $db->exec('PRAGMA user_version=1');
            $db->commit();
        }
        if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 1) {
            throw new RuntimeException('OAuth store version not supported.');
        }
        return $db;
    } finally {
        umask($mask);
    }
}

function cmsMcpOAuthScope(string $value, array $maximum): array
{
    $scopes = explode(' ', trim($value));
    try {
        cmsMcpValidateScopes($scopes);
    } catch (InvalidArgumentException) {
        throw new CmsMcpOAuthError('invalid_scope');
    }
    if (array_diff($scopes, $maximum) !== []) {
        throw new CmsMcpOAuthError('invalid_scope');
    }
    return $scopes;
}

function cmsMcpOAuthStoredScopes(string $json): array
{
    $scopes = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
    if (!is_array($scopes)) {
        throw new RuntimeException('Invalid OAuth scope record.');
    }
    cmsMcpValidateScopes($scopes);
    return $scopes;
}

function cmsMcpOAuthMetadata(array $config, bool $resource): array
{
    $issuer = $config['issuer'];
    if ($resource) {
        return ['resource' => $config['resource'], 'authorization_servers' => [$issuer],
            'bearer_methods_supported' => ['header'], 'scopes_supported' => $config['scopes']];
    }
    $base = $issuer . '/mcp-oauth.php?action=';
    return ['issuer' => $issuer, 'authorization_endpoint' => $base . 'authorize',
        'token_endpoint' => $base . 'token', 'registration_endpoint' => $base . 'register',
        'revocation_endpoint' => $base . 'revoke', 'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported' => ['none'], 'code_challenge_methods_supported' => ['S256'],
        'authorization_response_iss_parameter_supported' => true, 'scopes_supported' => $config['scopes']];
}

/** DCR is permitted only for the exact preconfigured ChatGPT callback and public clients with PKCE. */
function cmsMcpOAuthRegister(array $config, array $data): array
{
    $name = $data['client_name'] ?? 'MCP client';
    if (($data['redirect_uris'] ?? null) !== [$config['redirect']]
        || ($data['token_endpoint_auth_method'] ?? 'none') !== 'none'
        || ($data['response_types'] ?? ['code']) !== ['code']
        || !is_string($name) || trim($name) === '' || strlen($name) > 160 || !mb_check_encoding($name, 'UTF-8')) {
        throw new CmsMcpOAuthError('invalid_client_metadata');
    }
    $grantTypes = $data['grant_types'] ?? ['authorization_code', 'refresh_token'];
    if (!is_array($grantTypes) || !array_is_list($grantTypes)
        || !in_array('authorization_code', $grantTypes, true)
        || array_filter($grantTypes, static fn($type) => !is_string($type) || !in_array($type, ['authorization_code', 'refresh_token'], true)) !== []) {
        throw new CmsMcpOAuthError('invalid_client_metadata');
    }
    $scope = $data['scope'] ?? implode(' ', array_diff($config['scopes'],[CMS_MCP_MAIL_SCOPE]));
    if (!is_string($scope)) {
        throw new CmsMcpOAuthError('invalid_scope');
    }
    $scopes = cmsMcpOAuthScope($scope, $config['scopes']);
    $db = cmsMcpOAuthDatabase($config);
    $now = time();
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Bound storage and registration attempts even if a public endpoint is abused.
        foreach (['oauth_codes', 'oauth_access', 'oauth_refresh'] as $table) {
            $prune = $db->prepare('DELETE FROM ' . $table . ' WHERE grant_id IN (SELECT grant_id FROM oauth_grants WHERE expires < :cutoff)');
            $prune->execute(['cutoff' => $now - 86400]);
        }
        $prune = $db->prepare('DELETE FROM oauth_grants WHERE expires < :cutoff');
        $prune->execute(['cutoff' => $now - 86400]);
        $prune = $db->prepare('DELETE FROM oauth_clients WHERE created < :cutoff '
            . 'AND NOT EXISTS (SELECT 1 FROM oauth_grants g WHERE g.client_id=oauth_clients.client_id)');
        $prune->execute(['cutoff' => $now - 86400]);
        $recent = $db->prepare('SELECT COUNT(*) FROM oauth_clients WHERE created > :cutoff');
        $recent->execute(['cutoff' => $now - 600]);
        if ((int) $recent->fetchColumn() >= 20 || (int) $db->query('SELECT COUNT(*) FROM oauth_clients')->fetchColumn() >= 100) {
            throw new CmsMcpOAuthError('temporarily_unavailable', 429);
        }
        $id = 'hcms-client-' . bin2hex(random_bytes(24));
        $insert = $db->prepare('INSERT INTO oauth_clients VALUES (?, ?, ?, ?, ?)');
        $insert->execute([$id, trim($name), $config['redirect'], json_encode($scopes, JSON_THROW_ON_ERROR), $now]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    return ['client_id' => $id, 'client_id_issued_at' => $now, 'client_name' => trim($name),
        'redirect_uris' => [$config['redirect']], 'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
        'scope' => implode(' ', $scopes)];
}

function cmsMcpOAuthAuthorizeRequest(array $config, array $input): array
{
    foreach (['client_id','redirect_uri','response_type','code_challenge','code_challenge_method','resource','state','scope'] as $field) {
        if (!is_string($input[$field] ?? null)) {
            throw new CmsMcpOAuthError('invalid_request');
        }
    }
    if ($input['response_type'] !== 'code' || $input['redirect_uri'] !== $config['redirect']
        || $input['resource'] !== $config['resource'] || $input['code_challenge_method'] !== 'S256'
        || preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $input['code_challenge']) !== 1
        || strlen($input['state']) > 1024 || $input['state'] === ''
        || preg_match('/\A[\x21-\x7E]+\z/D', $input['state']) !== 1
        || preg_match('/\Ahcms-client-[a-f0-9]{48}\z/D', $input['client_id']) !== 1) {
        throw new CmsMcpOAuthError('invalid_request');
    }
    $db = cmsMcpOAuthDatabase($config);
    $query = $db->prepare('SELECT * FROM oauth_clients WHERE client_id=? AND redirect_uri=?');
    $query->execute([$input['client_id'], $config['redirect']]);
    $client = $query->fetch();
    if (!is_array($client)) {
        throw new CmsMcpOAuthError('invalid_client');
    }
    $maximum = array_intersect(cmsMcpOAuthStoredScopes($client['scope_json']), $config['scopes']);
    $scopes = cmsMcpOAuthScope($input['scope'], $maximum);
    return ['client_id' => $input['client_id'], 'client_name' => $client['name'],
        'redirect_uri' => $config['redirect'], 'challenge' => $input['code_challenge'], 'resource' => $config['resource'],
        'state' => $input['state'], 'scopes' => $scopes];
}

function cmsMcpOAuthGrantValid(array $config, array $grant): bool
{
    if ($grant['revoked'] !== null || (int) $grant['expires'] <= time()
        || $grant['issuer'] !== $config['issuer'] || $grant['resource'] !== $config['resource']
        || $grant['redirect_uri'] !== $config['redirect'] || $grant['actor'] !== $config['actor']
        || $grant['site_id'] !== splitSiteInstance()['site_id']
        || array_diff(cmsMcpOAuthStoredScopes($grant['scope_json']), $config['scopes']) !== []) {
        return false;
    }
    $version = cmsMcpEditorPasswordVersion($grant['site_id'], $grant['actor']);
    return $version !== null && hash_equals($grant['password_version'], $version);
}

function cmsMcpOAuthValidateSelection(array $config, array $request, array $selected): void
{
    try {
        cmsMcpValidateScopes($selected);
    } catch (InvalidArgumentException) {
        throw new CmsMcpOAuthError('invalid_scope');
    }
    if (array_diff($selected, $request['scopes']) !== [] || array_diff($selected, $config['scopes']) !== []
        || $request['resource'] !== $config['resource'] || $request['redirect_uri'] !== $config['redirect']) {
        throw new CmsMcpOAuthError('invalid_scope');
    }
}

/** Browser consent must be bound to the admin session before invoking this function. */
function cmsMcpOAuthConsent(array $config, array $request, array $selected, string $admin, array $mailAccounts=[],array $expectedMailIdentities=[]): string
{
    cmsMcpOAuthValidateSelection($config, $request, $selected);
    $site = splitSiteInstance()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $admin);
    $identities=[];
    if(in_array(CMS_MCP_MAIL_SCOPE,$selected,true)){
        try{$identities=cmsMcpMailValidateAccounts($site,$mailAccounts);}catch(InvalidArgumentException){throw new CmsMcpOAuthError('invalid_scope');}
        if($identities!==$expectedMailIdentities)throw new CmsMcpOAuthError('invalid_scope');
    }elseif($mailAccounts!==[])throw new CmsMcpOAuthError('invalid_scope');
    $version = cmsMcpEditorPasswordVersion($site, $config['actor']);
    if ($version === null) {
        throw new CmsMcpOAuthError('access_denied');
    }
    $db = cmsMcpOAuthDatabase($config);
    $grant = bin2hex(random_bytes(16));
    $code = 'hcms-code-' . bin2hex(random_bytes(32));
    $now = time();
    splitRecordAudit($cms, $site, $admin, 'mcp.oauth_consent_requested', 'mcp_oauth_grant', $grant,
        ['scopes' => $selected, 'actor' => $config['actor']], gmdate('Y-m-d\TH:i:s\Z'));
    $db->exec('BEGIN IMMEDIATE');
    try {
        // Reconnecting one client replaces its previous consent; never expands it.
        $revoke = $db->prepare('UPDATE oauth_grants SET revoked=? WHERE client_id=? AND site_id=? AND revoked IS NULL');
        $revoke->execute([$now, $request['client_id'], $site]);
        $insert = $db->prepare('INSERT INTO oauth_grants VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)');
        $insert->execute([$grant, $request['client_id'], $site, $config['actor'], $version, $config['issuer'],
            $config['resource'], $config['redirect'], json_encode($selected, JSON_THROW_ON_ERROR), $now, $now + 90 * 86400]);
        if($identities!==[])cmsMcpMailStoreGrantAccounts($db,$grant,$identities);
        $insert = $db->prepare('INSERT INTO oauth_codes VALUES (?, ?, ?, ?, NULL)');
        $insert->execute([hash('sha256', $code), $grant, $request['challenge'], $now + 300]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    try {
        splitRecordAudit($cms, $site, $admin, 'mcp.oauth_consent_granted', 'mcp_oauth_grant', $grant,
            ['scopes' => $selected, 'actor' => $config['actor']], gmdate('Y-m-d\TH:i:s\Z'));
    } catch (Throwable $error) {
        // The pre-action audit is already recorded; do not throw away the generated code
        // or silently issue a second consent if the completion audit cannot be saved.
        error_log('MCP OAuth consent completion audit failed: ' . get_class($error));
    }
    return $code;
}

function cmsMcpOAuthTokenPair(PDO $db, array $grant): array
{
    $access = 'hcms-at-' . bin2hex(random_bytes(32));
    $refresh = 'hcms-rt-' . bin2hex(random_bytes(32));
    $now = time();
    $expires = min($now + 900, (int) $grant['expires']);
    $db->prepare('INSERT INTO oauth_access VALUES (?, ?, ?)')->execute([hash('sha256', $access), $grant['grant_id'], $expires]);
    $db->prepare('INSERT INTO oauth_refresh VALUES (?, ?, ?, NULL)')
        ->execute([hash('sha256', $refresh), $grant['grant_id'], min($now + 30 * 86400, (int) $grant['expires'])]);
    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $expires - $now,
        'refresh_token' => $refresh, 'scope' => implode(' ', cmsMcpOAuthStoredScopes($grant['scope_json']))];
}

function cmsMcpOAuthExchange(array $config, array $input): array
{
    $client = $input['client_id'] ?? '';
    $resource = $input['resource'] ?? '';
    if (!is_string($client) || preg_match('/\Ahcms-client-[a-f0-9]{48}\z/D', $client) !== 1
        || $resource !== $config['resource']) {
        throw new CmsMcpOAuthError('invalid_request');
    }
    $db = cmsMcpOAuthDatabase($config);
    $now = time();
    $type = $input['grant_type'] ?? '';
    $db->exec('BEGIN IMMEDIATE');
    $open = true;
    try {
        if ($type === 'authorization_code') {
            $code = $input['code'] ?? '';
            $verifier = $input['code_verifier'] ?? '';
            if (!is_string($code) || preg_match('/\Ahcms-code-[a-f0-9]{64}\z/D', $code) !== 1
                || !is_string($verifier) || preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/D', $verifier) !== 1
                || ($input['redirect_uri'] ?? null) !== $config['redirect']) {
                throw new CmsMcpOAuthError('invalid_grant');
            }
            $digest = hash('sha256', $code);
            $query = $db->prepare('SELECT c.challenge,c.expires AS code_expires,c.used,g.* FROM oauth_codes c '
                . 'JOIN oauth_grants g ON g.grant_id=c.grant_id WHERE c.digest=? AND g.client_id=?');
            $query->execute([$digest, $client]);
            $grant = $query->fetch();
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!is_array($grant) || $grant['used'] !== null || (int) $grant['code_expires'] <= $now
                || !hash_equals($grant['challenge'], $challenge) || !cmsMcpOAuthGrantValid($config, $grant)) {
                throw new CmsMcpOAuthError('invalid_grant');
            }
            $db->prepare('UPDATE oauth_codes SET used=? WHERE digest=?')->execute([$now, $digest]);
        } elseif ($type === 'refresh_token') {
            $refresh = $input['refresh_token'] ?? '';
            if (!is_string($refresh) || preg_match('/\Ahcms-rt-[a-f0-9]{64}\z/D', $refresh) !== 1) {
                throw new CmsMcpOAuthError('invalid_grant');
            }
            $digest = hash('sha256', $refresh);
            $query = $db->prepare('SELECT r.expires AS refresh_expires,r.spent,g.* FROM oauth_refresh r '
                . 'JOIN oauth_grants g ON g.grant_id=r.grant_id WHERE r.digest=? AND g.client_id=?');
            $query->execute([$digest, $client]);
            $grant = $query->fetch();
            if (!is_array($grant) || !cmsMcpOAuthGrantValid($config, $grant)) {
                throw new CmsMcpOAuthError('invalid_grant');
            }
            if ($grant['spent'] !== null) {
                // A replay of a rotated refresh token revokes the whole token family.
                $db->prepare('UPDATE oauth_grants SET revoked=? WHERE grant_id=?')->execute([$now, $grant['grant_id']]);
                $db->exec('COMMIT');
                $open = false;
                throw new CmsMcpOAuthError('invalid_grant');
            }
            if ((int) $grant['refresh_expires'] <= $now) {
                throw new CmsMcpOAuthError('invalid_grant');
            }
            if (isset($input['scope'])) {
                $requested = cmsMcpOAuthScope($input['scope'], cmsMcpOAuthStoredScopes($grant['scope_json']));
                if (array_diff(cmsMcpOAuthStoredScopes($grant['scope_json']), $requested) !== []) {
                    throw new CmsMcpOAuthError('invalid_scope');
                }
            }
            $db->prepare('UPDATE oauth_refresh SET spent=? WHERE digest=?')->execute([$now, $digest]);
            // Replaced access tokens are invalid immediately, not just at timeout.
            $db->prepare('DELETE FROM oauth_access WHERE grant_id=?')->execute([$grant['grant_id']]);
        } else {
            throw new CmsMcpOAuthError('unsupported_grant_type');
        }
        $response = cmsMcpOAuthTokenPair($db, $grant);
        $db->exec('COMMIT');
        $open = false;
        return $response;
    } finally {
        if ($open) {
            $db->exec('ROLLBACK');
        }
    }
}

function cmsMcpOAuthAuthenticate(string $authorization): ?array
{
    if (preg_match('/\ABearer (hcms-at-[a-f0-9]{64})\z/D', $authorization, $match) !== 1) {
        return null;
    }
    $config = cmsMcpOAuthConfig();
    if ($config === null || !cmsMcpOAuthRequestHostMatches($config)) {
        return null;
    }
    $db = cmsMcpOAuthDatabase($config);
    $query = $db->prepare('SELECT a.expires AS token_expires,g.* FROM oauth_access a '
        . 'JOIN oauth_grants g ON g.grant_id=a.grant_id WHERE a.digest=?');
    $query->execute([hash('sha256', $match[1])]);
    $grant = $query->fetch();
    if (!is_array($grant) || (int) $grant['token_expires'] <= time() || !cmsMcpOAuthGrantValid($config, $grant)) {
        return null;
    }
    $scopes=cmsMcpOAuthStoredScopes($grant['scope_json']);
    $mailAccounts=in_array(CMS_MCP_MAIL_SCOPE,$scopes,true)?cmsMcpMailGrantAccounts($db,$grant['grant_id']):[];
    return ['site' => $grant['site_id'], 'actor' => $grant['actor'], 'scopes' => $scopes,
        'oauth' => true,'mail_accounts'=>$mailAccounts,'oauth_grant_id'=>$grant['grant_id'],'oauth_access_digest'=>hash('sha256',$match[1])];
}

function cmsMcpOAuthRevoke(array $config, string $client, string $token): void
{
    if (preg_match('/\Ahcms-client-[a-f0-9]{48}\z/D', $client) !== 1
        || preg_match('/\Ahcms-(?:at|rt)-[a-f0-9]{64}\z/D', $token) !== 1) {
        return; // RFC 7009: do not disclose token existence.
    }
    $db = cmsMcpOAuthDatabase($config);
    $table = str_starts_with($token, 'hcms-at-') ? 'oauth_access' : 'oauth_refresh';
    $query = $db->prepare('UPDATE oauth_grants SET revoked=? WHERE client_id=? AND grant_id IN '
        . '(SELECT grant_id FROM ' . $table . ' WHERE digest=?) AND resource=? AND issuer=?');
    $query->execute([time(), $client, hash('sha256', $token), $config['resource'], $config['issuer']]);
}

function cmsMcpOAuthRevokeAdmin(array $config, string $admin, string $grantId): void
{
    $site = splitSiteInstance()['site_id'];
    splitAssertAdminActor(splitCmsDatabase(), $site, $admin);
    $db = cmsMcpOAuthDatabase($config);
    if (preg_match('/\A[a-f0-9]{32}\z/D', $grantId) !== 1) {
        throw new InvalidArgumentException('Invalid grant ID.');
    }
    splitRecordAudit(splitCmsDatabase(), $site, $admin, 'mcp.oauth_revoke_requested', 'mcp_oauth_grant',
        $grantId, [], gmdate('Y-m-d\TH:i:s\Z'));
    $query = $db->prepare('UPDATE oauth_grants SET revoked=? WHERE grant_id=? AND site_id=? AND revoked IS NULL');
    $query->execute([time(), $grantId, $site]);
    try {
        splitRecordAudit(splitCmsDatabase(), $site, $admin, 'mcp.oauth_revoked', 'mcp_oauth_grant',
            $grantId, [], gmdate('Y-m-d\TH:i:s\Z'));
    } catch (Throwable $error) {
        error_log('MCP OAuth revocation completion audit failed: ' . get_class($error));
    }
}

/** Narrow an existing consent immediately; adding rights requires a new OAuth consent. */
function cmsMcpOAuthRestrictAdmin(array $config, string $admin, string $grantId, array $scopes): void
{
    $site = splitSiteInstance()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $admin);
    cmsMcpValidateScopes($scopes);
    if (preg_match('/\A[a-f0-9]{32}\z/D', $grantId) !== 1) {
        throw new InvalidArgumentException('Invalid grant ID.');
    }
    $db = cmsMcpOAuthDatabase($config);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT * FROM oauth_grants WHERE grant_id=? AND site_id=?');
        $query->execute([$grantId, $site]);
        $grant = $query->fetch();
        if (!is_array($grant) || !cmsMcpOAuthGrantValid($config, $grant)
            || array_diff($scopes, cmsMcpOAuthStoredScopes($grant['scope_json'])) !== []) {
            throw new InvalidArgumentException('OAuth scope expansion requires renewed consent.');
        }
        splitRecordAudit($cms, $site, $admin, 'mcp.oauth_restrict_requested', 'mcp_oauth_grant', $grantId,
            ['scopes' => $scopes], gmdate('Y-m-d\TH:i:s\Z'));
        $query = $db->prepare('UPDATE oauth_grants SET scope_json=? WHERE grant_id=? AND site_id=? AND revoked IS NULL');
        $query->execute([json_encode($scopes, JSON_THROW_ON_ERROR), $grantId, $site]);
        if(!in_array(CMS_MCP_MAIL_SCOPE,$scopes,true)&&cmsMcpMailTable($db,'oauth_mail_accounts'))
            $db->prepare('DELETE FROM oauth_mail_accounts WHERE grant_id=?')->execute([$grantId]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    try {
        splitRecordAudit($cms, $site, $admin, 'mcp.oauth_restricted', 'mcp_oauth_grant', $grantId,
            ['scopes' => $scopes], gmdate('Y-m-d\TH:i:s\Z'));
    } catch (Throwable $error) {
        error_log('MCP OAuth restriction completion audit failed: ' . get_class($error));
    }
}


/** Explicit admin-only local policy. Global disable strips only mail permissions; existing editorial scopes stay valid. */
function cmsMcpOAuthSetMailPolicy(array $config,string $admin,bool $enable):void
{
    $site=splitSiteInstance()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$admin);
    if(cmsMcpOAuthEnvironmentPresent()||!cmsMcpOAuthRequestHostMatches($config))throw new InvalidArgumentException('Der Hosting-Betreiber verwaltet die OAuth-Rechteobergrenze.');
    $db=cmsMcpOAuthDatabase($config);
    splitRecordAudit($cms,$site,$admin,'mcp.oauth_mail_policy_requested','mcp_oauth','mail',['enabled'=>$enable],gmdate('Y-m-d\\TH:i:s\\Z'));
    $db->exec('BEGIN IMMEDIATE');
    try{
        cmsMcpMailInitialize($db);
        $db->prepare('INSERT INTO oauth_mail_policy VALUES (?,?) ON CONFLICT(site_id) DO UPDATE SET enabled=excluded.enabled')->execute([$site,$enable?1:0]);
        if(!$enable){
            $q=$db->prepare('SELECT grant_id,scope_json FROM oauth_grants WHERE site_id=?');$q->execute([$site]);
            foreach($q->fetchAll() as $row){
                $scopes=cmsMcpOAuthStoredScopes($row['scope_json']);if(!in_array(CMS_MCP_MAIL_SCOPE,$scopes,true))continue;
                $remaining=array_values(array_diff($scopes,[CMS_MCP_MAIL_SCOPE]));
                // A mail-only grant is revoked; its historical consent remains intact.
                if($remaining===[])$db->prepare('UPDATE oauth_grants SET revoked=COALESCE(revoked,?) WHERE grant_id=? AND site_id=?')->execute([time(),$row['grant_id'],$site]);
                else $db->prepare('UPDATE oauth_grants SET scope_json=? WHERE grant_id=? AND site_id=?')->execute([json_encode($remaining,JSON_THROW_ON_ERROR),$row['grant_id'],$site]);
                $db->prepare('DELETE FROM oauth_mail_accounts WHERE grant_id=?')->execute([$row['grant_id']]);
            }
        }
        $db->exec('COMMIT');
    }catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}
    try{splitRecordAudit($cms,$site,$admin,'mcp.oauth_mail_policy_changed','mcp_oauth','mail',['enabled'=>$enable],gmdate('Y-m-d\\TH:i:s\\Z'));}catch(Throwable){error_log('MCP mail policy completion audit failed');}
}

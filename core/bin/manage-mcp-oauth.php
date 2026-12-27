<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/split-mcp-oauth.php';
try {
    $config = cmsMcpOAuthConfig();
    if ($config === null || $argc !== 2 || !in_array($argv[1], ['init','status','revoke-all'], true)) {
        throw new InvalidArgumentException('Usage: manage-mcp-oauth.php init|status|revoke-all');
    }
    $site = splitSiteInstance()['site_id'];
    $db = cmsMcpOAuthDatabase($config, $argv[1] === 'init');
    if ($argv[1] === 'revoke-all') {
        $query = $db->prepare('UPDATE oauth_grants SET revoked=? WHERE site_id=? AND revoked IS NULL');
        $query->execute([time(), $site]);
    }
    $query = $db->prepare('SELECT COUNT(*) FROM oauth_grants WHERE site_id=? AND revoked IS NULL AND expires>?');
    $query->execute([$site, time()]);
    echo json_encode(['status' => 'ok', 'active_grants' => (int) $query->fetchColumn()], JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR,"OAuth operation failed; check explicit host configuration.\n");
    exit(1);
}

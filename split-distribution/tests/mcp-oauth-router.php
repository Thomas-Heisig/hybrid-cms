<?php
declare(strict_types=1);
// Only the isolated PHP dev server uses this router. Apache production uses public/.htaccess.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($path === '/.well-known/oauth-authorization-server') {
    $_GET = ['action' => 'metadata'];
    require dirname(__DIR__) . '/public/mcp-oauth.php';
    return true;
}
if (in_array($path, ['/.well-known/oauth-protected-resource','/.well-known/oauth-protected-resource/mcp.php'], true)) {
    $_GET = ['action' => 'resource'];
    require dirname(__DIR__) . '/public/mcp-oauth.php';
    return true;
}
return false;

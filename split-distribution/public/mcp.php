<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-mcp.php';
require_once dirname(__DIR__) . '/core/app/split-mcp-oauth.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

function cmsMcpHttp(int $status, ?array $payload = null): never
{
    http_response_code($status);
    if ($payload !== null) {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    exit;
}

try {
    // Only the server TLS flag is trusted; no client-supplied forwarding headers.
    $tls = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
    $local = PHP_SAPI === 'cli-server'
        && in_array($_SERVER['SERVER_NAME'] ?? '', ['127.0.0.1', '::1'], true)
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if ((!$tls && !$local) || array_key_exists('HTTP_ORIGIN', $_SERVER) || ($_SERVER['QUERY_STRING'] ?? '') !== '') {
        cmsMcpHttp(403, cmsMcpRpcError(null, -32000, 'HTTPS required; browser origins and query parameters are not allowed.'));
    }
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $grant = cmsMcpAuthenticate(is_string($auth) ? $auth : '');
    if ($grant === null) {
        $grant = cmsMcpOAuthAuthenticate(is_string($auth) ? $auth : '');
    }
    if ($grant === null) {
        $challenge = 'Bearer realm="Hybrid CMS"';
        $oauth = cmsMcpOAuthConfig();
        if ($oauth !== null && cmsMcpOAuthRequestHostMatches($oauth) && is_file($oauth['path']) && !is_link($oauth['path'])) {
            cmsMcpOAuthDatabase($oauth);
            $challenge .= ', resource_metadata="' . $oauth['issuer'] . '/.well-known/oauth-protected-resource/mcp.php"';
        }
        header('WWW-Authenticate: ' . $challenge);
        cmsMcpHttp(401, cmsMcpRpcError(null, -32000, 'Unauthorized.'));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        cmsMcpHttp(405, cmsMcpRpcError(null, -32000, 'Only JSON POST is supported; no SSE stream.'));
    }
    $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
    if ($version !== null && !in_array($version, CMS_MCP_PROTOCOLS, true)) {
        cmsMcpHttp(400, cmsMcpRpcError(null, -32600, 'Unsupported protocol version.'));
    }
    // Streamable HTTP clients advertise JSON and SSE; this stateless server responds with JSON.
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '*/*';
    $jsonAccepted = false;
    if (is_string($accept) && strlen($accept) <= 8192) {
        foreach (explode(',', $accept) as $range) {
            if (preg_match('~\A\s*(?:application/json|application/\*|\*/\*)(?:\s*;[^,]*)?\s*\z~iD', $range) === 1
                && preg_match('~;\s*q\s*=\s*0(?:\.0*)?\s*(?:;|\z)~iD', $range) !== 1) {
                $jsonAccepted = true;
            }
        }
    }
    if (!$jsonAccepted) {
        cmsMcpHttp(406, cmsMcpRpcError(null, -32600, 'application/json response must be acceptable.'));
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!is_string($type) || preg_match('~\Aapplication/json(?:\s*;.*)?\z~iD', $type) !== 1) {
        cmsMcpHttp(415, cmsMcpRpcError(null, -32600, 'application/json required.'));
    }
    $limit = 524288;
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($body) || strlen($body) > $limit) {
        cmsMcpHttp(413, cmsMcpRpcError(null, -32600, 'Request too large.'));
    }
    [$status, $response] = cmsMcpHandle($body, $grant);
    cmsMcpHttp($status, $response);
} catch (Throwable $error) {
    // Do not log request content, credentials, grant file path or exception messages.
    error_log('MCP request failed: ' . get_class($error));
    cmsMcpHttp(503, cmsMcpRpcError(null, -32000, 'MCP temporarily unavailable.'));
}

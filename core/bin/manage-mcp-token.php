<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/split-mcp-grant.php';

try {
    if ($argc === 2 && $argv[1] === 'revoke') {
        cmsMcpRevokeGrant();
        fwrite(STDOUT, "MCP grant revoked.\n");
        exit(0);
    }
    if ($argc === 2 && $argv[1] === 'status') {
        $grant = cmsMcpReadGrant();
        $result = ['configured' => $grant !== null];
        if ($grant !== null) {
            $result += ['actor' => $grant['actor'], 'scopes' => $grant['scopes'],
                'expires_utc' => gmdate(DATE_ATOM, $grant['expires']), 'expired' => time() >= $grant['expires']];
        }
        echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if ($argc === 5 && $argv[1] === 'issue' && preg_match('/\A[1-9][0-9]?\z/D', $argv[3]) === 1) {
        $token = cmsMcpIssueGrant($argv[2], (int) $argv[3], explode(',', $argv[4]));
        // One-time output, never written to the grant file; use a private terminal, not CI or chat.
        fwrite(STDOUT, $token . "\n");
        exit(0);
    }
    fwrite(STDERR, "CMS_MCP_GRANT_FILE must point to .env.cms-mcp-grant in a private directory outside the site.\n"
        . "Usage: php core/bin/manage-mcp-token.php status|revoke\n"
        . "   or: php core/bin/manage-mcp-token.php issue <editor-id> <1–90 days> <comma-separated-scopes>\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, "MCP token operation failed. Check location, private permissions, active editor and scopes.\n");
    exit(1);
}

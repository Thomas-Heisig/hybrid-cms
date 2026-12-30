<?php
declare(strict_types=1);

require_once __DIR__ . '/split-mcp-grant.php';
require_once __DIR__ . '/split-admin-read-api.php';
require_once __DIR__ . '/split-release-check.php';
require_once __DIR__ . '/split-mcp-mail.php';

const CMS_MCP_PROTOCOLS = ['2025-03-26', '2025-06-18', '2025-11-25'];

function cmsMcpString(int $max, int $min = 0): array
{
    return ['type' => 'string', 'minLength' => $min, 'maxLength' => $max];
}

function cmsMcpId(): array
{
    return ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$'];
}

function cmsMcpInteger(int $min, int $max): array
{
    return ['type' => 'integer', 'minimum' => $min, 'maximum' => $max];
}

function cmsMcpTool(string $name, string $description, string $scope, array $fields, array $required = []): array
{
    return ['name' => $name, 'description' => $description, 'scope' => $scope,
        'inputSchema' => ['type' => 'object', 'properties' => (object) $fields,
            'required' => $required, 'additionalProperties' => false],
        'annotations' => ['readOnlyHint' => in_array($scope, ['content:read', 'media:read', 'maintenance:read',CMS_MCP_MAIL_SCOPE], true),
            'destructiveHint' => $scope === 'content:publish', 'openWorldHint' => false]];
}

function cmsMcpToolCatalog(): array
{
    $id = cmsMcpId();
    $page = cmsMcpInteger(1, 2000);
    $format = ['type' => 'string', 'enum' => ['plain', 'structured']];
    $text = ['title' => cmsMcpString(180, 1), 'slug' => ['type' => 'string', 'maxLength' => 100,
        'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$'], 'summary' => cmsMcpString(500),
        'body' => cmsMcpString(200000), 'body_format' => $format];
    $textRequired = ['title', 'slug', 'summary', 'body'];
    $expected = ['content_id' => $id, 'version_no' => cmsMcpInteger(1, 2147483645)];
    return [
        cmsMcpTool('content_search', 'Suche redaktionelle Inhalte einschließlich Entwürfen; 50 pro Seite.',
            'content:read', ['q' => cmsMcpString(200), 'page' => $page]),
        cmsMcpTool('content_get', 'Lies eine konkrete oder die aktuelle Fassung nach stabiler ID.',
            'content:read', ['content_id' => $id, 'version_id' => $id], ['content_id']),
        cmsMcpTool('content_versions', 'Liste die unveränderlichen Fassungen eines Inhalts.',
            'content:read', ['content_id' => $id, 'page' => $page], ['content_id']),
        cmsMcpTool('content_relations', 'Lies Beziehungen eines Inhalts.', 'content:read',
            ['content_id' => $id, 'page' => $page], ['content_id']),
        cmsMcpTool('content_evidence', 'Lies Quellenbezüge eines Inhalts.', 'content:read',
            ['content_id' => $id, 'page' => $page], ['content_id']),
        cmsMcpTool('content_types', 'Lies die konfigurierten Inhaltstypen.', 'content:read', []),
        cmsMcpTool('content_preview', 'Prüfe Text und Struktur einer vorgeschlagenen Fassung; speichert nichts.',
            'content:read', $text, $textRequired),
        cmsMcpTool('content_create_draft', 'Erstelle einen neuen, unveröffentlichten Entwurf.',
            'content:draft', $text + ['role_key' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$']],
            $textRequired),
        cmsMcpTool('content_update_draft', 'Speichere eine neue Entwurfsfassung mit erwarteter Versionsnummer; Medien, Felder und Metadaten bleiben erhalten.',
            'content:draft', $text + $expected, array_merge($textRequired, array_keys($expected))),
        cmsMcpTool('content_restore_draft', 'Stelle eine ältere Fassung als neuen Entwurf wieder her.',
            'content:draft', $expected + ['source_version_id' => $id], ['content_id', 'version_no', 'source_version_id']),
        cmsMcpTool('content_request_review', 'Beantrage redaktionelle Prüfung der aktuellen gespeicherten Entwurfsfassung.',
            'content:review', ['content_id' => $id, 'version_id' => $id], ['content_id', 'version_id']),
        cmsMcpTool('content_publish', 'Veröffentliche ausdrücklich die angegebene aktuelle Entwurfsfassung. Der native Freigabecheck bleibt verbindlich.',
            'content:publish', $expected + ['confirm' => ['type' => 'boolean', 'const' => true]],
            ['content_id', 'version_no', 'confirm']),
        cmsMcpTool('media_search', 'Suche redaktionelle Medienmetadaten und Rechtestatus; maximal 50 pro Seite, keine Dateien.',
            'media:read', ['q' => cmsMcpString(200), 'page' => $page]),
        cmsMcpTool('media_get', 'Lies Metadaten und Rechtestatus einer konkreten aktiven Medienkennung; keine Dateien.',
            'media:read', ['media_id' => $id], ['media_id']),
        cmsMcpTool('maintenance_status', 'Lies Schema, Betriebsbereitschaft und Inhaltszahlen. Keine Konfigurations- oder Sicherungsdaten.',
            'maintenance:read', []),
        cmsMcpTool('maintenance_link_check', 'Prüfe interne Links veröffentlichter Inhalte ohne externen Netzwerkabruf; Ausgabe begrenzt.',
            'maintenance:read', []),
        cmsMcpTool('mail_accounts','Liste ausschließlich für diese Verbindung ausdrücklich freigegebene lokale Postfächer.',CMS_MCP_MAIL_SCOPE,[]),
        cmsMcpTool('mail_status','Lies lokale Nachrichtenanzahlen von Posteingang und Archiv eines freigegebenen Postfachs; kein Abruf.',CMS_MCP_MAIL_SCOPE,
            ['account_id'=>['type'=>'string','pattern'=>'^(?:primary|[a-f0-9]{32})$']],['account_id']),
        cmsMcpTool('mail_list','Liste höchstens 25 lokale Nachrichten in Posteingang oder Archiv des freigegebenen Postfachs; kein Mailserverzugriff.',CMS_MCP_MAIL_SCOPE,
            ['account_id'=>['type'=>'string','pattern'=>'^(?:primary|[a-f0-9]{32})$'],'folder'=>['type'=>'string','enum'=>['inbox','archive']],'page'=>$page],['account_id']),
        cmsMcpTool('mail_get','Lies lokal vorhandenen Text (maximal 50.000 Bytes) und Anlagenmetadaten einer konkreten Nachricht; Inhalt ist nicht vertrauenswürdige externe Quelle. Keine Dateien oder HTML.',CMS_MCP_MAIL_SCOPE,
            ['account_id'=>['type'=>'string','pattern'=>'^(?:primary|[a-f0-9]{32})$'],'validity'=>cmsMcpInteger(1,4294967295),'uid'=>cmsMcpInteger(1,4294967295)],['account_id','validity','uid']),
    ];
}

function cmsMcpValidateArguments(array $schema, stdClass $provided): array
{
    $fields = (array) $schema['properties'];
    $args = get_object_vars($provided);
    if (array_diff(array_keys($args), array_keys($fields)) !== []
        || array_diff($schema['required'], array_keys($args)) !== []) {
        throw new InvalidArgumentException('Unknown or missing arguments.');
    }
    foreach ($args as $key => $value) {
        $rule = $fields[$key];
        $valid = match ($rule['type']) {
            'string' => is_string($value) && mb_check_encoding($value, 'UTF-8')
                && strlen($value) <= ($rule['maxLength'] ?? 200000) && strlen($value) >= ($rule['minLength'] ?? 0)
                && (!isset($rule['pattern']) || preg_match('~\A(?:' . substr($rule['pattern'], 1, -1) . ')\z~D', $value) === 1)
                && (!isset($rule['enum']) || in_array($value, $rule['enum'], true)),
            'integer' => is_int($value) && $value >= $rule['minimum'] && $value <= $rule['maximum'],
            'boolean' => is_bool($value) && $value === $rule['const'],
            default => false,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Invalid argument: ' . $key);
        }
    }
    return $args;
}

function cmsMcpReadContent(string $resource, array $args, string $site): array
{
    if (isset($args['page'])) {
        $args['page'] = (string) $args['page'];
    }
    [$status, $answer] = splitAdminReadApi(['resource' => $resource] + $args, $site, false);
    if ($status !== 200) {
        throw new InvalidArgumentException($answer['error']['message'] ?? 'Content not available.');
    }
    return $answer;
}

function cmsMcpPreview(array $args): array
{
    $format = $args['body_format'] ?? 'plain';
    $report = splitReleaseTextReport($args['title'], $args['summary'], json_encode($args['body'], JSON_THROW_ON_ERROR), $format);
    $findings = array_map(static fn($finding) => ['severity' => $finding->severity->value,
        'message' => $finding->message], $report->findings);
    return ['findings' => $findings, 'saved' => false, 'published' => false,
        'scope' => 'Text- und Strukturprüfung, keine vollständige Veröffentlichungsfreigabe.'];
}

function cmsMcpCreate(array $args, array $grant): array
{
    $role = $args['role_key'] ?? 'page';
    if (!in_array($role, splitContentRoles(splitContentDatabase(), $grant['site']), true)) {
        throw new InvalidArgumentException('Unknown content type.');
    }
    $id = splitCreateDraft($args['title'], $args['slug'], $args['summary'], $args['body'], $grant['actor'],
        $role, bodyFormat: $args['body_format'] ?? 'plain');
    return ['content_id' => $id, 'version_no' => 1, 'lifecycle' => 'draft'];
}

function cmsMcpUpdate(array $args, array $grant): array
{
    $number = splitUpdateDraft($args['content_id'], $args['version_no'], $args['title'],
        $args['slug'], $args['summary'], $args['body'], $grant['actor'], bodyFormat: $args['body_format'] ?? null);
    return ['content_id' => $args['content_id'], 'version_no' => $number, 'lifecycle' => 'draft'];
}

function cmsMcpRestore(array $args, array $grant): array
{
    $number = splitRestoreVersionAsDraft($args['content_id'], $args['source_version_id'], $args['version_no'], $grant['actor']);
    return ['content_id' => $args['content_id'], 'version_no' => $number, 'lifecycle' => 'draft'];
}

function cmsMcpReview(array $args, array $grant): array
{
    require_once __DIR__ . '/split-editorial-workflow.php';
    splitWorkflowRequest($grant['site'], $args['content_id'], $args['version_id'], $grant['actor']);
    return ['content_id' => $args['content_id'], 'version_id' => $args['version_id'], 'review_requested' => true];
}

function cmsMcpPublish(array $args, array $grant): array
{
    splitPublishDraft($args['content_id'], $grant['actor'], $args['version_no']);
    return ['content_id' => $args['content_id'], 'version_no' => $args['version_no'] + 1, 'lifecycle' => 'published'];
}

/** Read-only intentionally excludes storage keys, private files and arbitrary metadata JSON. */
function cmsMcpReadMedia(array $args, string $site): array
{
    $db = splitContentDatabase();
    $columns = 'media_id, media_type, mime_type, title, alt_text, creator, license, rights_status, status, created_at';
    $sql = 'SELECT ' . $columns . ' FROM media_assets WHERE site_id = :site AND deleted = 0';
    $parameters = ['site' => $site];
    if (isset($args['media_id'])) {
        $query = $db->prepare($sql . ' AND media_id = :id LIMIT 1');
        $query->execute($parameters + ['id' => $args['media_id']]);
        $row = $query->fetch();
        if (!is_array($row)) {
            throw new InvalidArgumentException('Media not available.');
        }
        return ['data' => $row];
    }
    $page = $args['page'] ?? 1;
    $q = trim($args['q'] ?? '');
    if ($q !== '') {
        $sql .= " AND (instr(lower(coalesce(title, '')), lower(:q)) > 0"
            . " OR instr(lower(coalesce(alt_text, '')), lower(:q)) > 0"
            . " OR instr(lower(coalesce(creator, '')), lower(:q)) > 0)";
        $parameters['q'] = $q;
    }
    $query = $db->prepare($sql . ' ORDER BY title COLLATE NOCASE, media_id LIMIT 51 OFFSET :offset');
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value);
    }
    $query->bindValue(':offset', ($page - 1) * 50, PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll();
    $more = count($rows) > 50;
    return ['data' => array_slice($rows, 0, 50), 'meta' => [
        'page' => $page, 'page_size' => 50, 'has_more' => $more,
    ]];
}

function cmsMcpStatus(string $site): array
{
    $db = splitContentDatabase();
    $counts = [];
    foreach (['content_items', 'content_versions', 'content_publications', 'content_relations', 'media_assets'] as $table) {
        $query = $db->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE site_id = :site');
        $query->execute(['site' => $site]);
        $counts[$table] = (int) $query->fetchColumn();
    }
    return ['status' => 'ok', 'site_id' => $site, 'data_schema' => (int) $db->query('PRAGMA user_version')->fetchColumn(),
        'counts' => $counts, 'code_install_via_mcp' => false];
}

function cmsMcpLinkCheck(): array
{
    require_once __DIR__ . '/split-link-audit.php';
    $answer = splitAuditPublicLinks();
    if (count($answer['findings']) > 100) {
        $answer['findings'] = array_slice($answer['findings'], 0, 100);
        $answer['findings_truncated'] = true;
    }
    return $answer;
}

function cmsMcpExecuteTool(string $name, array $args, array $grant): array
{
    return match ($name) {
        'content_search' => cmsMcpReadContent('contents', $args, $grant['site']),
        'content_get' => cmsMcpReadContent('version', $args, $grant['site']),
        'content_versions' => cmsMcpReadContent('versions', $args, $grant['site']),
        'content_relations' => cmsMcpReadContent('relations', $args, $grant['site']),
        'content_evidence' => cmsMcpReadContent('evidence', $args, $grant['site']),
        'content_types' => ['types' => splitContentRoles(splitContentDatabase(), $grant['site'])],
        'content_preview' => cmsMcpPreview($args),
        'content_create_draft' => cmsMcpCreate($args, $grant),
        'content_update_draft' => cmsMcpUpdate($args, $grant),
        'content_restore_draft' => cmsMcpRestore($args, $grant),
        'content_request_review' => cmsMcpReview($args, $grant),
        'content_publish' => cmsMcpPublish($args, $grant),
        'media_search', 'media_get' => cmsMcpReadMedia($args, $grant['site']),
        'maintenance_status' => cmsMcpStatus($grant['site']),
        'maintenance_link_check' => cmsMcpLinkCheck(),
        'mail_accounts','mail_status','mail_list','mail_get'=>cmsMcpMailRead($grant,$name,$args),
        default => throw new LogicException('Tool not allowed.'),
    };
}

function cmsMcpAudit(array $grant, string $name, string $phase, string $event): void
{
    splitRecordAudit(splitCmsDatabase(), $grant['site'], $grant['actor'], 'mcp.' . $phase,
        'mcp_tool', $event, ['tool' => $name], gmdate('Y-m-d\TH:i:s\Z'));
}

function cmsMcpResult(array $result, bool $error = false): array
{
    return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]],
        'isError' => $error];
}

function cmsMcpToolAuthorized(array $tool,array $grant):bool
{
    if(!in_array($tool['scope'],$grant['scopes'],true))return false;
    return $tool['scope']!==CMS_MCP_MAIL_SCOPE||(($grant['oauth']??false)===true&&!empty($grant['mail_accounts']));
}

function cmsMcpCall(stdClass $params, array $grant): array
{
    if (!is_string($params->name ?? null) || array_diff(array_keys(get_object_vars($params)), ['name', 'arguments', '_meta']) !== []
        || (property_exists($params, 'arguments') && !$params->arguments instanceof stdClass)) {
        throw new InvalidArgumentException('Invalid tool call.');
    }
    $name = $params->name;
    foreach (cmsMcpToolCatalog() as $tool) {
        if ($tool['name'] !== $name || !cmsMcpToolAuthorized($tool,$grant)) {
            continue;
        }
        try {
            $args = cmsMcpValidateArguments($tool['inputSchema'], $params->arguments ?? new stdClass());
        } catch (InvalidArgumentException $error) {
            return cmsMcpResult(['error' => $error->getMessage()], true);
        }
        $event = bin2hex(random_bytes(16));
        cmsMcpAudit($grant, $name, 'requested', $event);
        try {
            $answer = cmsMcpExecuteTool($name, $args, $grant);
        } catch (InvalidArgumentException $error) {
            cmsMcpAudit($grant, $name, 'rejected', $event);
            return cmsMcpResult(['error' => $error->getMessage()], true);
        } catch (Throwable $error) {
            error_log('MCP tool failed: ' . get_class($error));
            cmsMcpAudit($grant, $name, 'failed', $event);
            return cmsMcpResult(['error' => 'Tool failed; verify current state before retrying.'], true);
        }
        try {
            cmsMcpAudit($grant, $name, 'completed', $event);
        } catch (Throwable $error) {
            error_log('MCP completion audit failed: ' . get_class($error));
            return cmsMcpResult(['error' => 'Tool finished but audit confirmation failed; verify current state, do not repeat.',
                'result' => $answer], true);
        }
        return cmsMcpResult($answer);
    }
    throw new InvalidArgumentException('Unknown or unauthorized tool.');
}

function cmsMcpRpcError(mixed $id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

/** Stateless JSON-RPC: no sessions, no batch, no tool execution for notifications. */
function cmsMcpHandle(string $bytes, array $grant): array
{
    try {
        $message = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return [400, cmsMcpRpcError(null, -32700, 'Parse error')];
    }
    $id = $message instanceof stdClass ? ($message->id ?? null) : null;
    if (!$message instanceof stdClass || ($message->jsonrpc ?? null) !== '2.0'
        || !is_string($message->method ?? null)
        || array_diff(array_keys(get_object_vars($message)), ['jsonrpc', 'id', 'method', 'params']) !== []
        || (property_exists($message, 'id') && !is_int($id) && !is_string($id))
        || (property_exists($message, 'params') && !$message->params instanceof stdClass)) {
        return [400, cmsMcpRpcError(null, -32600, 'Invalid request')];
    }
    $params = $message->params ?? new stdClass();
    if (!property_exists($message, 'id')) {
        // Even a malicious tools/call notification is never executed.
        return in_array($message->method, ['notifications/initialized', 'notifications/cancelled'], true)
            ? [202, null] : [400, cmsMcpRpcError(null, -32600, 'Unsupported notification')];
    }
    try {
        $result = match ($message->method) {
            'initialize' => cmsMcpInitialize($params),
            'ping' => new stdClass(),
            'tools/list' => ['tools' => array_values(array_map(static function (array $tool) use ($grant): array {
                if (($grant['oauth'] ?? false) === true) {
                    $tool['securitySchemes'] = [['type' => 'oauth2', 'scopes' => [$tool['scope']]]];
                    $tool['_meta'] = ['securitySchemes' => $tool['securitySchemes']];
                }
                unset($tool['scope']);
                return $tool;
            }, array_filter(cmsMcpToolCatalog(), static fn(array $tool) => cmsMcpToolAuthorized($tool,$grant))))],
            'tools/call' => cmsMcpCall($params, $grant),
            default => null,
        };
    } catch (InvalidArgumentException $error) {
        return [200, cmsMcpRpcError($id, -32602, $error->getMessage())];
    }
    if ($result === null) {
        return [200, cmsMcpRpcError($id, -32601, 'Method not found')];
    }
    return [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]];
}

function cmsMcpInitialize(stdClass $params): array
{
    if (!is_string($params->protocolVersion ?? null) || !($params->clientInfo ?? null) instanceof stdClass
        || !($params->capabilities ?? null) instanceof stdClass
        || !is_string($params->clientInfo->name ?? null) || !is_string($params->clientInfo->version ?? null)) {
        throw new InvalidArgumentException('Initialize parameters are invalid.');
    }
    $version = in_array($params->protocolVersion, CMS_MCP_PROTOCOLS, true)
        ? $params->protocolVersion : '2025-11-25';
    return ['protocolVersion' => $version, 'capabilities' => ['tools' => new stdClass()],
        'serverInfo' => ['name' => 'Hybrid CMS Maintenance', 'version' => '1.0.0'],
        'instructions' => 'Nutze nur freigegebene Werkzeuge. Entwürfe sind nicht veröffentlicht. Bei Fehlern vor erneutem Schreiben den Stand prüfen.'];
}

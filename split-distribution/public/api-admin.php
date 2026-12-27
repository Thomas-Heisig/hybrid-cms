<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-admin-read-api.php';

function splitAdminApiResult(int $status, array $result): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function splitAdminApiError(int $status, string $code, string $message): never
{
    splitAdminApiResult($status, ['error' => ['code' => $code, 'message' => $message]]);
}

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        splitAdminApiError(401, 'unauthenticated', 'Bitte zuerst anmelden.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        if ($_GET === []) {
            splitAdminApiResult(200, ['data' => ['csrf_token' => csrfToken()]]);
        }
        if ($user['role_key'] === 'reviewer'
            && !in_array($_GET['resource'] ?? null, ['contents', 'versions', 'version', 'comparison'], true)) {
            splitAdminApiError(403, 'forbidden', 'Diese Ressource ist für den Prüfzugang nicht freigegeben.');
        }
        [$status, $result] = splitAdminReadApi($_GET, $site['site_id'], $user['role_key'] === 'admin');
        splitAdminApiResult($status, $result);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        splitAdminApiError(405, 'method_not_allowed', 'Nur GET und POST werden unterstützt.');
    }
    if ($user['role_key'] === 'reviewer') {
        splitAdminApiError(403, 'forbidden', 'Der Prüfzugang darf keine Änderungen vornehmen.');
    }
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (!is_string($token) || !hash_equals(csrfToken(), $token)) {
        splitAdminApiError(403, 'csrf_invalid', 'Ungültige Anfrage. Bitte erneut anmelden.');
    }
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!is_string($contentType) || preg_match('~\Aapplication/json(?:\s*;.*)?\z~iD', $contentType) !== 1) {
        splitAdminApiError(415, 'unsupported_media_type', 'JSON wird benötigt.');
    }
    $body = file_get_contents('php://input', false, null, 0, 262145);
    if ($body === false) {
        throw new RuntimeException('Die API-Anfrage konnte nicht gelesen werden.');
    }
    if (strlen($body) > 262144) {
        splitAdminApiError(413, 'request_too_large', 'Die Anfrage ist zu groß.');
    }
    try {
        $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($input) || array_is_list($input) || !is_string($input['action'] ?? null)) {
            throw new InvalidArgumentException('Die Anfrage ist ungültig.');
        }
        $action = $input['action'];
        $fields = match ($action) {
            'create' => ['action', 'title', 'slug', 'summary', 'body', 'role_key', 'body_format'],
            'update' => ['action', 'content_id', 'version_no', 'title', 'slug', 'summary', 'body', 'body_format'],
            'publish' => ['action', 'content_id', 'version_no'],
            'restore' => ['action', 'content_id', 'version_no', 'source_version_id'],
            'add_relation' => ['action', 'content_id', 'target_content_id', 'relation_type', 'sort_order', 'label'],
            'add_evidence' => ['action', 'content_id', 'source_content_id', 'block_id', 'relation_type', 'locator'],
            'review_evidence' => ['action', 'evidence_id', 'status'],
            'task_status' => ['action', 'task_id', 'expected', 'status'],
            default => throw new InvalidArgumentException('Die Aktion ist ungültig.'),
        };
        if (array_diff(array_keys($input), $fields) !== []) {
            throw new InvalidArgumentException('Die Anfrage enthält unbekannte Felder.');
        }
        $required = match ($action) {
            'create' => ['title', 'slug', 'summary', 'body'],
            'update' => ['content_id', 'version_no', 'title', 'slug', 'summary', 'body'],
            'publish' => ['content_id', 'version_no'],
            'restore' => ['content_id', 'version_no', 'source_version_id'],
            'add_relation' => ['content_id', 'target_content_id', 'relation_type', 'sort_order', 'label'],
            'add_evidence' => ['content_id', 'source_content_id', 'block_id', 'relation_type', 'locator'],
            'review_evidence' => ['evidence_id', 'status'],
            'task_status' => ['task_id', 'expected', 'status'],
        };
        if (array_diff($required, array_keys($input)) !== []) {
            throw new InvalidArgumentException('Die Anfrage ist unvollständig.');
        }
        if ($action === 'create' || $action === 'update') {
            $title = splitText($input, 'title', 180);
            $slug = splitText($input, 'slug', 100);
            $summary = splitText($input, 'summary', 500);
            $text = splitText($input, 'body', 200000);
            if ($slug === '') {
                $slug = splitSlug($title);
            }
        }
        if ($action === 'create') {
            $role = array_key_exists('role_key', $input) ? splitText($input, 'role_key', 64) : 'page';
            if (!in_array($role, splitContentRoles(splitContentDatabase(), $site['site_id']), true)) {
                throw new InvalidArgumentException('Der Inhaltstyp ist unbekannt.');
            }
            $format = array_key_exists('body_format', $input) ? splitText($input, 'body_format', 10) : 'plain';
            $contentId = splitCreateDraft($title, $slug, $summary, $text, $user['user_id'], $role, bodyFormat: $format);
            splitAdminApiResult(201, ['data' => ['content_id' => $contentId, 'version_no' => 1]]);
        }
        if ($action === 'task_status') {
            if ($user['role_key'] !== 'admin') {
                splitAdminApiError(403, 'forbidden', 'Nur Admins dürfen Aufgaben ändern.');
            }
            $taskId = $input['task_id'];
            $expected = $input['expected'];
            $status = $input['status'];
            if (!is_string($taskId) || !is_string($expected) || !is_string($status)) {
                throw new InvalidArgumentException('Die Aufgabenänderung ist ungültig.');
            }
            splitEditorialTaskStatus($site['site_id'], $taskId, $expected, $status, $user['user_id']);
            splitAdminApiResult(200, ['data' => ['task_id' => $taskId, 'status' => $status]]);
        }
        if ($action === 'review_evidence') {
            if ($user['role_key'] !== 'admin') {
                splitAdminApiError(403, 'forbidden', 'Nur Admins dürfen Quellenbezüge prüfen.');
            }
            $evidenceId = $input['evidence_id'];
            $status = $input['status'];
            if (!is_string($evidenceId) || preg_match('/\A[a-f0-9]{32}\z/D', $evidenceId) !== 1
                || !is_string($status) || !in_array($status, ['verified', 'rejected'], true)) {
                throw new InvalidArgumentException('Der Quellenbezug oder Prüfstatus ist ungültig.');
            }
            $cms = splitCmsDatabase();
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.evidence_review_requested',
                'evidence_link', $evidenceId, ['review_status' => $status], gmdate('Y-m-d\TH:i:s\Z'));
            splitReviewEvidenceLink(splitContentDatabase(), $site['site_id'], $evidenceId, $status, $user['user_id']);
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.evidence_reviewed',
                'evidence_link', $evidenceId, ['review_status' => $status], gmdate('Y-m-d\TH:i:s\Z'));
            splitAdminApiResult(200, ['data' => ['evidence_id' => $evidenceId, 'review_status' => $status]]);
        }
        if ($action === 'add_relation' || $action === 'add_evidence') {
            $contentId = $input['content_id'];
            $target = $action === 'add_relation' ? $input['target_content_id'] : $input['source_content_id'];
            if (!is_string($contentId) || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
                || !is_string($target) || preg_match('/\A[a-f0-9]{32}\z/D', $target) !== 1
                || $contentId === $target) {
                throw new InvalidArgumentException('Quell- oder Zielinhalt ist ungültig.');
            }
            $type = splitText($input, 'relation_type', 64);
            if (preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1) {
                throw new InvalidArgumentException('Der Beziehungstyp ist ungültig.');
            }
            $cms = splitCmsDatabase();
            $database = splitContentDatabase();
            if ($action === 'add_relation') {
                $order = $input['sort_order'];
                if (!is_int($order) || $order < -100000 || $order > 100000) {
                    throw new InvalidArgumentException('Die Reihenfolge ist ungültig.');
                }
                $label = splitText($input, 'label', 240);
                splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.relation_add_requested',
                    'content', $contentId, ['target' => $target, 'type' => $type], gmdate('Y-m-d\TH:i:s\Z'));
                $id = splitAddContentRelation($database, $site['site_id'], $contentId, $target, $type, $order, $label);
                splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.relation_added',
                    'content_relation', $id, ['from' => $contentId, 'to' => $target, 'type' => $type], gmdate('Y-m-d\TH:i:s\Z'));
                splitAdminApiResult(201, ['data' => ['relation_id' => $id]]);
            }
            $blockId = splitText($input, 'block_id', 128);
            $locator = splitText($input, 'locator', 500);
            if ($blockId !== '' && preg_match('/\A[a-zA-Z0-9._:-]{1,128}\z/D', $blockId) !== 1) {
                throw new InvalidArgumentException('Die Blockkennung ist ungültig.');
            }
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.evidence_add_requested',
                'content', $contentId, ['source' => $target, 'type' => $type], gmdate('Y-m-d\TH:i:s\Z'));
            $id = splitAddEvidenceLink($database, $site['site_id'], $contentId, $target,
                $blockId === '' ? null : $blockId, $type, $locator);
            splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content.evidence_added',
                'evidence_link', $id, ['content_id' => $contentId, 'source_content_id' => $target],
                gmdate('Y-m-d\TH:i:s\Z'));
            splitAdminApiResult(201, ['data' => ['evidence_id' => $id]]);
        }
        $contentId = $input['content_id'] ?? null;
        $versionNo = $input['version_no'] ?? null;
        if (!is_string($contentId) || !is_int($versionNo) || $versionNo < 1 || $versionNo > 2147483646) {
            throw new InvalidArgumentException('Inhaltskennung oder Fassung ist ungültig.');
        }
        if ($action === 'update') {
            $format = array_key_exists('body_format', $input) ? splitText($input, 'body_format', 10) : null;
            $newVersion = splitUpdateDraft($contentId, $versionNo, $title, $slug, $summary, $text, $user['user_id'],
                bodyFormat: $format);
            splitAdminApiResult(200, ['data' => ['content_id' => $contentId, 'version_no' => $newVersion]]);
        }
        if ($action === 'publish') {
            splitPublishDraft($contentId, $user['user_id'], $versionNo);
            splitAdminApiResult(200, ['data' => ['content_id' => $contentId, 'published_from_version' => $versionNo]]);
        }
        $source = $input['source_version_id'] ?? null;
        if (!is_string($source)) {
            throw new InvalidArgumentException('Die Quellfassung ist ungültig.');
        }
        $newVersion = splitRestoreVersionAsDraft($contentId, $source, $versionNo, $user['user_id']);
        splitAdminApiResult(200, ['data' => ['content_id' => $contentId, 'version_no' => $newVersion]]);
    } catch (JsonException | InvalidArgumentException $exception) {
        splitAdminApiError(400, 'invalid_request', $exception->getMessage());
    }
} catch (Throwable $error) {
    error_log('Split admin API failed: ' . get_class($error) . ': ' . $error->getMessage());
    splitAdminApiError(503, 'unavailable', 'Die Redaktion ist vorübergehend nicht verfügbar.');
}

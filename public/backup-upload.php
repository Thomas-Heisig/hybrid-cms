<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/backup-resumable.php';

starterHeaders(true);
header('Content-Type: application/json; charset=UTF-8');

/** Integer-only raw request fields; no path, filename, URL or model controls the storage location. */
function backupUploadNumber(mixed $value): int
{
    if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $value) ||
        strlen($value) === 10 && strcmp($value, '2100000000') > 0) {
        throw new \HybridCms\Backup\BackupFileException('Ungültiger Wert für den ZIP-Upload.');
    }
    return (int)$value;
}

function backupUploadResponse(int $code, array $response): never
{
    http_response_code($code);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        backupUploadResponse(405, ['error'=>'Nur POST ist erlaubt.']);
    }
    session_name('STARTERCMS');
    if (!starterAuthenticated()) {
        backupUploadResponse(401, ['error'=>'Bitte erneut anmelden.']);
    }
    $csrf = $_SERVER['HTTP_X_CMS_CSRF'] ?? null;
    if (!is_string($csrf) || !hash_equals(csrfToken(), $csrf)) {
        backupUploadResponse(403, ['error'=>'Ungültige Anfrage. Bitte die Seite neu laden.']);
    }
    $owner = \HybridCms\Backup\resumableSessionOwner();
    $op = $_GET['op'] ?? null;
    if ($op === 'append') {
        $length = backupUploadNumber($_SERVER['CONTENT_LENGTH'] ?? null);
        $offset = backupUploadNumber($_SERVER['HTTP_X_BACKUP_OFFSET'] ?? null);
        $key = $_SERVER['HTTP_X_BACKUP_KEY'] ?? null;
        if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/D', $key)) {
            throw new \HybridCms\Backup\BackupFileException('Unbekannte ZIP-Dateikennung.');
        }
        $input = fopen('php://input', 'rb');
        try { $state = \HybridCms\Backup\appendResumable($owner, $key, $offset, $length, $input); }
        finally { if (is_resource($input)) { fclose($input); } }
    } else {
        $state = match ($op) {
            'start' => \HybridCms\Backup\startResumable($owner,
                is_string($_POST['key'] ?? null) ? $_POST['key'] : '', backupUploadNumber($_POST['size'] ?? null)),
            'status' => \HybridCms\Backup\resumableStatus($owner),
            'cancel' => \HybridCms\Backup\cancelResumable($owner),
            default => backupUploadResponse(400, ['error'=>'Unbekannte ZIP-Upload-Aktion.']),
        };
    }
    backupUploadResponse(200, $state);
} catch (\HybridCms\Backup\BackupFileException $error) {
    backupUploadResponse(422, ['error'=>$error->getMessage()]);
} catch (\Throwable $error) {
    error_log('CMS-06 ZIP-Upload: ' . get_class($error));
    backupUploadResponse(500, ['error'=>'ZIP-Upload konnte nicht verarbeitet werden.']);
}

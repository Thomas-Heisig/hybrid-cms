<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-backup-upload.php';

splitSecurityHeaders(true);
header('Content-Type: application/json; charset=UTF-8');
try {
    $site=splitSiteInstance(); $user=splitCurrentUser();
    if ($user===null || $user['role_key']!=='admin') {http_response_code(403);echo '{"error":"Nur Administratoren."}';exit;}
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); header('Allow: POST'); echo '{"error":"POST erforderlich."}'; exit; }
    $csrf=$_SERVER['HTTP_X_CSRF_TOKEN']??null;
    if(!is_string($csrf)||!hash_equals(csrfToken(),$csrf)){http_response_code(403);echo '{"error":"Ungültige Anfrage. Bitte neu laden."}';exit;}
    // Release the PHP session before the bounded filesystem operation.
    if(session_status()===PHP_SESSION_ACTIVE) session_write_close();
    $owner=$site['site_id'].':'.$user['user_id'];
    $action=$_SERVER['HTTP_X_BACKUP_ACTION']??''; $key=$_SERVER['HTTP_X_BACKUP_KEY']??'';
    if(!is_string($action)||!is_string($key)) throw new RuntimeException('Anfrage ungültig.');
    $dir=splitBackupUploadDir(splitRuntimeRoot());
    $number=static function(string $value):int{if(!preg_match('/\A[0-9]{1,10}\z/D',$value))throw new RuntimeException('Ungültiger Zahlenwert.');return (int)$value;};
    $result=match($action){
        'status'=>splitBackupUploadLocked($dir,static fn()=>splitBackupUploadProgress(splitBackupUploadState($dir),$owner)),
        'start'=>splitBackupUploadStart($dir,$owner,$key,$number((string)($_SERVER['HTTP_X_BACKUP_SIZE']??''))),
        'append'=>splitBackupUploadAppend($dir,$owner,$key,$number((string)($_SERVER['HTTP_X_BACKUP_OFFSET']??'')),
            $number((string)($_SERVER['CONTENT_LENGTH']??'')),(string)($_SERVER['HTTP_X_BACKUP_SHA256']??''),fopen('php://input','rb')),
        'cancel'=>splitBackupUploadCancel($dir,$owner,$key),
        'seal'=>splitBackupUploadSeal($dir,$owner,$key,splitSiteConfig()),
        default=>throw new RuntimeException('Unbekannte Aktion.'),
    };
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch(Throwable $error) {
    http_response_code(400);
    // Runtime exceptions are controlled domain messages; internal PDO/PHP diagnostics stay off the response.
    $message=get_class($error)===RuntimeException::class?$error->getMessage():'Sicherung konnte nicht verarbeitet werden.';
    echo json_encode(['error'=>$message],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
}

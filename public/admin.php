<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/accessibility.php';
require_once __DIR__ . '/../app/relations.php';
require_once __DIR__ . '/../app/diff.php';
require_once __DIR__ . '/../app/versions.php';
require_once __DIR__ . '/../app/restore.php';
require_once __DIR__ . '/../app/backup.php';
require_once __DIR__ . '/../app/backup-recovery.php';
require_once __DIR__ . '/../app/backup-media-recovery.php';
require_once __DIR__ . '/../app/admin-git-sync.php';
require_once __DIR__ . '/../app/backup-resumable.php';
require_once __DIR__ . '/../app/admin-layout.php';
require_once __DIR__ . '/../app/admin-workspace.php';
require_once __DIR__ . '/../app/admin-classic.php';
require_once __DIR__ . '/../app/admin-seo.php';
require_once __DIR__ . '/../app/admin-content-update.php';
require_once __DIR__ . '/../app/admin-structured.php';
require_once __DIR__ . '/../app/admin-calculator.php';
require_once __DIR__ . '/../app/admin-media.php';
require_once __DIR__ . '/../app/update.php';
starterHeaders(true);

function starter_action(string $action): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

try {
    $store = starterStorage();
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
    if (function_exists('canonicalTestGuard') && canonicalTestGuard()) {
        canonicalHttpAdmin($store,$authenticated);
    }
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/admin.php', PHP_URL_PATH);
    if (is_string($requestPath) && preg_match('~/api/content/(\d+)(?:/versions(?:/(\d+))?(?:/(diff|restore))?)?/?$~D', $requestPath, $apiMatch)) {
        if (!$authenticated) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            echo json_encode(['error'=>'authentication_required'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }
        $contentId = (int)$apiMatch[1];
        $versionId = isset($apiMatch[2]) && $apiMatch[2] !== '' ? (int)$apiMatch[2] : null;
        $action = $apiMatch[3] ?? null;
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET' && $versionId === null && $action === null) {
            echo json_encode(['versions'=>$store->listVersions($contentId)], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($method === 'GET' && $versionId !== null && $action === null) {
            $version = $store->getVersion($contentId,$versionId);
            if ($version === null) { http_response_code(404); echo json_encode(['error'=>'not_found']); exit; }
            echo json_encode(['version'=>$version], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($method === 'GET' && $versionId !== null && $action === 'diff') {
            $againstId = filter_var($_GET['against'] ?? null, FILTER_VALIDATE_INT);
            if ($againstId === false) { http_response_code(400); echo json_encode(['error'=>'against_required']); exit; }
            $a = $store->getVersion($contentId,$versionId);
            $b = $store->getVersion($contentId,$againstId);
            if ($a === null || $b === null) { http_response_code(404); echo json_encode(['error'=>'not_found']); exit; }
            $aSnapshot = is_array($a['snapshot'] ?? null) ? $a['snapshot'] : [];
            $bSnapshot = is_array($b['snapshot'] ?? null) ? $b['snapshot'] : [];
            $aSnapshot['id'] = $versionId;
            $bSnapshot['id'] = $againstId;
            echo json_encode(['diff'=>\HybridCms\Diff\diffVersions($aSnapshot,$bSnapshot)], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($method === 'POST' && $versionId !== null && $action === 'restore') {
            checkCsrf();
            $expected = filter_var($_POST['expected_version'] ?? null,FILTER_VALIDATE_INT);
            if ($expected === false || $expected < 1) {
                http_response_code(422);
                echo json_encode(['error'=>'invalid_editor_version']);
                exit;
            }
            try {
                $result = $store->restoreAsDraft($contentId,$versionId,'admin',$expected);
                if ($result['conflict'] ?? false) { http_response_code(409); }
                echo json_encode(['restore'=>$result], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            } catch (InvalidArgumentException) {
                http_response_code(404);
                echo json_encode(['error'=>'not_found']);
            }
            exit;
        }
        http_response_code(404);
        echo json_encode(['error'=>'not_found'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        exit;
    }
    $error = '';
    $releaseHtml = '';
    $releaseReport = null;
    $submitted = null;
    $releaseFromEditor = false;
    $manualChecks = ['keyboard' => false, 'focus' => false, 'mobile' => false];
    $structuredResult = [];
    $calculatorResult = [];
    $mediaResult = [];
    $updateResult = null;
    $versionHistory = [];
    $restoreResult = null;
    $redirectNotice = '';
    $demoDataNotice = '';
    $pluginNotice = '';
    $backupValidation = null;
    $backupImportResult = null;
    $zipBackupValidation = null;
    $zipBackupImportResult = null;
    if (is_array($_SESSION['cms06_zip_backup'] ?? null) &&
        is_array($_SESSION['cms06_zip_backup']['counts'] ?? null)) {
        $zipBackupValidation = ['valid'=>true,'counts'=>$_SESSION['cms06_zip_backup']['counts']];
    }
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $adminSection = adminWorkspaceSection($_GET, $isPost ? ($_POST['action'] ?? null) : null);
    if ($isPost) {
        checkCsrf();
        $action = $_POST['action'] ?? '';
        if ($action === 'login' && !$authenticated) {
            [$result,$version] = $store->attemptLogin(is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
            if ($result === 'limited') {
                http_response_code(429);
                $error = 'Zu viele Anmeldeversuche. Bitte später erneut versuchen.';
            } elseif ($result === 'unconfigured') {
                $error = 'Die Redaktion muss zunächst eingerichtet werden.';
            } elseif ($result === 'accepted') {
                session_regenerate_id(true);
                $_SESSION = ['admin'=>true,'last_activity'=>time(),'password_version'=>$version,'installation'=>starterInstallationId()];
                redirect('admin.php');
            } else {
                $error = 'Anmeldung fehlgeschlagen.';
            }
        } elseif ($action === 'logout' && $authenticated) {
            endSession();
            redirect('admin.php');
        } elseif ($action === 'load-demo-data' && $authenticated) {
            if (!starterDemoDataEnabled()) {
                http_response_code(403);
                $error = 'Demo-Daten sind für diese Installation nicht freigegeben.';
            } elseif (($_POST['enable_demo_data'] ?? null) !== '1') {
                http_response_code(422);
                $error = 'Bitte das Häkchen setzen, um die fiktiven Demo-Daten ausdrücklich anzulegen.';
            } else {
                try {
                    starterLoadDemoData($store);
                    $demoDataNotice = 'Drei fiktive Demo-Inhalte wurden angelegt und veröffentlicht.';
                } catch (InvalidArgumentException $problem) {
                    http_response_code(409);
                    $error = 'Demo-Daten wurden nicht angelegt: ' . $problem->getMessage();
                }
            }
        } elseif ($action === 'check-update' && $authenticated) {
            $updateResult = \HybridCms\Update\checkForUpdate();
            if ($updateResult['status'] !== 'success') {
                http_response_code(422);
                $error = $updateResult['error'];
            }
        } elseif ($authenticated && in_array($action, ['plan-core-patch','plan-program-package','apply-core-patch','rollback-core-patch'], true)) {
            $updateResult = match ($action) {
                'plan-core-patch' => \HybridCms\Update\planUpdate(),
                'plan-program-package' => (new \HybridCms\Update\UpdateChecker(dirname(__DIR__)))->planPackage(),
                'apply-core-patch' => \HybridCms\Update\applyPlannedUpdate($_POST['plan_fingerprint'] ?? null),
                default => \HybridCms\Update\rollbackUpdate(is_string($_POST['backup_id'] ?? null) ? $_POST['backup_id'] : ''),
            };
            if ($updateResult['status'] !== 'success') {
                http_response_code(422);
                $error = $updateResult['error'];
            }
        } elseif (in_array($action, ['git-sync-baseline','git-sync-export','git-sync-plan','git-sync-retire'], true)) {
            if (!$authenticated) {
                http_response_code(403);
                exit('Der Git-Abgleich ist dem Haupt-Admin-Konto vorbehalten.');
            }
            try {
                \HybridCms\GitSync\queueJob(substr($action,9), $_POST);
                redirect('admin.php?bereich=sicherung#git-sync');
            } catch (Throwable $problem) {
                http_response_code(422);
                $error = 'Git-Abgleichsauftrag nicht gespeichert. Angaben, Bestätigung und vorhandene Aufträge prüfen.';
            }
        } elseif ($action === 'inspect-media-recovery') {
            if (!($authenticated)) {
                http_response_code(403);
                exit('Die Medienprüfung ist dem Haupt-Admin-Konto vorbehalten.');
            }
            try {
                $json = \\HybridCms\\Backup\\mediaInspectionJson($store, $_POST);
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="cms-medien-pruefung-' . (int)$_POST['media_recovery_offset'] . '-' . gmdate('Ymd-His') . '.json"');
                header('Cache-Control: no-store');
                echo $json;
                exit;
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = 'Prüfabschnitt ungültig oder Medienbestand inzwischen geändert. Bitte Sicherungsseite neu laden.';
            } catch (Throwable $problem) {
                http_response_code(503);
                error_log('CMS-06 Medienprüfung: ' . get_class($problem));
                $error = 'Medienprüfung konnte nicht abgeschlossen werden. Es wurden keine Inhalte geändert.';
            }
        } elseif ($action === 'export-media-recovery') {
            if (!($authenticated)) {
                http_response_code(403);
                exit('Die Medienrettung ist dem Haupt-Admin-Konto vorbehalten.');
            }
            $archive = null;
            try {
                $archive = \HybridCms\Backup\createMediaRecovery($store, $_POST);
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = 'Rettungsabschnitt ungültig oder Medienbestand inzwischen geändert. Bitte Sicherungsseite neu laden.';
            } catch (Throwable $problem) {
                http_response_code(503);
                error_log('CMS-06 Medienrettung: ' . get_class($problem));
                $error = 'Medienrettungs-ZIP konnte nicht erstellt werden. ZIP-Unterstützung und freien privaten Speicher prüfen. Es wurden keine Inhalte geändert.';
            }
            if ($archive !== null) {
                try {
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename="cms-medien-rettung-' . (int)$_POST['media_recovery_offset'] . '-' . gmdate('Ymd-His') . '.zip"');
                    header('Content-Length: ' . (string)filesize($archive));
                    header('Cache-Control: no-store');
                    if (readfile($archive) === false) { error_log('CMS-06 Medienrettungsdownload unvollständig.'); }
                } finally {
                    if (is_file($archive) && !@unlink($archive)) { error_log('CMS-06 Medienrettungsdownload konnte nicht bereinigt werden.'); }
                }
                exit;
            }
        } elseif ($action === 'export-editorial-recovery') {
            if (!($authenticated)) {
                http_response_code(403);
                exit('Das Redaktionsdaten-Rettungsinventar ist dem Haupt-Admin-Konto vorbehalten.');
            }
            try {
                $json = \HybridCms\Backup\editorialRecoveryJson($store);
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="cms-redaktionsdaten-rettung-' . gmdate('Ymd-His') . '.json"');
                header('Cache-Control: no-store');
                echo $json;
                exit;
            } catch (Throwable $problem) {
                http_response_code(503);
                $error = \HybridCms\Backup\exportFailureMessage($problem, true);
            }
        } elseif ($action === 'export-backup' && $authenticated) {
            $options = [
                'contents' => ($_POST['backup_contents'] ?? null) === '1',
                'drafts' => ($_POST['backup_drafts'] ?? null) === '1',
                'versions' => ($_POST['backup_versions'] ?? null) === '1',
                'relations' => ($_POST['backup_relations'] ?? null) === '1',
                'redirects' => ($_POST['backup_redirects'] ?? null) === '1',
                'settings' => true,
            ];
            try {
                $backup = \HybridCms\Backup\exportBackup($store, $options);
                $json = json_encode($backup, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                $_SESSION['cms06_last_export'] = gmdate('c');
                header('Content-Type: application/json; charset=UTF-8');
                header('Content-Disposition: attachment; filename="hybrid-cms-backup-' . gmdate('Ymd-His') . '.json"');
                header('Cache-Control: no-store');
                echo $json;
                exit;
            } catch (Throwable $problem) {
                http_response_code(503);
                $error = \HybridCms\Backup\exportFailureMessage($problem);
            }
        } elseif ($action === 'export-zip-backup' && $authenticated) {
            $archive = null;
            try {
                $archive = \HybridCms\Backup\createZipBackup($store);
            } catch (Throwable $problem) {
                http_response_code(503);
                $error = \HybridCms\Backup\exportFailureMessage($problem);
            }
            // Only begin the download if all validation and staging succeeded.
            if ($archive !== null) {
                try {
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename="hybrid-cms-vollbackup-' . gmdate('Ymd-His') . '.zip"');
                    header('Content-Length: ' . (string)filesize($archive));
                    header('Cache-Control: no-store');
                    if (readfile($archive) === false) {
                        error_log('CMS-06-ZIP-Download konnte nicht vollständig ausgegeben werden.');
                    }
                } finally {
                    if (is_file($archive) && !unlink($archive)) {
                        error_log('CMS-06-ZIP-Downloaddatei konnte nicht entfernt werden.');
                    }
                }
                exit;
            }
        } elseif ($action === 'download-restore-rollback' && $authenticated) {
            $rollback = \HybridCms\Backup\rollbackZipPath();
            $stream = is_file($rollback) ? fopen($rollback, 'rb') : false;
            if ($stream === false) {
                http_response_code(404);
                $error = 'Es gibt noch keine Vorher-Sicherung einer ZIP-Wiederherstellung.';
            } else {
                $facts = fstat($stream);
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="hybrid-cms-vor-ersetzung.zip"');
                if (is_array($facts)) { header('Content-Length: ' . (string)$facts['size']); }
                fpassthru($stream);
                fclose($stream);
                exit;
            }
        } elseif (in_array($action, ['validate-zip-backup','validate-received-archive'], true) && $authenticated) {
            $previous = $_SESSION['cms06_zip_backup'] ?? null;
            unset($_SESSION['cms06_zip_backup']);
            if (is_array($previous)) {
                try { \HybridCms\Backup\removeStoredZipBackup($previous); }
                catch (Throwable $cleanupError) {
                    error_log('Alte CMS-06-ZIP-Prüfdatei konnte nicht entfernt werden: ' .
                        get_class($cleanupError) . ': ' . $cleanupError->getMessage());
                }
            }
            $storedZip = null;
            try {
                if ($action === 'validate-received-archive') {
                    // A client disconnect must not leave the upload promoted but unrecorded.
                    ignore_user_abort(true);
                    $storedZip = \HybridCms\Backup\sealResumable(\HybridCms\Backup\resumableSessionOwner());
                } else {
                    $upload = $_FILES['backup_zip_file'] ?? null;
                    if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
                        !is_string($upload['tmp_name'] ?? null)) {
                        throw new InvalidArgumentException('Bitte eine ZIP-Datei auswählen und die PHP-Uploadgrenze beachten.');
                    }
                    $storedZip = \HybridCms\Backup\saveUploadedZip($upload['tmp_name']);
                }
                $inspection = \HybridCms\Backup\validateStoredZipBackup($storedZip);
                $storedZip['counts'] = $inspection['counts'];
                $_SESSION['cms06_zip_backup'] = $storedZip;
                $zipBackupValidation = ['valid'=>true,'counts'=>$inspection['counts']];
            } catch (Throwable $problem) {
                http_response_code(422);
                $error = 'ZIP-Prüfung abgebrochen: ' . $problem->getMessage();
                $zipBackupValidation = ['valid'=>false];
                if (is_array($storedZip)) {
                    try { \HybridCms\Backup\removeStoredZipBackup($storedZip); }
                    catch (Throwable $cleanupError) {
                        error_log('Ungültiger CMS-06-ZIP-Upload konnte nicht entfernt werden: ' .
                            get_class($cleanupError) . ': ' . $cleanupError->getMessage());
                    }
                }
            }
        } elseif ($action === 'validate-backup' && $authenticated) {
            unset($_SESSION['cms06_backup']);
            $raw = '';
            $posted = $_POST['backup_json'] ?? null;
            if (is_string($posted) && trim($posted) !== '') {
                $raw = trim($posted);
            } elseif (isset($_FILES['backup_file']) && is_array($_FILES['backup_file']) &&
                ($_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp = $_FILES['backup_file']['tmp_name'] ?? '';
                if (is_string($tmp) && is_uploaded_file($tmp)) {
                    $loaded = file_get_contents($tmp, false, null, 0, 33554433);
                    if (is_string($loaded) && strlen($loaded) <= 33554432) { $raw = $loaded; }
                }
            }
            try {
                if ($raw === '' || strlen($raw) > 33554432) {
                    throw new InvalidArgumentException('Keine Backup-Datei ausgewählt oder Datei ist zu groß.');
                }
                $backup = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($backup)) { throw new InvalidArgumentException('Backup ist keine JSON-Struktur.'); }
                $backupValidation = \HybridCms\Backup\validateBackup($backup);
                if ($backupValidation['valid']) {
                    $_SESSION['cms06_backup'] = $backup;
                } else {
                    http_response_code(422);
                }
            } catch (JsonException|InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
                $backupValidation = ['valid'=>false,'problems'=>[['severity'=>'error','message'=>$problem->getMessage(),'fixHint'=>'Eine gültige CMS-06-Backup-Datei verwenden.']],'counts'=>[]];
            }
        } elseif ($action === 'restore-backup' && $authenticated) {
            $backup = $_SESSION['cms06_backup'] ?? null;
            if (!is_array($backup)) {
                http_response_code(422);
                $error = 'Zuerst das Backup prüfen.';
            } else {
                $validation = \HybridCms\Backup\validateBackup($backup);
                if (!$validation['valid']) {
                    http_response_code(422);
                    $error = 'Wiederherstellung abgebrochen: ' . implode(' ', array_column($validation['problems'], 'message'));
                } elseif (($_POST['confirm_empty'] ?? null) !== '1') {
                    http_response_code(422);
                    $error = 'Wiederherstellung benötigt eine ausdrückliche Bestätigung des leeren Zielspeichers.';
                } else {
                    try {
                        $backupImportResult = \HybridCms\Backup\importBackup($store, $backup, ['target_must_be_empty'=>true]);
                        unset($_SESSION['cms06_backup']);
                    } catch (PDOException $problem) {
                        http_response_code(422);
                        $error = 'Wiederherstellung im Zielspeicher fehlgeschlagen. Es wurde nichts übernommen.';
                    } catch (Throwable $problem) {
                        http_response_code(422);
                        $error = 'Wiederherstellung abgebrochen: ' . $problem->getMessage();
                    }
                }
            }
        } elseif ($action === 'restore-zip-backup' && $authenticated) {
            $storedZip = $_SESSION['cms06_zip_backup'] ?? null;
            $mode = $_POST['restore_mode'] ?? null;
            $replaceExisting = $mode === 'replace';
            $confirmed = $replaceExisting
                ? ($_POST['confirm_replace'] ?? null) === 'ERSETZEN'
                : $mode === 'empty' && ($_POST['confirm_empty_zip'] ?? null) === '1';
            if (!is_array($storedZip) || !($zipBackupValidation['valid'] ?? false)) {
                http_response_code(422);
                $error = 'Zuerst ein vollständiges ZIP-Backup hochladen und prüfen.';
            } elseif (!is_string($_POST['restore_zip_digest'] ?? null) ||
                !is_string($storedZip['sha256'] ?? null) || !hash_equals($storedZip['sha256'], $_POST['restore_zip_digest'])) {
                http_response_code(409);
                $error = 'Die geprüfte ZIP-Sicherung hat sich geändert. Bitte die aktuelle Prüfansicht verwenden.';
            } elseif (!$confirmed) {
                http_response_code(422);
                $error = $replaceExisting
                    ? 'Zum Ersetzen muss die Bestätigung ERSETZEN eingegeben werden.'
                    : 'Die Wiederherstellung benötigt eine ausdrückliche Bestätigung des leeren Zielspeichers.';
            } else {
                try {
                    $zipBackupImportResult = $replaceExisting
                        ? \HybridCms\Backup\importZipWithRollback($store, $storedZip)
                        : \HybridCms\Backup\importStoredZipBackup($store, $storedZip);
                    try { \HybridCms\Backup\removeStoredZipBackup($storedZip); }
                    catch (Throwable $cleanupError) {
                        error_log('CMS-06-Backupdatei konnte nach Wiederherstellung nicht entfernt werden: ' .
                            get_class($cleanupError) . ': ' . $cleanupError->getMessage());
                        $zipBackupImportResult['cleanup_warnings'][] = 'Die hochgeladene ZIP-Datei konnte nach der Wiederherstellung nicht entfernt werden.';
                    }
                    unset($_SESSION['cms06_zip_backup']);
                    $zipBackupValidation = null;
                } catch (PDOException $problem) {
                    http_response_code(422);
                    $error = 'Wiederherstellung im Zielspeicher fehlgeschlagen. Es wurde nichts übernommen.';
                } catch (Throwable $problem) {
                    http_response_code(422);
                    $error = 'ZIP-Wiederherstellung abgebrochen: ' . $problem->getMessage();
                }
            }
        } elseif (in_array($action, ['install-plugin','enable-plugin','disable-plugin','remove-plugin'], true) && $authenticated) {
            $pluginId = $_POST['plugin_id'] ?? '';
            $pluginId = is_string($pluginId) ? $pluginId : '';
            $pluginResult = match ($action) {
                'install-plugin' => \HybridCms\Plugins\install($pluginId, ($_POST['plugin_enable'] ?? null) === '1'),
                'enable-plugin' => \HybridCms\Plugins\setEnabled($pluginId, true),
                'disable-plugin' => \HybridCms\Plugins\setEnabled($pluginId, false),
                default => \HybridCms\Plugins\remove($pluginId),
            };
            if ($pluginResult['ok']) {
                $pluginNotice = $pluginResult['message'];
            } else {
                http_response_code(422);
                $error = $pluginResult['message'];
            }
        } elseif ($action === 'save-redirect' && $authenticated) {
            try {
                $redirectId = filter_var($_POST['redirect_id'] ?? 0, FILTER_VALIDATE_INT);
                $redirectId = $redirectId === false ? 0 : $redirectId;
                $store->saveRedirect($redirectId, [
                    'old_path' => starterText($_POST, 'redirect_old_path', 255),
                    'new_path' => starterText($_POST, 'redirect_new_path', 255),
                    'source' => starterText($_POST, 'redirect_source', 16),
                ]);
                redirect('admin.php?bereich=weiterleitungen#cms05');
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } elseif ($action === 'delete-redirect' && $authenticated) {
            $redirectId = filter_var($_POST['redirect_id'] ?? null, FILTER_VALIDATE_INT);
            if ($redirectId === false || $redirectId < 1) {
                http_response_code(422);
                $error = 'Redirect ist ungültig.';
            } else {
                $store->deleteRedirect($redirectId);
                redirect('admin.php?bereich=weiterleitungen#cms05');
            }
        } elseif ($action === 'import-redirects' && $authenticated) {
            $csvValue = $_POST['redirect_csv'] ?? '';
            $csv = is_string($csvValue) ? trim($csvValue) : '';
            if ($csv === '' && isset($_FILES['redirect_csv_file']) && is_array($_FILES['redirect_csv_file']) &&
                ($_FILES['redirect_csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $tmp = $_FILES['redirect_csv_file']['tmp_name'] ?? '';
                if (is_string($tmp) && is_uploaded_file($tmp)) {
                    $loaded = file_get_contents($tmp, false, null, 0, 65537);
                    if (is_string($loaded) && strlen($loaded) <= 65536) { $csv = $loaded; }
                }
            }
            try {
                if ($csv === '' || strlen($csv) > 65536) {
                    throw new InvalidArgumentException('Die CSV-Datei ist leer oder zu groß.');
                }
                $import = $store->importRedirectCsv($csv);
                $redirectNotice = 'Import: ' . $import['created'] . ' angelegt';
                if ($import['duplicates'] !== []) {
                    $redirectNotice .= '; Duplikate: ' . implode(', ', $import['duplicates']);
                }
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } elseif ($action === 'restore-version' && $authenticated) {
            $contentId = filter_var($_POST['content_id'] ?? null,FILTER_VALIDATE_INT);
            $versionId = filter_var($_POST['version_id'] ?? null,FILTER_VALIDATE_INT);
            $expected = filter_var($_POST['expected_version'] ?? null,FILTER_VALIDATE_INT);
            if ($contentId === false || $contentId < 1 || $versionId === false || $versionId < 1 || $expected === false || $expected < 1) {
                http_response_code(422);
                $error = 'Die wiederherzustellende Fassung oder der Editorstand ist ungültig.';
            } else {
                try {
                    $restoreResult = $store->restoreAsDraft($contentId,$versionId,'admin',$expected);
                    if ($restoreResult['conflict'] ?? false) { http_response_code(409); }
                    elseif ($restoreResult['draft_created'] ?? false) {
                        redirect('admin.php?bearbeiten=' . $contentId);
                    }
                } catch (InvalidArgumentException $problem) {
                    http_response_code(422);
                    $error = $problem->getMessage();
                }
            }
        } elseif ($authenticated && \HybridCms\AdminContentUpdate\isAction($action)) {
            try {
                \HybridCms\AdminContentUpdate\handle($store, $action, $_POST, $_FILES);
            } catch (\HybridCms\ContentUpdate\ContentUpdateException $problem) {
                $_SESSION['content_update_problem'] = $problem->getMessage();
            } catch (Throwable $problem) {
                error_log('CMS content update action failed: ' . get_class($problem));
                $_SESSION['content_update_problem'] =
                    'Prüfung nicht möglich: Private Konfiguration, Speicher und Schreibrechte der Zwischenablage prüfen.';
            }
            redirect(\HybridCms\AdminContentUpdate\target());
        } elseif ($action === 'duplicate' && $authenticated) {
            try {
                $id = adminDuplicateClassicContent($store, $_POST['content_id'] ?? null, $_POST['expected_version'] ?? null);
                redirect('admin.php?bearbeiten=' . $id);
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } elseif ($action === 'release-check' && $authenticated) {
            try {
                $releaseHtml = starterText($_POST, 'release_html', 65536);
                $postedChecks = $_POST['manual_checks'] ?? [];
                if (!is_array($postedChecks)) {
                    throw new InvalidArgumentException('Die Auswahl der manuellen Tests ist ungültig.');
                }
                foreach (array_keys($manualChecks) as $key) {
                    $manualChecks[$key] = ($postedChecks[$key] ?? null) === 'done';
                }
                $releaseReport = \HybridCms\Accessibility\analyzeHtml($releaseHtml);
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } elseif ($action === 'save' && $authenticated) {
            try {
                $title = starterText($_POST,'title',180);
                $slug = starterText($_POST,'slug',100);
                $excerpt = starterText($_POST,'excerpt',1000);
                $body = starterText($_POST,'body',65536);
                $type = starterText($_POST,'type',10);
                $withdraw = ($_POST['withdraw'] ?? null) === '1';
                $status = $withdraw || !array_key_exists('status', $_POST) ? 'draft' : starterText($_POST,'status',10);
                $id = filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT);
                $version = filter_var($_POST['version'] ?? null,FILTER_VALIDATE_INT);
                $stored = $id !== false && $id > 0 ? $store->editorPage($id) : null;
                if (array_key_exists('body_format', $_POST)) {
                    $body_format = starterText($_POST,'body_format',10);
                } else {
                    $body_format = $stored['body_format'] ?? 'plain';
                }
                $submitted = compact('id','version','title','slug','excerpt','body','type','status','body_format','withdraw');
                $submitted['classic_topics'] = $stored['classic_topics'] ?? null;
                if ($title === '' || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug) ||
                    !in_array($body_format,['plain','structured'],true) || !in_array($type,['page','post','project'],true) || !in_array($status,['draft','published'],true) ||
                    $id === false || $id < 0 || $version === false || $version < 1) {
                    throw new InvalidArgumentException('Bitte Titel, Adresse und Inhaltsdaten prüfen.');
                }
                $submitted['classic_topics'] = \HybridCms\ClassicTopics\submittedAssignment(
                    $_POST, \HybridCms\ClassicTopics\editorOptions($store), $stored ?? [],
                );
                $submitted['classic_parent_pages'] = \HybridCms\ClassicPages\submittedSelection(
                    $_POST, \HybridCms\ClassicPages\editorOptions($store, $id), $stored ?? [], $type,
                );
                $submitted += \HybridCms\ClassicMetadata\submitted($_POST, $stored ?? []);
                $checkOnly = ($_POST['editor_check'] ?? null) === '1';
                if ($status === 'published' || $checkOnly) {
                    $releaseFromEditor = true;
                    $releaseHtml = \HybridCms\Accessibility\contentReleaseHtml($submitted);
                    $releaseReport = \HybridCms\Accessibility\analyzeContent($submitted);
                    if (!$checkOnly && array_filter($releaseReport->findings,
                        static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error
                    )) {
                        throw new InvalidArgumentException('Nicht veröffentlicht: Bitte die Fehler im Freigabecheck korrigieren oder als Entwurf speichern.');
                    }
                }
                if (!$checkOnly) {
                    $id = $store->save($id,$version,$submitted);
                    redirect('admin.php?bearbeiten=' . $id);
                }
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } elseif ($authenticated && in_array($action, ['save-calculator', 'preview-calculator', 'delete-calculator'], true)) {
            $calculatorResult = \HybridCms\AdminCalculator\handleAction($store, $action, $_POST);
            $error = $calculatorResult['error'];
        } elseif ($authenticated && \HybridCms\AdminStructured\isAction($action)) {
            $structuredResult = \HybridCms\AdminStructured\handleAction($store, $action, $_POST);
            $error = $structuredResult['error'];
        } elseif ($authenticated && \HybridCms\AdminMedia\isAction($action)) {
            $mediaResult = \HybridCms\AdminMedia\handleAction($store, $action, $_POST, $_FILES);
            $error = $mediaResult['error'];
        } else {
            http_response_code(403);
            $error = 'Aktion nicht erlaubt.';
        }
    }
    if (!$authenticated) {
        $siteName = $store->name();
        ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h('Anmelden · ' . $siteName) ?></title>
<link rel="stylesheet" href="<?= h(adminAssetUrl('assets/admin.css')) ?>">
</head>
<body class="admin-body">
<main class="admin-login">
<section class="admin-login-card" aria-labelledby="admin-login-title">
<div class="admin-login-brand">
<?= adminBrandMark() ?>
<span><strong><?= h($siteName) ?></strong><small>Redaktion</small></span>
</div>
<h1 id="admin-login-title">Willkommen zurück</h1>
<p>Melde dich an, um Inhalte zu bearbeiten und zu veröffentlichen.</p>
<?php if ($error !== ''): ?>
<?php adminAlert($error); ?>
<?php endif; ?>
<form method="post">
<?php starter_action('login'); ?>
<label for="admin-password">Passwort</label>
<input id="admin-password" type="password" name="password" autocomplete="current-password" maxlength="72" required autofocus>
<button type="submit">Anmelden</button>
</form>
<p class="admin-login-hint">Geschützter Bereich. Die Anmeldung ist nur über HTTPS oder lokal auf dem Loopback zulässig.</p>
</section>
</main>
</body>
</html>
<?php
        exit;
    }
    $sectionTitles = [
        'uebersicht' => ['Übersicht', 'Die wichtigsten Bereiche und der aktuelle Stand deiner Website.'],
        'inhalte' => ['Seiten & Beiträge', 'Klassische Seiten, Beiträge und Projekte mit Vorschau, Freigabe und Fassungsverlauf.'],
        'struktur' => ['Strukturierte Inhalte', 'Themen, Referenzen, Quellen und weitere verknüpfte Datensätze.'],
        'medien' => ['Medienbibliothek', 'Bilder, Dokumente, Audio und Video verwalten.'],
        'rechner' => ['Rechner und Tabellen', 'Optionale generische Definitionen und Beispieldaten.'],
        'weiterleitungen' => ['Weiterleitungen', 'Alte Adressen pflegen und WordPress-Weiterleitungen importieren.'],
        'sicherung' => ['Sicherung', 'Backups exportieren, prüfen und in einer leeren Instanz wiederherstellen.'],
        'erweiterungen' => ['Erweiterungen', 'Geprüfte Erweiterungen aus dem Katalog installieren, aktivieren und entfernen.'],
        'updates' => ['Updates', 'Die festgelegte Update-Quelle prüfen.'],
        'inhaltsupdate' => ['Inhaltsupdates', 'Geprüfte Inhaltspakete prüfen und ausschließlich als Entwürfe übernehmen.'],
    ];
    [$sectionTitle, $sectionSubtitle] = $sectionTitles[$adminSection] ?? $sectionTitles['uebersicht'];
    adminShellStart($sectionTitle, $adminSection, $store->name(), $sectionSubtitle);
    if ($error !== '') {
        echo '<div class="admin-alert admin-alert--error" role="alert"><span>' . h($error);
        if ($releaseFromEditor && $releaseReport !== null) {
            echo ' <a href="#freigabecheck" data-admin-focus>Zu den Befunden</a>';
        }
        echo '</span></div>';
    }
    if ($demoDataNotice !== '') {
        adminAlert($demoDataNotice, 'success');
    }
    if ($redirectNotice !== '') {
        adminAlert($redirectNotice, 'success');
    }
    if ($pluginNotice !== '') {
        adminAlert($pluginNotice, 'success');
    }
    if ($adminSection === 'uebersicht') {
        adminWorkspaceOverview($_GET);
    }
    if ($adminSection === 'updates') {
        $checker = new \HybridCms\Update\UpdateChecker(dirname(__DIR__));
        $updateConfig = null;
        $updateCommit = null;
        $updateLog = null;
        $patchStatus = null;
        $programStatus = null;
        $updateStatusErrors = [];
        try {
            $updateConfig = $checker->configuration();
        } catch (RuntimeException $problem) {
            $updateStatusErrors[] = $problem->getMessage();
        }
        try {
            $updateCommit = $checker->localCommit();
        } catch (RuntimeException $problem) {
            $updateStatusErrors[] = $problem->getMessage();
        }
        try {
            $updateLog = $checker->recentLog();
        } catch (RuntimeException $problem) {
            $updateStatusErrors[] = $problem->getMessage();
        }
        try {
            $patchStatus = $checker->patchStatus();
            if (($patchStatus['state'] ?? null) === 'package-active') {
                $programStatus = $checker->packageStatus();
            }
        } catch (RuntimeException $problem) {
            $updateStatusErrors[] = $problem->getMessage();
        }
        adminPageHeader('Updates', 'Programm, Inhalte und Sicherungen getrennt verwalten.');
        ?>
<section class="admin-card">
<header class="admin-card-header"><h2>Update-Status</h2></header>
<div class="admin-card-body">
<p>Lokale Konfiguration, Daten und Zugangsdaten bleiben bei Programmkorrekturen unverändert.</p>
<p><a class="admin-button" href="admin.php?bereich=inhaltsupdate#inhaltsupdates">Inhaltspakete prüfen</a> <a class="admin-button" href="admin.php?bereich=sicherung">Sicherung und Wiederherstellung</a> <a class="admin-button" href="verify-sites.php">Website nach Update prüfen</a></p>
<p>Mehrdatei-Installation im Browser: <strong>nicht eingerichtet</strong>. Die Redaktion bereitet einen exakten Plan vor; der Wartungsoperator führt ihn mit gestoppter Website aus.</p>
<?php foreach ($updateStatusErrors as $problem): ?><?php adminAlert($problem); ?><?php endforeach; ?>
<?php if ($updateConfig !== null): ?>
<dl class="admin-status-list">
<div><dt>Quelle</dt><dd><?= h($updateConfig['repository_url']) ?></dd></div>
<div><dt>Referenz</dt><dd><?= h($updateConfig['ref_type'] . ': ' . $updateConfig['ref_name']) ?></dd></div>
<?php if (isset($updateConfig['approved_commit'])): ?><div><dt>Freigegebener Zielcommit</dt><dd><code><?= h($updateConfig['approved_commit']) ?></code></dd></div><?php endif; ?>
</dl>
<?php endif; ?>
<?php if ($updateCommit !== null): ?><p>Ausgangscommit (Git, nicht Nachweis aller Dateibytes): <code><?= h($updateCommit) ?></code></p><?php else: ?><p>Kein Git-Ausgangsstand nachweisbar. Entpackte Installationen benötigen ihren geprüften, projektspezifischen Release-Updateweg.</p><?php endif; ?>
<form method="post" class="admin-form" action="admin.php?bereich=updates">
<?php starter_action('check-update'); ?>
<button type="submit" class="admin-button">Nach Update prüfen</button>
</form>
<?php if ($updateResult !== null && $updateResult['status'] === 'success' && isset($updateResult['available'])): ?>
<p role="status"><?= $updateResult['available'] ? 'Neuer Stand verfügbar:' : 'Kein neuer Stand:' ?> <?= h($updateResult['commit']) ?></p>
<p><?= h($updateResult['summary']) ?></p>
<?php endif; ?>
<?php if ($updateResult !== null && $updateResult['status'] === 'success' && isset($updateResult['backup_id'])): ?>
<p role="status"><?= h($updateResult['summary']) ?> Rücknahme-ID: <code><?= h($updateResult['backup_id']) ?></code></p>
<?php endif; ?>
<?php if (($patchStatus['state'] ?? null) === 'package-active'): ?>
<p role="status">Mehrdatei-Programmkorrektur aktiv. Einzeldatei-Korrekturen bleiben gesperrt.</p>
<?php if ($programStatus !== null): ?>
<p>Dateizustand: <?= h($programStatus['state']) ?> · Zielcommit: <code><?= h($programStatus['commit']) ?></code></p>
<ul><?php foreach ($programStatus['files'] as $path => $state): ?><li><code><?= h($path) ?></code>: <?= h($state) ?></li><?php endforeach; ?></ul>
<?php if ($programStatus['state'] !== 'abweichend'): ?>
<p>Rücknahme bei gestoppter Website als Installationsinhaber:</p>
<pre><code>php bin/program-package.php --rollback <?= h($programStatus['id']) ?> --maintenance-confirmed</code></pre>
<?php else: ?><p>Fremde Dateiänderungen erkannt. Keine automatische Rücknahme starten.</p><?php endif; ?>
<?php endif; ?>
<p>Dateistatus erneut in der Kommandozeile prüfen: <code>php bin/program-package.php --status</code>.</p>
<?php elseif (($patchStatus['state'] ?? null) === 'patched'): ?>
<p role="status">Programmkorrektur aktiv: <code><?= h($patchStatus['path']) ?></code> · <code><?= h($patchStatus['commit']) ?></code>.</p>
<form method="post" class="admin-form" action="admin.php?bereich=updates">
<?php starter_action('rollback-core-patch'); ?>
<input type="hidden" name="backup_id" value="<?= h($patchStatus['id']) ?>">
<button type="submit" class="admin-button">Programmkorrektur zurücknehmen</button>
</form>
<?php elseif (($patchStatus['state'] ?? null) === 'abweichend'): ?>
<p role="status">Die Programmdatei weicht von der gesicherten und der aktualisierten Fassung ab. Manuelle Prüfung erforderlich.</p>
<?php elseif (isset($updateConfig['approved_commit']) && DIRECTORY_SEPARATOR === '/'): ?>
<form method="post" class="admin-form" action="admin.php?bereich=updates">
<?php starter_action('plan-program-package'); ?>
<button type="submit" class="admin-button admin-button--primary">Mehrdatei-Programmupdate prüfen</button>
<p>Nur kompatible, vorab freigegebene Programmdateien. Keine Installation oder Datenänderung.</p>
</form>
<?php if (($updateResult['status'] ?? null) === 'success' && isset($updateResult['files'], $updateResult['fingerprint'])): ?>
<?php require dirname(__DIR__) . '/app/views/admin-program-package-plan.php'; ?>
<?php endif; ?>
<form method="post" class="admin-form" action="admin.php?bereich=updates">
<?php starter_action('plan-core-patch'); ?>
<button type="submit" class="admin-button">Programmkorrektur prüfen</button>
<p class="admin-field-help">Prüft ausschließlich einen kompatiblen, lokal festgelegten Zielcommit. Noch keine Programmdatei wird ersetzt.</p>
</form>
<?php if (($updateResult['status'] ?? null) === 'success' && isset($updateResult['fingerprint'], $updateResult['path'])): ?>
<section aria-labelledby="patch-plan-title">
<h3 id="patch-plan-title">Geprüfter Update-Plan</h3>
<dl class="admin-status-list">
<div><dt>Ausgangscommit</dt><dd><code><?= h($updateResult['base']) ?></code></dd></div>
<div><dt>Zielcommit</dt><dd><code><?= h($updateResult['commit']) ?></code></dd></div>
<div><dt>Programmdatei</dt><dd><code><?= h($updateResult['path']) ?></code></dd></div>
<div><dt>Datenspeicher</dt><dd><?= h($updateResult['driver']) ?></dd></div>
<div><dt>SHA-256 vorher</dt><dd><code><?= h($updateResult['before']) ?></code></dd></div>
<div><dt>SHA-256 nachher</dt><dd><code><?= h($updateResult['after']) ?></code></dd></div>
</dl>
<p>Der Plan ist keine Live-Abnahme. Sichern Sie zuerst die Installation. Vor dem Austausch werden die geprüften Angaben erneut abgeglichen; bei einer Abweichung wird nichts ersetzt.</p>
<form method="post" class="admin-form" action="admin.php?bereich=updates">
<?php starter_action('apply-core-patch'); ?>
<input type="hidden" name="plan_fingerprint" value="<?= h($updateResult['fingerprint']) ?>">
<button type="submit" class="admin-button admin-button--primary">Geprüfte Programmkorrektur installieren</button>
</form>
</section>
<?php endif; ?>
<?php else: ?>
<p class="admin-field-help">Keine automatische Einzelkorrektur freigegeben oder diese Installation unterstützt den atomaren Dateiaustausch nicht.</p>
<?php endif; ?>
<h3>Letzte Log-Einträge</h3>
<?php if ($updateLog === []): ?><p>Keine Einträge vorhanden.</p><?php elseif ($updateLog !== null): ?>
<ul><?php foreach ($updateLog as $line): ?><li><code><?= h($line) ?></code></li><?php endforeach; ?></ul>
<?php endif; ?>
</div>
</section>
<?php
    }
    if ($adminSection === 'inhaltsupdate') {
        adminPageHeader('Inhaltsupdates', 'Neue Inhalte prüfen und als private Entwürfe übernehmen.');
        \HybridCms\AdminContentUpdate\render();
    }
    $listOnly = !$isPost && $adminSection === 'inhalte' && ($_GET['ansicht'] ?? null) === 'liste'
        && !array_key_exists('bearbeiten', $_GET);
    if ($listOnly) {
        adminPageHeader('Seiten, Beiträge und Projekte', 'Inhalte nach Typ, Status und Titel finden.',
            '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Neuer Entwurf</a>');
        require dirname(__DIR__) . '/app/views/admin-content-list.php';
    } elseif ($adminSection === 'inhalte') {
        $filter = filter_var($_GET['bearbeiten'] ?? null,FILTER_VALIDATE_INT);
        $item = false;
        if ($filter && $filter > 0) {
            $item = $store->editorPage($filter);
        }
        $savedItem = $item ?: null;
        $item = $submitted ?? $savedItem ?? [
            'id'=>0,'title'=>'','excerpt'=>'','body'=>'','type'=>'page','status'=>'draft','slug'=>'','version'=>1,
            'body_format'=>'plain',
        ];
?>
<?php
        if ($releaseReport === null && $releaseHtml === '') {
            $releaseHtml = \HybridCms\Accessibility\contentReleaseHtml($item);
        }
        $mediaState = $store->mediaState();
        $editorMedia = $mediaState === null ? [] : \HybridCms\Media\items($store);
?>
<?php
adminPageHeader(
    'Seiten, Beiträge und Projekte',
    'Klassische Inhalte mit geschützter Vorschau, Freigabecheck und vollständiger Fassungshistorie.',
    '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Neuer Entwurf</a>'
        . ' <a class="admin-button" href="admin.php?bereich=inhalte&amp;ansicht=liste#content-list-title">Alle Inhalte finden</a>'
        . ' <a class="admin-button" href="admin.php?bereich=struktur">Strukturierte Inhalte</a>'
);
?>
<div class="admin-editor-layout">
<div class="admin-editor-main">
<?php if ($savedItem !== null): ?>
<?php $versionHistory = $store->listVersions((int)$savedItem['id']); ?>
<details class="admin-details" <?= $restoreResult !== null || isset($_GET['version_a'], $_GET['version_b']) ? 'open' : '' ?>>
<summary>Fassungen ansehen und vergleichen</summary>
<div class="admin-details-body">
<section aria-labelledby="version-history-title">
<h2 id="version-history-title" class="admin-mb-0">CMS-04 · Fassungshistorie</h2>
<p class="admin-field-help">Fassungen sind unveränderliche Schnappschüsse. Die Wiederherstellung öffnet nur einen neuen Arbeitsentwurf.</p>
<?php if ($restoreResult !== null): ?>
<div class="admin-alert admin-alert--error" role="alert"><span><strong>Konflikt:</strong> Zwischenzeitliche Bearbeitungen wurden erkannt und nicht überschrieben. <a href="admin.php?bearbeiten=<?= (int)$savedItem['id'] ?>">Aktuellen Entwurf öffnen</a>.</span></div>
<?php endif; ?>
<form method="get" class="admin-form" action="admin.php">
<input type="hidden" name="bearbeiten" value="<?= (int)$savedItem['id'] ?>">
<div class="admin-form-grid">
<label class="admin-field"><span>Fassung A</span><select name="version_a">
<?php foreach ($versionHistory as $version): ?>
<option value="<?= (int)$version['id'] ?>" <?= (int)($_GET['version_a'] ?? 0) === (int)$version['id'] ? 'selected' : '' ?>>#<?= (int)$version['version_number'] ?> · <?= h($version['created_at']) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span>Fassung B</span><select name="version_b">
<?php foreach ($versionHistory as $version): ?>
<option value="<?= (int)$version['id'] ?>" <?= (int)($_GET['version_b'] ?? 0) === (int)$version['id'] ? 'selected' : '' ?>>#<?= (int)$version['version_number'] ?> · <?= h($version['created_at']) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<div class="admin-form-actions"><button class="admin-button">Fassungen vergleichen</button></div>
</form>
<ul class="admin-version-list">
<?php foreach ($versionHistory as $version): ?>
<li>
<div class="admin-version-meta">
<strong>Fassung <?= (int)$version['version_number'] ?></strong>
· <?= h($version['created_at']) ?> · <?= h($version['author'] ?? 'admin') ?><br>
<?= h($version['change_summary']) ?>
<?php if ($version['published']): ?> <span class="admin-version-current">Aktuell öffentlich</span><?php endif; ?>
</div>
<form method="post" class="admin-form" data-confirm="Wird als Entwurf übernommen. Die öffentliche Fassung bleibt unverändert.">
<?php starter_action('restore-version'); ?>
<input type="hidden" name="content_id" value="<?= (int)$savedItem['id'] ?>">
<input type="hidden" name="version_id" value="<?= (int)$version['id'] ?>">
<input type="hidden" name="expected_version" value="<?= (int)$savedItem['version'] ?>">
<button class="admin-button">Als Entwurf wiederherstellen</button>
</form>
</li>
<?php endforeach; ?>
</ul>
<?php
$diffA = filter_var($_GET['version_a'] ?? null,FILTER_VALIDATE_INT);
$diffB = filter_var($_GET['version_b'] ?? null,FILTER_VALIDATE_INT);
if ($diffA !== false && $diffB !== false) {
    $a = $store->getVersion((int)$savedItem['id'],$diffA);
    $b = $store->getVersion((int)$savedItem['id'],$diffB);
    if ($a !== null && $b !== null) {
        $aSnapshot = is_array($a['snapshot']) ? $a['snapshot'] : [];
        $bSnapshot = is_array($b['snapshot']) ? $b['snapshot'] : [];
        $aSnapshot['id']=$diffA;
        $bSnapshot['id']=$diffB;
        $diff = \HybridCms\Diff\diffVersions($aSnapshot,$bSnapshot);
        echo '<h3>Vergleich</h3>';
        if ($diff['identical']) {
            echo '<p>Keine Unterschiede.</p>';
        }
        echo '<div class="admin-diff">';
        $formatValue = static fn(mixed $value): string => is_array($value)
            ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            : (string)$value;
        foreach ($diff['changes'] as $field=>$change) {
            echo '<div class="admin-diff-pane"><h4>' . h(match ($field) { 'classic_topics' => 'Themenzuordnung', 'classic_parent_pages' => 'Seitenzuordnung', 'editorial_publication_date' => 'Erstveröffentlichung', default => $field }) . ' · vorher</h4><pre class="admin-diff-removed">' . h($formatValue($change['before'])) . '</pre></div>';
            echo '<div class="admin-diff-pane"><h4>' . h(match ($field) { 'classic_topics' => 'Themenzuordnung', 'classic_parent_pages' => 'Seitenzuordnung', 'editorial_publication_date' => 'Erstveröffentlichung', default => $field }) . ' · nachher</h4><pre class="admin-diff-added">' . h($formatValue($change['after'])) . '</pre></div>';
        }
        echo '</div>';
    }
}
?>
</section>
</div>
</details>
<?php endif; ?>
<section class="admin-card" aria-labelledby="inhalt-bearbeiten">
<header class="admin-card-header"><h2 id="inhalt-bearbeiten"><?= $item['id'] ? 'Inhalt ändern' : 'Inhalt anlegen' ?></h2></header>
<div class="admin-card-body">
<nav class="admin-form-actions admin-editor-jump" aria-label="Im Editor springen">
    <a class="admin-button" href="#editor-stammdaten">Titel und Adresse</a>
    <a class="admin-button" href="#editor-seo">SEO</a>
    <a class="admin-button" href="#editor-body">Text</a>
    <a class="admin-button" href="#editor-bausteine">Bausteine und Medien</a>
    <a class="admin-button" href="#editor-organisation">Themen und Seiten</a>
    <a class="admin-button" href="#editor-veroeffentlichung">Veröffentlichung</a>
    <a class="admin-button" href="#content-list-title">Alle Inhalte</a>
</nav>
<div class="admin-accordion-toolbar">
<button type="button" class="admin-button" data-accordion-expand hidden>Alle Bereiche öffnen</button>
<button type="button" class="admin-button" data-accordion-collapse hidden>Alle Bereiche schließen</button>
</div>
<form method="post" class="admin-form" id="content-editor" rel="noopener">
<?php starter_action('save'); ?>
<input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
<input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
<div class="admin-accordion" data-admin-accordion>
<details open>
<summary><span class="admin-accordion-step">1</span> Titel, Adresse und Kurztext</summary>
<div class="admin-accordion-body"><div class="admin-form-grid">
<label class="admin-field admin-field--full"><span id="editor-stammdaten">Titel</span><input name="title" id="editor-title" value="<?= h($item['title']) ?>" maxlength="180" required></label>
<output class="admin-counter" for="editor-title" data-admin-counter="editor-title"></output>
<label class="admin-field admin-field--full"><span>Adresse (Kleinbuchstaben, Zahlen und Bindestriche)</span><input name="slug" value="<?= h($item['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required></label>
<label class="admin-field admin-field--full"><span>Kurztext</span><textarea name="excerpt" id="editor-excerpt" rows="3" maxlength="1000"><?= h($item['excerpt']) ?></textarea></label>
<output class="admin-counter" for="editor-excerpt" data-admin-counter="editor-excerpt"></output>
<?php \HybridCms\AdminSeo\render($item, \HybridCms\AdminSeo\classicPublished($store, $savedItem), false); ?>
<label class="admin-field"><span>Textformat</span><select name="body_format" aria-describedby="editor-text-help">
<option value="plain" <?= ($item['body_format'] ?? 'plain') === 'plain' ? 'selected' : '' ?>>Klartext</option>
<option value="structured" <?= ($item['body_format'] ?? 'plain') === 'structured' ? 'selected' : '' ?>>Strukturierter Text</option>
</select></label>
<label class="admin-field"><span>Inhaltstyp</span><select name="type">
<?php foreach (['page'=>'Seite','post'=>'Beitrag','project'=>'Projekt'] as $value=>$label): ?>
<option value="<?= $value ?>" <?= $item['type']===$value ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span>Redaktionelle Erstveröffentlichung (optional)</span><input type="date" name="editorial_publication_date" value="<?= h($item['editorial_publication_date'] ?? '') ?>" aria-describedby="editorial-date-help"></label>
<p class="admin-field-help" id="editorial-date-help">Nur ein bekanntes Datum der ursprünglichen Veröffentlichung eintragen. Das CMS speichert den tatsächlichen Freigabezeitpunkt weiterhin getrennt. Leeren entfernt eine bereits eingetragene Datumsangabe.</p>
</div></div></details>
<details id="editor-text" open>
<summary><span class="admin-accordion-step">2</span> Text</summary>
<div class="admin-accordion-body">
<div class="admin-field admin-field--full">
<details class="admin-details" id="editor-text-help"><summary>Formatierung, Bilder und Links</summary>
<p class="admin-field-help">Strukturierter Text: <code># Abschnitt</code> (H2), <code>## Unterabschnitt</code> (H3),
<code>[Aussagekräftiger Linktext](https://beispiel.de/themen)</code>.
Bilder als eigene Zeile: <code>![Beschreibung](assets/images/datei.png)</code> für vorhandene Dateien oder
<code>![Bild](media:123)</code> für ein Bibliotheksbild; Dateilinks verwenden <code>[Datei herunterladen](media:123)</code>.
<code>!{decorative}(assets/images/datei.png)</code> kennzeichnet ein dekoratives Alt-Text-freies Legacy-Bild. Kein HTML.</p>
</details>
</div>
<label class="admin-field admin-field--full"><span>Text</span><textarea class="admin-editor-body" id="editor-body" name="body" rows="16" maxlength="65536" aria-describedby="editor-text-help"><?= h($item['body']) ?></textarea></label>
<output class="admin-counter" for="editor-body" data-admin-counter="editor-body"></output>
</div></details>
<details id="editor-bausteine" open>
<summary><span class="admin-accordion-step">3</span> Bausteine und Medien</summary>
<div class="admin-accordion-body">
<fieldset class="admin-field admin-field--full" data-page-block-builder>
<legend>Funktionsbaustein: Frage und Antwort</legend>
<p class="admin-field-help">Den Baustein im strukturierten Text einsetzen und danach wie gewohnt prüfen oder als Entwurf speichern.</p>
<label class="admin-field"><span>Frage</span><input type="text" data-page-block-question maxlength="180"></label>
<label class="admin-field"><span>Antwort</span><input type="text" data-page-block-answer maxlength="700"></label>
<button class="admin-button" type="button" data-page-block-insert disabled>Frage und Antwort einsetzen</button>
<p class="admin-field-help" data-page-block-feedback role="status"></p>
<noscript><p class="admin-field-help">Ohne JavaScript im strukturierten Text eintragen:
<code>:::block faq {&quot;frage&quot;:&quot;Meine Frage&quot;,&quot;antwort&quot;:&quot;Meine Antwort&quot;}</code>.</p></noscript>
</fieldset>
<?php require dirname(__DIR__) . '/app/views/admin-reading-blocks.php'; ?>
<?php require dirname(__DIR__) . '/app/views/admin-opening-hours.php'; ?>
<?php $toolOptions = \HybridCms\PageBlocks\toolOptions(); ?>
<?php if ($toolOptions !== []): ?>
<fieldset class="admin-field admin-field--full" data-tool-link-builder>
<legend>Funktionsbaustein: Werkzeuglink</legend>
<label class="admin-field"><span>Geprüftes Werkzeug</span><select data-tool-link-id>
<option value="">Werkzeug wählen</option>
<?php foreach ($toolOptions as $toolId => $toolLabel): ?>
<option value="<?= h($toolId) ?>"><?= h($toolLabel) ?></option>
<?php endforeach; ?>
</select></label>
<button class="admin-button" type="button" data-tool-link-insert disabled>Werkzeuglink einsetzen</button>
<p class="admin-field-help" data-tool-link-feedback role="status"></p>
<noscript><p class="admin-field-help">Ohne JavaScript im strukturierten Text eine dieser Kennungen verwenden:</p>
<ul><?php foreach ($toolOptions as $toolId => $toolLabel): ?>
<li><?= h($toolLabel) ?>: <code>:::block tool-link {&quot;id&quot;:&quot;<?= h($toolId) ?>&quot;}</code></li>
<?php endforeach; ?></ul></noscript>
</fieldset>
<?php endif; ?>
<?php if ($mediaState !== null): ?>
<div class="admin-field admin-field--full">
<label for="editor-media-select">Medium in den Text einsetzen</label>
<div class="admin-inline-media">
<select id="editor-media-select"><option value="">Medium wählen</option>
<?php foreach ($editorMedia as $media): ?>
<option value="<?= (int)$media['id'] ?>" data-kind="<?= str_starts_with($media['mimeType'], 'image/') ? 'image' : 'file' ?>" data-alt="<?= h($media['altText']) ?>" data-name="<?= h($media['originalName']) ?>">
<?= h($media['originalName']) ?> · <?= h($media['status']) ?> · #<?= (int)$media['id'] ?>
</option>
<?php endforeach; ?>
</select>
<button type="button" class="admin-button" data-insert-media="#editor-body"<?= $editorMedia === [] ? ' disabled' : '' ?>>Referenz einsetzen</button>
</div>
<p class="admin-field-help">Medien bleiben durch die veröffentlichte Inhaltsfassung referenziert. Entwürfe werden öffentlich nicht ausgeliefert.</p>
</div>
<?php else: ?>
<p class="admin-field-help admin-field--full">Für die Medienauswahl zuerst <code>php bin/migrate-cms09.php</code> ausführen.</p>
<?php endif; ?>
</div>
</details>
<details id="editor-organisation" open>
<summary><span class="admin-accordion-step">4</span> Themen und Seitenzuordnung</summary>
<div class="admin-accordion-body">
<?php \HybridCms\ClassicTopics\renderEditor($item, \HybridCms\ClassicTopics\editorOptions($store)); ?>
<?php \HybridCms\ClassicPages\renderEditor($item, \HybridCms\ClassicPages\editorOptions($store, (int)$item['id'])); ?>
</div></details></div>
<div class="admin-action-bar" data-admin-action-bar>
<?php $canPublishClassic = true; ?>
<?php require dirname(__DIR__) . '/app/views/admin-classic-actions.php'; ?>
<span class="admin-action-bar__status" data-admin-dirty-state data-dirty="0" role="status">Keine ungespeicherten Änderungen</span>
</div>
</form>
<?php if ($savedItem !== null): ?>
<form method="post" id="duplicate-editor" class="admin-form">
<?php starter_action('duplicate'); ?>
<input type="hidden" name="content_id" value="<?= (int)$savedItem['id'] ?>">
<input type="hidden" name="expected_version" value="<?= (int)$savedItem['version'] ?>">
</form>
<?php endif; ?>
</div>
</section>
</div>
<aside class="admin-editor-side">
<section class="admin-card admin-side-card">
<header class="admin-card-header"><h2 id="editor-veroeffentlichung">Veröffentlichung</h2></header>
<div class="admin-card-body">
<?php if ($savedItem !== null): ?>
<div><?= adminStatusBadge((string)$savedItem['status']) ?></div>
<?php endif; ?>
<?php if ($savedItem !== null && $savedItem['status'] === 'draft'): ?>
<a class="admin-button" href="preview.php?id=<?= (int)$savedItem['id'] ?>&amp;version=<?= (int)$savedItem['version'] ?>" target="_blank" rel="noopener">Gespeicherten Entwurf in der Vorschau öffnen</a>
<?php endif; ?>
<div class="admin-side-actions">
<?php if ((int)($savedItem['published_version_id'] ?? 0) > 0): ?>
<button class="admin-button admin-button--danger" form="content-editor" name="withdraw" value="1" data-confirm="Öffentliche Fassung zurücknehmen? Der Arbeitsentwurf bleibt erhalten.">Veröffentlichung zurücknehmen und als Entwurf speichern</button>
<?php endif; ?>
<?php if ($savedItem !== null): ?>
<button class="admin-button" form="duplicate-editor" data-confirm="Die gespeicherte Arbeitsfassung als neuen privaten Entwurf duplizieren? Die öffentliche Fassung bleibt unverändert.">Als neuen Entwurf duplizieren</button>
<?php endif; ?>
</div>
<p class="admin-field-help">Entwürfe bleiben privat. Erst „Veröffentlichen“ ersetzt die öffentliche Fassung.</p>
</div>
</section>
<section class="admin-card admin-side-card">
<header class="admin-card-header"><h2>Hinweise</h2></header>
<div class="admin-card-body">
<p class="admin-field-help">Beim Veröffentlichen prüft der Freigabecheck die aktuellen Eingaben. Fehler blockieren die Veröffentlichung, Entwürfe bleiben speicherbar.</p>
<p class="admin-field-help">Die Vorschau zeigt den gespeicherten Entwurf oder die aktuellen Eingaben, ohne den Status zu ändern.</p>
</div>
</section>
</aside>
</div>
<section class="admin-card admin-release admin-mt-1" id="freigabecheck" aria-labelledby="freigabecheck-title">
<header class="admin-card-header"><h2 id="freigabecheck-title">Freigabecheck: Barrierefreiheit &amp; Vorschau</h2></header>
<div class="admin-card-body">
<p class="admin-release-intro">Beim Veröffentlichen prüft das CMS die aktuellen Eingaben. Fehler müssen korrigiert werden; Warnungen bitte im Kontext beurteilen. Entwürfe können trotzdem gespeichert werden.</p>
<details class="admin-details" <?= !$releaseFromEditor && $releaseReport !== null ? 'open' : '' ?>>
<summary>Separaten HTML-Ausschnitt und manuelle Prüfliste öffnen</summary>
<div class="admin-details-body">
<p class="admin-field-help">Diese zusätzliche Prüfung dient nur zur Orientierung. Der HTML-Ausschnitt und die Häkchen werden nicht gespeichert und beeinflussen die Freigabe nicht.</p>
<form method="post" class="admin-form">
<?php starter_action('release-check'); ?>
<label class="admin-field"><span>HTML-Ausschnitt</span><textarea name="release_html" rows="10" maxlength="65536"><?= h($releaseHtml) ?></textarea></label>
<fieldset class="admin-manual-tests">
<legend>Manuelle Tests (erst nach tatsächlichem Test markieren)</legend>
<label class="admin-checkbox"><input type="checkbox" name="manual_checks[keyboard]" value="done" <?= $manualChecks['keyboard'] ? 'checked' : '' ?>> Tastaturbedienung</label>
<label class="admin-checkbox"><input type="checkbox" name="manual_checks[focus]" value="done" <?= $manualChecks['focus'] ? 'checked' : '' ?>> Fokusreihenfolge und sichtbarer Fokus</label>
<label class="admin-checkbox"><input type="checkbox" name="manual_checks[mobile]" value="done" <?= $manualChecks['mobile'] ? 'checked' : '' ?>> Mobilansicht</label>
</fieldset>
<div class="admin-form-actions"><button class="admin-button">HTML-Ausschnitt prüfen</button></div>
</form>
</div>
</details>
<?php if ($releaseReport instanceof \HybridCms\Accessibility\Report): ?>
<section class="release-results" aria-labelledby="release-results-title" aria-live="polite">
<h3>Automatische Befunde <?= $releaseFromEditor ? 'für die aktuellen Eingaben' : 'für den separaten HTML-Ausschnitt' ?></h3>
<p class="admin-field-help">Diese Hinweise ersetzen keine manuelle Prüfung und sind keine Konformitätsaussage nach WCAG.</p>
<?php if ($releaseReport->findings === []): ?>
<p>Für die geprüften Merkmale wurden keine automatischen Auffälligkeiten gefunden.</p>
<?php else: ?>
<ul class="admin-findings">
<?php foreach ($releaseReport->findings as $finding): ?>
<li>
<span class="admin-severity admin-severity--<?= h($finding->severity->value) ?>"><?= h(match ($finding->severity) {
    \HybridCms\Accessibility\Severity::error => 'Fehler',
    \HybridCms\Accessibility\Severity::warning => 'Prüfen',
    \HybridCms\Accessibility\Severity::info => 'Hinweis',
}) ?></span>
<strong><?= h($finding->element) ?>:</strong> <?= h($finding->message) ?>
<p>Vorschlag: <?= h($finding->fixHint) ?></p>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<h3>Bilder im Ausschnitt</h3>
<?php if ($releaseReport->images === []): ?>
<p>Keine Bilder gefunden.</p>
<?php else: ?>
<ul class="admin-release-images">
<?php foreach ($releaseReport->images as $image): ?>
<li>
<strong>Bild <?= (int) $image->index ?>:</strong>
<?= h(match ($image->role) {
    \HybridCms\Accessibility\ImageRole::informative => 'informativ',
    \HybridCms\Accessibility\ImageRole::decorative => 'dekorativ',
    \HybridCms\Accessibility\ImageRole::needsReview => 'Einordnung offen',
}) ?>;
Alt-Text: <?= h(match ($image->altStatus) {
    'provided' => 'vorhanden („' . $image->altText . '“)',
    'empty' => 'leer (alt="")',
    'whitespace' => 'besteht nur aus Leerzeichen',
    default => 'fehlt',
}) ?>.
<?php if ($image->source !== ''): ?><code><?= h($image->source) ?></code><?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<h3>Sanitisierte Vorschau</h3>
<div class="admin-release-preview"><?= \HybridCms\Accessibility\renderSafePreview($releaseHtml, $releaseFromEditor ? 1024 * 1024 : 65536) ?></div>
<p class="admin-field-help">Aktive Inhalte und externe Bildquellen werden in der Vorschau nicht geladen.</p>
</section>
<?php endif; ?>
</div>
</section>
<?php require dirname(__DIR__) . '/app/views/admin-content-list.php'; ?>
<?php } elseif ($adminSection === 'sicherung') { ?>
<?php
adminPageHeader(
    'Sicherung & Wiederherstellung',
    'CMS-06 · Konfiguration und freigegebenen Sicherungsumfang dokumentieren, prüfen und getrennt wiederherstellen.'
);
?>
<div class="admin-stack" id="cms06">
<section class="admin-card" aria-labelledby="cms06-title">
<header class="admin-card-header"><h2 id="cms06-title">CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel</h2></header>
<div class="admin-card-body">
<p class="admin-field-help"><strong>Aktiver Speicher:</strong> <?= h($store->backupStorageName()) ?></p>
<?php $backupStatus = $store->backupStatus(); ?>
<?php if (!($backupStatus['available'] ?? true)): ?>
<div class="admin-alert admin-alert--info" role="status"><span><?= h($backupStatus['reason']) ?></span></div>
<?php else: ?>
<p class="admin-field-help">Letzter Export: <?= h(is_string($_SESSION['cms06_last_export'] ?? null) ? $_SESSION['cms06_last_export'] : 'in dieser Sitzung noch keiner') ?></p>
<div class="admin-backup-stats">
<span><?= (int)$backupStatus['counts']['content'] ?> Inhalte</span>
<span><?= (int)$backupStatus['counts']['structured_content'] ?> strukturierte Datensätze</span>
<span><?= (int)$backupStatus['counts']['relations'] ?> Beziehungen</span>
<span><?= (int)$backupStatus['counts']['versions'] ?> Fassungen</span>
<span><?= (int)$backupStatus['counts']['redirects'] ?> Redirects</span>
</div>
<p class="admin-field-help">Status-Verteilung: Entwürfe <?= (int)$backupStatus['status']['draft'] ?> ·
Veröffentlicht <?= (int)$backupStatus['status']['published'] ?> ·
Zurückgezogen <?= (int)$backupStatus['status']['withdrawn'] ?>.</p>
<p class="admin-backup-warning">Ein Export ist eine Sicherung. Eine Wiederherstellung erfolgt nur in eine neue oder ausdrücklich leere Instanz. Das Original bleibt unangetastet; es gibt keinen stillen Speicher-Fallback.</p>
</div>
</section>
<?php
require_once __DIR__ . '/../app/admin-storage.php';
renderStorageSwitchGuide($store->backupStorageName(), $_GET);
renderGitSyncAdmin();
?>
<div class="admin-form-grid">
<section class="admin-card">
<header class="admin-card-header"><h2>Vollständiges ZIP-Backup</h2></header>
<div class="admin-card-body">
<p>Enthält den vollständigen CMS-Datenstand einschließlich Entwürfen, Fassungen, Beziehungen, Weiterleitungen, Erweiterungen, Rechnerdaten und Medien.</p>
<p class="admin-field-help">PHP-Programmdateien, Administrator-Anmeldung und Passwortdaten sind nicht enthalten. Die ZIP-Datei ist für die Übertragung oder Wiederherstellung gedacht.</p>
<form method="post" class="admin-form">
<?php starter_action('export-zip-backup'); ?>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Vollbackup als ZIP herunterladen</button></div>
</form>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Redaktionsdaten-Rettungsinventar (ohne Medienbytes)</h2></header>
<div class="admin-card-body">
<p>Falls ein regulärer Sicherungsexport fehlschlägt, können hier die nativen redaktionellen Datensätze, Fassungen, Entwürfe, Beziehungen, Weiterleitungen und CMS-Medienmetadaten für einen Datenabgleich separat gesichert werden.</p>
<p class="admin-field-help">Dieses JSON ist ausdrücklich <strong>keine wiederherstellbare Sicherung</strong>. Es wird nicht auf Wiederherstellbarkeit geprüft und enthält keine Medien-Dateibytes, Zugangsdaten, privaten Eingänge oder Erweiterungszustände. Enthaltene redaktionelle Entwürfe und Fassungen sind vertraulich. Bitte die Datei privat aufbewahren und für eine Wiederherstellung weiterhin ein geprüftes vollständiges Backup verwenden.</p>
<form method="post" class="admin-form">
<?php starter_action('export-editorial-recovery'); ?>
<div class="admin-form-actions"><button class="admin-button">Redaktionsdaten-Rettungsinventar herunterladen</button></div>
</form>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Medienrettung in Abschnitten (private ZIP-Dateien)</h2></header>
<div class="admin-card-body">
<p>Aktuell referenzierte Originale, Bildvarianten und private Quelldateien unverändert in kleinen Abschnitten herunterladen. Jeder Abschnitt enthält eine Pfadliste mit SHA-256, Größe und Fehlerstatus. Gelöschte Medien werden nicht ausgewählt. Dies ist keine Vollsicherung und kein Importformat.</p>
<p class="admin-field-help">Nur für den vertraulichen Datenabgleich. Nicht öffentlich teilen. Eine vollständige Sicherung bleibt erforderlich. Die ZIP-Datei enthält keine Konten, privaten Nachrichten, Konfiguration oder Erweiterungsdaten.</p>
<?php
$mediaRecoveryPlan = null;
try { $mediaRecoveryPlan = \HybridCms\Backup\mediaRecoveryPlan($store); }
catch (Throwable $problem) { error_log('CMS-06 Medienrettungsinventar: ' . get_class($problem)); }
?>
<?php if ($mediaRecoveryPlan !== null): ?>
<p><?= count($mediaRecoveryPlan['paths']) ?> eindeutige aktuelle Dateipfade. Bis zu 50 Pfade und 128 MiB je Abschnitt; bei Erreichen des Größenlimits zeigt das Manifest den nächsten Startindex. Beginnen bei Index 0. Die nächsten Abschnitte mit dem im Manifest angegebenen <code>next_offset</code> laden; bei <code>null</code> ist das Ende erreicht.</p>
<form method="post" class="admin-form">
<?php starter_action('export-media-recovery'); ?>
<input type="hidden" name="media_recovery_fingerprint" value="<?= h($mediaRecoveryPlan['fingerprint']) ?>">
<label>Startindex (0-basiert)<input type="number" name="media_recovery_offset" value="0" min="0" max="<?= max(0, count($mediaRecoveryPlan['paths']) - 1) ?>" required></label>
<label>Anzahl Pfade<input type="number" name="media_recovery_count" value="20" min="1" max="50" required></label>
<div class="admin-form-actions"><button class="admin-button">Medienrettungsabschnitt herunterladen</button></div>
</form>
<p class="admin-field-help">Bei fehlerhaften Sicherungen zunächst einen kleinen Abschnitt ohne ZIP und ohne Dateibytes prüfen. Der Bericht bestätigt nur die Pfadauflösung, Dateigröße und einen kurzen Leseversuch, nicht den vollständigen Dateiinhalt.</p>
<form method="post" class="admin-form">
<?php starter_action('inspect-media-recovery'); ?>
<input type="hidden" name="media_recovery_fingerprint" value="<?= h($mediaRecoveryPlan['fingerprint']) ?>">
<label>Prüfung: Startindex (0-basiert)<input type="number" name="media_recovery_offset" value="0" min="0" max="<?= max(0, count($mediaRecoveryPlan['paths']) - 1) ?>" required></label>
<label>Prüfung: Anzahl Pfade<input type="number" name="media_recovery_count" value="20" min="1" max="50" required></label>
<div class="admin-form-actions"><button class="admin-button">Medien-Schnellprüfung (JSON)</button></div>
</form>
<?php else: ?>
<p class="admin-field-help">Das native Medieninventar konnte nicht gelesen werden; bitte den privaten Datenbestand prüfen.</p>
<?php endif; ?>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Sicherung exportieren</h2></header>
<div class="admin-card-body">
<form method="post" class="admin-form">
<?php starter_action('export-backup'); ?>
<fieldset>
<legend>Sicherungsumfang</legend>
<div class="admin-checkbox-list">
<label class="admin-checkbox"><input type="checkbox" name="backup_contents" value="1" checked> Beiträge, Projekte und Seiten</label>
<label class="admin-checkbox"><input type="checkbox" name="backup_drafts" value="1" checked> Private Inhalte und Arbeitsentwürfe</label>
<label class="admin-checkbox"><input type="checkbox" name="backup_versions" value="1" checked> Fassungsverlauf (mit privaten Inhalten)</label>
<label class="admin-checkbox"><input type="checkbox" name="backup_relations" value="1" checked> Strukturierte Inhalte und Beziehungen</label>
<label class="admin-checkbox"><input type="checkbox" name="backup_redirects" value="1" checked> CMS-05-Redirects</label>
</div>
</fieldset>
<p class="admin-field-help">Ohne private Inhalte werden nur aktuell öffentliche Inhalte und ihre öffentlichen Fassungen gesichert. Ohne Fassungsverlauf bleiben die für Veröffentlichung und Arbeitsentwürfe nötigen Fassungen erhalten. Zugangsdaten und Passwort-Hashes sind nie Teil der Datei.</p>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Backup-Datei herunterladen</button></div>
</form>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Vollbackup aus ZIP wiederherstellen</h2></header>
<div class="admin-card-body">
<p>Die ZIP-Datei wird vor der Wiederherstellung vollständig auf Format, Inhalte, Medienpfade und Prüfsummen geprüft. Unterstützt werden nur CMS-Vollbackups, keine Programmdateien.</p>
<section class="admin-mt-1" data-backup-upload data-csrf="<?= h(csrfToken()) ?>">
<h3>ZIP hochladen und unterbrochenen Upload fortsetzen</h3>
<p>Der Upload läuft in kleinen Abschnitten. Wähle nach einer Unterbrechung dieselbe Datei in derselben Anmeldung. Der Upload allein ändert keine Inhalte.</p>
<label class="admin-field"><span>Lokales Vollbackup-ZIP</span><input type="file" accept=".zip,application/zip" data-backup-file></label>
<div class="admin-form-actions">
<button type="button" class="admin-button" data-backup-start>Hochladen / fortsetzen</button>
<button type="button" class="admin-button" data-backup-cancel hidden>Upload verwerfen</button>
</div>
<progress max="100" value="0" data-backup-progress aria-label="ZIP-Uploadfortschritt"></progress>
<p role="status" aria-live="polite" data-backup-message></p>
<form method="post" class="admin-form" data-backup-verify hidden>
<?php starter_action('validate-received-archive'); ?>
<div class="admin-form-actions"><button class="admin-button">Fertiges ZIP prüfen</button></div>
</form>
<noscript><p>Für das Fortsetzen in kleinen Abschnitten muss JavaScript aktiviert sein. Kleine ZIPs kannst du unten direkt hochladen.</p></noscript>
</section>
<script defer src="assets/backup-upload.js"></script>
<details class="admin-mt-1">
<summary>Kleine ZIP-Datei direkt hochladen</summary>

<form method="post" class="admin-form" enctype="multipart/form-data">
<?php starter_action('validate-zip-backup'); ?>
<label class="admin-field"><span>Vollbackup-ZIP auswählen</span><input type="file" name="backup_zip_file" accept=".zip,application/zip" required></label>
<div class="admin-form-actions"><button class="admin-button">ZIP hochladen und prüfen</button></div>
</form>
</details>
<?php if (is_file(\HybridCms\Backup\rollbackZipPath())): ?>
<form method="post" class="admin-form admin-mt-1">
<?php starter_action('download-restore-rollback'); ?>
<div class="admin-form-actions"><button class="admin-button">Letzte Vorher-Sicherung herunterladen</button></div>
</form>
<?php endif; ?>
<?php if (($zipBackupValidation['valid'] ?? false) && isset($_SESSION['cms06_zip_backup'])): ?>
<section class="admin-mt-1" aria-live="polite">
<h3>ZIP-Prüfung erfolgreich</h3>
<div class="admin-alert admin-alert--success"><span>
<?= (int)$zipBackupValidation['counts']['content'] ?> Inhalte,
<?= (int)$zipBackupValidation['counts']['structured_content'] ?> strukturierte Datensätze,
<?= (int)$zipBackupValidation['counts']['relations'] ?> Beziehungen,
<?= (int)$zipBackupValidation['counts']['versions'] ?> Fassungen und
<?= (int)$zipBackupValidation['counts']['media'] ?> Medien sind vollständig geprüft.
</span></div>
<form method="post" class="admin-form admin-mt-1" data-confirm="Dieses vollständige ZIP-Backup in den ausdrücklich bestätigten leeren Zielspeicher wiederherstellen?">
<?php starter_action('restore-zip-backup'); ?>
<input type="hidden" name="restore_zip_digest" value="<?= h($_SESSION['cms06_zip_backup']['sha256']) ?>">
<input type="hidden" name="restore_mode" value="empty">
<label class="admin-checkbox"><input type="checkbox" name="confirm_empty_zip" value="1" required> Ich bestätige, dass dieser Speicher neu oder leer ist.</label>
<div class="admin-form-actions"><button class="admin-button admin-button--danger">Im leeren Speicher wiederherstellen</button></div>
</form>
<form method="post" class="admin-form admin-mt-1" data-confirm="Achtung: Der vorhandene CMS-Datenstand wird vollständig ersetzt. Die Administrator-Anmeldung bleibt erhalten. Fortfahren?">
<?php starter_action('restore-zip-backup'); ?>
<input type="hidden" name="restore_zip_digest" value="<?= h($_SESSION['cms06_zip_backup']['sha256']) ?>">
<input type="hidden" name="restore_mode" value="replace">
<label class="admin-field"><span>Vorhandene CMS-Daten vollständig ersetzen</span><input name="confirm_replace" value="" placeholder="ERSETZEN" pattern="ERSETZEN" maxlength="8" autocomplete="off" required></label>
<p class="admin-field-help"><strong>Nur als Wartungsschritt:</strong> Weitere Schreibzugriffe vorher unterbrechen. Das CMS legt vor dem Ersetzen eine geprüfte private Vorher-Sicherung an. Inhalte, Medien, Erweiterungszustand und Rechnerdaten werden ersetzt. Die Administrator-Anmeldung und Passwortdaten des Zielsystems bleiben erhalten.</p>
<div class="admin-form-actions"><button class="admin-button admin-button--danger">Vorhandene Daten ersetzen</button></div>
</form>
</section>
<?php endif; ?>
<?php if ($zipBackupImportResult !== null): ?>
<div class="admin-alert admin-alert--success admin-mt-1" role="status"><span>ZIP-Wiederherstellung abgeschlossen:
<?= (int)$zipBackupImportResult['counts']['content'] ?> Inhalte,
<?= (int)$zipBackupImportResult['counts']['relations'] ?> Beziehungen,
<?= (int)$zipBackupImportResult['counts']['versions'] ?> Fassungen.</span></div>
<?php foreach ($zipBackupImportResult['cleanup_warnings'] ?? [] as $warning): ?>
<div class="admin-alert admin-alert--info admin-mt-1" role="status"><span><?= h($warning) ?></span></div>
<?php endforeach; ?>
<?php endif; ?>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Backup prüfen und wiederherstellen</h2></header>
<div class="admin-card-body">
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php starter_action('validate-backup'); ?>
<label class="admin-field"><span>Backup-Datei hochladen</span><input type="file" name="backup_file" accept=".json,application/json"></label>
<label class="admin-field"><span>Oder Backup-JSON einfügen</span><textarea name="backup_json" rows="8" maxlength="33554432"></textarea></label>
<div class="admin-form-actions"><button class="admin-button">Backup prüfen</button></div>
</form>
<?php if ($backupValidation !== null): ?>
<section class="admin-mt-1" aria-live="polite">
<h3>Prüfergebnis</h3>
<?php if ($backupValidation['valid']): ?>
<div class="admin-alert admin-alert--success"><span>Keine Lücken gefunden. Wiederherstellung ist erst in einem bestätigten leeren Ziel möglich.</span></div>
<?php else: ?>
<ul class="admin-problem-list">
<?php foreach ($backupValidation['problems'] as $problem): ?>
<li><strong><?= h($problem['severity']) ?>:</strong> <?= h($problem['message']) ?> <span class="admin-fix">Abhilfe: <?= h($problem['fixHint']) ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if (($backupValidation['valid'] ?? false) && isset($_SESSION['cms06_backup'])): ?>
<form method="post" class="admin-form admin-mt-1" data-confirm="Das Backup in den ausdrücklich bestätigten leeren Zielspeicher wiederherstellen?">
<?php starter_action('restore-backup'); ?>
<label class="admin-checkbox"><input type="checkbox" name="confirm_empty" value="1" required> Ich bestätige, dass dieser Speicher neu oder leer ist.</label>
<div class="admin-form-actions"><button class="admin-button admin-button--danger">Backup wiederherstellen</button></div>
</form>
<?php endif; ?>
<?php if ($backupImportResult !== null): ?>
<div class="admin-alert admin-alert--success admin-mt-1" role="status"><span>Wiederherstellung abgeschlossen: <?= (int)$backupImportResult['counts']['content'] ?> Inhalte,
<?= (int)$backupImportResult['counts']['relations'] ?> Beziehungen,
<?= (int)$backupImportResult['counts']['versions'] ?> Fassungen.</span></div>
<?php endif; ?>
</div>
</section>
</div>
<?php endif; ?>
</div>
<?php } elseif ($adminSection === 'weiterleitungen') { ?>
<?php
adminPageHeader(
    'Weiterleitungen',
    'CMS-05 · Alte Adressen behalten und auf veröffentlichte Ziele weiterleiten.'
);
?>
<div class="admin-stack" id="cms05">
<section class="admin-card" aria-labelledby="cms05-title">
<header class="admin-card-header"><h2 id="cms05-title">CMS-05 · Alte Adressen behalten</h2></header>
<div class="admin-card-body">
<p class="admin-field-help">Ein Redirect wird nur verwendet, wenn sein Ziel aktuell veröffentlicht und öffentlich sichtbar ist. Ziele dürfen keine weiteren Redirects sein.</p>
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php starter_action('save-redirect'); ?>
<input type="hidden" name="redirect_id" value="<?= (int)filter_var($_GET['redirect'] ?? 0,FILTER_VALIDATE_INT) ?>">
<?php
$editRedirectId = filter_var($_GET['redirect'] ?? null,FILTER_VALIDATE_INT);
$editRedirect = $editRedirectId !== false ? $store->getRedirect($editRedirectId) : null;
?>
<div class="admin-form-grid">
<label class="admin-field"><span>Alter Pfad</span><input name="redirect_old_path" value="<?= h($editRedirect['old_path'] ?? '') ?>" maxlength="255" required></label>
<label class="admin-field"><span>Neuer Pfad oder Zieladresse</span><input name="redirect_new_path" value="<?= h($editRedirect['new_path'] ?? '') ?>" maxlength="255" required></label>
<label class="admin-field"><span>Quelle</span><select name="redirect_source">
<?php foreach (['manual'=>'Manuell','wordpress'=>'WordPress','slug_change'=>'Slug-Änderung'] as $source=>$label): ?>
<option value="<?= h($source) ?>" <?= ($editRedirect['source'] ?? 'manual') === $source ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Redirect speichern</button></div>
</form>
</div>
</section>
<section class="admin-card" aria-labelledby="redirect-list-title">
<header class="admin-card-header"><h2 id="redirect-list-title">Redirect-Liste</h2><span class="admin-badge admin-badge--neutral"><?= count($store->listRedirects()) ?></span></header>
<div class="admin-card-body admin-card-body--flush">
<?php $redirects = $store->listRedirects(); ?>
<?php if ($redirects === []): ?>
<div class="admin-card-body"><?php adminEmptyState('Noch keine Weiterleitungen', 'Lege oben den ersten Redirect an oder importiere eine WordPress-CSV.'); ?></div>
<?php else: ?>
<div class="admin-table-wrap">
<table class="admin-table">
<thead><tr><th scope="col">Alt</th><th scope="col">Neu</th><th scope="col">Status</th><th scope="col">Quelle</th><th scope="col"><span class="admin-sr-only">Aktionen</span></th></tr></thead>
<tbody>
<?php foreach ($redirects as $redirect): ?>
<?php
$slug = \HybridCms\Redirects\targetSlug((string)$redirect['new_path']);
$publicTarget = $slug !== null ? $store->publicPage($slug) : null;
?>
<tr>
<td><code><?= h($redirect['old_path']) ?></code></td>
<td><code><?= h($redirect['new_path']) ?></code></td>
<td><?= $publicTarget !== null ? '<span class="admin-badge admin-badge--success">Ziel öffentlich sichtbar</span>' : '<span class="admin-badge admin-badge--neutral">Ziel nicht öffentlich; kein Redirect</span>' ?></td>
<td class="admin-small admin-muted"><?= h($redirect['source']) ?><br><?= h($redirect['created_at']) ?></td>
<td>
<div class="admin-table-actions">
<a class="admin-button admin-button--ghost" href="admin.php?redirect=<?= (int)$redirect['id'] ?>#cms05">Bearbeiten</a>
<form method="post" data-confirm="Diesen Redirect löschen?">
<?php starter_action('delete-redirect'); ?>
<input type="hidden" name="redirect_id" value="<?= (int)$redirect['id'] ?>">
<button class="admin-button admin-button--danger">Löschen</button>
</form>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>
</section>
<section class="admin-card" aria-labelledby="redirect-import-title">
<header class="admin-card-header"><h2 id="redirect-import-title">WordPress-CSV importieren</h2></header>
<div class="admin-card-body">
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php starter_action('import-redirects'); ?>
<div class="admin-form-grid">
<label class="admin-field"><span>CSV-Datei</span><input type="file" name="redirect_csv_file" accept=".csv,text/csv"></label>
<label class="admin-field admin-field--full"><span>Oder CSV-Inhalt</span><textarea name="redirect_csv" rows="6" maxlength="65536" placeholder="old_path,new_path&#10;/alt-seite,/neue-seite"></textarea></label>
</div>
<div class="admin-form-actions"><button class="admin-button">Importieren</button></div>
</form>
</div>
</section>
</div>
<?php } elseif ($adminSection === 'erweiterungen') { ?>
<?php
$pluginSummary = \HybridCms\Plugins\summary();
$pluginCatalog = \HybridCms\Plugins\loadCatalog();
$pluginInstalled = \HybridCms\Plugins\installedPlugins();
$pluginInstalledIds = array_column($pluginInstalled, 'id');
adminPageHeader(
    'Erweiterungen',
    'Erweiterungen sind geprüfte Daten, kein fremder Code. Jede Fähigkeit füllt einen festen Platz im CMS; beliebiger Fremdcode und Sandboxing bleiben ein eigener, noch nicht umgesetzter Schritt.'
);
?>
<div class="admin-stack" id="plugins">
<section class="admin-card" aria-labelledby="plugins-status-title">
<header class="admin-card-header"><h2 id="plugins-status-title">Status</h2></header>
<div class="admin-card-body">
<div class="admin-backup-stats">
<span><?= (int)$pluginSummary['installed'] ?> installiert</span>
<span><?= (int)$pluginSummary['enabled'] ?> aktiv</span>
<span><?= (int)$pluginSummary['available'] ?> im Katalog verfügbar</span>
</div>
<p class="admin-field-help">Der Katalog liegt in <code>config/plugins/catalog.json</code>. Ein Eintrag gilt nur mit passender Prüfsumme des Manifests. Fehlerhafte oder unbekannte Erweiterungen werden nicht geladen.</p>
<?php if ($pluginSummary['problems'] !== []): ?>
<ul class="admin-problem-list">
<?php foreach ($pluginSummary['problems'] as $problem): ?>
<li><strong>Katalog:</strong> <?= h($problem) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
</section>
<section class="admin-card" aria-labelledby="plugins-installed-title">
<header class="admin-card-header"><h2 id="plugins-installed-title">Installierte Erweiterungen</h2><span class="admin-badge admin-badge--neutral"><?= count($pluginInstalled) ?></span></header>
<div class="admin-card-body admin-card-body--flush">
<?php if ($pluginInstalled === []): ?>
<div class="admin-card-body"><?php adminEmptyState('Noch keine Erweiterung', 'Installiere unten eine Erweiterung aus dem geprüften Katalog.'); ?></div>
<?php else: ?>
<div class="admin-table-wrap">
<table class="admin-table">
<thead><tr><th scope="col">Erweiterung</th><th scope="col">Fähigkeiten</th><th scope="col">Status</th><th scope="col"><span class="admin-sr-only">Aktionen</span></th></tr></thead>
<tbody>
<?php foreach ($pluginInstalled as $plugin): ?>
<tr>
<td><strong><?= h($plugin['manifest']['name']) ?></strong><br><code><?= h($plugin['id']) ?></code> · <?= h($plugin['manifest']['version']) ?></td>
<td class="admin-small"><?php
$labels = array_map(static fn(string $capability): string => \HybridCms\Plugins\CAPABILITIES[$capability]['label'] ?? $capability,
    $plugin['manifest']['capabilities']);
echo h(implode(', ', $labels)); ?></td>
<td><?= $plugin['enabled']
    ? '<span class="admin-badge admin-badge--success">Aktiv</span>'
    : '<span class="admin-badge admin-badge--neutral">Inaktiv</span>' ?></td>
<td>
<div class="admin-table-actions">
<form method="post">
<?php starter_action($plugin['enabled'] ? 'disable-plugin' : 'enable-plugin'); ?>
<input type="hidden" name="plugin_id" value="<?= h($plugin['id']) ?>">
<button class="admin-button"><?= $plugin['enabled'] ? 'Deaktivieren' : 'Aktivieren' ?></button>
</form>
<form method="post" data-confirm="Diese Erweiterung entfernen? Öffentliche Ausgaben ändern sich sofort.">
<?php starter_action('remove-plugin'); ?>
<input type="hidden" name="plugin_id" value="<?= h($plugin['id']) ?>">
<button class="admin-button admin-button--danger">Entfernen</button>
</form>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>
</section>
<section class="admin-card" aria-labelledby="plugins-catalog-title">
<header class="admin-card-header"><h2 id="plugins-catalog-title">Katalog</h2><span class="admin-badge admin-badge--neutral"><?= count($pluginCatalog['entries']) ?></span></header>
<div class="admin-card-body admin-card-body--flush">
<?php if ($pluginCatalog['entries'] === []): ?>
<div class="admin-card-body"><?php adminEmptyState('Kein Katalog', 'Lege config/plugins/catalog.json mit geprüften Einträgen an.'); ?></div>
<?php else: ?>
<div class="admin-table-wrap">
<table class="admin-table">
<thead><tr><th scope="col">Erweiterung</th><th scope="col">Version</th><th scope="col">Quelle</th><th scope="col"><span class="admin-sr-only">Aktionen</span></th></tr></thead>
<tbody>
<?php foreach ($pluginCatalog['entries'] as $entry): ?>
<?php $installed = in_array($entry['id'], $pluginInstalledIds, true); ?>
<tr>
<td><strong><?= h($entry['name']) ?></strong><br><code><?= h($entry['id']) ?></code><?php if ($entry['description'] !== ''): ?><br><span class="admin-small admin-muted"><?= h($entry['description']) ?></span><?php endif; ?></td>
<td><?= h($entry['version']) ?></td>
<td class="admin-small admin-muted"><?= h($entry['author'] !== '' ? $entry['author'] : 'ohne Angabe') ?><?php if ($entry['license'] !== null): ?><br><?= h($entry['license']) ?><?php endif; ?><?php if ($entry['homepage'] !== null): ?><br><a href="<?= h($entry['homepage']) ?>" target="_blank" rel="noopener noreferrer">Projektseite</a><?php endif; ?></td>
<td>
<div class="admin-table-actions">
<form method="post">
<?php starter_action('install-plugin'); ?>
<input type="hidden" name="plugin_id" value="<?= h($entry['id']) ?>">
<input type="hidden" name="plugin_enable" value="1">
<button class="admin-button<?= $installed ? '' : ' admin-button--primary' ?>"><?= $installed ? 'Neu einlesen' : 'Installieren' ?></button>
</form>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>
</section>
</div>
<?php } elseif ($adminSection === 'rechner' && \HybridCms\Calculator\enabled()) { ?>
<?php \HybridCms\AdminCalculator\editor($store, $_GET, $calculatorResult); ?>
<?php } elseif ($adminSection === 'medien') { ?>
<?php \HybridCms\AdminMedia\editor($store, $_GET, $mediaResult); ?>
<?php } elseif ($adminSection === 'struktur') { ?>
<?php
$structuredView = \HybridCms\AdminStructured\viewState($store, $_GET, $structuredResult);
require __DIR__ . '/../app/views/admin-structured.php';
?>
<?php
        }
    adminShellEnd();
} catch (Throwable $error) {
    starterError($error);
}

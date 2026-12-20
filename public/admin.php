<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/accessibility.php';
require_once __DIR__ . '/../app/relations.php';
require_once __DIR__ . '/../app/diff.php';
require_once __DIR__ . '/../app/versions.php';
require_once __DIR__ . '/../app/restore.php';
require_once __DIR__ . '/../app/backup.php';
require_once __DIR__ . '/../app/admin-workspace.php';
starterHeaders(true);

function starter_action(string $action): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

try {
    $store = starterStorage();
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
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
    $structuredForm = null;
    $structuredFormRelations = [];
    $structuredFormId = null;
    $structuredFormVersion = null;
    $versionHistory = [];
    $restoreResult = null;
    $redirectNotice = '';
    $backupValidation = null;
    $backupImportResult = null;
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
                $_SESSION = ['admin'=>true,'last_activity'=>time(),'password_version'=>$version];
                redirect('admin.php');
            } else {
                $error = 'Anmeldung fehlgeschlagen.';
            }
        } elseif ($action === 'logout' && $authenticated) {
            $_SESSION = [];
            session_destroy();
            redirect('admin.php');
        } elseif ($action === 'export-backup' && $authenticated) {
            $options = [
                'contents' => ($_POST['backup_contents'] ?? null) === '1',
                'drafts' => ($_POST['backup_drafts'] ?? null) === '1',
                'versions' => ($_POST['backup_versions'] ?? null) === '1',
                'relations' => ($_POST['backup_relations'] ?? null) === '1',
                'redirects' => ($_POST['backup_redirects'] ?? null) === '1',
                'settings' => true,
            ];
            $backup = \HybridCms\Backup\exportBackup($store, $options);
            $_SESSION['cms06_last_export'] = gmdate('c');
            header('Content-Type: application/json; charset=UTF-8');
            header('Content-Disposition: attachment; filename="hybrid-cms-backup-' . gmdate('Ymd-His') . '.json"');
            header('Cache-Control: no-store');
            echo json_encode($backup, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            exit;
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
                $status = $withdraw ? 'draft' : starterText($_POST,'status',10);
                $id = filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT);
                $version = filter_var($_POST['version'] ?? null,FILTER_VALIDATE_INT);
                if (array_key_exists('body_format', $_POST)) {
                    $body_format = starterText($_POST,'body_format',10);
                } else {
                    $stored = $id !== false && $id > 0 ? $store->editorPage($id) : null;
                    $body_format = $stored['body_format'] ?? 'plain';
                }
                $submitted = compact('id','version','title','slug','excerpt','body','type','status','body_format','withdraw');
                if ($title === '' || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug) ||
                    !in_array($body_format,['plain','structured'],true) || !in_array($type,['page','post','project'],true) || !in_array($status,['draft','published'],true) ||
                    $id === false || $id < 0 || $version === false || $version < 1) {
                    throw new InvalidArgumentException('Bitte Titel, Adresse und Inhaltsdaten prüfen.');
                }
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
        } elseif ($action === 'save-structured' && $authenticated) {
            try {
                $structuredForm = [
                    'type' => starterText($_POST, 'structured_type', 16),
                    'status' => starterText($_POST, 'structured_status', 16),
                    'slug' => starterText($_POST, 'structured_slug', 100),
                    'title' => starterText($_POST, 'structured_title', 180),
                    'summary' => starterText($_POST, 'structured_summary', 1000),
                    'body' => starterText($_POST, 'structured_body', 65536),
                ];
                $structuredFormId = filter_var($_POST['structured_id'] ?? null, FILTER_VALIDATE_INT);
                $structuredFormVersion = filter_var($_POST['structured_version'] ?? null, FILTER_VALIDATE_INT);
                $structuredFormRelations = $_POST['relations'] ?? [];
                if (!is_array($structuredFormRelations) || $structuredFormId === false || $structuredFormId < 0 ||
                    $structuredFormVersion === false || $structuredFormVersion < 0 ||
                    ($structuredFormId === 0 && $structuredFormVersion !== 0) ||
                    ($structuredFormId > 0 && $structuredFormVersion < 1)) {
                    throw new InvalidArgumentException('Bitte Datensatz und Beziehungen prüfen.');
                }
                $structuredFormId = $store->saveStructuredItem(
                    $structuredFormId,
                    $structuredFormVersion,
                    $structuredForm,
                    $structuredFormRelations,
                );
                redirect('admin.php?strukturiert=' . $structuredFormId);
            } catch (InvalidArgumentException $problem) {
                http_response_code(422);
                $error = $problem->getMessage();
            }
        } else {
            http_response_code(403);
            $error = 'Aktion nicht erlaubt.';
        }
    }
    starterPage('Redaktion');
    echo '<h1>Redaktion</h1>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error);
        if ($releaseFromEditor && $releaseReport !== null) {
            echo ' <a href="#freigabecheck" data-admin-focus>Zu den Befunden</a>';
        }
        echo '</p>';
    }
    if ($redirectNotice !== '') {
        echo '<p role="status">' . h($redirectNotice) . '</p>';
    }
    if (!$authenticated) {
        echo '<form method="post" class="starter-form">';
        starter_action('login');
        echo '<label>Passwort<input type="password" name="password" autocomplete="current-password" maxlength="72" required></label><button>Anmelden</button></form>';
    } else {
        adminWorkspaceNavigation($adminSection);
        echo '<script defer src="assets/admin.js"></script>';
        if ($adminSection === 'uebersicht') {
            adminWorkspaceOverview();
        }
        if ($adminSection === 'inhalte') {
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
?>
<h2>Seiten, Beiträge und Projekte</h2>
<p><a href="admin.php?bereich=inhalte#inhalt-bearbeiten">Neuer Entwurf</a></p>
<ul>
<?php foreach ($store->contents(false) as $row): ?>
<li><a href="admin.php?bearbeiten=<?= (int) $row['id'] ?>"><?= h($row['title']) ?></a> (<?= $row['status'] === 'published' ? 'Veröffentlicht' : 'Entwurf' ?>)</li>
<?php endforeach; ?>
</ul>
<?php if ($savedItem !== null): ?>
<?php $versionHistory = $store->listVersions((int)$savedItem['id']); ?>
<details class="version-history" <?= $restoreResult !== null || isset($_GET['version_a'], $_GET['version_b']) ? 'open' : '' ?>>
<summary>Fassungen ansehen und vergleichen</summary>
<section aria-labelledby="version-history-title">
<h2 id="version-history-title">CMS-04 · Fassungshistorie</h2>
<p>Fassungen sind unveränderliche Schnappschüsse. Die Wiederherstellung öffnet nur einen neuen Arbeitsentwurf.</p>
<?php if ($restoreResult !== null): ?>
<p role="alert"><strong>Konflikt:</strong> Zwischenzeitliche Bearbeitungen wurden erkannt und nicht überschrieben. <a href="admin.php?bearbeiten=<?= (int)$savedItem['id'] ?>">Aktuellen Entwurf öffnen</a>.</p>
<?php endif; ?>
<form method="get" class="starter-form" action="admin.php">
<input type="hidden" name="bearbeiten" value="<?= (int)$savedItem['id'] ?>">
<label>Fassung A<select name="version_a">
<?php foreach ($versionHistory as $version): ?>
<option value="<?= (int)$version['id'] ?>" <?= (int)($_GET['version_a'] ?? 0) === (int)$version['id'] ? 'selected' : '' ?>>#<?= (int)$version['version_number'] ?> · <?= h($version['created_at']) ?></option>
<?php endforeach; ?>
</select></label>
<label>Fassung B<select name="version_b">
<?php foreach ($versionHistory as $version): ?>
<option value="<?= (int)$version['id'] ?>" <?= (int)($_GET['version_b'] ?? 0) === (int)$version['id'] ? 'selected' : '' ?>>#<?= (int)$version['version_number'] ?> · <?= h($version['created_at']) ?></option>
<?php endforeach; ?>
</select></label>
<button>Fassungen vergleichen</button>
</form>
<ul class="starter-list">
<?php foreach ($versionHistory as $version): ?>
<li>
<strong>Fassung <?= (int)$version['version_number'] ?></strong>
— <?= h($version['created_at']) ?> — <?= h($version['author'] ?? 'admin') ?><br>
<?= h($version['change_summary']) ?>
<?php if ($version['published']): ?> <strong>Aktuell öffentlich</strong><?php endif; ?>
<form method="post" class="starter-form" data-confirm="Wird als Entwurf übernommen. Die öffentliche Fassung bleibt unverändert.">
<?php starter_action('restore-version'); ?>
<input type="hidden" name="content_id" value="<?= (int)$savedItem['id'] ?>">
<input type="hidden" name="version_id" value="<?= (int)$version['id'] ?>">
<input type="hidden" name="expected_version" value="<?= (int)$savedItem['version'] ?>">
<button>Als Entwurf wiederherstellen</button>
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
        echo '<h3>Vergleich</h3><dl>';
        foreach ($diff['changes'] as $field=>$change) {
            echo '<dt>' . h($field) . '</dt><dd><span class="diff-removed">' . h((string)$change['before']) . '</span><br><span class="diff-added">' . h((string)$change['after']) . '</span></dd>';
        }
        if ($diff['identical']) { echo '<dd>Keine Unterschiede.</dd>'; }
        echo '</dl>';
    }
}
?>
</section>
</details>
<?php endif; ?>
<h2 id="inhalt-bearbeiten"><?= $item['id'] ? 'Inhalt ändern' : 'Inhalt anlegen' ?></h2>
<form method="post" class="starter-form" id="content-editor" rel="noopener">
<?php starter_action('save'); ?>
<input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
<input type="hidden" name="version" value="<?= (int) $item['version'] ?>">
<label>Titel<input name="title" value="<?= h($item['title']) ?>" maxlength="180" required></label>
<label>Adresse (Kleinbuchstaben, Zahlen und Bindestriche)<input name="slug" value="<?= h($item['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required></label>
<label>Kurztext<textarea name="excerpt" maxlength="1000"><?= h($item['excerpt']) ?></textarea></label>
<label>Textformat<select name="body_format" aria-describedby="editor-text-help">
<option value="plain" <?= ($item['body_format'] ?? 'plain') === 'plain' ? 'selected' : '' ?>>Klartext</option>
<option value="structured" <?= ($item['body_format'] ?? 'plain') === 'structured' ? 'selected' : '' ?>>Strukturierter Text</option>
</select></label>
<p id="editor-text-help">Strukturierter Text: <code># Abschnitt</code> (H2), <code>## Unterabschnitt</code> (H3),
<code>[Aussagekräftiger Linktext](https://beispiel.de/themen)</code>.
Bilder als eigene Zeile: <code>![Beschreibung](assets/images/datei.png)</code> oder
<code>!{decorative}(assets/images/datei.png)</code> für rein dekorative Bilder. Kein HTML oder Upload.</p>
<label>Text<textarea id="editor-body" name="body" rows="12" maxlength="65536" aria-describedby="editor-text-help"><?= h($item['body']) ?></textarea></label>
<label>Inhaltstyp<select name="type">
<?php foreach (['page'=>'Seite','post'=>'Beitrag','project'=>'Projekt'] as $value=>$label): ?>
<option value="<?= $value ?>" <?= $item['type']===$value ? 'selected' : '' ?>><?= $label ?></option>
<?php endforeach; ?>
</select></label>
<label>Sichtbarkeit<select name="status"><option value="draft" <?= $item['status']==='draft' ? 'selected' : '' ?>>Entwurf</option><option value="published" <?= $item['status']==='published' ? 'selected' : '' ?>>Veröffentlicht</option></select></label>
<?php if ($savedItem !== null && $savedItem['status'] === 'draft'): ?>
<p><a class="preview-link" href="preview.php?id=<?= (int)$savedItem['id'] ?>&amp;version=<?= (int)$savedItem['version'] ?>" target="_blank" rel="noopener">Gespeicherten Entwurf in der Vorschau öffnen</a></p>
<?php endif; ?>
<button>Speichern</button>
<?php if ((int)($savedItem['published_version_id'] ?? 0) > 0): ?>
<button name="withdraw" value="1" data-confirm="Öffentliche Fassung zurücknehmen? Der Arbeitsentwurf bleibt erhalten.">Veröffentlichung zurücknehmen und als Entwurf speichern</button>
<?php endif; ?>
<button name="editor_check" value="1">Aktuelle Eingaben prüfen, ohne zu speichern</button>
</form>
<div class="starter-form">
  <button type="submit" form="content-editor" formaction="preview.php" formtarget="_blank" formnovalidate name="preview" value="inputs">Aktuelle Eingaben ansehen (neuer Tab)</button>
</div>
<section class="release-check" id="freigabecheck" aria-labelledby="freigabecheck-title">
<h2 id="freigabecheck-title">Freigabecheck: Barrierefreiheit &amp; Vorschau</h2>
<p>Beim Veröffentlichen prüft das CMS die aktuellen Eingaben. Fehler müssen korrigiert werden; Warnungen bitte im Kontext beurteilen. Entwürfe können trotzdem gespeichert werden.</p>
<details <?= !$releaseFromEditor && $releaseReport !== null ? 'open' : '' ?>>
<summary>Separaten HTML-Ausschnitt und manuelle Prüfliste öffnen</summary>
<p>Diese zusätzliche Prüfung dient nur zur Orientierung. Der HTML-Ausschnitt und die Häkchen werden nicht gespeichert und beeinflussen die Freigabe nicht.</p>
<form method="post" class="starter-form">
<?php starter_action('release-check'); ?>
<label>HTML-Ausschnitt<textarea name="release_html" rows="12" maxlength="65536"><?= h($releaseHtml) ?></textarea></label>
<fieldset class="release-manual-tests">
<legend>Manuelle Tests (erst nach tatsächlichem Test markieren)</legend>
<label><input type="checkbox" name="manual_checks[keyboard]" value="done" <?= $manualChecks['keyboard'] ? 'checked' : '' ?>> Tastaturbedienung</label>
<label><input type="checkbox" name="manual_checks[focus]" value="done" <?= $manualChecks['focus'] ? 'checked' : '' ?>> Fokusreihenfolge und sichtbarer Fokus</label>
<label><input type="checkbox" name="manual_checks[mobile]" value="done" <?= $manualChecks['mobile'] ? 'checked' : '' ?>> Mobilansicht</label>
</fieldset>
<button>HTML-Ausschnitt prüfen</button>
</form>
</details>
<?php if ($releaseReport instanceof \HybridCms\Accessibility\Report): ?>
<section class="release-results" aria-labelledby="release-results-title" aria-live="polite">
<h3 id="release-results-title">Automatische Befunde <?= $releaseFromEditor ? 'für die aktuellen Eingaben' : 'für den separaten HTML-Ausschnitt' ?></h3>
<p>Diese Hinweise ersetzen keine manuelle Prüfung und sind keine Konformitätsaussage nach WCAG.</p>
<?php if ($releaseReport->findings === []): ?>
<p>Für die geprüften Merkmale wurden keine automatischen Auffälligkeiten gefunden.</p>
<?php else: ?>
<ul class="release-findings">
<?php foreach ($releaseReport->findings as $finding): ?>
<li>
<span class="release-severity release-severity--<?= h($finding->severity->value) ?>"><?= h(match ($finding->severity) {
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
<ul class="release-images">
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
<div class="release-preview"><?= \HybridCms\Accessibility\renderSafePreview($releaseHtml, $releaseFromEditor ? 1024 * 1024 : 65536) ?></div>
<p>Aktive Inhalte und externe Bildquellen werden in der Vorschau nicht geladen.</p>
</section>
<?php endif; ?>
</section>
<?php } elseif ($adminSection === 'sicherung') { ?>
<section class="backup-admin" id="cms06" aria-labelledby="cms06-title">
<h2 id="cms06-title">CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel</h2>
<p><strong>Aktiver Speicher:</strong> <?= h($store->backupStorageName()) ?></p>
<?php $backupStatus = $store->backupStatus(); ?>
<?php if (!($backupStatus['available'] ?? true)): ?>
<p role="status"><?= h($backupStatus['reason']) ?></p>
<?php else: ?>
<p>Letzter Export: <?= h(is_string($_SESSION['cms06_last_export'] ?? null) ? $_SESSION['cms06_last_export'] : 'in dieser Sitzung noch keiner') ?></p>
<p>Datensätze: <?= (int)$backupStatus['counts']['content'] ?> Inhalte,
<?= (int)$backupStatus['counts']['structured_content'] ?> strukturierte Datensätze,
<?= (int)$backupStatus['counts']['relations'] ?> Beziehungen,
<?= (int)$backupStatus['counts']['versions'] ?> Fassungen,
<?= (int)$backupStatus['counts']['redirects'] ?> Redirects.</p>
<p>Status-Verteilung: Entwürfe <?= (int)$backupStatus['status']['draft'] ?> ·
Veröffentlicht <?= (int)$backupStatus['status']['published'] ?> ·
Zurückgezogen <?= (int)$backupStatus['status']['withdrawn'] ?>.</p>
<p class="backup-warning">Ein Export ist eine Sicherung. Eine Wiederherstellung erfolgt nur in eine neue oder ausdrücklich leere Instanz. Das Original bleibt unangetastet; es gibt keinen stillen Speicher-Fallback.</p>
<h3>Sicherung exportieren</h3>
<form method="post" class="starter-form">
<?php starter_action('export-backup'); ?>
<fieldset>
<legend>Sicherungsumfang</legend>
<label><input type="checkbox" name="backup_contents" value="1" checked> Beiträge, Projekte und Seiten</label>
<label><input type="checkbox" name="backup_drafts" value="1" checked> Private Inhalte und Arbeitsentwürfe</label>
<label><input type="checkbox" name="backup_versions" value="1" checked> Fassungsverlauf (mit privaten Inhalten)</label>
<label><input type="checkbox" name="backup_relations" value="1" checked> Strukturierte Inhalte und Beziehungen</label>
<label><input type="checkbox" name="backup_redirects" value="1" checked> CMS-05-Redirects</label>
</fieldset>
<p>Ohne private Inhalte werden nur aktuell öffentliche Inhalte und ihre öffentlichen Fassungen gesichert. Ohne Fassungsverlauf bleiben die für Veröffentlichung und Arbeitsentwürfe nötigen Fassungen erhalten. Zugangsdaten und Passwort-Hashes sind nie Teil der Datei.</p>
<button>Backup-Datei herunterladen</button>
</form>
<h3>Backup prüfen und wiederherstellen</h3>
<form method="post" class="starter-form" enctype="multipart/form-data">
<?php starter_action('validate-backup'); ?>
<label>Backup-Datei hochladen<input type="file" name="backup_file" accept=".json,application/json"></label>
<label>Oder Backup-JSON einfügen<textarea name="backup_json" rows="8" maxlength="33554432"></textarea></label>
<button>Backup prüfen</button>
</form>
<?php if ($backupValidation !== null): ?>
<section aria-live="polite">
<h4>Prüfergebnis</h4>
<?php if ($backupValidation['valid']): ?>
<p>Keine Lücken gefunden. Wiederherstellung ist erst in einem bestätigten leeren Ziel möglich.</p>
<?php else: ?>
<ul>
<?php foreach ($backupValidation['problems'] as $problem): ?>
<li><strong><?= h($problem['severity']) ?>:</strong> <?= h($problem['message']) ?> <span>Abhilfe: <?= h($problem['fixHint']) ?></span></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if (($backupValidation['valid'] ?? false) && isset($_SESSION['cms06_backup'])): ?>
<form method="post" class="starter-form" data-confirm="Das Backup in den ausdrücklich bestätigten leeren Zielspeicher wiederherstellen?">
<?php starter_action('restore-backup'); ?>
<label><input type="checkbox" name="confirm_empty" value="1" required> Ich bestätige, dass dieser Speicher neu oder leer ist.</label>
<button>Backup wiederherstellen</button>
</form>
<?php endif; ?>
<?php if ($backupImportResult !== null): ?>
<p role="status">Wiederherstellung abgeschlossen: <?= (int)$backupImportResult['counts']['content'] ?> Inhalte,
<?= (int)$backupImportResult['counts']['relations'] ?> Beziehungen,
<?= (int)$backupImportResult['counts']['versions'] ?> Fassungen.</p>
<?php endif; ?>
<?php endif; ?>
</section>
<?php } elseif ($adminSection === 'weiterleitungen') { ?>
<section class="redirect-admin" id="cms05" aria-labelledby="cms05-title">
<h2 id="cms05-title">CMS-05 · Alte Adressen behalten</h2>
<p>Ein Redirect wird nur verwendet, wenn sein Ziel aktuell veröffentlicht und öffentlich sichtbar ist. Ziele dürfen keine weiteren Redirects sein.</p>
<h3>Redirect anlegen oder bearbeiten</h3>
<form method="post" class="starter-form" enctype="multipart/form-data">
<?php starter_action('save-redirect'); ?>
<input type="hidden" name="redirect_id" value="<?= (int)filter_var($_GET['redirect'] ?? 0,FILTER_VALIDATE_INT) ?>">
<?php
$editRedirectId = filter_var($_GET['redirect'] ?? null,FILTER_VALIDATE_INT);
$editRedirect = $editRedirectId !== false ? $store->getRedirect($editRedirectId) : null;
?>
<label>Alter Pfad<input name="redirect_old_path" value="<?= h($editRedirect['old_path'] ?? '') ?>" maxlength="255" required></label>
<label>Neuer Pfad oder Zieladresse<input name="redirect_new_path" value="<?= h($editRedirect['new_path'] ?? '') ?>" maxlength="255" required></label>
<label>Quelle<select name="redirect_source">
<?php foreach (['manual'=>'Manuell','wordpress'=>'WordPress','slug_change'=>'Slug-Änderung'] as $source=>$label): ?>
<option value="<?= h($source) ?>" <?= ($editRedirect['source'] ?? 'manual') === $source ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
<button>Redirect speichern</button>
</form>
<h3>Redirect-Liste</h3>
<ul class="starter-list">
<?php foreach ($store->listRedirects() as $redirect): ?>
<?php
$slug = \HybridCms\Redirects\targetSlug((string)$redirect['new_path']);
$publicTarget = $slug !== null ? $store->publicPage($slug) : null;
?>
<li>
<code><?= h($redirect['old_path']) ?></code> → <code><?= h($redirect['new_path']) ?></code>
<br>Quelle: <?= h($redirect['source']) ?> · <?= h($redirect['created_at']) ?>
<br><strong><?= $publicTarget !== null ? 'Ziel öffentlich sichtbar' : 'Ziel nicht öffentlich; kein Redirect' ?></strong>
<a href="admin.php?redirect=<?= (int)$redirect['id'] ?>#cms05">Bearbeiten</a>
<form method="post" class="starter-form">
<?php starter_action('delete-redirect'); ?>
<input type="hidden" name="redirect_id" value="<?= (int)$redirect['id'] ?>">
<button>Löschen</button>
</form>
</li>
<?php endforeach; ?>
</ul>
<h3>WordPress-CSV importieren</h3>
<form method="post" class="starter-form" enctype="multipart/form-data">
<?php starter_action('import-redirects'); ?>
<label>CSV-Datei<input type="file" name="redirect_csv_file" accept=".csv,text/csv"></label>
<label>Oder CSV-Inhalt<textarea name="redirect_csv" rows="6" maxlength="65536" placeholder="old_path,new_path&#10;/alt-seite,/neue-seite"></textarea></label>
<button>Importieren</button>
</form>
</section>
<?php } elseif ($adminSection === 'struktur') { ?>
<section class="structured-editor" id="cms03" aria-labelledby="cms03-title">
<h2 id="cms03-title">CMS-03 · Typen, Themen und Beziehungen</h2>
<p>Verknüpfungen speichern ausschließlich Datensatz-IDs. Zurückgezogene Ziele bleiben hier sichtbar und werden in öffentlichen Abrufen ausgeblendet.</p>
<p><a href="admin.php?strukturiert=0">Neuen strukturierten Datensatz anlegen</a></p>
<h3>Strukturierte Datensätze</h3>
<?php $structuredItems = $store->structuredItems(false); ?>
<?php if ($structuredItems === []): ?>
<p>Noch keine strukturierten Datensätze angelegt.</p>
<?php else: ?>
<ul class="starter-list">
<?php foreach ($structuredItems as $structuredItem): ?>
<li><a href="admin.php?strukturiert=<?= $structuredItem->id ?>"><?= h($structuredItem->title) ?></a>
(<?= h($structuredItem->type->value) ?> · <?= h(match ($structuredItem->status) {
    \HybridCms\Content\ContentStatus::published => 'Veröffentlicht',
    \HybridCms\Content\ContentStatus::withdrawn => 'Zurückgezogen',
    \HybridCms\Content\ContentStatus::draft => 'Entwurf',
}) ?>)
<?php $editorEdges = \HybridCms\Content\getEditorRelations($structuredItem->id); ?>
<?php if ($editorEdges): ?><ul>
<?php foreach ($editorEdges as $editorEdge): ?>
<li><?= h($editorEdge['relation']->type->value) ?> →
<?php if ($editorEdge['item'] === null): ?>fehlender Datensatz
<?php else: ?>
<?= h($editorEdge['item']->title) ?>
(<?= h($editorEdge['item']->type->value) ?> · <?= h($editorEdge['item']->status->value) ?>)
<?php if ($editorEdge['item']->status === \HybridCms\Content\ContentStatus::withdrawn): ?>
<strong>Hinweis: verknüpfter Datensatz ist zurückgezogen.</strong>
<?php endif; ?>
<?php endif; ?>
</li>
<?php endforeach; ?>
</ul><?php endif; ?>
</li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<?php
$requestedStructuredId = filter_var($_GET['strukturiert'] ?? null, FILTER_VALIDATE_INT);
$requestedStructuredId = $structuredFormId ?? ($requestedStructuredId === false ? null : $requestedStructuredId);
$selectedStructured = $requestedStructuredId !== null && $requestedStructuredId > 0
    ? $store->structuredItem($requestedStructuredId, false) : null;
$structuredValues = $structuredForm ?? ($selectedStructured?->toArray() ?? [
    'type' => 'service', 'status' => 'draft', 'slug' => '', 'title' => '', 'summary' => '', 'body' => '',
]);
$selectedStructuredId = $requestedStructuredId ?? 0;
$selectedStructuredVersion = $structuredFormVersion ?? ($selectedStructured?->version ?? 0);
$selectedEdges = $selectedStructuredId > 0 ? \HybridCms\Content\getEditorRelations($selectedStructuredId) : [];
$selectedIds = [];
foreach ($selectedEdges as $editorEdge) {
    $selectedIds[$editorEdge['relation']->type->value][] = $editorEdge['relation']->targetId;
}
$relationTargets = [
    'belongsTo' => [\HybridCms\Content\StructuredType::topic],
    'references' => [\HybridCms\Content\StructuredType::reference],
    'partOf' => [\HybridCms\Content\StructuredType::project, \HybridCms\Content\StructuredType::chapter],
    'cites' => [\HybridCms\Content\StructuredType::source],
    'relatedTo' => \HybridCms\Content\StructuredType::cases(),
];
?>
<h3><?= $selectedStructuredId > 0 ? 'Strukturierten Datensatz ändern' : 'Strukturierten Datensatz anlegen' ?></h3>
<form method="post" class="starter-form">
<?php starter_action('save-structured'); ?>
<input type="hidden" name="structured_id" value="<?= $selectedStructuredId ?>">
<input type="hidden" name="structured_version" value="<?= $selectedStructuredVersion ?>">
<label>Titel<input name="structured_title" value="<?= h($structuredValues['title']) ?>" maxlength="180" required></label>
<label>Adresse<input name="structured_slug" value="<?= h($structuredValues['slug']) ?>" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" required <?= $selectedStructuredId > 0 ? 'readonly' : '' ?>></label>
<label>Kurzbeschreibung<textarea name="structured_summary" maxlength="1000"><?= h($structuredValues['summary']) ?></textarea></label>
<label>Text<textarea name="structured_body" rows="10" maxlength="65536"><?= h($structuredValues['body']) ?></textarea></label>
<label>Typ<select name="structured_type">
<?php foreach (\HybridCms\Content\StructuredType::cases() as $option): ?>
<option value="<?= h($option->value) ?>" <?= $structuredValues['type'] === $option->value ? 'selected' : '' ?>><?= h(ucfirst($option->value)) ?></option>
<?php endforeach; ?>
</select></label>
<label>Status<select name="structured_status">
<?php foreach (\HybridCms\Content\ContentStatus::cases() as $option): ?>
<option value="<?= h($option->value) ?>" <?= $structuredValues['status'] === $option->value ? 'selected' : '' ?>><?= h(match ($option) {
    \HybridCms\Content\ContentStatus::published => 'Veröffentlicht',
    \HybridCms\Content\ContentStatus::withdrawn => 'Zurückgezogen',
    \HybridCms\Content\ContentStatus::draft => 'Entwurf',
}) ?></option>
<?php endforeach; ?>
</select></label>
<h4>Beziehungen (Ziele bleiben IDs, keine Textkopien)</h4>
<?php foreach ($relationTargets as $relationName => $allowedTypes): ?>
<fieldset class="relation-picker">
<legend><?= h($relationName) ?></legend>
<?php
$options = array_values(array_filter(
    $structuredItems,
    static fn(\HybridCms\Content\StructuredItem $candidate): bool =>
        $candidate->id !== $selectedStructuredId && in_array($candidate->type, $allowedTypes, true),
));
?>
<?php if ($options === []): ?><p>Keine passenden Ziele vorhanden.</p><?php else: ?>
<?php foreach ($options as $option): ?>
<label class="relation-option"><input type="checkbox" name="relations[<?= h($relationName) ?>][]" value="<?= $option->id ?>"
<?= in_array($option->id, $selectedIds[$relationName] ?? [], true) ? 'checked' : '' ?>>
<?= h($option->title) ?> (<?= h($option->type->value) ?> · <?= h($option->status->value) ?>)
<?php if ($option->status === \HybridCms\Content\ContentStatus::withdrawn): ?>
<strong>Zurückgezogen – bleibt im Editor sichtbar, wird öffentlich ausgefiltert.</strong>
<?php endif; ?>
</label>
<?php endforeach; ?>
<?php endif; ?>
</fieldset>
<?php endforeach; ?>
<button>Strukturierten Datensatz speichern</button>
</form>
</section>
<?php
        }
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-trash.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor'], true)) {
        http_response_code(403);
        exit('Dieser Bereich ist der Redaktion vorbehalten.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }
    checkCsrf();
    $selected = $_POST['content'] ?? null;
    $action = $_POST['action'] ?? null;
    $language = $_POST['language'] ?? '';
    if (!in_array($action, ['publish', 'repair-headings', 'language', 'archive', 'trash'], true) || ($_POST['confirm'] ?? null) !== '1'
        || !is_string($language) || ($action === 'language' && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)
        || !is_array($selected) || !array_is_list($selected) || count($selected) < 1 || count($selected) > 100) {
        http_response_code(400);
        exit('Aktion, Auswahl, Sprache oder Bestätigung ist ungültig.');
    }
    if (in_array($action, ['archive', 'trash'], true) && $user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Archivieren und Löschen sind Admins vorbehalten.');
    }
    $items = [];
    foreach ($selected as $value) {
        if (!is_string($value) || preg_match('/\A([a-f0-9]{32}):([1-9][0-9]{0,9})\z/D', $value, $parts) !== 1
            || (int) $parts[2] > 2147483646 || isset($items[$parts[1]])) {
            http_response_code(400);
            exit('Die Inhaltsauswahl ist ungültig oder enthält doppelte Inhalte.');
        }
        $items[$parts[1]] = (int) $parts[2];
    }
    $results = [];
    $uncertain = false;
    foreach ($items as $contentId => $versionNo) {
        try {
            if ($action === 'publish') {
                splitPublishDraft($contentId, $user['user_id'], $versionNo);
                $status = 'Veröffentlicht';
            } elseif ($action === 'repair-headings') {
                require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
                    . DIRECTORY_SEPARATOR . 'split-release-check.php';
                $newVersion = splitRepairFlatHeadingDraft($contentId, $versionNo, $user['user_id']);
                $status = 'Überschriften korrigiert; neue Entwurfsfassung ' . $newVersion;
            } elseif ($action === 'language') {
                $newVersion = splitChangeDraftLanguage($contentId, $versionNo, $language, $user['user_id']);
                $status = 'Sprache zugewiesen; neue Entwurfsfassung ' . $newVersion;
            } elseif ($action === 'archive') {
                $newVersion = splitArchiveContent($contentId, $versionNo, $user['user_id']);
                $status = 'Archiviert; neue Fassung ' . $newVersion;
            } else {
                splitSetContentTrash($contentId, $versionNo, $user['user_id'], true);
                $status = 'In den Papierkorb verschoben';
            }
            $results[] = ['id' => $contentId, 'status' => $status];
        } catch (InvalidArgumentException $exception) {
            $results[] = ['id' => $contentId, 'status' => ($action === 'publish' ? 'Nicht veröffentlicht: ' : 'Nicht geändert: ')
                . $exception->getMessage()];
        } catch (Throwable $exception) {
            error_log('Inhaltsmassenaktion bei ' . $contentId . ' nicht bestätigt: ' . $exception->getMessage());
            $results[] = ['id' => $contentId, 'status' => 'Ergebnis nicht bestätigt; Inhalt und Audit prüfen.'];
            $uncertain = true;
            break;
        }
    }
    if ($uncertain) {
        http_response_code(503);
    }
    $title = match ($action) {
        'publish' => 'Massenveröffentlichung',
        'repair-headings' => 'Überschriften korrigieren',
        'language' => 'Sprache zuweisen',
        'archive' => 'Inhalte archivieren',
        'trash' => 'Inhalte löschen',
    };
    splitHtmlStart($site, $title, true);
    echo '<h1>' . h($title) . '</h1><p>Jede bearbeitete Fassung wurde einzeln geprüft. '
        . 'Bereits ausgeführte Änderungen werden bei einem Fehler nicht zurückgenommen.</p><ul>';
    foreach ($results as $result) {
        echo '<li><a href="' . ($action === 'trash' ? 'admin-content-trash.php' : 'admin.php?'
            . ($action === 'archive' ? 'versionen=' : 'bearbeiten=') . rawurlencode($result['id'])) . '">'
            . h($result['id']) . '</a> · ' . h($result['status']) . '</li>';
    }
    echo '</ul>';
    if ($uncertain) {
        echo '<p role="alert">Der Vorgang wurde wegen eines Fehlers gestoppt. '
            . 'Nicht aufgeführte Inhalte wurden nicht bearbeitet. Bitte den tatsächlichen Stand vor einer Wiederholung prüfen.</p>';
    }
    echo '<p><a href="admin-content.php">Zur Inhaltsliste</a></p>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

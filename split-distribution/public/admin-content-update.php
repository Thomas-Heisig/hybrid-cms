<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-update.php';

try {
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Inhaltspakete prüfen oder übernehmen.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $error = '';
    $entries = null;
    $result = null;
    $encoded = '';
    $generation = '';
    $source = null;
    $sourceError = '';
    try {
        $source = splitContentUpdateSource();
    } catch (InvalidArgumentException | \HybridCms\ContentUpdate\ContentUpdateException $exception) {
        $sourceError = $exception->getMessage();
    }
    if ($method === 'POST') {
        checkCsrf();
        try {
            $action = $_POST['action'] ?? null;
            if ($action === 'prepare' || $action === 'prepare-github') {
                if ($action === 'prepare-github') {
                    $expected = $_POST['expected_source'] ?? null;
                    if ($source === null || !is_string($expected)
                        || !hash_equals(hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)), $expected)) {
                        throw new InvalidArgumentException('Die GitHub-Quelle wurde geändert oder ist nicht konfiguriert.');
                    }
                    $bytes = \HybridCms\ContentUpdate\pull($source);
                } else {
                    $upload = $_FILES['package'] ?? null;
                    if (!is_array($upload) || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
                        || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
                        || !is_int($upload['size'] ?? null) || $upload['size'] < 1
                        || $upload['size'] > \HybridCms\ContentUpdate\MAX_BYTES) {
                        throw new InvalidArgumentException('Das JSON-Paket fehlt oder ist größer als 1 MiB.');
                    }
                    $bytes = file_get_contents($upload['tmp_name'], false, null, 0, \HybridCms\ContentUpdate\MAX_BYTES + 1);
                    if (!is_string($bytes) || strlen($bytes) !== $upload['size']) {
                        throw new InvalidArgumentException('Das JSON-Paket konnte nicht vollständig gelesen werden.');
                    }
                }
                $entries = splitContentUpdateEntries($bytes, splitContentDatabase(), $site['site_id']);
                $encoded = base64_encode($bytes);
                $generation = bin2hex(random_bytes(16));
                $_SESSION['split_content_update'] = ['generation' => $generation,
                    'digest' => hash('sha256', $bytes), 'expires' => time() + 900];
            } elseif ($action === 'apply') {
                $stage = $_SESSION['split_content_update'] ?? null;
                $encoded = $_POST['package'] ?? null;
                $generation = $_POST['generation'] ?? null;
                if (!is_array($stage) || !is_string($encoded)
                    || strlen($encoded) > 4 * (int) ceil(\HybridCms\ContentUpdate\MAX_BYTES / 3)
                    || !is_string($generation) || !is_string($stage['generation'] ?? null)
                    || !hash_equals($stage['generation'], $generation)
                    || !is_string($stage['digest'] ?? null) || !is_int($stage['expires'] ?? null)
                    || $stage['expires'] < time() || ($_POST['confirm'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Die Paketprüfung ist abgelaufen oder die Bestätigung fehlt.');
                }
                $bytes = base64_decode($encoded, true);
                if (!is_string($bytes) || !hash_equals($stage['digest'], hash('sha256', $bytes))) {
                    throw new InvalidArgumentException('Das Paket weicht vom geprüften Stand ab.');
                }
                $result = splitApplyContentUpdate($bytes, $user['user_id']);
                unset($_SESSION['split_content_update']);
                $encoded = '';
            } else {
                throw new InvalidArgumentException('Die angeforderte Aktion ist unbekannt.');
            }
        } catch (InvalidArgumentException | \HybridCms\ContentUpdate\ContentUpdateException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    splitHtmlStart($site, 'Inhaltspakete importieren', true);
    if (is_file(ROOT . '/public/admin-git-editorial.php') && !is_link(ROOT . '/public/admin-git-editorial.php')) {
        echo '<p><a href="admin-git-editorial.php">Optionale Git-Redaktion: veröffentlichte Texte exportieren und Änderungen feldgenau vergleichen</a></p>';
    }
    if (is_file(ROOT . '/public/admin-content-sync.php') && !is_link(ROOT . '/public/admin-content-sync.php')) {
        echo '<p><a href="admin-content-sync.php">Gezielter Abgleich bestehender Inhalte und Altadressen zwischen Installationen</a></p>';
    }
    echo '<h1>Inhaltspakete importieren</h1><p>JSON-Pakete zunächst prüfen. Nach Bestätigung werden nur freie Adressen '
        . 'als Entwürfe angelegt. Bestehende Inhalte und alte Weiterleitungen werden nicht überschrieben; '
        . 'es wird nichts veröffentlicht. Nur der ausdrücklich gestartete GitHub-Abruf kontaktiert einen externen Dienst.</p>'
        . '<p class="admin-process-steps"><strong>1.</strong> Paket auswählen und prüfen <span aria-hidden="true">→</span> '
        . '<strong>2.</strong> Ergebnisse kontrollieren <span aria-hidden="true">→</span> <strong>3.</strong> Übernahme bestätigen</p>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    echo '<form method="post" enctype="multipart/form-data">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="prepare">'
        . '<label for="update-package">JSON-Inhaltspaket (höchstens 1 MiB)</label>'
        . '<input id="update-package" type="file" name="package" accept="application/json,.json" required>'
        . '<button>Nur prüfen</button></form>';
    if ($sourceError !== '') {
        echo '<p role="alert">GitHub-Quelle: ' . h($sourceError) . '</p>';
    } elseif ($source === null) {
        echo '<details class="admin-compact-create"><summary>Optionale GitHub-Quelle</summary>'
            . '<p>Für einen optionalen GitHub-Abruf ist keine private Quelle konfiguriert.</p></details>';
    } else {
        echo '<details class="admin-compact-create"><summary>Freigegebene GitHub-Quelle</summary><p>Repository: ' . h($source['repository'])
            . '<br>Commit: <code>' . h($source['commit']) . '</code><br>Datei: <code>' . h($source['path'])
            . '</code><br>SHA-256: <code>' . h($source['sha256']) . '</code></p>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="prepare-github">'
            . '<input type="hidden" name="expected_source" value="'
            . h(hash('sha256', json_encode($source, JSON_THROW_ON_ERROR))) . '">'
            . '<button>GitHub-Paket abrufen und prüfen</button></form></details>';
    }
    if (is_array($entries)) {
        $reserved = splitContentUpdateReservedSlugs(splitContentDatabase(), $site['site_id']);
        echo '<section><h2>Geprüftes Paket</h2><p>Die Adressen werden bei der Übernahme erneut geprüft. '
            . 'Die Prüfung gilt 15 Minuten und wird nicht gespeichert.</p><ul data-cms-paginate>';
        foreach ($entries as $entry) {
            echo '<li>' . h($entry['title']) . ' · <code>' . h($entry['slug']) . '</code> · '
                . (isset($reserved[$entry['slug']]) ? 'bereits belegt – wird übersprungen' : 'derzeit frei')
                . '<details><summary>Inhalt prüfen</summary><p>Typ: ' . h($entry['type'])
                . ' · Format: ' . h($entry['body_format']) . '</p><h3>Kurztext</h3><pre>'
                . h($entry['excerpt']) . '</pre><h3>Text</h3><pre>' . h($entry['body'])
                . '</pre></details></li>';
        }
        echo '</ul><form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="apply">'
            . '<input type="hidden" name="generation" value="' . h($generation) . '">'
            . '<input type="hidden" name="package" value="' . h($encoded) . '">'
            . '<label><input type="checkbox" name="confirm" value="1" required> '
            . 'Ich habe das Paket geprüft und möchte freie Adressen als Entwürfe übernehmen.</label>'
            . '<button>Geprüftes Paket übernehmen</button></form></section>';
    }
    if (is_array($result)) {
        echo '<section><h2>Übernahme abgeschlossen</h2><p>' . count($result['created']) . ' Entwürfe angelegt; '
            . count($result['skipped']) . ' belegte Adressen übersprungen.</p>';
        if (!$result['report_saved']) {
            echo '<p role="alert">Die Entwürfe wurden übernommen, aber der dauerhafte Bericht konnte '
                . 'nicht gespeichert werden. Bitte Auditprotokoll und Server-Log prüfen.</p>';
        }
        echo '<ul>';
        foreach ($result['created'] as $slug) {
            echo '<li>Angelegt: ' . h($slug) . '</li>';
        }
        foreach ($result['skipped'] as $slug) {
            echo '<li>Übersprungen: ' . h($slug) . '</li>';
        }
        echo '</ul><p><a href="admin.php#inhalte">Zur Inhaltsübersicht</a></p></section>';
    }
    $lastReport = is_array($result) && !$result['report_saved'] ? null : splitLastContentUpdateReport();
    if ($lastReport !== null) {
        echo '<details class="admin-compact-create"><summary>Letzter gespeicherter Übernahmebericht</summary><p>'
            . h($lastReport['created_at']) . ' · SHA-256: <code>' . h($lastReport['digest'])
            . '</code></p><p>' . $lastReport['created_count'] . ' angelegt; '
            . $lastReport['skipped_count'] . ' übersprungen.</p>';
        if ($lastReport['created'] === null) {
            echo '<p>Für diesen älteren Bericht wurden keine einzelnen Adressen gespeichert.</p>';
        } else {
            echo '<details><summary>Adressen einsehen</summary><ul>';
            foreach (['created' => 'Angelegt', 'skipped' => 'Übersprungen'] as $key => $label) {
                foreach ($lastReport[$key] as $slug) {
                    echo '<li>' . h($label . ': ' . $slug) . '</li>';
                }
            }
            echo '</ul></details>';
        }
        echo '</details>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

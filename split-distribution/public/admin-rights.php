<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-rights-requests.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Dieser Bereich ist Admins vorbehalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        try {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $revision = $_POST['revision'] ?? null;
            if ($id === false || !is_string($revision)) {
                throw new InvalidArgumentException('Die Rechteanfrage ist ungültig.');
            }
            splitUpdateRightsRequest($id, $revision, $_POST, $user['user_id']);
            redirect('admin-rights.php?saved=1');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $state = splitRightsRead();
    splitHtmlStart($site, 'Rechteanfragen', true);
    echo '<h1>Rechteanfragen</h1><p>Private historische Nachweise; Änderungen bewirken keine Medienfreigabe. '
        . 'Alte Mediennummern und Beitragsadressen müssen ausdrücklich zugeordnet werden.</p>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<p role="status">Rechtenachweis gespeichert. Eine Medienfreigabe erfolgt dadurch nicht.</p>';
    }
    if ($state === null) {
        echo '<p>Es wurde noch kein Rechtebestand importiert. Der Import erfolgt einmalig über '
            . '<code>core/bin/import-legacy-rights.php</code>.</p>';
    } elseif ($state['requests'] === []) {
        echo '<p>Keine Rechteanfragen vorhanden.</p>';
    } else {
        $labels = [
            'pending' => 'Ausstehend', 'requested' => 'Anfrage versendet', 'confirmed' => 'Bestätigt',
            'denied' => 'Abgelehnt', 'not_needed' => 'Keine Anfrage erforderlich',
        ];
        echo '<p>' . count($state['requests']) . ' Rechteanfragen.</p>'
            . '<div class="admin-compact-list" data-cms-paginate data-cms-page-size="10">';
        foreach (array_reverse($state['requests']) as $entry) {
            echo '<details class="admin-compact-item"><summary><span><strong>' . h($entry['subject'])
                . '</strong><small>' . h($entry['owner']) . ' · Anfrage ' . (int) $entry['id']
                . '</small></span><span class="admin-compact-badge">' . h($labels[$entry['status']]) . '</span></summary>'
                . '<div class="admin-compact-body"><dl>';
            foreach (['owner' => 'Rechteinhaber', 'request_type' => 'Art', 'source_url' => 'Quelle',
                'article_slug' => 'Alte Beitragsadresse'] as $key => $label) {
                echo '<dt>' . h($label) . '</dt><dd>' . h($entry[$key]) . '</dd>';
            }
            echo '<dt>Alte Mediennummer</dt><dd>' . $entry['media_id'] . '</dd></dl>'
                . '<p><a href="admin-media.php?q=' . $entry['media_id'] . '">Alte Mediennummer suchen</a> · '
                . '<a href="admin.php?suche=' . rawurlencode($entry['article_slug']) . '">Alte Beitragsadresse suchen</a>';
            if (($entry['linked_content_id'] ?? '') !== '') {
                echo ' · <a href="admin.php?bearbeiten=' . h($entry['linked_content_id']) . '">Zugeordneten Inhalt öffnen</a>';
            }
            if (($entry['linked_media_id'] ?? '') !== '') {
                echo ' · <a href="admin-media.php?q=' . h($entry['linked_media_id']) . '">Zugeordnetes Medium suchen</a>';
            }
            echo '</p><form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="id" value="' . $entry['id'] . '">'
                . '<input type="hidden" name="revision" value="' . h(splitRightsRevision($entry)) . '">'
                . '<div class="cms-form-tabs" data-cms-tabs="Rechtenachweis"><div data-cms-tab="Prüfung">'
                . '<label>Status <select name="status">';
            foreach ($labels as $key => $label) {
                echo '<option value="' . h($key) . '"' . ($entry['status'] === $key ? ' selected' : '')
                    . '>' . h($label) . '</option>';
            }
            echo '</select></label>';
            foreach (['confirmation' => 'Bestätigung / Referenz', 'scope' => 'Nutzungsumfang', 'notes' => 'Interne Notizen'] as $key => $label) {
                echo '<label>' . h($label) . ' <textarea name="' . h($key) . '" maxlength="4000">'
                    . h($entry[$key]) . '</textarea></label>';
            }
            echo '<label>Bestätigungsdatum <input type="date" name="confirmation_date" value="'
                . h($entry['confirmation_date']) . '"></label></div><div data-cms-tab="Zuordnung">'
                . '<label>Inhalts-ID <input name="linked_content_id" maxlength="32" value="'
                . h($entry['linked_content_id'] ?? '') . '"></label>'
                . '<label>Medien-ID <input name="linked_media_id" maxlength="32" value="'
                . h($entry['linked_media_id'] ?? '') . '"></label></div></div>'
                . '<button>Rechtenachweis speichern</button></form></div></details>';
        }
        echo '</div>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

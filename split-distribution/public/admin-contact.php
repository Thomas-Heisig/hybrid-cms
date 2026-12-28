<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-contact.php';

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
            $action = $_POST['action'] ?? null;
            if ($action === 'settings') {
                $enabled = $_POST['enabled'] ?? null;
                $expected = $_POST['expected'] ?? null;
                if (!in_array($enabled, ['0', '1'], true) || !in_array($expected, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Die Kontakteinstellung ist ungültig.');
                }
                splitContactSetEnabled($enabled === '1', $expected === '1', $user['user_id']);
            } elseif ($action === 'delete') {
                $messageId = $_POST['message_id'] ?? null;
                $database = splitContactDatabase(false);
                if (!is_string($messageId) || ($_POST['confirm'] ?? null) !== '1' || $database === null) {
                    throw new InvalidArgumentException('Bitte die Löschung ausdrücklich bestätigen.');
                }
                splitContactDelete($database, $site['site_id'], $messageId, $user['user_id']);
            } else {
                throw new InvalidArgumentException('Die Kontaktaktion ist ungültig.');
            }
            redirect('admin-contact.php' . ($action === 'settings' ? '#kontakt-einstellungen' : '#kontakt-nachrichten'));
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $database = splitContactDatabase(false);
    $enabled = splitContactEnabled($database, $site['site_id']);
    $messages = $database === null ? [] : splitContactMessages($database, $site['site_id'], $user['user_id']);
    splitHtmlStart($site, 'Kontakt-Eingang', true);
    echo '<header class="contact-page-header"><div><h1>Kontakt-Eingang</h1>'
        . '<p>Private Nachrichten verwalten und den öffentlichen Kontaktkanal steuern.</p></div>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>';
    echo '<section class="contact-stats" aria-label="Kontaktübersicht">'
        . '<article><span>Nachrichten</span><strong>' . count($messages) . '</strong></article>'
        . '<article><span>Kontaktformular</span><strong>' . ($enabled ? 'Aktiv' : 'Deaktiviert') . '</strong></article>'
        . '<article><span>Speicherung</span><strong>Privat</strong></article></section>';
    if ($error !== '') {
        echo '<div class="contact-alert contact-alert--error" role="alert">' . h($error) . '</div>';
    }
    $settingsActive = $method === 'POST' && ($_POST['action'] ?? null) === 'settings';
    echo '<div class="cms-tab-container" data-cms-tabs="Kontakt-Eingang">'
        . '<section id="kontakt-einstellungen" data-cms-tab="Einstellungen"'
        . ($settingsActive ? ' data-cms-tab-active' : '') . '><div class="contact-section-heading"><div><h2>Einstellungen</h2>'
        . '<p>Verfügbarkeit des öffentlichen Kontaktformulars dieser Installation.</p></div></div>'
        . '<p>Der private Posteingang und diese Freigabe bleiben bei Programm- und Inhaltsupdates geschützt und '
        . 'werden bewusst nicht über Git synchronisiert. Die Freigabe daher auf jeder Installation prüfen.</p>'
        . '<div class="contact-settings-card"><span class="contact-settings-icon" aria-hidden="true">' . ($enabled ? '✓' : '—') . '</span>'
        . '<div><strong>' . ($enabled ? 'Kontaktformular aktiv' : 'Kontaktformular deaktiviert') . '</strong>'
        . '<p>' . ($enabled ? 'Neue Nachrichten können über die öffentliche Seite eingehen.' : 'Das Formular ist aktuell nicht verfügbar.') . '</p></div>'
        . '<form method="post" action="admin-contact.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="settings"><input type="hidden" name="expected" value="'
        . ($enabled ? '1' : '0') . '"><input type="hidden" name="enabled" value="'
        . ($enabled ? '0' : '1') . '">'
        . '<button class="contact-settings-button">' . ($enabled ? 'Deaktivieren' : 'Aktivieren') . '</button></form></div>';
    echo '<a class="cms-secondary-action contact-form-link" href="contact.php">Öffentliche Kontaktseite prüfen</a>';
    if (splitPublicLegalHref('privacy') === null) {
        echo '<p role="status">Hinweis: Vor der öffentlichen Freigabe eine veröffentlichte Datenschutzerklärung bereitstellen.</p>';
    }
    echo '</section><section id="kontakt-nachrichten" data-cms-tab="Nachrichten"'
        . (!$settingsActive ? ' data-cms-tab-active' : '') . '>'
        . '<div class="contact-section-heading"><div><h2>Nachrichten</h2>'
        . '<p>' . count($messages) . ' gespeicherte Einträge</p></div></div>'
        . '<div class="contact-search"><label for="contact-search">Nachrichten durchsuchen</label>'
        . '<input id="contact-search" type="search" placeholder="Name, E-Mail oder Nachricht">'
        . '</div><div class="contact-grid" data-cms-paginate>';
    foreach ($messages as $message) {
        $initial = mb_strtoupper(mb_substr(trim($message['name']), 0, 1));
        $searchText = strtolower($message['name'] . ' ' . $message['email'] . ' ' . $message['message']);
        echo '<article class="contact-card" data-contact-search="' . h($searchText) . '">'
            . '<header><span class="contact-avatar" aria-hidden="true">' . h($initial) . '</span>'
            . '<div><h3>' . h($message['name']) . '</h3><a href="mailto:' . h(rawurlencode($message['email']))
            . '">' . h($message['email']) . '</a></div></header>'
            . '<time datetime="' . h($message['received_at']) . '">' . h($message['received_at']) . '</time>'
            . '<div class="contact-message">' . nl2br(h($message['message']), false) . '</div>'
            . '<form method="post" action="admin-contact.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="message_id" value="'
            . h($message['message_id']) . '"><label><input type="checkbox" name="confirm" value="1" required>'
            . ' Diese Nachricht endgültig löschen</label><button class="contact-delete-button">Nachricht löschen</button></form></article>';
    }
    if ($messages === []) {
        echo '<div class="contact-empty"><strong>Noch keine Nachrichten</strong>'
            . '<p>Neue Einsendungen werden hier nach Eingang angezeigt.</p></div>';
    }
    echo '</div></section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

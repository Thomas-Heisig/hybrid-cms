<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/contact-inbox.php';
require_once __DIR__ . '/../app/admin-layout.php';

use HybridCms\ContactInbox;
use HybridCms\ArticleFeedback;

starterHeaders(true);
header('Referrer-Policy: no-referrer');

try {
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
    // PHP's session cache limiter may set its own header. Keep the explicit private policy.
    header('Cache-Control: no-store');
    if (!$authenticated) {
        http_response_code(403);
        exit('Bitte zuerst in der Redaktion anmelden.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','HEAD','POST'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD, POST');
        exit('Methode nicht erlaubt.');
    }

    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        try {
            switch ($_POST['action'] ?? '') {
                case 'save-contact-settings':
                    $enabled = $_POST['enabled'] ?? '0';
                    if (!in_array($enabled, ['0','1'], true)) {
                        throw new InvalidArgumentException('Die Einstellung ist ungültig.');
                    }
                    ContactInbox\setEnabled($enabled === '1');
                    break;
                case 'delete-contact-message':
                    $id = $_POST['message_id'] ?? null;
                    if (!is_string($id) || ($_POST['confirm_delete'] ?? '') !== '1') {
                        throw new InvalidArgumentException('Bitte die Löschung ausdrücklich bestätigen.');
                    }
                    ContactInbox\deleteMessage($id);
                    break;
                default:
                    throw new InvalidArgumentException('Aktion ist ungültig.');
            }
            redirect('admin-contact.php');
        } catch (InvalidArgumentException $problem) {
            http_response_code(422);
            $error = $problem->getMessage();
        }
    }
    $state = ContactInbox\adminState();
    $settings = $state['settings'];
    $entries = $state['messages'];
    $csrf = csrfToken();
    adminShellStart('Kontakt-Eingang', 'kontakt', starterStorage()->name());
    adminPageHeader('Kontakt-Eingang', 'Optionale private Nachrichten. Inhalte, Medien und Veröffentlichungen bleiben davon getrennt.');
    ?>
<?php if ($error !== ''): ?><p role="alert" class="admin-alert admin-alert--error"><?= h($error) ?></p><?php endif; ?>
<div class="admin-stack">
<section class="admin-card" aria-labelledby="contact-settings">
<header class="admin-card-header"><h2 id="contact-settings">Kontaktformular</h2><span class="admin-badge <?= $settings['enabled'] ? 'admin-badge--success' : 'admin-badge--neutral' ?>"><?= $settings['enabled'] ? 'Aktiv' : 'Deaktiviert' ?></span></header>
<div class="admin-card-body">
<p>Nachrichten und Hinweise zu veröffentlichten Inhalten bleiben ausschließlich in diesem privaten Eingang. Sie werden weder per E-Mail verschickt noch in Inhalts-Backups übernommen. Vor der Aktivierung rechtliche Informationen, Aufbewahrung und Löschabläufe der Website festlegen.</p>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="action" value="save-contact-settings">
<label class="admin-checkbox"><input type="checkbox" name="enabled" value="1" <?= $settings['enabled'] ? 'checked' : '' ?>> Öffentliches Kontaktformular und Inhaltshinweise aktivieren</label>
<button class="admin-button admin-button--primary">Einstellung speichern</button>
</form>
<?php if ($settings['enabled']): ?><p><a href="contact.php">Öffentliches Formular öffnen</a></p><?php endif; ?>
</div></section>
<section class="admin-card" aria-labelledby="contact-messages">
<header class="admin-card-header"><h2 id="contact-messages">Nachrichten (<?= count($entries) ?>)</h2></header>
<div class="admin-card-body">
<?php if ($entries === []): ?><p>Keine Nachrichten vorhanden.</p><?php else: ?>
<p>Nach Erledigung nicht mehr benötigte Einträge löschen. Es werden höchstens <?= ContactInbox\MAX_MESSAGES ?> Nachrichten gespeichert.</p>
<div class="admin-stack">
<?php foreach ($entries as $entry): ?>
<article class="admin-card">
<header class="admin-card-header"><h3><?= h(($entry['name'] ?? '') !== '' ? $entry['name'] : 'Anonymer Hinweis') ?></h3><time datetime="<?= h($entry['received_at']) ?>"><?= h(gmdate('d.m.Y H:i', strtotime($entry['received_at']))) ?> UTC</time></header>
<div class="admin-card-body">
<?php if (isset($entry['article'])):
    $article = $entry['article'];
    $href = ArticleFeedback\currentSourceUrl($article);
?>
<p><strong><?= h(ArticleFeedback\REASONS[$article['reason']]) ?></strong> zu
<?php if ($href !== null): ?><a href="<?= h($href) ?>"><?= h($article['title']) ?></a>
<?php else: ?><?= h($article['title']) ?> <small>(Inhalt nicht mehr an dieser Adresse veröffentlicht)</small><?php endif; ?>.
<br><small>Inhaltskennung: <?= h($article['kind']) ?> · <?= (int)$article['id'] ?> · <?= h($article['slug']) ?></small></p>
<?php endif; ?>
<?php if (($entry['email'] ?? '') !== ''): ?><p>E-Mail: <?= h($entry['email']) ?></p><?php endif; ?>
<p><?= nl2br(h($entry['message']), false) ?></p>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="action" value="delete-contact-message">
<input type="hidden" name="message_id" value="<?= h($entry['id']) ?>">
<label class="admin-checkbox"><input type="checkbox" name="confirm_delete" value="1" required> Diese Nachricht endgültig löschen</label>
<button class="admin-button admin-button--danger">Nachricht löschen</button>
</form></div></article>
<?php endforeach; ?>
</div><?php endif; ?>
</div></section></div>
<?php
    adminShellEnd();
} catch (Throwable $problem) {
    error_log('CMS contact administration failed: ' . get_class($problem));
    http_response_code(503);
    exit('Der Kontakt-Eingang ist vorübergehend nicht verfügbar. Private Dateikonfiguration prüfen.');
}

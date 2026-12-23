<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/contact-inbox.php';
/** The adapter may select its published legal route; the neutral profile uses configured pages. */
function starterContactPrivacyUrl(): ?string
{
    if (function_exists('hybridCmsSitePrivacyNoticeUrl')) {
        $url = hybridCmsSitePrivacyNoticeUrl();
        return is_string($url) && preg_match('/\Aindex\.php\?seite=[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $url)
            ? $url : null;
    }
    foreach (starterLegalPages(starterStorage()) as $slug => $page) {
        if (in_array($slug, ['datenschutzerklaerung', 'datenschutz', 'privacy'], true)) {
            return 'index.php?seite=' . rawurlencode($slug);
        }
    }
    return null;
}

starterHeaders();
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

try {
    if (!\HybridCms\ContactInbox\available()) {
        http_response_code(404);
        starterPage('Nicht gefunden');
        echo '<h1>Nicht gefunden</h1>';
        starterEnd();
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','HEAD','POST'], true)) {
        header('Allow: GET, HEAD, POST');
        http_response_code(405);
        exit('Methode nicht erlaubt.');
    }
    // Sessions are required only on this form; the public navigation stays cookie-free.
    session_name('STARTERCONTACT');
    startSession();
    header('Cache-Control: no-store');
    $error = '';
    $sent = false;
    if ($method === 'POST') {
        $error = \HybridCms\ContactInbox\handlePublicSubmission($_POST);
        if ($error === 'sent') {
            redirect('contact.php?gesendet=1');
        }
    } else {
        $sent = ($_GET['gesendet'] ?? null) === '1' && ($_SESSION['contact_inbox_success'] ?? false) === true;
        unset($_SESSION['contact_inbox_success']);
    }
    $token = csrfToken();
    $privacyUrl = starterContactPrivacyUrl();
    starterPage('Kontakt');
    starterBreadcrumb([['label'=>'Startseite','href'=>'index.php'], ['label'=>'Kontakt']]);
    ?>
<article class="public-contact">
<h1>Kontakt</h1>
<?php if (function_exists('hybridCmsSiteContactInformation')) { echo hybridCmsSiteContactInformation(); } ?>
<?php if ($sent): ?>
<p role="status">Danke. Deine Nachricht wurde an die Redaktion übermittelt.</p>
<?php else: ?>
<?php if ($error !== ''): ?><p role="alert" class="public-empty"><?= h($error) ?></p><?php endif; ?>
<form action="contact.php" method="post" class="public-contact-form">
<input type="hidden" name="csrf" value="<?= h($token) ?>">
<label for="contact-name">Name</label>
<input id="contact-name" name="name" autocomplete="name" maxlength="80" required>
<label for="contact-email">E-Mail-Adresse</label>
<input id="contact-email" type="email" name="email" autocomplete="email" maxlength="254" required>
<label for="contact-message">Nachricht</label>
<textarea id="contact-message" name="message" rows="8" maxlength="3000" aria-describedby="contact-data-note" required></textarea>
<div hidden aria-hidden="true"><label for="contact-website">Website</label><input id="contact-website" name="website" tabindex="-1" autocomplete="off"></div>
<p id="contact-data-note">Bitte keine Kundenakten, Rechnungen, Gesundheitsdaten, Passwörter oder sonstigen sensiblen Angaben senden. Die Redaktion verarbeitet deine Angaben zur Bearbeitung deiner Nachricht. Die Nachricht wird im geschützten Kontakt-Eingang gespeichert, nicht veröffentlicht und nicht automatisch per E-Mail weitergeleitet. Zur Sicherheit des Formulars wird ein technisches Sitzungscookie verwendet. <?php if ($privacyUrl !== null): ?>Weitere Hinweise zur Verarbeitung deiner Daten stehen in der <a href="<?= h($privacyUrl) ?>">Datenschutzerklärung</a>.<?php else: ?>Weitere Hinweise findest du in den Rechtstexten der Website.<?php endif; ?></p>
<button type="submit">Nachricht senden</button>
</form>
<?php endif; ?>
</article>
<?php
    starterEnd();
} catch (Throwable $problem) {
    // Contact payload or private paths must never enter HTTP output or error logs.
    error_log('CMS contact request failed: ' . get_class($problem));
    http_response_code(503);
    exit('Der Kontakt-Eingang ist vorübergehend nicht verfügbar.');
}

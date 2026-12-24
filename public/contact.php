<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/contact-inbox.php';
use HybridCms\ArticleFeedback;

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
    $kind = $method === 'POST' ? ($_POST['context_kind'] ?? null) : ($_GET['typ'] ?? null);
    $slug = $method === 'POST' ? ($_POST['context_slug'] ?? null) : ($_GET['artikel'] ?? null);
    $article = null;
    if ($method === 'POST') {
        checkCsrf();
    }
    if ($kind !== null || $slug !== null) {
        $article = is_string($kind) && is_string($slug) ? ArticleFeedback\resolve($kind, $slug) : null;
        if ($article === null) {
            http_response_code(404);
            starterPage('Nicht gefunden');
            echo '<h1>Nicht gefunden</h1><p>Dieser Inhalt ist nicht verfügbar.</p><p><a href="contact.php">Allgemeine Nachricht senden</a></p>';
            starterEnd();
            exit;
        }
    }
    $heading = $article === null ? 'Kontakt' : 'Nachricht zu diesem Inhalt';
    if ($method === 'POST') {
        $error = \HybridCms\ContactInbox\handlePublicSubmission($_POST, $article);
        if ($error === 'sent') {
            redirect('contact.php?gesendet=1');
        }
    } else {
        $sent = ($_GET['gesendet'] ?? null) === '1' && ($_SESSION['contact_inbox_success'] ?? false) === true;
        unset($_SESSION['contact_inbox_success']);
    }
    $token = csrfToken();
    $privacyUrl = starterContactPrivacyUrl();
    starterPage($heading);
    $breadcrumbs = [['label'=>'Startseite','href'=>'index.php']];
    if ($article !== null) {
        $breadcrumbs[] = ['label'=>$article['title'], 'href'=>ArticleFeedback\sourceUrl($article['kind'], $article['slug'])];
    }
    $breadcrumbs[] = ['label'=>$heading];
    starterBreadcrumb($breadcrumbs);
    // Retain bounded, valid text after validation errors, never echo oversized or non-text payloads.
    $retained = static function (string $field, int $maxBytes) use ($method): string {
        $value = $method === 'POST' ? ($_POST[$field] ?? '') : '';
        return is_string($value) && strlen($value) <= $maxBytes && mb_check_encoding($value, 'UTF-8') ? $value : '';
    };
    ?>
<article class="public-contact">
<h1><?= h($heading) ?></h1>
<?php if (function_exists('hybridCmsSiteContactInformation')) { echo hybridCmsSiteContactInformation(); } ?>
<?php if ($sent): ?>
<p role="status">Danke. Deine Nachricht wurde an die Redaktion übermittelt.</p>
<?php else: ?>
<?php if ($error !== ''): ?><p role="alert" class="public-empty"><?= h($error) ?></p><?php endif; ?>
<form action="contact.php" method="post" class="public-contact-form">
<input type="hidden" name="csrf" value="<?= h($token) ?>">
<?php if ($article !== null): ?>
<p>Bezug: <a href="<?= h(ArticleFeedback\sourceUrl($article['kind'], $article['slug'])) ?>"><?= h($article['title']) ?></a></p>
<input type="hidden" name="context_kind" value="<?= h($article['kind']) ?>">
<input type="hidden" name="context_slug" value="<?= h($article['slug']) ?>">
<label for="contact-reason">Worum geht es?</label>
<select id="contact-reason" name="reason">
<?php foreach (ArticleFeedback\REASONS as $key => $label): ?>
<option value="<?= h($key) ?>" <?= $retained('reason', 20) === $key ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select>
<p>Die Nachricht geht ausschließlich an die Redaktion, nicht in ein öffentliches Forum. Name und E-Mail sind freiwillig; eine E-Mail ermöglicht Rückfragen.</p>
<?php endif; ?>
<label for="contact-name">Name<?= $article !== null ? ' (freiwillig)' : '' ?></label>
<input id="contact-name" name="name" autocomplete="name" maxlength="80" value="<?= h($retained('name', 320)) ?>" <?= $article === null ? 'required' : '' ?>>
<label for="contact-email">E-Mail-Adresse<?= $article !== null ? ' (freiwillig)' : '' ?></label>
<input id="contact-email" type="email" name="email" autocomplete="email" maxlength="254" value="<?= h($retained('email', 254)) ?>" <?= $article === null ? 'required' : '' ?>>
<label for="contact-message">Nachricht</label>
<textarea id="contact-message" name="message" rows="8" maxlength="3000" aria-describedby="contact-data-note" required><?= h($retained('message', 10000)) ?></textarea>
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

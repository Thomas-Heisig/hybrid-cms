<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-proposal-review.php';

use function HybridCms\ProposalReview\confirmedDraft;
use function HybridCms\ProposalReview\currentReview;
use function HybridCms\ProposalReview\draft;
use function HybridCms\ProposalReview\stage;

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $credential = $user['user_id'] . ':' . $_SESSION['split_password_version'];
    $review = currentReview($_SESSION[SPLIT_PROPOSAL_SESSION_KEY] ?? null, $credential, time());
    if ($review === null) {
        unset($_SESSION[SPLIT_PROPOSAL_SESSION_KEY]);
    }
    $values = ['title' => '', 'slug' => '', 'type' => 'page', 'excerpt' => '',
        'origin' => '', 'kind' => 'editorial', 'sources' => '', 'proposal' => ''];
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        try {
            if ($action === 'review') {
                foreach (['title' => 180, 'slug' => 100, 'type' => 16, 'excerpt' => 500,
                    'origin' => 300, 'kind' => 16, 'sources' => 12000, 'proposal' => 40000] as $key => $limit) {
                    if (is_string($_POST[$key] ?? null) && strlen($_POST[$key]) <= $limit
                        && mb_check_encoding($_POST[$key], 'UTF-8')) {
                        $values[$key] = $_POST[$key];
                    }
                }
                if (!is_string($_POST['excerpt'] ?? null) || strlen($_POST['excerpt']) > 500) {
                    throw new InvalidArgumentException('Der Kurztext darf höchstens 500 Bytes lang sein.');
                }
                $_SESSION[SPLIT_PROPOSAL_SESSION_KEY] = stage($_POST, $credential, time());
                redirect('admin-proposal.php');
            }
            if ($action === 'discard') {
                unset($_SESSION[SPLIT_PROPOSAL_SESSION_KEY]);
                redirect('admin-proposal.php');
            }
            if ($action === 'accept' && $review !== null) {
                $accepted = confirmedDraft($review, $_POST['review_token'] ?? null, $_POST['confirm'] ?? null);
                $values = $review['proposal'];
                unset($_SESSION[SPLIT_PROPOSAL_SESSION_KEY]);
                $review = null;
                if (!session_write_close()) {
                    throw new RuntimeException('Die Vorschlagsprüfung konnte nicht abgeschlossen werden.');
                }
                try {
                    $contentId = splitCreateDraft($accepted['title'], $accepted['slug'], $accepted['excerpt'],
                        $accepted['body'], $user['user_id'], $accepted['type']);
                } catch (InvalidArgumentException $exception) {
                    throw new InvalidArgumentException(
                        $exception->getMessage() . ' Bitte den Inhaltsstand prüfen und den Vorschlag erneut vorbereiten.',
                        0,
                        $exception
                    );
                }
                redirect('admin.php?bearbeiten=' . rawurlencode($contentId) . '&saved=1');
            }
            throw new InvalidArgumentException('Die Aktion ist ungültig oder die Prüfung ist abgelaufen.');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    if ($review !== null && $method === 'GET') {
        $values = $review['proposal'];
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Vorschläge prüfen', true);
    echo '<header class="proposal-page-header"><div><h1>Vorschläge prüfen</h1>'
        . '<p>Redaktionelle Texte vorbereiten, prüfen und als Entwurf übernehmen.</p></div>'
        . '<a class="cms-secondary-action" href="admin-ai-generate.php">Mit Ollama erzeugen</a></header>'
        . '<section class="proposal-stats" aria-label="Vorschlagsübersicht">'
        . '<article><span>Aktive Prüfung</span><strong>' . ($review === null ? 'Keine' : 'Vorhanden') . '</strong></article>'
        . '<article><span>Prüfzeit</span><strong>15 Min.</strong></article>'
        . '<article><span>Übernahme</span><strong>Entwurf</strong></article></section>'
        . '<div class="proposal-info"><strong>Prüfhinweis</strong><p>Texte und Quellenhinweise werden nicht automatisch geprüft oder veröffentlicht. '
        . 'Diese Ansicht sendet keine Daten an externe Dienste und ruft keine Quellen ab.</p></div>';
    if ($error !== '') {
        echo '<div class="proposal-alert proposal-alert--error" role="alert">' . h($error) . '</div>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Vorschläge">';
    if ($review !== null) {
        $accepted = draft($review['proposal']);
        echo '<section data-cms-tab="Vorschau" data-cms-tab-active><div class="proposal-section-heading"><div><h2>Geprüfte Vorschau</h2>'
            . '<p>Die Prüfung läuft nach 15 Minuten ab. Nur der angezeigte Stand wird übernommen.</p></div></div>'
            . '<div class="proposal-preview-layout"><article class="proposal-preview"><dl>'
            . '<div><dt>Titel</dt><dd>' . h($accepted['title']) . '</dd></div>'
            . '<div><dt>Adresse</dt><dd><code>' . h($accepted['slug']) . '</code></dd></div>'
            . '<div><dt>Typ</dt><dd>' . h($accepted['type']) . '</dd></div>'
            . '<div><dt>Kurztext</dt><dd>' . h($accepted['excerpt']) . '</dd></div>'
            . '</dl><h3>Text einschließlich Herkunft und Quellenhinweisen</h3><pre>' . h($accepted['body']) . '</pre></article>'
            . '<aside class="proposal-actions"><h3>Übernahme</h3><form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="accept"><input type="hidden" name="review_token" value="'
            . h($review['token']) . '"><label><input type="checkbox" name="confirm" value="1" required> '
            . 'Ich habe diesen Stand geprüft.</label>'
            . '<button type="submit">Als Entwurf übernehmen</button></form>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="discard"><button type="submit" class="proposal-discard-button">Prüfung verwerfen</button></form>'
            . '</aside></div></section>';
    }
    echo '<section data-cms-tab="Vorbereiten"><div class="proposal-section-heading"><div><h2>Vorschlag vorbereiten</h2>'
        . '<p>Grunddaten, Herkunft und Text strukturiert erfassen.</p></div></div><form method="post" class="proposal-form">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="review">'
        . '<div class="cms-form-tabs" data-cms-tabs="Vorschlag vorbereiten"><div data-cms-tab="Grunddaten">'
        . '<label for="proposal-title">Titel</label><input id="proposal-title" name="title" required maxlength="180" value="'
        . h($values['title']) . '"><label for="proposal-slug">Adresse</label><input id="proposal-slug" name="slug" required '
        . 'maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="' . h($values['slug']) . '">'
        . '<label for="proposal-type">Inhaltstyp</label><select id="proposal-type" name="type">';
    foreach (['page' => 'Seite', 'post' => 'Beitrag', 'project' => 'Projekt'] as $type => $label) {
        echo '<option value="' . h($type) . '"' . ($values['type'] === $type ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select><label for="proposal-excerpt">Kurztext</label><textarea id="proposal-excerpt" name="excerpt" maxlength="500">'
        . h($values['excerpt']) . '</textarea></div><div data-cms-tab="Herkunft"><label for="proposal-kind">Art des Vorschlags</label>'
        . '<select id="proposal-kind" name="kind">';
    foreach (['editorial' => 'Redaktionell', 'ai' => 'KI-unterstützt'] as $kind => $label) {
        echo '<option value="' . h($kind) . '"' . ($values['kind'] === $kind ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select><label for="proposal-origin">Herkunft (Angabe der Redaktion)</label>'
        . '<input id="proposal-origin" name="origin" required maxlength="300" value="' . h($values['origin']) . '">'
        . '<label for="proposal-sources">Quellenhinweise</label><textarea id="proposal-sources" name="sources" '
        . 'required maxlength="12000" rows="5">' . h($values['sources']) . '</textarea></div><div data-cms-tab="Vorschlagstext">'
        . '<label for="proposal-text">Vorschlagstext</label><textarea id="proposal-text" name="proposal" '
        . 'required maxlength="40000" rows="12">' . h($values['proposal']) . '</textarea></div></div>'
        . '<button type="submit">Zur Prüfung vorbereiten</button></form></section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

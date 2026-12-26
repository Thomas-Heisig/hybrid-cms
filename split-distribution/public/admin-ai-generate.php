<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-ai-proposals.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-proposal-review.php';

use const HybridCms\ProposalReview\REVIEW_LIFETIME;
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
    $pending = $_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY] ?? null;
    if (!is_array($pending) || ($pending['credential'] ?? null) !== $credential
        || !is_int($pending['expires'] ?? null) || $pending['expires'] <= time()
        || !is_string($pending['token'] ?? null) || !is_string($pending['text'] ?? null)
        || !is_string($pending['sources'] ?? null) || !is_string($pending['model'] ?? null)) {
        $pending = null;
        unset($_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY]);
    }
    $values = ['topic' => '', 'sources' => '', 'title' => '', 'slug' => '', 'type' => 'page', 'excerpt' => ''];
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        foreach (['topic' => 4000, 'sources' => 12000, 'title' => 180, 'slug' => 100,
            'type' => 16, 'excerpt' => 500] as $key => $limit) {
            if (is_string($_POST[$key] ?? null) && strlen($_POST[$key]) <= $limit
                && mb_check_encoding($_POST[$key], 'UTF-8')) {
                $values[$key] = $_POST[$key];
            }
        }
        try {
            if ($action === 'generate') {
                $topic = splitAiInput($_POST, 'topic', 4000);
                $sources = splitAiInput($_POST, 'sources', 12000);
                unset($_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY]);
                $pending = null;
                if (!session_write_close()) {
                    throw new RuntimeException('Die Redaktionssitzung konnte nicht freigegeben werden.');
                }
                try {
                    $generated = splitAiGenerate($topic, $sources);
                } finally {
                    startSession();
                    $currentUser = splitCurrentUser();
                    if ($currentUser === null || $currentUser['user_id'] !== $user['user_id']
                        || ($currentUser['user_id'] . ':' . $_SESSION['split_password_version']) !== $credential) {
                        redirect('login.php');
                    }
                }
                $_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY] = [
                    'credential' => $credential, 'token' => bin2hex(random_bytes(32)),
                    'expires' => time() + REVIEW_LIFETIME, 'text' => $generated['text'],
                    'sources' => $sources, 'model' => $generated['model'],
                ];
                redirect('admin-ai-generate.php');
            }
            if ($action === 'discard') {
                unset($_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY]);
                redirect('admin-ai-generate.php');
            }
            if ($action === 'review' && $pending !== null && is_string($_POST['local_token'] ?? null)
                && hash_equals($pending['token'], $_POST['local_token'])) {
                if (!is_string($_POST['excerpt'] ?? null) || strlen($_POST['excerpt']) > 500) {
                    throw new InvalidArgumentException('Der Kurztext darf höchstens 500 Bytes lang sein.');
                }
                $proposal = [
                    'title' => $_POST['title'] ?? null, 'slug' => $_POST['slug'] ?? null,
                    'type' => $_POST['type'] ?? null, 'excerpt' => $_POST['excerpt'],
                    'origin' => 'Lokales Ollama-Modell: ' . $pending['model'], 'kind' => 'ai',
                    'sources' => $pending['sources'], 'proposal' => $pending['text'],
                ];
                $_SESSION[SPLIT_PROPOSAL_SESSION_KEY] = stage($proposal, $credential, time());
                unset($_SESSION[SPLIT_AI_PROPOSAL_SESSION_KEY]);
                redirect('admin-proposal.php');
            }
            throw new InvalidArgumentException('Die Aktion ist ungültig oder die lokale Ausgabe ist abgelaufen.');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        } catch (SplitAiProposalException $exception) {
            http_response_code(503);
            $error = $exception->getMessage();
        }
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Lokaler KI-Vorschlag', true);
    echo '<h1>Lokaler KI-Vorschlag</h1><p>Nur beim ausdrücklichen Erzeugen werden Auftrag und Quellenhinweise '
        . 'an den auf diesem Server über 127.0.0.1 erreichbaren Ollama-Dienst gesendet. '
        . 'Dienst und lokal installierte Modelle müssen vertrauenswürdig betrieben werden. '
        . 'Quellen werden nicht abgerufen; die Ausgabe wird nicht automatisch übernommen oder veröffentlicht.</p>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Lokaler KI-Vorschlag">';
    if ($pending !== null) {
        echo '<section data-cms-tab="Ausgabe" data-cms-tab-active><h2>Lokale Ausgabe</h2><p>Modell: ' . h($pending['model']) . '</p><pre>'
            . h($pending['text']) . '</pre><h3>Quellenhinweise</h3><pre>' . h($pending['sources']) . '</pre>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="review"><input type="hidden" name="local_token" value="'
            . h($pending['token']) . '"><label for="ai-title">Titel</label><input id="ai-title" name="title" '
            . 'required maxlength="180" value="' . h($values['title']) . '">'
            . '<label for="ai-slug">Adresse</label><input id="ai-slug" name="slug" required maxlength="100" '
            . 'pattern="[a-z0-9]+(-[a-z0-9]+)*" value="' . h($values['slug']) . '">'
            . '<label for="ai-type">Inhaltstyp</label><select id="ai-type" name="type">';
        foreach (['page' => 'Seite', 'post' => 'Beitrag', 'project' => 'Projekt'] as $type => $label) {
            echo '<option value="' . h($type) . '"' . ($values['type'] === $type ? ' selected' : '') . '>'
                . h($label) . '</option>';
        }
        echo '</select><label for="ai-excerpt">Kurztext</label><textarea id="ai-excerpt" name="excerpt" '
            . 'maxlength="500">' . h($values['excerpt']) . '</textarea>'
            . '<button type="submit">Zur Prüfung übernehmen</button></form>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="discard"><button type="submit">Ausgabe verwerfen</button>'
            . '</form></section>';
    }
    echo '<section data-cms-tab="Auftrag"><h2>Auftrag und Quellenhinweise</h2><form method="post">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="generate">'
        . '<label for="ai-topic">Thema oder Arbeitsauftrag</label><textarea id="ai-topic" name="topic" '
        . 'rows="4" maxlength="4000" required>' . h($values['topic']) . '</textarea>'
        . '<label for="ai-sources">Quellenhinweise</label><textarea id="ai-sources" name="sources" '
        . 'rows="5" maxlength="12000" required>' . h($values['sources']) . '</textarea>'
        . '<button type="submit">Lokal erzeugen</button></form></section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

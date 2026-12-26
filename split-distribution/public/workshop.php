<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-workshop-inbox.php';

try {
    splitSecurityHeaders();
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $catalog = splitWorkshopCatalog();
    $database = splitWorkshopInbox(false);
    if ($catalog === null || $database === null || !splitWorkshopInboxEnabled($database, $site['site_id'])
        || count(splitPublishedPages($catalog['page_slug'])) !== 1) {
        http_response_code(404);
        exit('Die Werkstatt ist nicht verfügbar.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $themePreview = splitThemePreview();
    if ($method === 'POST' && $themePreview !== null) {
        http_response_code(403);
        exit('Einsendungen sind in der Theme-Vorschau deaktiviert.');
    }
    $id = $method === 'POST' ? ($_POST['task'] ?? null) : ($_GET['aufgabe'] ?? null);
    if ($id !== null && (!is_string($id) || !isset($catalog['tasks'][$id]))) {
        http_response_code(404);
        exit('Die Aufgabe wurde nicht gefunden.');
    }
    startSession();
    $error = '';
    if ($method === 'POST') {
        if (!is_string($id)) {
            http_response_code(400);
            exit('Die Aufgabe fehlt.');
        }
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_string($length) && ctype_digit($length) && (int) $length > SPLIT_WORKSHOP_FILE_LIMIT + 65536) {
            http_response_code(413);
            exit('Die Einsendung ist zu groß.');
        }
        checkCsrf();
        $now = time();
        $recent = $_SESSION['split_workshop_submissions'] ?? [];
        if (!is_array($recent)) {
            throw new SplitRuntimeException('Die Werkstattsitzung ist ungültig.');
        }
        $recent = array_values(array_filter($recent, static fn(mixed $value): bool =>
            is_int($value) && $value > $now - 3600 && $value <= $now
        ));
        try {
            if (count($recent) >= 5) {
                throw new SplitWorkshopLimitException('Bitte versuchen Sie es später erneut.');
            }
            splitWorkshopSubmit($database, $site['site_id'], $id, $_POST, $_FILES['attachment'] ?? null, $now);
            $recent[] = $now;
            $_SESSION['split_workshop_submissions'] = $recent;
            $_SESSION['split_workshop_sent'] = $id;
            redirect('workshop.php?aufgabe=' . rawurlencode($id));
        } catch (SplitWorkshopLimitException $exception) {
            http_response_code(429);
            header('Retry-After: 3600');
            $error = $exception->getMessage();
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $state = splitWorkshopState($site['site_id']);
    $labels = ['open' => 'Offen', 'review' => 'In Prüfung', 'done' => 'Erledigt'];
    splitHtmlStart($site, $id === null ? $catalog['title'] : $catalog['tasks'][$id]['title']);
    if ($id === null) {
        echo '<h1>' . h($catalog['title']) . '</h1><p>' . nl2br(h($catalog['intro']), false) . '</p><ul>';
        foreach ($catalog['tasks'] as $task) {
            echo '<li><a href="workshop.php?aufgabe=' . rawurlencode($task['id']) . '">'
                . h($task['title']) . '</a> · ' . h($task['location']) . ' · '
                . h($labels[$state['statuses'][$task['id']] ?? 'open']) . '</li>';
        }
        echo '</ul>';
        splitHtmlEnd();
        exit;
    }
    $task = $catalog['tasks'][$id];
    $status = $state['statuses'][$id] ?? 'open';
    echo '<article><h1>' . h($task['title']) . '</h1><p>' . h($task['group']) . ' · '
        . h($task['location']) . ' · ' . h($labels[$status]) . '</p><p>'
        . nl2br(h($task['note']), false) . '</p>';
    if ($task['source'] !== '') {
        echo '<p><a href="' . h($task['source']) . '">Quellverzeichnis</a></p>';
    }
    echo '<p><a href="workshop.php">Alle Aufgaben</a></p>';
    if (($_SESSION['split_workshop_sent'] ?? null) === $id) {
        echo '<p role="status">Die Einsendung wurde zur privaten Prüfung gespeichert.</p>';
        unset($_SESSION['split_workshop_sent']);
    }
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    if ($themePreview !== null) {
        echo '<p>Einsendungen sind in der Theme-Vorschau deaktiviert.</p>';
    } elseif ($status === 'done') {
        echo '<p>Für diese Aufgabe sind Einsendungen geschlossen.</p>';
    } else {
        echo '<h2>Beitrag an die Redaktion</h2><p>Keine sensiblen personenbezogenen Daten senden. '
            . 'Dateien bleiben ungeprüft und werden nicht automatisch veröffentlicht.</p>'
            . '<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="task" value="' . h($id) . '">'
            . '<label>Hinweis <textarea name="message" maxlength="3000"></textarea></label>'
            . '<label>Datei (JPEG, PNG, WebP, PDF oder TXT; höchstens 10 MiB) '
            . '<input type="file" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf,text/plain"></label>'
            . '<label>Urheber, Datum und Herkunft (bei Dateien erforderlich) <textarea name="source" maxlength="500"></textarea></label>'
            . '<label>Rechte <select name="rights"><option value="unknown">Ungeklärt</option>'
            . '<option value="own">Eigene Aufnahme oder eigener Text</option>'
            . '<option value="licensed">Nutzungserlaubnis vorhanden</option></select></label>'
            . '<label>Name (freiwillig) <input name="name" maxlength="80" autocomplete="name"></label>'
            . '<label>E-Mail (freiwillig) <input name="email" type="email" maxlength="254" autocomplete="email"></label>'
            . '<label><input type="checkbox" name="consent" value="1" required> '
            . 'Ich übermittle die Angaben zur privaten redaktionellen Prüfung.</label>'
            . '<p>Für das Formular wird ein technisches Sitzungscookie verwendet.</p>';
        foreach (['datenschutz', 'datenschutzerklaerung', 'privacy'] as $privacySlug) {
            if (count(splitPublishedPages($privacySlug)) === 1) {
                echo '<p><a href="index.php?seite=' . rawurlencode($privacySlug) . '">Datenschutzerklärung</a></p>';
                break;
            }
        }
        echo '<button>Einsenden</button></form>';
    }
    echo '</article>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}

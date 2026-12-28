<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-contact.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $database = splitContactPublicDatabase($site['site_id']);
    if ($database === null) {
        if ($method === 'POST') {
            http_response_code(403);
            exit('Das Kontaktformular ist nicht verfügbar.');
        }
        splitHtmlStart($site, 'Kontakt');
        echo '<h1>Kontakt</h1><p>Das Kontaktformular ist derzeit nicht verfügbar.</p>';
        $contactHref = splitPublicLegalHref('contact');
        if ($contactHref !== null) {
            $email = splitPublicLegalEmail();
            if ($email !== null) {
                echo '<p>E-Mail: <a href="mailto:' . h($email) . '">' . h($email) . '</a></p>';
            }
            echo '<p><a href="' . h($contactHref) . '">Veröffentlichte Kontaktinformationen der Redaktion</a></p>';
        }
        splitHtmlEnd();
        exit;
    }
    $themePreview = splitThemePreview();
    if ($method === 'POST' && $themePreview !== null) {
        http_response_code(403);
        exit('Das Kontaktformular ist in der Theme-Vorschau deaktiviert.');
    }
    startSession();
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        $now = time();
        $recent = $_SESSION['split_contact_submissions'] ?? [];
        if (!is_array($recent)) {
            throw new SplitRuntimeException('Die Kontaktsitzung ist ungültig.');
        }
        $recent = array_values(array_filter($recent, static fn(mixed $value): bool =>
            is_int($value) && $value > $now - SPLIT_CONTACT_WINDOW && $value <= $now
        ));
        try {
            if (count($recent) >= 5) {
                throw new SplitContactLimitException('Bitte versuchen Sie es später erneut.');
            }
            splitContactSubmit($database, $site['site_id'], $_POST, $now);
            $recent[] = $now;
            $_SESSION['split_contact_submissions'] = $recent;
            $_SESSION['split_contact_sent'] = true;
            redirect('contact.php');
        } catch (SplitContactLimitException $exception) {
            http_response_code(429);
            header('Retry-After: ' . SPLIT_CONTACT_WINDOW);
            $error = $exception->getMessage();
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $sent = ($_SESSION['split_contact_sent'] ?? false) === true;
    unset($_SESSION['split_contact_sent']);
    splitHtmlStart($site, 'Kontakt');
    echo '<h1>Kontakt</h1>';
    if ($sent) {
        echo '<p role="status">Ihre Nachricht wurde gespeichert.</p>';
    }
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    if ($themePreview !== null) {
        echo '<p>Das Kontaktformular ist in der Theme-Vorschau deaktiviert.</p>';
    } else {
        $privacyHref = splitPublicLegalHref('privacy');
        echo '<p>Ihre Nachricht wird im geschützten Posteingang der Redaktion gespeichert. '
            . 'Name und E-Mail-Adresse werden zur Bearbeitung Ihrer Anfrage verwendet.';
        if ($privacyHref !== null) {
            echo ' <a href="' . h($privacyHref) . '">Datenschutzerklärung</a>';
        }
        echo '</p>';
        echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<label>Name <input name="name" maxlength="80" required autocomplete="name"></label>'
            . '<label>E-Mail <input type="email" name="email" maxlength="254" required autocomplete="email"></label>'
            . '<label>Nachricht <textarea name="message" maxlength="3000" required></textarea></label>'
            . '<button>Nachricht senden</button></form>';
    }
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-workshop-inbox.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-public-legal.php';

function renderWorkshopRouteActions(array $task, string $region): string
{
    $links = splitWorkshopRouteLinks($task, $region);
    if ($links === []) {
        return '<small>Standort noch nicht angegeben.</small>';
    }
    $label = $links['directions'] ? 'Route planen' : 'Ziel suchen';
    return '<div class="workshop-route-actions" data-workshop-map-choices role="group" aria-label="Karten-App auswählen">'
        . '<a class="workshop-route-link" data-workshop-map="apple" href="' . h($links['apple'])
        . '" rel="noreferrer">Apple Karten · ' . h($label) . '</a>'
        . '<a class="workshop-route-link" data-workshop-map="google" href="' . h($links['google'])
        . '" rel="noreferrer">Google Maps · ' . h($label) . '</a>'
        . '<a class="workshop-route-link" data-workshop-map="map" href="' . h($links['map'])
        . '" target="_blank" rel="noopener noreferrer">OpenStreetMap · Karte</a></div>'
        . '<small class="workshop-location-hint">' . ($links['directions']
            ? 'Zieladresse laut Quelle; vor Start Lage und Zugang selbst prüfen.'
            : 'Ziel nicht eindeutig verortet. Bitte in der Karten-App zunächst suchen und Treffer prüfen.') . '</small>';
}

try {
    splitSecurityHeaders();
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $catalog = splitWorkshopCatalog();
    $database = splitWorkshopInbox(false);
    if ($catalog === null || count(splitPublishedPages($catalog['page_slug'])) !== 1) {
        http_response_code(404);
        exit('Die Werkstatt ist nicht verfügbar.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $inboxEnabled = $database !== null && splitWorkshopInboxEnabled($database, $site['site_id']);
    if ($method === 'POST' && !$inboxEnabled) {
        http_response_code(403);
        exit('Der Werkstatteingang ist nicht aktiviert.');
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
    $view = (string) ($_GET['ansicht'] ?? 'aufgaben');
    $search = trim((string) ($_GET['q'] ?? ''));
    $kindFilter = (string) ($_GET['aufgabenart'] ?? '');
    $statusFilter = (string) ($_GET['status'] ?? '');
    if (!in_array($view, ['aufgaben', 'ideen', 'reisen'], true) || strlen($search) > 128
        || mb_check_encoding($search, 'UTF-8') === false) {
        http_response_code(400);
        exit('Die Werkstattansicht ist ungültig.');
    }
    $visibleTasks = array_values(array_filter($catalog['tasks'], static function (array $task) use (
        $state, $search, $kindFilter, $statusFilter
    ): bool {
        $status = $state['statuses'][$task['id']] ?? 'open';
        $text = implode(' ', [$task['title'], $task['location'], $task['id'], $task['kind'], $task['group'], $task['note']]);
        return ($search === '' || mb_stripos($text, $search, 0, 'UTF-8') !== false)
            && ($kindFilter === '' || $task['kind'] === $kindFilter)
            && ($statusFilter === '' || $status === $statusFilter);
    }));
    $kindOptions = array_values(array_unique(array_column($catalog['tasks'], 'kind')));
    sort($kindOptions);
    $doneCount = count(array_filter($state['statuses'], static fn(string $status): bool => $status === 'done'));
    $reviewCount = count(array_filter($state['statuses'], static fn(string $status): bool => $status === 'review'));
    $pageSize = 25;
    $lastPage = max(1, (int) ceil(count($visibleTasks) / $pageSize));
    $pageParam = $_GET['page'] ?? null;
    $page = is_string($pageParam) && ctype_digit($pageParam) ? min($lastPage, max(1, (int) $pageParam)) : 1;
    if ($pageParam === null && $id !== null) {
        $selectedIndex = array_search($id, array_column($visibleTasks, 'id'), true);
        if ($selectedIndex !== false) {
            $page = intdiv($selectedIndex, $pageSize) + 1;
        }
    }
    $offset = ($page - 1) * $pageSize;
    $selectedId = $id ?? ($visibleTasks[$offset]['id'] ?? null);
    $taskQuery = ['ansicht' => 'aufgaben', 'q' => $search, 'aufgabenart' => $kindFilter, 'status' => $statusFilter];
    splitHtmlStart($site, $view === 'reisen' ? 'Themenreisen' : 'Themenwerkstatt');
    echo '<div class="workshop-page">'
        . '<header class="workshop-hero"><div><p class="workshop-eyebrow">Mitmachen · Recherchieren · Dokumentieren</p>'
        . '<h1>Themenwerkstatt</h1><p>Offene Aufgaben helfen, Orte, Quellen und Bilder zu prüfen und zu ergänzen.</p></div></header>'
        . '<div class="workshop-overview-bar"><span class="workshop-stat"><strong>' . count($catalog['tasks']) . '</strong> Aufgaben</span>'
        . '<span class="workshop-stat"><strong>' . $doneCount . '</strong> geprüft und erledigt</span>'
        . '<span class="workshop-outdated" role="note">Ältere Themenideen sind noch nicht abschließend geprüft.</span></div>'
        . '<nav class="workshop-tabs" aria-label="Themenwerkstatt-Bereiche">'
        . '<a href="workshop.php?ansicht=aufgaben"' . ($view === 'aufgaben' ? ' aria-current="page"' : '') . '>Rechercheaufgaben</a>'
        . '<a href="index.php?seite=' . rawurlencode($catalog['page_slug']) . '">Themenideen</a>'
        . '<a href="workshop.php?ansicht=reisen#themenreisen"' . ($view === 'reisen' ? ' aria-current="page"' : '') . '>Themenreisen</a>'
        . '</nav>'
        . '<section class="workshop-guide"><h2>So können Sie mitmachen</h2>'
        . '<ol class="workshop-guide-steps"><li><strong>Entdecken</strong><span>Aufgabe oder Themenreise wählen, Ort und Quellen ansehen.</span></li>'
        . '<li><strong>Dokumentieren</strong><span>Beobachtungen, Fotos oder Scans mit Herkunft, Datum und Urheber erfassen.</span></li>'
        . '<li><strong>Einreichen</strong><span>Hinweis an die Redaktion senden. Sie prüft Inhalt, Rechte und Einordnung vor jeder Veröffentlichung.</span></li></ol>'
        . '<details><summary>Was geschieht mit meinen Daten und Urheberrechten?</summary>'
        . '<p>Ihre Einsendung und Dateien werden ausschließlich im geschützten Redaktionseingang gespeichert und sind nicht öffentlich sichtbar. Eine freiwillige E-Mail-Adresse dient Rückfragen, nicht der Veröffentlichung. Die Redaktion prüft die Angaben, lädt Dateien bei Bedarf zur Bearbeitung herunter, kann Einsendungen als bearbeitet markieren oder löschen und übernimmt geeignete Inhalte erst nach gesonderter Prüfung in die Website.</p>'
        . '<p>Sie dürfen nur eigenes Material oder Material mit entsprechender Erlaubnis zur Veröffentlichung freigeben. Als Urheber können Sie Ihren Namen für die Veröffentlichung angeben oder auf die Namensnennung verzichten. Ihr Urheberrecht bleibt unberührt. Ungeklärte Rechte und fehlende Freigaben werden nicht als Erlaubnis zur Veröffentlichung gewertet.</p>'
        . '<p>Die optionale Freigabe räumt dem Betreiber ein einfaches, unentgeltliches Nutzungsrecht für diese Website ein, einschließlich üblicher redaktioneller Formatierung und Größenanpassung. Rechte Dritter und bestehende Lizenzbedingungen bleiben maßgeblich. Eine reine Einsendung erteilt keine solche Freigabe.</p>'
        . '</details></section>';
    if ($view === 'reisen') {
        $routeGroups = [];
        foreach ($catalog['tasks'] as $task) {
            $routeGroups[$task['group']][] = $task;
        }
        echo '<section class="workshop-routes" id="themenreisen"><header><div><h2>Themenreisen</h2><p>'
            . h($catalog['title']) . '</p></div><span>' . count($routeGroups) . ' Entdeckertouren</span></header>'
            . '<p>' . h($catalog['intro']) . '</p>'
            . '<p class="workshop-route-note">Planen Sie Ihren eigenen Ausflug: Die Reihenfolge ist ein Vorschlag. Die externen Karten dienen der Zielsuche; Wegführung, Zugänglichkeit und aktuelle Bedingungen sind nicht geprüft. Bitte öffentliche Wege nutzen und private Grundstücke nur mit Erlaubnis betreten.</p>';
        $firstGroup = true;
        foreach ($routeGroups as $group => $tasks) {
            echo '<details class="workshop-route"' . ($firstGroup ? ' open' : '') . '><summary><strong>'
                . h($group) . '</strong><span>' . count($tasks) . ' Stationen</span></summary><ol class="workshop-stations">';
            $firstGroup = false;
            foreach ($tasks as $task) {
                echo '<li><article class="workshop-station"><h3><a href="workshop.php?aufgabe=' . rawurlencode($task['id'])
                    . '&amp;ansicht=aufgaben">' . h($task['title']) . '</a></h3>'
                    . '<p><strong>' . h($task['location']) . '</strong> · ' . h($task['kind']) . '</p>'
                    . renderWorkshopRouteActions($task, $catalog['route_region']);
                if ($task['source'] !== '') {
                    echo '<a class="workshop-source-link" href="' . h($task['source'])
                        . '" target="_blank" rel="noopener noreferrer">Originalquelle ↗</a>';
                }
                echo '</article></li>';
            }
            echo '</ol></details>';
        }
        echo '</section>';
    } else {
        echo '<div class="workshop-workarea"><aside class="workshop-sidebar">'
            . '<form class="workshop-search" method="get" action="workshop.php" role="search">'
            . '<input type="hidden" name="ansicht" value="aufgaben">'
            . '<label for="workshop-search"><span class="atlas-sr-only">Aufgaben durchsuchen</span>'
            . '<input id="workshop-search" type="search" name="q" value="' . h($search) . '" maxlength="128" placeholder="Aufgaben durchsuchen"></label>'
            . '<div class="workshop-filter-grid"><label>Aufgabenart<select name="aufgabenart"><option value="">Alle Aufgabenarten</option>';
        foreach ($kindOptions as $kind) {
            echo '<option value="' . h($kind) . '"' . ($kindFilter === $kind ? ' selected' : '') . '>' . h($kind) . '</option>';
        }
        echo '</select></label><label>Status<select name="status"><option value="">Alle Status</option>';
        foreach ($labels as $statusValue => $statusLabel) {
            echo '<option value="' . h($statusValue) . '"' . ($statusFilter === $statusValue ? ' selected' : '') . '>' . h($statusLabel) . '</option>';
        }
        echo '</select></label></div><button type="submit">Filtern</button></form>'
            . '<div class="workshop-task-list">';
        foreach (array_slice($visibleTasks, $offset, $pageSize) as $task) {
            $taskStatus = $state['statuses'][$task['id']] ?? 'open';
            $query = http_build_query($taskQuery + ['aufgabe' => $task['id'], 'page' => $page]);
            $cardId = str_starts_with($task['id'], 'denkmal-') ? substr($task['id'], 8) : $task['id'];
            $cardAction = $task['kind'] === 'Bodendenkmal'
                ? 'Fundort und Bodenlage prüfen'
                : 'Objektfoto zuordnen oder aufnehmen';
            echo '<a class="workshop-task-card' . ($selectedId === $task['id'] ? ' is-selected' : '') . '" href="workshop.php?' . h($query) . '">'
                . '<span class="workshop-task-thumb" aria-hidden="true"></span><span><strong>' . h($task['title']) . ', ID ' . h($cardId) . '</strong>'
                . '<small>' . h($cardAction) . '</small></span><em>' . h($labels[$taskStatus]) . '</em></a>';
        }
        if ($visibleTasks === []) {
            echo '<p class="workshop-empty">Keine Aufgaben gefunden.</p>';
        }
        echo '</div>';
        if ($lastPage > 1) {
            echo '<nav class="workshop-pagination" aria-label="Aufgabenseiten">';
            if ($page > 1) {
                echo '<a href="workshop.php?' . h(http_build_query($taskQuery + ['page' => $page - 1])) . '">Zurück</a>';
            }
            echo '<span>Seite ' . $page . ' von ' . $lastPage . '</span>';
            if ($page < $lastPage) {
                echo '<a href="workshop.php?' . h(http_build_query($taskQuery + ['page' => $page + 1])) . '">Weiter</a>';
            }
            echo '</nav>';
        }
        echo '</aside><section class="workshop-detail">';
        if ($selectedId !== null && isset($catalog['tasks'][$selectedId])) {
            $task = $catalog['tasks'][$selectedId];
            $status = $state['statuses'][$selectedId] ?? 'open';
            $displayId = str_starts_with($selectedId, 'denkmal-') ? substr($selectedId, 8) : $selectedId;
            echo '<h2>' . h($task['title']) . ', ID ' . h($displayId) . '</h2>'
                . '<div class="workshop-task-callout"><span aria-hidden="true">▧</span><p><strong>Aufgabe</strong><br>' . h($task['note']) . '</p></div>'
                . '<p class="workshop-location"><strong>Zielobjekt:</strong> ' . h($task['location']) . ' · ' . h($task['kind']) . '</p>'
                . renderWorkshopRouteActions($task, $catalog['route_region']);
            if ($task['source'] !== '') {
                echo '<p class="workshop-source"><strong>Quellenhinweis:</strong> <a href="' . h($task['source']) . '" target="_blank" rel="noopener noreferrer">Quelle öffnen</a></p>';
            }
            $target = splitWorkshopPublishedTarget($task, $state);
            if ($target !== null) {
                echo '<p class="workshop-source"><strong>Vorhandener Beitrag:</strong> <a href="index.php?seite='
                    . rawurlencode($target['slug']) . '">' . h($target['title']) . '</a>. '
                    . 'Die Rechercheaufgabe gilt damit nicht automatisch als erledigt.</p>';
            }
            if (($_SESSION['split_workshop_sent'] ?? null) === $selectedId) {
                echo '<p role="status" class="workshop-success">Die Einsendung wurde zur privaten Prüfung gespeichert.</p>';
                unset($_SESSION['split_workshop_sent']);
            }
            if ($error !== '') {
                echo '<p role="alert" class="workshop-error">' . h($error) . '</p>';
            }
            if ($status === 'done') {
                echo '<p class="workshop-private-note">Für diese Aufgabe sind Einsendungen geschlossen.</p>';
            } elseif ($themePreview !== null) {
                echo '<p class="workshop-private-note">Einsendungen sind in der Theme-Vorschau deaktiviert.</p>';
            } elseif (!$inboxEnabled) {
                echo '<p class="workshop-private-note">Einsendungen werden derzeit nicht angenommen. Die Aufgabe bleibt öffentlich lesbar.</p>';
            } else {
                echo '<h3>Beitrag an die Redaktion</h3><form class="workshop-contribution" method="post" enctype="multipart/form-data">'
                    . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="task" value="' . h($selectedId) . '">'
                    . '<div class="workshop-form-wide"><label>Hinweise, Beobachtungen, Korrekturen<textarea name="message" maxlength="3000"></textarea></label>'
                    . '<label>Foto, Scan oder Dokument (optional)<input type="file" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf,text/plain"></label></div>'
                    . '<div class="workshop-form-grid"><label>Urheber, Aufnahmezeitpunkt, Bildrichtung und Herkunft<input name="source" maxlength="500"></label>'
                    . '<label>Rechte / Herkunft der Datei<select name="rights"><option value="unknown">Rechte ungeklärt – nicht veröffentlichen</option><option value="own">Eigene Aufnahme oder eigener Text</option><option value="licensed">Nutzungserlaubnis vorhanden</option></select></label>'
                    . '<label>Ihr Name für Rückfragen (optional, privat)<input name="name" maxlength="80" autocomplete="name"></label>'
                    . '<label>E-Mail für Rückfragen (optional, privat)<input name="email" type="email" maxlength="254" autocomplete="email"></label></div>'
                    . '<fieldset class="workshop-rights" data-workshop-location><legend>Aufnahmeort (freiwillig)</legend>'
                    . '<p>Wenn Sie direkt am Objekt stehen, können Sie den aktuellen Geräte-Standort übernehmen. Vorhandene GPS-Daten aus JPEG-Fotos können ebenfalls gelesen werden. Beide Angaben bleiben im privaten Werkstatteingang; sie werden nicht automatisch veröffentlicht.</p>'
                    . '<label class="workshop-consent"><input type="checkbox" name="location_consent" value="1"> Ich stimme der privaten Verarbeitung des Standorts zu.</label>'
                    . '<button type="button" data-location-request>Aktuellen Standort übernehmen</button> '
                    . '<button type="button" data-location-clear>Standort entfernen</button>'
                    . '<input type="hidden" name="latitude"><input type="hidden" name="longitude"><input type="hidden" name="accuracy">'
                    . '<p data-location-status role="status" aria-live="polite">Kein Geräte-Standort ausgewählt. Ohne GPS kann die Ortsangabe im Herkunftsfeld erfolgen.</p>'
                    . '<p>iPhone: Kamera unter Einstellungen → Datenschutz &amp; Sicherheit → Ortungsdienste zulassen. Bitte JPEG wählen (Kamera → Formate → Maximale Kompatibilität); HEIC wird noch nicht angenommen. Hochgeladene Originale können eigene Metadaten enthalten und bleiben privat.</p></fieldset>'
                    . '<fieldset class="workshop-rights"><legend>Urhebernennung und Veröffentlichung</legend>'
                    . '<label>Gewünschte Urhebernennung<select name="credit_preference"><option value="undecided">Noch ungeklärt / erst nach Rücksprache</option><option value="named">Name des Urhebers soll genannt werden</option><option value="anonymous">Keine Namensnennung gewünscht (nur wenn berechtigt)</option></select></label>'
                    . '<label>Öffentlicher Urhebername (bei Namensnennung)<input name="credit_name" maxlength="80"></label>'
                    . '<label class="workshop-consent"><input type="checkbox" name="publication_permission" value="1"> Optional: Ich bin zur Freigabe berechtigt und gestatte die unentgeltliche, nicht ausschließliche Nutzung auf dieser Website einschließlich üblicher redaktioneller Bearbeitung. Mein Urheberrecht und Rechte Dritter bleiben unberührt.</label></fieldset>'
                    . '<label class="workshop-consent"><input type="checkbox" name="consent" value="1" required> Ich übermittle die Angaben zur privaten redaktionellen Prüfung.</label>'
                    . (($privacyHref = splitPublicLegalHref('privacy')) === null ? ''
                        : '<p><a href="' . h($privacyHref) . '">Datenschutzerklärung zur Verarbeitung Ihrer Einsendung</a></p>')
                    . '<button type="submit">An die Redaktion senden</button>'
                    . '<p class="workshop-private-note">Einsendungen werden privat redaktionell geprüft. Sie werden nicht automatisch veröffentlicht.</p></form>';
            }
        } else {
            echo '<p class="workshop-empty">Bitte eine Aufgabe auswählen.</p>';
        }
        echo '</section></div>';
    }
    echo '</div>';
    echo '<script src="assets/workshop-location.js" defer></script><script src="assets/workshop-device-maps.js" defer></script>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}

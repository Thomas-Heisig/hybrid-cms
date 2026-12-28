<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-design-history.php';
require_once dirname(__DIR__) . '/core/app/split-website-elements.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance(); $user = splitCurrentUser();
    if ($user === null) { redirect('login.php'); }
    if ($user['role_key'] !== 'admin') { http_response_code(403); exit('Dieser Bereich ist Admins vorbehalten.'); }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) { http_response_code(405); header('Allow: GET, POST'); exit; }
    $resources = splitDesignHistoryResources();
    if ($method === 'POST') {
        checkCsrf();
        $id = $_POST['id'] ?? null; $revision = $_POST['revision'] ?? null;
        if (($_POST['action'] ?? null) !== 'restore' || ($_POST['confirm'] ?? null) !== '1' || !is_string($id) || !is_string($revision)) {
            throw new InvalidArgumentException('Bitte die Wiederherstellung ausdrücklich bestätigen.');
        }
        $entry = splitDesignHistoryRead($id);
        splitDesignHistoryRestore($id, $revision, $user['user_id']);
        redirect('admin-design-history.php?' . http_build_query(['resource' => $entry['resource'], 'saved' => 1]));
    }
    $resource = $_GET['resource'] ?? 'theme-settings';
    $page = filter_var($_GET['page'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
    if (!is_string($resource) || !isset($resources[$resource]) || $page === false) { throw new InvalidArgumentException('Ungültiger Gestaltungsbereich.'); }
    $history = splitDesignHistoryList($resource, $page);
    if ($page > $history['pages']) { http_response_code(404); exit('Diese Seite existiert nicht.'); }
    $id = $_GET['details'] ?? null;
    $snapshot = $id === null ? null : (is_string($id) ? splitDesignHistoryRead($id) : throw new InvalidArgumentException('Ungültige Vorfassung.'));
    if ($snapshot !== null && $snapshot['resource'] !== $resource) { throw new InvalidArgumentException('Die Vorfassung gehört nicht zu diesem Bereich.'); }
    splitHtmlStart($site, 'Gestaltung – Versionsverlauf', true);
    echo '<header class="cms-content-header"><div><h1>Gestaltung – Versionsverlauf</h1><p>Vor jeder Änderung über die Redaktion wird die bisherige Konfiguration privat gesichert. Einzelne Bereiche lassen sich getrennt wiederherstellen.</p></div><a class="cms-secondary-action" href="admin-theme.php">Zu den Themes</a> <a class="cms-secondary-action" href="admin-website.php">Website-Bausteine</a></header>';
    if (($_GET['saved'] ?? null) === '1') { echo '<p role="status">Die Wiederherstellungsanfrage wurde verarbeitet. Ein Theme-Wechsel unterliegt weiterhin der gegebenenfalls erforderlichen Freigabe.</p>'; }
    echo '<nav aria-label="Gestaltungsbereiche" class="cms-tabs cms-page-tabs">';
    foreach ($resources as $key => $definition) {
        echo '<a href="' . h('admin-design-history.php?resource=' . $key) . '"' . ($key === $resource ? ' aria-current="page"' : '') . '>' . h($definition['label']) . '</a>';
    }
    echo '</nav><h2>' . h($resources[$resource]['label']) . '</h2><p>Nur gespeicherte Vorfassungen dieser Website. Externe Git-/Dateiänderungen werden nicht rückwirkend erfasst. Inhalte, Medien und Zugangsdaten werden hier nicht wiederhergestellt.</p>';
    if ($snapshot !== null) {
        $data = splitDesignHistoryPayload($snapshot);
        echo '<article class="cms-dashboard-card"><h3>Vorfassung vom ' . h($snapshot['captured_at']) . ' (UTC)</h3>';
        if ($data === null) { echo '<p>Vor dieser Änderung gab es noch keine gespeicherte Konfiguration; es gelten die Core-Standardwerte.</p>'; }
        elseif ($resource === 'theme-selection') { echo '<p>Gespeichertes Theme: ' . h((string) ($data['theme_id'] ?? 'Bisherige Darstellung')) . '. Frühere Freigaben oder Zeitpläne werden nicht erneut ausgeführt.</p>'; }
        elseif ($resource === 'theme-settings') {
            echo '<ul>'; foreach (($data['themes'] ?? []) as $key => $value) {
                if (is_string($key) && is_array($value)) { echo '<li>' . h($key) . ': ' . count($value) . ' gespeicherte Optionen</li>'; }
            } echo '</ul>';
        } else {
            $data = splitWebsiteElementsValidate($data);
            foreach (['navigation' => 'Navigation', 'footer_links' => 'Fußzeile', 'home_cards' => 'Startseite', 'archive_cards' => 'Sammlungen'] as $key => $label) {
                echo '<h4>' . h($label) . '</h4><ol>'; foreach ($data[$key] as $entry) { echo '<li>' . h($entry['label']) . '</li>'; } echo '</ol>';
            }
        }
        echo '<p>Diese Aktion sichert den aktuellen Stand erneut. Ist ein Ziel oder Bild nicht mehr freigegeben, kann die Wiederherstellung abgelehnt werden.</p><form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="id" value="' . h($snapshot['id']) . '"><input type="hidden" name="revision" value="' . h(splitDesignHistoryRevision($resource)) . '"><input type="hidden" name="action" value="restore"><label><input type="checkbox" name="confirm" value="1" required> Diese Vorfassung als neue Gestaltung übernehmen</label><p><button type="submit">Vorfassung wiederherstellen</button></p></form></article>';
    }
    if ($history['total'] === 0) { echo '<p>Noch keine Vorfassungen. Die erste tatsächliche Änderung sichert den aktuellen Stand.</p>'; }
    else {
        echo '<p>' . (int) $history['total'] . ' Vorfassungen</p><ul class="admin-compact-list">';
        foreach ($history['items'] as $item) {
            echo '<li>';
            if (!$item['valid']) { echo 'Eine Vorfassung ist beschädigt oder nicht diesem Mandanten zugeordnet.'; }
            else { echo '<a href="' . h('admin-design-history.php?' . http_build_query(['resource' => $resource, 'page' => $page, 'details' => $item['id']])) . '">' . h($item['captured_at']) . ' UTC' . ($item['default'] ? ' · Standardwerte' : '') . '</a>'; }
            echo '</li>';
        }
        echo '</ul><nav aria-label="Historienseiten">';
        if ($page > 1) { echo '<a href="' . h('admin-design-history.php?' . http_build_query(['resource' => $resource, 'page' => $page - 1])) . '">Zurück</a> '; }
        echo 'Seite ' . (int) $page . ' von ' . (int) $history['pages'];
        if ($page < $history['pages']) { echo ' <a href="' . h('admin-design-history.php?' . http_build_query(['resource' => $resource, 'page' => $page + 1])) . '">Weiter</a>'; }
        echo '</nav>';
    }
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) { http_response_code(400); exit(h($error->getMessage())); }
catch (Throwable $error) { splitHttpError($error); }

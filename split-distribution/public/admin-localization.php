<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-localization.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) redirect('login.php');
    if ($user['role_key'] !== 'admin') { http_response_code(403); exit('Dieser Bereich ist Admins vorbehalten.'); }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET','POST'], true)) { http_response_code(405); header('Allow: GET, POST'); exit; }
    try { $settings = splitLocalizationSettings($site); }
    catch (Throwable $error) {
        http_response_code(409);
        splitHtmlStart($site, 'Lokalisierung', true);
        echo '<h1>Lokalisierung</h1><p role="alert">Die vorhandene optionale Lokalisierungskonfiguration ist ungültig oder nicht verfügbar. '
            . 'Sie wird nicht überschrieben; die öffentliche Seite verwendet die bisherigen Vorgaben. '
            . 'Bitte die Konfiguration dieser Installation prüfen und gegebenenfalls aus der Sicherung wiederherstellen.</p>';
        splitHtmlEnd('', true); exit;
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        try {
            if (($_POST['action'] ?? null) !== 'save' || !is_string($_POST['enabled_locales'] ?? null)
                || strlen($_POST['enabled_locales']) > 256 || !is_string($_POST['default_locale'] ?? null)
                || !is_string($_POST['content_mode'] ?? null) || !is_string($_POST['ui_mode'] ?? null)
                || !is_string($_POST['revision'] ?? null)) throw new InvalidArgumentException('Ungültige Sprachvorgaben.');
            $enabled = preg_split('/[\s,;]+/', trim($_POST['enabled_locales']), -1, PREG_SPLIT_NO_EMPTY);
            $values = array_replace($settings,['enabled_locales'=>$enabled,'default_locale'=>trim($_POST['default_locale']),
                'content_mode'=>$_POST['content_mode'],'ui_mode'=>$_POST['ui_mode']]);
            splitLocalizationSave($values,$_POST['revision'],$user['user_id']);
            redirect('admin-localization.php?saved=1');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400); $error = $exception->getMessage();
        }
    }
    $available = splitPublishedLocaleCounts(splitContentDatabase(),$site['site_id'],gmdate('Y-m-d\TH:i:s\Z'));
    splitHtmlStart($site,'Lokalisierung',true);
    echo '<header class="cms-content-header"><div><h1>Lokalisierung</h1><p>Sprachvorgaben und Übersetzungsstruktur dieser Website.</p></div>'
        . '<a class="cms-secondary-action" href="admin-website.php">Website-Bausteine</a></header>';
    if ($error !== '') echo '<p role="alert">' . h($error) . '</p>';
    elseif (($_GET['saved'] ?? null) === '1') echo '<p role="status">Sprachvorgaben gespeichert.</p>';
    echo '<section><h2>Inhaltssprachen</h2><p>Die Basissprache bei der Erstellung neuer Inhalte bleibt unverändert: <strong>'
        . h(splitLocaleLabel($site['language'])) . '</strong>. Vorhandene Inhalte, direkte Links, Sprachbeziehungen und Veröffentlichungen werden durch diese Einstellungen nicht geändert.</p>';
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="' . h(splitLocalizationRevision($settings)) . '">'
        . '<label for="locale-enabled">Aktivierte Sprachen der automatischen Auswahl</label><input id="locale-enabled" name="enabled_locales" maxlength="256" value="'
        . h(implode(', ', $settings['enabled_locales'])) . '" placeholder="de, en, en-GB">'
        . '<p>Leer bedeutet alle veröffentlichten Sprachen. Codes mit Komma trennen; ein Basiscode wie en umfasst auch en-GB. '
        . 'Eine explizite Sprachauswahl oder direkte Inhaltsadresse bleibt immer möglich.</p>'
        . '<label for="locale-default">Vorgabesprache</label><input id="locale-default" name="default_locale" required maxlength="5" pattern="[A-Za-z]{2}([-_][A-Za-z]{2})?" value="'
        . h($settings['default_locale']) . '">'
        . '<label for="locale-mode">Vorgabe für Übersichten</label><select id="locale-mode" name="content_mode">';
    foreach (['inherit'=>'Bisherige Theme-Einstellung beibehalten','browser'=>'Browsersprache, dann Vorgabesprache','default'=>'Vorgabesprache','all'=>'Alle Sprachen'] as $value=>$label) {
        echo '<option value="' . h($value) . '"' . ($settings['content_mode']===$value?' selected':'') . '>' . h($label) . '</option>';
    }
    echo '</select><label for="locale-ui">Sprache der übersetzbaren öffentlichen Bedienoberfläche</label><select id="locale-ui" name="ui_mode">';
    foreach (['inherit'=>'Bisherige Oberfläche (Deutsch)','site'=>'Basissprache der Website','content'=>'Gewählte Inhalts- oder Vorgabesprache','de'=>'Deutsch','en'=>'English'] as $value=>$label) {
        echo '<option value="' . h($value) . '"' . ($settings['ui_mode']===$value?' selected':'') . '>' . h($label) . '</option>';
    }
    echo '</select><p>Deutsche und englische Wörterbücher sind enthalten. Fehlende Oberflächentexte fallen auf Deutsch zurück. '
        . 'Inhalte, benutzerdefinierte Menüs, einzelne Themenmodule und die Verwaltung werden nicht automatisch übersetzt.</p>'
        . '<p><button type="submit">Sprachvorgaben speichern</button></p></form></section>'
        . '<section><h2>Veröffentlichte Inhaltssprachen</h2>';
    if ($available === []) echo '<p>Noch keine veröffentlichten Inhalte.</p>';
    else {
        echo '<ul>'; foreach ($available as $locale=>$count) echo '<li><a href="index.php?sprache=' . rawurlencode($locale) . '">' . h(splitLocaleLabel($locale)) . '</a> – ' . $count . ' Inhalte</li>'; echo '</ul>';
    }
    echo '<p>Übersetzungen als eigenständige Inhalte erstellen und im Inhaltseditor mit der Funktion „Öffentliche Übersetzungen“ verbinden. '
        . 'Nur veröffentlichte und aktuell freigegebene Übersetzungen sind öffentlich verknüpft.</p></section>';
    splitHtmlEnd('',true);
} catch (Throwable $error) { splitHttpError($error); }

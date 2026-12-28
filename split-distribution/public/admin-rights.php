<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-rights-requests.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Dieser Bereich ist Admins vorbehalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        try {
            if (isset($_POST['linked_media_ids_text'])) {
                if (!is_string($_POST['linked_media_ids_text']) || strlen($_POST['linked_media_ids_text']) > 36000) throw new InvalidArgumentException('Mediengruppe ungültig.');
                $_POST['linked_media_ids'] = preg_split('/[\s,;]+/', trim($_POST['linked_media_ids_text']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                unset($_POST['linked_media_ids_text']);
            }
            $action = $_POST['action'] ?? 'update';
            if ($action === 'create') {
                $id = splitCreateRightsRequest($_POST, $user['user_id']);
            } elseif ($action === 'update') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $revision = $_POST['revision'] ?? null;
                if ($id === false || !is_string($revision)) {
                    throw new InvalidArgumentException('Die Rechteanfrage ist ungültig.');
                }
                splitUpdateRightsRequest($id, $revision, $_POST, $user['user_id']);
            } else {
                throw new InvalidArgumentException('Die Aktion ist ungültig.');
            }
            redirect('admin-rights.php?saved=1&selected=' . $id . '#rights-' . $id);
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $filters = [];
    foreach (['q', 'status', 'due', 'media', 'content', 'selected', 'create'] as $name) {
        $value = $_GET[$name] ?? '';
        if (!is_string($value) || strlen($value) > 400 || !mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Ungültiger Filter.');
        }
        $filters[$name] = trim($value);
    }
    if (($filters['status'] !== '' && !in_array($filters['status'], SPLIT_RIGHTS_STATUSES, true))
        || !in_array($filters['due'], ['', '1'], true) || !in_array($filters['create'], ['', '1'], true)
        || ($filters['selected'] !== '' && preg_match('/\A[1-9][0-9]{0,18}\z/D', $filters['selected']) !== 1)) {
        throw new InvalidArgumentException('Ungültiger Filter.');
    }
    foreach (['media', 'content'] as $name) {
        if ($filters[$name] !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $filters[$name]) !== 1) {
            throw new InvalidArgumentException('Ungültige Objektkennung.');
        }
    }
    $state = splitRightsRead();
    $today = gmdate('Y-m-d');
    $counts = splitRightsSummary($state, $today);
    $labels = [
        'pending' => 'Ausstehend', 'requested' => 'Anfrage versendet', 'confirmed' => 'Bestätigt',
        'denied' => 'Abgelehnt', 'not_needed' => 'Keine Anfrage erforderlich',
    ];
    $items = array_filter($state['requests'] ?? [], static function (array $entry) use ($filters, $today): bool {
        if (($filters['status'] !== '' && $entry['status'] !== $filters['status'])
            || ($filters['due'] === '1' && !splitRightsDue($entry, $today))
            || ($filters['media'] !== '' && !in_array($filters['media'],splitRightsMediaIds($entry),true))
            || ($filters['content'] !== '' && ($entry['linked_content_id'] ?? '') !== $filters['content'])) {
            return false;
        }
        if ($filters['q'] === '') {
            return true;
        }
        $haystack = implode(' ', array_map(static fn(string $key): string => (string) ($entry[$key] ?? ''),
            ['id', 'media_id', 'subject', 'owner', 'source_url', 'article_slug', 'contact_reference', 'linked_media_id',
                'linked_content_id', 'email_address', 'request_type', 'confirmation', 'scope', 'notes']));
        return mb_stripos($haystack, $filters['q'], 0, 'UTF-8') !== false;
    });
    usort($items, static function (array $a, array $b) use ($today, $filters): int {
        $selectedA = (string) $a['id'] === $filters['selected'];
        $selectedB = (string) $b['id'] === $filters['selected'];
        return ($selectedB <=> $selectedA) ?: ((int) splitRightsDue($b, $today) <=> (int) splitRightsDue($a, $today))
            ?: strcmp($b['updated_at'], $a['updated_at']) ?: ($b['id'] <=> $a['id']);
    });
    $linkedStates = $items === [] ? [] : splitRightsLinkedMediaStates(splitContentDatabase(), $site['site_id'], $items);
    $defaultDraft = "Guten Tag,\n\nich möchte das oben bezeichnete Material im Rahmen unseres redaktionellen Webprojekts verwenden. "
        . "Bitte teilen Sie mir mit, ob eine Veröffentlichung zulässig ist, unter welchen Bedingungen "
        . "und mit welcher Urheber- und Quellenangabe.\n\nVielen Dank und freundliche Grüße";
    $field = static function (string $name, string $label, string $value, int $max = 500, string $type = 'text', bool $required = false): string {
        return '<label>' . h($label) . ' <input type="' . h($type) . '" name="' . h($name)
            . '" maxlength="' . $max . '" value="' . h($value) . '"' . ($required ? ' required' : '') . '></label>';
    };
    $area = static fn(string $name, string $label, string $value): string =>
        '<label>' . h($label) . ' <textarea name="' . h($name) . '" maxlength="4000" rows="5">' . h($value) . '</textarea></label>';
    $new = ($method === 'POST' && ($_POST['action'] ?? null) === 'create') ? $_POST : [];
    $prefill = static fn(string $name, string $fallback = ''): string =>
        is_string($new[$name] ?? null) ? $new[$name] : $fallback;
    splitHtmlStart($site, 'E-Mail · Rechteanfragen', true);
    splitMailAdminTabs('rights');
    echo '<header class="cms-content-header"><div><h1>Rechteanfragen</h1>'
        . '<p>Private Verwaltung der Nutzungsrechte. Anfragen vorbereiten, nach tatsächlichem Versand dokumentieren '
        . 'und Antworten nachhalten. Änderungen bewirken keine Medienfreigabe.</p></div>'
        . '<a class="cms-action-link" href="admin-rights.php?create=1#new-rights">Neue Rechteanfrage</a></header>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<p role="status">Rechtenachweis gespeichert. Eine Medienfreigabe erfolgt dadurch nicht.</p>';
    }
    echo '<section class="content-list-stats" aria-label="Rechteübersicht">';
    foreach (['total' => 'Anfragen gesamt', 'pending' => 'Offen', 'requested' => 'Versendet', 'due' => 'Wiedervorlage fällig'] as $key => $label) {
        $href = $key === 'total' ? 'admin-rights.php' : 'admin-rights.php?' . ($key === 'due' ? 'due=1' : 'status=' . $key);
        echo '<article><a href="' . h($href) . '">' . h($label) . '</a><strong>' . $counts[$key] . '</strong></article>';
    }
    echo '</section><details id="new-rights"' . ($state === null || $new !== [] || $filters['create'] === '1' || $filters['media'] !== '' || $filters['content'] !== '' ? ' open' : '')
        . '><summary>Neue Rechteanfrage anlegen</summary><p>Die Anfrage wird privat und ausstehend gespeichert. '
        . 'Den vorbereiteten Text können Sie selbst kopieren oder nach Konfiguration und Prüfung über den CMS-Versand senden.</p>'
        . '<form method="post" action="admin-rights.php"><input type="hidden" name="csrf" value="' . h(csrfToken())
        . '"><input type="hidden" name="action" value="create">'
        . $field('subject', 'Gegenstand / Bildtitel', $prefill('subject'), 500, 'text', true)
        . $field('owner', 'Rechteinhaber (falls bekannt)', $prefill('owner'))
        . $field('request_type', 'Art der Anfrage', $prefill('request_type', 'Veröffentlichungsrecht'))
        . $field('source_url', 'Originalquelle (URL)', $prefill('source_url'), 500, 'url')
        . $field('email_address', 'E-Mail-Adresse', $prefill('email_address'), 254, 'email')
        . $field('contact_reference', 'Weitere Kontaktangaben (Postanschrift / Formular)', $prefill('contact_reference'))
        . $area('request_draft', 'Anfragetext zum Kopieren', $prefill('request_draft', $defaultDraft))
        . $area('scope', 'Geplante Nutzung', $prefill('scope'))
        . $area('notes', 'Interne Notizen', $prefill('notes'))
        . $field('followup_date', 'Wiedervorlage', $prefill('followup_date'), 10, 'date')
        . $field('linked_content_id', 'Inhalts-ID', $prefill('linked_content_id', $filters['content']), 32)
        . $field('linked_media_id', 'Hauptmedium / Medien-ID', $prefill('linked_media_id', $filters['media']), 32)
        . '<label>Weitere Medien-IDs (max. 1000, jeweils eine pro Zeile)<textarea name="linked_media_ids_text" rows="3" maxlength="36000"></textarea></label>'
        . '<p>IDs können aus Inhaltsliste oder Medienverwaltung übernommen werden. '
        . '<a href="admin-content.php">Inhalte suchen</a> · <a href="admin-media.php">Medien suchen</a></p>'
        . '<button>Rechteanfrage anlegen</button></form></details>';
    echo '<form method="get" action="admin-rights.php" class="cms-content-filters">'
        . $field('q', 'Suche (Titel, Rechteinhaber, Quelle oder ID)', $filters['q'], 128, 'search')
        . '<label>Status <select name="status"><option value="">Alle Status</option>';
    foreach ($labels as $key => $label) {
        echo '<option value="' . h($key) . '"' . ($filters['status'] === $key ? ' selected' : '')
            . '>' . h($label) . ' (' . $counts[$key] . ')</option>';
    }
    echo '</select></label><label><input type="checkbox" name="due" value="1"'
        . ($filters['due'] === '1' ? ' checked' : '') . '> Nur fällige Wiedervorlagen</label>'
        . '<button>Filtern</button> <a href="admin-rights.php">Zurücksetzen</a></form>'
        . '<p>' . count($items) . ' von ' . $counts['total'] . ' Rechteanfragen.</p>';
    if ($state === null) {
        echo '<p>Es existiert noch kein Rechtebestand. Legen Sie die erste Anfrage oben an. '
            . 'Ein historischer Bestand kann alternativ einmalig über <code>core/bin/import-legacy-rights.php</code> importiert werden, '
            . 'bevor die erste Anfrage angelegt wird.</p>';
    } elseif ($items === []) {
        echo '<p>Keine passenden Rechteanfragen vorhanden.</p>';
    } else {
        echo '<div class="admin-compact-list" data-cms-paginate data-cms-page-size="10">';
        foreach ($items as $entry) {
            $id = (int) $entry['id'];
            echo '<details id="rights-' . $id . '" class="admin-compact-item"'
                . ((string) $id === $filters['selected'] ? ' open' : '') . '><summary><span><strong>' . h($entry['subject'])
                . '</strong><small>' . h($entry['owner']) . ' · Anfrage ' . $id
                . ' · geändert ' . h($entry['updated_at']) . '</small></span><span class="admin-compact-badge">'
                . h($labels[$entry['status']]) . (splitRightsDue($entry, $today) ? ' · Wiedervorlage fällig' : '') . '</span></summary>'
                . '<div class="admin-compact-body"><dl>';
            foreach (['owner' => 'Rechteinhaber', 'request_type' => 'Art', 'source_url' => 'Quelle',
                'article_slug' => 'Alte Beitragsadresse', 'created_at' => 'Angelegt',
                'request_sent_date' => 'Versendet am', 'followup_date' => 'Wiedervorlage', 'response_date' => 'Antwort erhalten'] as $key => $label) {
                $value = $entry[$key] ?? '';
                $safeSource = $key === 'source_url' && filter_var($value, FILTER_VALIDATE_URL) !== false
                    && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)
                    && parse_url($value, PHP_URL_USER) === null;
                echo '<dt>' . h($label) . '</dt><dd>' . ($safeSource
                    ? '<a href="' . h($value) . '" rel="noopener noreferrer" target="_blank">' . h($value) . '</a>'
                    : h($value)) . '</dd>';
            }
            echo '<dt>Alte Mediennummer</dt><dd>' . ((int) $entry['media_id'] > 0 ? (int) $entry['media_id'] : '—') . '</dd></dl><p>';
            if ($entry['media_id'] > 0) {
                echo '<a href="admin-media.php?q=' . (int) $entry['media_id'] . '">Alte Mediennummer suchen</a> · ';
            }
            if ($entry['article_slug'] !== '') {
                echo '<a href="admin.php?suche=' . rawurlencode($entry['article_slug']) . '">Alte Beitragsadresse suchen</a> · ';
            }
            if (($entry['linked_content_id'] ?? '') !== '') {
                echo '<a href="admin.php?bearbeiten=' . h($entry['linked_content_id']) . '">Zugeordneten Inhalt öffnen</a> · ';
            }
            if (($entry['linked_media_id'] ?? '') !== '') {
                echo '<a href="admin-media.php?selected=' . h($entry['linked_media_id']) . '">Zugeordnetes Medium öffnen</a>';
                $mediaState = $linkedStates[$entry['linked_media_id']] ?? null;
                $mediaRights = is_array($mediaState) && (int) $mediaState['deleted'] === 0
                    ? (['approved' => 'Freigegeben', 'restricted' => 'Gesperrt', 'unverified' => 'Ungeprüft', 'unknown' => 'Unbekannt']
                        [$mediaState['rights_status']] ?? 'Unbekannt') . ' / ' . $mediaState['status'] : 'Nicht verfügbar';
                echo ' · Aktueller Medienstatus: <strong>' . h($mediaRights) . '</strong>';
            }
            echo '</p><p><strong>E-Mail:</strong> ' . h(splitRightsRecipient($entry) ?: 'Noch nicht ermittelt') . '</p>';
            $mediaIds=splitRightsMediaIds($entry);
            if ($mediaIds!==[]) {
                echo '<details><summary>Medienakte · '.count($mediaIds).' verknüpfte Originaldateien</summary><p>Alle Dateien bleiben intern dem Vorgang zugeordnet. Die verknüpften Originale und Rechteinformationen öffnen sich in der geschützten Medienverwaltung.</p><ul>';
                foreach ($mediaIds as $mediaId) {
                    $m=$linkedStates[$mediaId]??null;
                    echo '<li><a href="admin-media.php?selected='.h($mediaId).'">'.h(is_array($m)?((string)$m['title']?:$mediaId):$mediaId).'</a> · '.h(is_array($m)?((string)$m['mime_type'].' / '.(string)$m['rights_status']):'Nicht verfügbar').'</li>';
                }
                echo '</ul></details>';
            }
            echo '<p><a href="admin-mail-settings.php">E-Mail-Einstellungen</a>';
            if ($entry['status'] === 'pending' && splitRightsRecipient($entry)!=='') echo ' · <a href="admin-mail.php?rights=' . $id . '&amp;kind=request">Anfrage vorbereiten / Versandstatus</a>';
            if ($entry['status'] === 'requested' || ($entry['request_sent_date']??'')!=='') echo ' · <a href="admin-mail.php?rights=' . $id . '&amp;kind=request">Versandnachweis / Gesprächsverlauf</a>';
            if ($entry['status'] === 'confirmed' && splitRightsRecipient($entry)!=='') echo ' · <a href="admin-mail.php?rights=' . $id . '&amp;kind=thanks">Dankesmail prüfen / Versandstatus</a>';
            echo '</p><form method="post" action="admin-rights.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="update"><input type="hidden" name="id" value="' . $id . '">'
                . '<input type="hidden" name="revision" value="' . h(splitRightsRevision($entry)) . '">'
                . '<div class="cms-form-tabs" data-cms-tabs="Rechtenachweis"><div data-cms-tab="Prüfung">'
                . '<label>Status <select name="status">';
            foreach ($labels as $key => $label) {
                echo '<option value="' . h($key) . '"' . ($entry['status'] === $key ? ' selected' : '')
                    . '>' . h($label) . '</option>';
            }
            echo '</select></label>'
                . $area('confirmation', 'Bestätigung / Referenz (z. B. E-Mail oder Archivsignatur)', $entry['confirmation'])
                . $area('scope', 'Nutzungsumfang und Auflagen (z. B. Lizenz, Namensnennung)', $entry['scope'])
                . $area('notes', 'Interne Notizen', $entry['notes'])
                . $field('confirmation_date', 'Bestätigungsdatum', $entry['confirmation_date'], 10, 'date')
                . '<p>Bestätigt erfordert einen Nachweis, ein Datum und einen Nutzungsumfang. '
                . 'Die Medienfreigabe erfolgt weiterhin getrennt in der Medienverwaltung.</p></div>'
                . '<div data-cms-tab="Anfrage und Kontakt">'
                . $field('subject', 'Gegenstand / Bildtitel', $entry['subject'], 500, 'text', true)
                . $field('owner', 'Rechteinhaber', $entry['owner'])
                . $field('request_type', 'Art der Anfrage', $entry['request_type'])
                . $field('source_url', 'Originalquelle (URL)', $entry['source_url'])
                . $field('email_address', 'E-Mail-Adresse', splitRightsRecipient($entry), 254, 'email')
                . $field('contact_reference', 'Weitere Kontaktangaben', $entry['contact_reference'] ?? '')
                . $field('request_subject', 'E-Mail-Betreff der Anfrage (optional)', $entry['request_subject'] ?? '')
                . $field('thanks_subject', 'Dankesmail Betreff (optional)', $entry['thanks_subject'] ?? '')
                . $area('thanks_draft', 'Dankesmail Entwurf (optional, unverändert; mit öffentlichem Beitragslink)', $entry['thanks_draft'] ?? '')
                . $area('request_draft', 'Anfragetext (Versand nach Prüfung)', $entry['request_draft'] ?? $defaultDraft)
                . $field('request_sent_date', 'Tatsächlich versendet am', $entry['request_sent_date'] ?? '', 10, 'date')
                . $field('followup_date', 'Wiedervorlage', $entry['followup_date'] ?? '', 10, 'date')
                . $field('response_date', 'Antwort erhalten am', $entry['response_date'] ?? '', 10, 'date')
                . '</div><div data-cms-tab="Zuordnung">'
                . $field('linked_content_id', 'Inhalts-ID', $entry['linked_content_id'] ?? '', 32)
                . $field('linked_media_id', 'Hauptmedium / Medien-ID', $entry['linked_media_id'] ?? '', 32)
                . '<label>Weitere Medien-IDs (vollständige Medienakte, eine pro Zeile)<textarea name="linked_media_ids_text" rows="6" maxlength="36000">'.h(implode("\n",splitRightsMediaIds($entry))).'</textarea></label>'
                . '</div></div><button>Rechtenachweis speichern</button></form></div></details>';
        }
        echo '</div>';
    }
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(h($error->getMessage()));
} catch (Throwable $error) {
    splitHttpError($error);
}

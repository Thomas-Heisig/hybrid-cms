<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-website-elements.php';
require_once dirname(__DIR__) . '/core/app/split-search-metadata.php';

function websiteRows(mixed $raw, bool $cards = false, bool $navigation = false): array
{
    if (!is_array($raw) || count($raw) > ($navigation ? 40 : 20)) {
        throw new InvalidArgumentException('Ungültige Linkliste oder zu viele Einträge.');
    }
    $rows = [];
    foreach ($raw as $row) {
        if (!is_array($row) || !is_string($row['label'] ?? null) || !is_string($row['target'] ?? null)) {
            throw new InvalidArgumentException('Ungültiger Website-Link.');
        }
        $label = trim($row['label']);
        $target = $row['target'];
        $mediaId = $cards ? ($row['media_id'] ?? null) : '';
        $parent = $navigation ? ($row['parent'] ?? '') : '';
        if (!is_string($mediaId) || !is_string($parent)) {
            throw new InvalidArgumentException('Ungültiges Kartenbild.');
        }
        if ($label === '' && $target === '' && $mediaId === '' && $parent === '') {
            continue;
        }
        $entry = ['label' => $label, 'target' => $target];
        if ($cards) {
            $entry['media_id'] = $mediaId;
        }
        if ($navigation && $parent !== '') {
            $entry['parent'] = $parent;
        }
        $rows[] = $entry;
    }
    return $rows;
}

function websiteRowInputs(string $field, array $rows, array $targets, array $mediaTargets = [], array $targetStatuses = []): void
{
    $legend = match ($field) {
        'navigation' => 'Hauptnavigation', 'footer_links' => 'Fußzeilenlinks',
        'home_cards' => 'Hauptthemen', 'archive_cards' => 'Weitere Sammlungen',
    };
    $description = match ($field) {
        'navigation' => 'Beschriftung und Ziel wählen; optional ein bestehendes Hauptmenü-Ziel als übergeordneten Link wählen. Untermenüs können nicht weiter verschachtelt werden.',
        'footer_links' => 'Je Eintrag Beschriftung und Ziel; die Reihenfolge entspricht der Fußzeile.',
        'home_cards' => 'Je Karte Beschriftung, Ziel und optionales Bild.',
        'archive_cards' => 'Je Karte Beschriftung, Ziel und optionales Bild.',
    };
    echo '<fieldset class="website-link-fieldset"><legend>' . h($legend) . '</legend>'
        . '<p class="website-field-help">' . h($description) . '</p><div data-cms-paginate data-cms-page-size="5"'
        . ($field === 'navigation' ? ' data-website-navigation' : '') . '>';
    $rowLimit = $field === 'navigation' ? 40 : 20;
    for ($index = 0; $index < $rowLimit; $index++) {
        $row = $rows[$index] ?? ['label' => '', 'target' => ''];
        $label = is_string($row['label'] ?? null) ? $row['label'] : '';
        $target = is_string($row['target'] ?? null) ? $row['target'] : '';
        $id = $field . '-' . $index;
        echo '<div class="website-link-row" data-website-row>'
            . '<span class="website-row-number" aria-hidden="true">' . ($index + 1) . '</span>'
            . '<div class="website-row-fields"><div class="website-field"><label class="cms-visually-hidden" for="' . h($id) . '-label">Beschriftung ' . ($index + 1) . '</label>'
            . '<input id="' . h($id) . '-label" name="' . h($field) . '[' . $index . '][label]" maxlength="100" value="'
            . h($label) . '" placeholder="Beschriftung"></div>'
            . '<div class="website-field"><label class="cms-visually-hidden" for="' . h($id) . '-target">Ziel ' . ($index + 1) . '</label>'
            . '<select id="' . h($id) . '-target" name="' . h($field) . '[' . $index . '][target]">'
            . '<option value="">Kein Link</option>';
        if ($target !== '' && !isset($targets[$target])) {
            echo '<option value="' . h($target) . '" selected>'
                . h($targetStatuses[$target] ?? 'Nicht öffentlich verfügbar') . ': ' . h($target) . '</option>';
        }
        foreach ($targets as $key => $name) {
            echo '<option value="' . h($key) . '"' . ($key === $target ? ' selected' : '') . '>'
                . h($name) . '</option>';
        }
        echo '</select></div>';
        if ($field === 'navigation') {
            $parent = is_string($row['parent'] ?? null) ? $row['parent'] : '';
            echo '<div class="website-field"><label for="' . h($id) . '-parent">Übergeordnetes Ziel</label>'
                . '<select id="' . h($id) . '-parent" name="navigation[' . $index . '][parent]">'
                . '<option value="">Hauptmenü</option>';
            if ($parent !== '' && !isset($targets[$parent])) {
                echo '<option value="' . h($parent) . '" selected>Nicht öffentlich verfügbar: ' . h($parent) . '</option>';
            }
            foreach ($targets as $key => $name) {
                echo '<option value="' . h($key) . '"' . ($key === $parent ? ' selected' : '') . '>'
                    . h($name) . '</option>';
            }
            echo '</select></div>';
        }
        if (in_array($field, ['home_cards', 'archive_cards'], true)) {
            $mediaId = is_string($row['media_id'] ?? null) ? $row['media_id'] : '';
            echo '<div class="website-field"><label class="cms-visually-hidden" for="' . h($id) . '-media">Kartenbild ' . ($index + 1) . '</label>'
                . '<select id="' . h($id) . '-media" name="' . h($field) . '[' . $index . '][media_id]">'
                . '<option value="">Kein Bild</option>';
            if ($mediaId !== '' && !isset($mediaTargets[$mediaId])) {
                echo '<option value="' . h($mediaId) . '" selected>Nicht öffentlich verfügbar: ' . h($mediaId) . '</option>';
            }
            foreach ($mediaTargets as $mediaKey => $name) {
                echo '<option value="' . h($mediaKey) . '"' . ($mediaKey === $mediaId ? ' selected' : '') . '>'
                    . h($name) . '</option>';
            }
            echo '</select></div>';
        }
        echo '</div><div class="website-row-actions">'
            . '<button type="button" data-website-move="up" aria-label="Eintrag ' . ($index + 1) . ' nach oben" title="Nach oben" hidden>↑</button>'
            . '<button type="button" data-website-move="down" aria-label="Eintrag ' . ($index + 1) . ' nach unten" title="Nach unten" hidden>↓</button>'
            . '<button type="button" data-website-clear aria-label="Eintrag ' . ($index + 1) . ' leeren" title="Leeren" hidden>×</button>'
            . '</div></div>';
    }
    echo '</div></fieldset>';
}

function websiteLegacyProposal(array $legacy, array $published): array
{
    $values = splitWebsiteElementsDefaults();
    $bySlug = [];
    foreach ($published as $page) {
        $bySlug[$page['slug']][] = $page;
    }
    $skipped = 0;
    $images = 0;
    foreach ([
        ['navigation', $legacy['navigation']['primary'] ?? []],
        ['footer_links', $legacy['footer']['links'] ?? []],
        ['home_cards', $legacy['home']['main_sections'] ?? []],
        ['archive_cards', $legacy['home']['archive_sections'] ?? []],
    ] as [$field, $rows]) {
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new InvalidArgumentException('Eine alte Website-Linkliste ist ungültig.');
        }
        foreach ($rows as $row) {
            $card = in_array($field, ['home_cards', 'archive_cards'], true);
            if (!is_array($row) || !is_string($row['label'] ?? null) || trim($row['label']) === ''
                || strlen($row['label']) > 400 || !mb_check_encoding($row['label'], 'UTF-8')
                || !is_string($row['target'] ?? null)) {
                $skipped++;
                continue;
            }
            $target = $row['target'];
            if (str_starts_with($target, 'page:')) {
                $matches = $bySlug[substr($target, 5)] ?? [];
                $target = count($matches) === 1 && $matches[0]['role_key'] === 'page'
                    ? 'content:' . $matches[0]['content_id'] : '';
            } elseif ($card || !in_array($target,
                ['route:home', 'route:search', 'route:editor', 'route:contact', 'route:image-library'], true)) {
                $target = '';
            }
            if ($target === '' || count($values[$field]) >= ($field === 'navigation' ? 40 : 20)) {
                $skipped++;
                continue;
            }
            $entry = ['label' => trim($row['label']), 'target' => $target];
            if ($card) {
                $entry['media_id'] = '';
                if (($row['image_media_id'] ?? null) !== null && ($row['image_media_id'] ?? '') !== '') {
                    $images++;
                }
            }
            $values[$field][] = $entry;
        }
    }
    foreach ([
        ['footer_note', $legacy['footer']['note'] ?? ''],
        ['home_heading', $legacy['home']['copy']['explore_heading'] ?? ''],
        ['archive_heading', $legacy['home']['copy']['archive_heading'] ?? ''],
    ] as [$field, $text]) {
        if (!is_string($text) || strlen($text) > 720 || !mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Eine alte Website-Beschriftung ist ungültig.');
        }
        $values[$field] = trim($text);
    }
    return [$values, $skipped, $images];
}

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Website-Bausteine verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $saved = splitWebsiteElements();
    $values = $saved;
    $expected = splitWebsiteElementsRevision($saved);
    $error = '';
    $notice = '';
    $legacy = splitWebsiteLegacyElements();
    $published = splitPublishedPages();
    if ($method === 'POST') {
        checkCsrf();
        $expected = is_string($_POST['expected_revision'] ?? null) ? $_POST['expected_revision'] : '';
        $action = $_POST['action'] ?? null;
        if ($action === 'prepare-legacy') {
            try {
                if (($_POST['confirm'] ?? null) !== '1' || $legacy === null
                    || !hash_equals(splitWebsiteElementsRevision($saved), $expected)) {
                    throw new InvalidArgumentException('Die Vorbelegung muss bestätigt werden und einen aktuellen Stand verwenden.');
                }
                [$values, $skipped, $images] = websiteLegacyProposal($legacy, $published);
                $values['branding'] = $saved['branding'];
                $values['public_llms_index'] = $saved['public_llms_index'];
                $values['public_cms_version'] = $saved['public_cms_version'];
                $notice = 'Vorbelegung erstellt, nicht gespeichert und nicht aktiviert. '
                    . $skipped . ' alte Links konnten nicht eindeutig übernommen werden; '
                    . $images . ' Bildzuordnungen müssen geprüft und selbst ausgewählt werden. '
                    . 'Bitte auch die vorgeschlagenen Inhaltsziele anhand ihrer Identität prüfen.';
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                $error = $exception->getMessage();
            }
        } elseif ($action === 'save') {
            foreach (['navigation', 'footer_links', 'home_cards', 'archive_cards'] as $field) {
                if (is_array($_POST[$field] ?? null)) {
                    $values[$field] = array_slice($_POST[$field], 0, $field === 'navigation' ? 40 : 20);
                }
            }
            foreach (['footer_note', 'home_heading', 'archive_heading'] as $field) {
                if (is_string($_POST[$field] ?? null)) {
                    $values[$field] = $_POST[$field];
                }
            }
            if (in_array($_POST['enabled'] ?? null, ['0', '1'], true)) {
                $values['enabled'] = $_POST['enabled'] === '1';
            }
            if (in_array($_POST['home_enabled'] ?? null, ['0', '1'], true)) {
                $values['home_enabled'] = $_POST['home_enabled'] === '1';
            }
            try {
                if (!is_string($_POST['footer_note'] ?? null)
                    || !is_string($_POST['home_heading'] ?? null) || !is_string($_POST['archive_heading'] ?? null)
                    || !in_array($_POST['enabled'] ?? null, ['0', '1'], true)
                    || !in_array($_POST['home_enabled'] ?? null, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Ungültige Website-Bausteine.');
                }
                $updated = ['schema_version' => 1, 'site_id' => $site['site_id'],
                    'enabled' => $_POST['enabled'] === '1',
                    'navigation' => websiteRows($_POST['navigation'] ?? null, false, true),
                    'footer_links' => websiteRows($_POST['footer_links'] ?? null),
                    'footer_note' => trim($_POST['footer_note']),
                    'home_enabled' => $_POST['home_enabled'] === '1',
                    'home_heading' => trim($_POST['home_heading']),
                    'home_cards' => websiteRows($_POST['home_cards'] ?? null, true),
                    'archive_heading' => trim($_POST['archive_heading']),
                    'archive_cards' => websiteRows($_POST['archive_cards'] ?? null, true)];
                $updated['branding'] = $saved['branding'];
                $updated['public_llms_index'] = $saved['public_llms_index'];
                $updated['public_cms_version'] = $saved['public_cms_version'];
                if (array_key_exists('public_cms_version', $_POST)) {
                    if (!in_array($_POST['public_cms_version'], ['0','1'], true)) throw new InvalidArgumentException('Ungültige Versionsanzeige.');
                    $updated['public_cms_version'] = $values['public_cms_version'] = $_POST['public_cms_version'] === '1';
                }
                if (array_key_exists('public_llms_index', $_POST)) {
                    if (!in_array($_POST['public_llms_index'], ['0','1'], true)) {
                        throw new InvalidArgumentException('Ungültige KI-Index-Einstellung.');
                    }
                    $updated['public_llms_index'] = $values['public_llms_index'] = $_POST['public_llms_index'] === '1';
                }
                if (array_key_exists('branding', $_POST)) {
                    $raw = $_POST['branding'];
                    if (!is_array($raw) || !in_array($raw['enabled'] ?? null, ['0','1'], true)
                        || !is_array($raw['social_links'] ?? null) || count($raw['social_links']) > 8) {
                        throw new InvalidArgumentException('Ungültige Markenangaben.');
                    }
                    $brand = ['enabled' => $raw['enabled'] === '1'];
                    foreach (['name','claim','email','phone','address','default_image'] as $field) {
                        if (!is_string($raw[$field] ?? null)) throw new InvalidArgumentException('Ungültige Markenangabe.');
                        $brand[$field] = trim($raw[$field]);
                    }
                    $brand['social_links'] = [];
                    foreach ($raw['social_links'] as $row) {
                        if (!is_array($row) || !is_string($row['label'] ?? null) || !is_string($row['url'] ?? null)) {
                            throw new InvalidArgumentException('Ungültiger Social-Link.');
                        }
                        if (trim($row['label']) === '' && trim($row['url']) === '') continue;
                        $brand['social_links'][] = ['label' => trim($row['label']), 'url' => trim($row['url'])];
                    }
                    $values['branding'] = $brand;
                    $updated['branding'] = splitWebsiteBrandingValidate($brand);
                }
                splitSaveWebsiteElements($updated, $expected, $user['user_id']);
                redirect('admin-website.php?saved=1');
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                $error = $exception->getMessage();
            }
        } else {
            http_response_code(400);
            $error = 'Unbekannte Aktion.';
        }
    }
    $targets = ['route:home' => 'Startseite', 'route:search' => 'Suche',
        'route:editor' => 'Redaktion', 'route:contact' => 'Kontakt (nur wenn aktiviert)',
        'route:image-library' => 'Bildarchiv', 'route:places' => 'Orte', 'route:chronology' => 'Zeitreise',
        'route:topics' => 'Themen', 'route:people' => 'Personenverzeichnis', 'route:all-topics' => 'Alle Themen',
        'route:legends' => 'Sagen und Märchen', 'route:posts' => 'Geschichten', 'route:latest-posts' => 'Neueste Beiträge',
        'route:all-posts' => 'Alle Beiträge', 'route:journeys' => 'Themenreisen',
        'route:sources' => 'Quellenhinweise', 'route:source-references' => 'Quellenhinweise',
        'route:collections' => 'Bibliothek', 'route:places-map' => 'Karte', 'route:places-list' => 'Orte als Liste',
        'route:chronology-index' => 'Chronologie', 'route:chronology-events' => 'Ereignisse und Überlieferungen',
        'route:all-content' => 'Alle Inhalte','route:calculators'=>'Rechner und Tabellen (nur verfügbare Werkzeuge)'];
    require_once dirname(__DIR__) . '/core/app/split-project-catalog.php';
    if (splitProjectRegistryPresent()) $targets['route:projects'] = 'Projekte (nur öffentliche Freigaben)';
    require_once dirname(__DIR__) . '/core/app/split-application-navigation.php';
    foreach (splitApplicationPublicTargets() as $key => $application) $targets[$key] = 'Anwendung · ' . $application['label'];
    $mediaTargets = [];
    $brandImages = [];
    foreach ($published as $page) {
        $targets['content:' . $page['content_id']] = $page['title'] . ' · ' . $page['slug'];
        foreach ($page['public_media'] as $media) {
            $mediaTargets[$media['media_id']] = ($media['title'] ?: $media['media_id']) . ' · ' . $page['title'];
            // public_media already excludes audio, video, documents and unapproved images.
            $brandImages[$page['content_id'] . ':' . $media['media_id']] = $mediaTargets[$media['media_id']];
        }
    }
    $targetStatuses = splitWebsiteUnavailableContentTargets(splitContentDatabase(), $site['site_id'], $values, $targets);
    splitHtmlStart($site, 'Website-Bausteine', true);
    echo '<div class="website-page-heading"><h1>Website-Bausteine</h1>'
        . '<a href="admin-localization.php">Lokalisierung</a> · <a href="index.php" target="_blank" rel="noopener">Website ansehen ↗</a></div>';
    try {
        $publicBase = splitPublicBaseUrl();
        if ($publicBase === null) {
            $seoInfo = 'Suchmaschinen-Metadaten: Keine öffentliche Basisadresse eingerichtet. '
                . 'Betreiber können public_base_url in content-data/site-config/site.json setzen.';
        } else {
            $seoInfo = 'Suchmaschinen-Basisadresse: <code>' . h($publicBase) . '</code>. '
                . '<a href="search-metadata.php?document=sitemap">Sitemap prüfen</a> · '
                . '<a href="search-metadata.php?document=robots">robots.txt prüfen</a>';
        }
    } catch (SplitRuntimeException) {
        $seoInfo = '';
        echo '<p role="alert">Suchmaschinen-Basisadresse ungültig. Bitte public_base_url '
            . 'in content-data/site-config/site.json prüfen.</p>';
    }
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    } elseif ($notice !== '') {
        echo '<p role="status">' . h($notice) . '</p>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<p role="status">Website-Bausteine gespeichert.</p>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Website-Verwaltung">'
        . '<section id="website-bearbeiten" data-cms-tab="Bearbeiten" data-cms-tab-active>';
    echo '<form method="post" action="admin-website.php" data-website-form><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="save">'
        . '<input type="hidden" name="expected_revision" value="' . h($expected) . '">'
        . '<div class="cms-form-tabs" data-cms-tabs="Website-Bausteine"><div data-cms-tab="Navigation">'
        . '<label for="website-enabled">Darstellung</label><select id="website-enabled" name="enabled">'
        . '<option value="0"' . (!$values['enabled'] ? ' selected' : '') . '>Bisherige Darstellung</option>'
        . '<option value="1"' . ($values['enabled'] ? ' selected' : '') . '>Diese Bausteine verwenden</option></select>';
    websiteRowInputs('navigation', $values['navigation'], $targets, [], $targetStatuses);
    echo '</div><div data-cms-tab="Website &amp; Marke">';
    $brand = $values['branding'];
    echo '<p>Diese optionalen Angaben gelten unabhängig vom Menü und Theme. Der öffentliche Anzeigename ändert weder Website-ID noch Adresse. Nur zur Veröffentlichung bestimmte Kontaktdaten eintragen.</p>'
        . '<div class="website-branding-grid"><div class="website-brand-field"><label for="branding-enabled">Markenangaben</label><select name="branding[enabled]" id="branding-enabled">'
        . '<option value="0"' . (!$brand['enabled'] ? ' selected' : '') . '>Deaktiviert</option>'
        . '<option value="1"' . ($brand['enabled'] ? ' selected' : '') . '>Aktiviert</option></select></div>';
    foreach (['name'=>['Website-Anzeigename',120,'text'], 'claim'=>['Untertitel / Claim',400,'text'],
        'email'=>['Öffentliche E-Mail',254,'email'], 'phone'=>['Öffentliche Telefonnummer',64,'tel'],
        'address'=>['Öffentliche Kontaktanschrift',600,'text']] as $field => [$label,$max,$type]) {
        echo '<div class="website-brand-field"><label for="branding-' . h($field) . '">' . h($label) . '</label><input id="branding-' . h($field)
            . '" type="' . h($type) . '" maxlength="' . $max . '" name="branding[' . h($field) . ']" value="' . h($brand[$field]) . '"></div>';
    }
    echo '<div class="website-brand-field website-brand-field-wide"><label for="branding-image">Standardbild für Inhalte ohne Bild</label><select name="branding[default_image]" id="branding-image">'
        . '<option value="">Theme-eigene Platzhalter beibehalten</option>';
    if ($brand['default_image'] !== '' && !isset($brandImages[$brand['default_image']])) {
        echo '<option selected value="' . h($brand['default_image']) . '">Nicht mehr öffentlich verfügbar</option>';
    }
    foreach ($brandImages as $id => $label) {
        echo '<option value="' . h($id) . '"' . ($id === $brand['default_image'] ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></div></div><fieldset class="website-social-fieldset"><legend>Social-Media-Profile</legend>'
        . '<p class="website-field-help">Plattform wählen oder eigenen Namen eingeben, dann die <strong>vollständige HTTPS-Profiladresse</strong>. Keine Einbettung, kein Tracking. Leere Zeilen werden nicht gespeichert.</p>';
    $socialPresets = [
        'Facebook'=>'https://www.facebook.com/…', 'Instagram'=>'https://www.instagram.com/…',
        'X'=>'https://x.com/…', 'YouTube'=>'https://www.youtube.com/@…', 'LinkedIn'=>'https://www.linkedin.com/in/…',
        'TikTok'=>'https://www.tiktok.com/@…', 'Threads'=>'https://www.threads.net/@…',
        'Bluesky'=>'https://bsky.app/profile/…', 'Mastodon'=>'https://instanz.example/@…',
        'Pinterest'=>'https://www.pinterest.com/…', 'GitHub'=>'https://github.com/…',
        'WhatsApp'=>'https://whatsapp.com/channel/…', 'Telegram'=>'https://t.me/…',
        'Vimeo'=>'https://vimeo.com/…', 'Flickr'=>'https://www.flickr.com/photos/…',
    ];
    echo '<datalist id="brand-social-platforms">';
    foreach ($socialPresets as $platform => $example) echo '<option value="' . h($platform) . '"></option>';
    echo '</datalist><p class="website-social-count">' . count($brand['social_links']) . ' von 8 Profilen belegt. Änderungen erst nach Speichern.</p>';
    $visibleSocial = min(8, count($brand['social_links'])+1);
    for ($i=0; $i<8; $i++) {
        if ($i === $visibleSocial) echo '<details class="website-social-more"><summary>Weitere Profilplätze (' . (8-$visibleSocial) . ')</summary>';
        $link = $brand['social_links'][$i] ?? ['label'=>'','url'=>''];
        echo '<div class="website-social-row" data-website-social-row>'
            . '<div class="website-brand-field website-social-platform" hidden data-social-preset-control><label for="brand-social-preset-' . $i . '">Vorauswahl ' . ($i+1) . '</label>'
            . '<select id="brand-social-preset-' . $i . '" data-social-preset><option value="">Individuell</option>';
        foreach ($socialPresets as $platform => $example) {
            echo '<option data-example="' . h($example) . '" value="' . h($platform) . '"' .
                ($link['label'] === $platform ? ' selected' : '') . '>' . h($platform) . '</option>';
        }
        echo '</select></div><div class="website-brand-field"><label for="brand-social-label-' . $i . '">Name ' . ($i+1) . '</label>'
            . '<input id="brand-social-label-' . $i . '" name="branding[social_links][' . $i . '][label]" list="brand-social-platforms" maxlength="100" data-social-label value="' . h($link['label']) . '"></div>'
            . '<div class="website-brand-field"><label for="brand-social-url-' . $i . '">Profiladresse ' . ($i+1) . '</label>'
            . '<input id="brand-social-url-' . $i . '" type="url" name="branding[social_links][' . $i . '][url]" maxlength="1024" data-social-url placeholder="HTTPS-Profiladresse" value="' . h($link['url']) . '"></div></div>';
    }
    if ($visibleSocial < 8) echo '</details>';
    echo '<script defer src="assets/website-branding.js"></script>';
    echo '</fieldset><label for="website-llms-index">KI-Inhaltsindex (nur veröffentlichte gelistete Inhalte)</label>'
        . '<select name="public_llms_index" id="website-llms-index"><option value="0"'
        . (!$values['public_llms_index'] ? ' selected' : '') . '>Aus</option><option value="1"'
        . ($values['public_llms_index'] ? ' selected' : '') . '>Ein</option></select>'
        . '<p>Diese Einstellung steuert nur den öffentlichen Inhaltsindex; keine Änderung an robots.txt oder KI-Trainingsfreigaben.</p>'
        . '</div><div data-cms-tab="Fußzeile">';
    websiteRowInputs('footer_links', $values['footer_links'], $targets, [], $targetStatuses);
    echo '<label for="website-footer-note">Fußzeilenhinweis</label><input id="website-footer-note" '
        . 'name="footer_note" maxlength="180" data-character-limit="180" value="' . h($values['footer_note']) . '">'
        . '<label for="public-cms-version">Installierte CMS-Version öffentlich anzeigen</label><select name="public_cms_version" id="public-cms-version">'
        . '<option value="0"' . (!$values['public_cms_version'] ? ' selected' : '') . '>Aus (empfohlen)</option>'
        . '<option value="1"' . ($values['public_cms_version'] ? ' selected' : '') . '>Ein</option></select>'
        . '<p>Zeigt nur die kurze Release-Bezeichnung in der Fußzeile. Gilt für alle Themes; standardmäßig aus.</p></div>'
        . '<div data-cms-tab="Startseite">';
    echo '<p class="website-field-help">Karten zeigen nur veröffentlichte Inhalte. '
        . 'Kartenbilder müssen freigegeben und der veröffentlichten Zielfassung zugeordnet sein. '
        . 'Alte Galeriezuordnungen werden nicht automatisch übernommen.</p>'
        . '<label for="home-enabled">Startseite</label><select id="home-enabled" name="home_enabled">'
        . '<option value="0"' . (!$values['home_enabled'] ? ' selected' : '') . '>Bisherige Inhaltsliste</option>'
        . '<option value="1"' . ($values['home_enabled'] ? ' selected' : '') . '>Startseitenkarten verwenden</option>'
        . '</select><div class="cms-form-tabs" data-cms-tabs="Startseitenkarten">'
        . '<div data-cms-tab="Hauptthemen"><label for="home-heading">Überschrift Hauptthemen</label>'
        . '<input id="home-heading" name="home_heading" maxlength="180" data-character-limit="180" value="' . h($values['home_heading']) . '">';
    $contentTargets = array_filter($targets, static fn(string $key): bool => str_starts_with($key, 'content:'), ARRAY_FILTER_USE_KEY);
    websiteRowInputs('home_cards', $values['home_cards'], $contentTargets, $mediaTargets, $targetStatuses);
    echo '</div><div data-cms-tab="Sammlungen"><label for="archive-heading">Überschrift Sammlungen</label>'
        . '<input id="archive-heading" name="archive_heading" maxlength="180" data-character-limit="180" value="' . h($values['archive_heading']) . '">';
    websiteRowInputs('archive_cards', $values['archive_cards'], $contentTargets, $mediaTargets, $targetStatuses);
    echo '</div></div></div></div><div class="website-action-bar">'
        . '<span class="website-action-status" aria-live="polite" data-website-action-status>Änderungen gelten nach dem Speichern.</span>'
        . '<button class="cms-button cms-button-primary" type="submit">Website-Bausteine speichern</button>'
        . '</div></form></section>';
    echo '<section id="website-altangaben" data-cms-tab="Hinweise"><h2>Hinweise</h2>'
        . '<p>Inhaltslinks erscheinen nur, solange ihr Ziel veröffentlicht ist. '
        . 'Kontakt erscheint nur bei aktiviertem Kontaktformular.</p>'
        . ($seoInfo !== '' ? '<p>' . $seoInfo . '</p>' : '');
    if ($legacy !== null) {
        echo '<h3>Alte Website-Bausteine</h3>'
            . '<p>Unveränderte Importquelle. Alte Ziele und Medien werden nicht automatisch zugeordnet oder veröffentlicht; '
            . 'bitte die neuen Links anhand der gespeicherten Angaben selbst auswählen. '
            . 'Alte Startseitenbilder und Galerien werden nicht automatisch übernommen.</p>'
            . '<form method="post" action="admin-website.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="prepare-legacy">'
            . '<input type="hidden" name="expected_revision" value="' . h(splitWebsiteElementsRevision($saved)) . '">'
            . '<label><input type="checkbox" name="confirm" value="1" required> '
            . 'Alte Angaben für die Prüfung vorbelegen; noch nicht gespeicherte Formulareingaben werden ersetzt.</label>'
            . '<button type="submit">Alte Angaben vorbelegen</button></form><pre>'
            . h(json_encode($legacy, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
            . '</pre>';
    }
    echo '</section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

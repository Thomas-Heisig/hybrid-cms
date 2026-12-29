<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

function splitThemeCardImage(string $id, string $name): string
{
    $relative = 'assets/theme-' . $id . '-preview.png';
    $path = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D', $id) !== 1 || is_link($path) || !is_file($path)) {
        return '<div class="theme-card-image-fallback" aria-label="' . h($name . ' – Live-Vorschau verfügbar') . '">Vorschau ↗</div>';
    }
    return '<img src="' . h($relative) . '" alt="' . h('Statische Theme-Vorschau: ' . $name) . '">';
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
        exit('Nur Admins dürfen Themes verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $catalog = splitThemeCatalog();
    $selectable = splitSelectableThemeCatalog();
    $coreRelease = splitThemeCoreRelease();
    $error = '';
    $failedCss = null;
    $failedCssTheme = null;
    $failedCssEnabled = false;
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? '';
        $id = $_POST['theme_id'] ?? null;
        if (!is_string($id) || !is_string($action)) {
            http_response_code(400);
            exit('Ungültige Theme-Anfrage.');
        }
        try {
            if ($action === 'activate') {
                $expected = $_POST['expected_theme_id'] ?? null;
                $scheduled = $_POST['scheduled_at'] ?? '';
                if (!is_string($expected) || !is_string($scheduled)) {
                    throw new InvalidArgumentException('Ungültiger Bearbeitungsstand.');
                }
                $scheduledAt = null;
                if ($scheduled !== '') {
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduled, new DateTimeZone('UTC'));
                    if ($date === false || $date->format('Y-m-d\TH:i') !== $scheduled) {
                        throw new InvalidArgumentException('Der geplante Zeitpunkt ist ungültig.');
                    }
                    $scheduledAt = $date->format('Y-m-d\TH:i:s\Z');
                }
                if ($id === 'nordlicht' && !in_array($id, [
                    splitThemeSelectionState()['previous_theme_id'], splitThemeSelectionState()['theme_id']
                ], true)) {
                    throw new InvalidArgumentException('Nordlicht ist keine neue Theme-Auswahl mehr. Verwende Klar mit der Farbvariante Nordlicht.');
                }
                splitThemeRequestChange($id === '' ? null : $id, $expected === '' ? null : $expected,
                    $scheduledAt, $user['user_id']);
            } elseif ($action === 'approve' || $action === 'cancel') {
                $revision = $_POST['revision'] ?? null;
                if (!is_string($revision)) {
                    throw new InvalidArgumentException('Ungültiger Bearbeitungsstand.');
                }
                splitThemeDecideChange($action, $revision, $user['user_id']);
            } elseif ($action === 'copy-nordlicht') {
                $revision = $_POST['revision'] ?? null;
                if ($id !== 'klar' || !is_string($revision) || ($_POST['acknowledge'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Bitte die Übernahme der bisherigen Einstellungen bestätigen.');
                }
                $legacy = splitThemeLayeredOverrides($catalog['nordlicht'], splitThemeSettings()['nordlicht'] ?? []);
                unset($legacy['child_template']);
                $legacy = array_replace(['palette' => 'forest'], $legacy);
                splitSaveThemeSettings('klar', $legacy, $revision, $user['user_id']);
            } elseif ($action === 'child-create') {
                $revision = $_POST['revision'] ?? null;
                $childRevision = $_POST['child_revision'] ?? null;
                $childId = $_POST['child_id'] ?? null;
                $childName = $_POST['child_name'] ?? null;
                $childVersion = $_POST['child_version'] ?? null;
                $layouts = $_POST['layouts'] ?? [];
                if (!is_string($revision) || !is_string($childRevision) || !is_string($childId)
                    || !is_string($childName) || !is_string($childVersion) || !is_array($layouts)) {
                    throw new InvalidArgumentException('Ungültige Kindvorlage.');
                }
                splitSaveThemeChildTemplate($id, $childId, $childName, $childVersion, $layouts,
                    $childRevision, $revision, $user['user_id']);
                redirect('admin-theme.php?configure=' . rawurlencode($id) . '&saved=1#konfiguration');
            } elseif (in_array($action, ['settings', 'settings-preview', 'reset', 'reset-overrides'], true)) {
                $revision = $_POST['revision'] ?? null;
                if (!is_string($revision) || !isset($catalog[$id])) {
                    throw new InvalidArgumentException('Ungültige Theme-Konfiguration.');
                }
                $settings = [];
                if ($action === 'settings' || $action === 'settings-preview') {
                    $custom = $_POST['custom'] ?? [];
                    $values = $_POST['values'] ?? [];
                    if (!is_array($custom) || !is_array($values)
                        || array_diff(array_keys($custom), array_keys($catalog[$id]['config_schema'])) !== []
                        || array_diff(array_keys($values), array_keys($catalog[$id]['config_schema'])) !== []) {
                        throw new InvalidArgumentException('Ungültige Theme-Optionen.');
                    }
                    // Never erase existing options merely because an older/partial form did not send them.
                    $settings = splitThemeSettings()[$id] ?? [];
                    foreach ($catalog[$id]['config_schema'] as $key => $field) {
                        if (!array_key_exists($key, $values) && !isset($custom[$key])) {
                            continue;
                        }
                        if (isset($custom[$key])) {
                            if ($custom[$key] !== '1' || !is_string($values[$key] ?? null)) {
                                throw new InvalidArgumentException('Ungültige Theme-Optionen.');
                            }
                            if ($field['type'] === 'css') {
                                splitThemeParseCustomCss($values[$key]);
                            }
                            $settings[$key] = $field['type'] === 'color'
                                ? strtolower($values[$key]) : $values[$key];
                        } else {
                            unset($settings[$key]);
                        }
                    }
                }
                if ($action === 'reset-overrides') {
                    $storedProfile = splitThemeSettings()[$id]['child_template'] ?? SPLIT_THEME_CHILD_PARENT;
                    if ($storedProfile !== SPLIT_THEME_CHILD_PARENT) {
                        $settings = ['child_template' => $storedProfile];
                    }
                }
                splitSaveThemeSettings($id, $settings, $revision, $user['user_id']);
            } else {
                throw new InvalidArgumentException('Unbekannte Aktion.');
            }
            if ($action === 'settings-preview') {
                redirect('admin-theme.php?configure=' . rawurlencode($id) . '&live_preview=' . rawurlencode($id) . '&saved=1#live-preview');
            }
            redirect('admin-theme.php?saved=1');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
            $submittedCss = $_POST['values']['custom_css'] ?? null;
            if (in_array($action, ['settings','settings-preview'], true) && isset($catalog[$id]) && is_string($submittedCss)
                && mb_check_encoding($submittedCss, 'UTF-8')) {
                $failedCss = mb_strcut($submittedCss, 0, SPLIT_THEME_CUSTOM_CSS_MAX_BYTES, 'UTF-8');
                $failedCssTheme = $id;
                $failedCssEnabled = ($_POST['custom']['custom_css'] ?? null) === '1';
            }
        }
    }
    $state = splitThemeSelectionState();
    $selected = $state['theme_id'];
    $settings = splitThemeSettings();
    $confirm = $_GET['confirm'] ?? null;
    $configure = $_GET['configure'] ?? $failedCssTheme;
    $livePreview = $_GET['live_preview'] ?? null;
    $previewSize = $_GET['preview_size'] ?? 'desktop';
    if (($livePreview !== null && (!is_string($livePreview) || !isset($catalog[$livePreview])))
        || !is_string($previewSize) || !in_array($previewSize, ['desktop', 'mobile'], true)) {
        http_response_code(400);
        exit('Unbekannte Theme-Vorschau.');
    }
    if (($confirm !== null && (!is_string($confirm) || ($confirm !== '' && !isset($catalog[$confirm]))))
        || ($configure !== null && (!is_string($configure) || !isset($catalog[$configure])))) {
        http_response_code(400);
        exit('Unbekanntes Theme.');
    }
    $actor = null;
    if ($state['actor_id'] !== null) {
        $query = splitCmsDatabase()->prepare('SELECT display_name FROM cms_users WHERE site_id = :site AND user_id = :id');
        $query->execute(['site' => $site['site_id'], 'id' => $state['actor_id']]);
        $actor = $query->fetchColumn();
    }
    splitHtmlStart($site, 'Themes', true);
    echo '<p><a class="theme-button" href="admin-theme-builder.php">Theme Builder · eigene Themes erstellen</a>';
    if (is_file(__DIR__.'/admin-performance.php')&&!is_link(__DIR__.'/admin-performance.php')) {
        echo ' · <a href="admin-performance.php">Ausgabe, Vor-Rendering und Cache</a>';
    }
    echo '</p>';
    $overrideCount = count(array_intersect(array_keys($settings), array_keys($catalog)));
    echo '<div class="theme-page"><header class="theme-page-head"><div><p class="theme-eyebrow">Website · Gestaltung</p>'
        . '<h1>Themes</h1><p>Website: ' . h($site['site_name']) . ' · Auswahl gilt nur für diese Website.</p></div>'
        . '<a class="theme-button theme-button--secondary" href="index.php" target="_blank" rel="noopener">Website ansehen ↗</a></header>';
    if ($error !== '') {
        echo '<p class="theme-notice" role="alert">' . h($error) . '</p>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<p class="theme-notice" role="status">Die Änderung wurde gespeichert.</p>';
    }
    echo '<section class="theme-overview" aria-label="Theme-Übersicht">'
        . '<article><span>Verfügbar</span><strong>' . count($selectable) . '</strong><small>Core-Themes</small></article>'
        . '<article><span>Aktives Theme</span><strong>' . ($selected === null ? 'Keines' : h($catalog[$selected]['name'])) . '</strong><small>'
        . ($selected === null ? 'Bisherige Darstellung' : 'Aktiv auf dieser Website') . '</small></article>'
        . '<article><span>Website-Overrides</span><strong>' . $overrideCount . '</strong><small>Gespeicherte Konfigurationen</small></article>'
        . '<article><span>Geplante Änderung</span><strong>' . (is_array($state['pending_change']) ? 'Ja' : 'Nein') . '</strong><small>'
        . (is_array($state['pending_change']) ? 'Freigabe oder Wechsel offen' : 'Keine Änderung offen') . '</small></article>'
        . '</section>';
    echo '<p>Core-Pakete werden mit dem CMS bereitgestellt. Kein Upload und keine Code-Bearbeitung. '
        . 'Einstellungen bleiben beim Theme-Wechsel erhalten. '
        . '<a href="admin-site-portfolio.php">Theme-Iststände im Website-Portfolio</a></p>';

    if ($confirm !== null) {
        $issues = splitThemeCompatibility(splitPublishedPages(), splitContentDatabase(), $site['site_id']);
        $targetName = $confirm === '' ? 'Bisherige Darstellung' : $catalog[$confirm]['name'] . ' v' . $catalog[$confirm]['version'];
        $currentName = $selected === null ? 'Bisherige Darstellung' : $catalog[$selected]['name'] . ' v' . $catalog[$selected]['version'];
        echo '<section class="theme-panel" aria-labelledby="confirm-title"><p class="theme-eyebrow">Bestätigung</p>'
            . '<h2 id="confirm-title">Theme wechseln?</h2><p><strong>' . h($currentName) . ' → ' . h($targetName)
            . '</strong> für ' . h($site['site_name']) . '.</p><ul>'
            . '<li>Die Konfiguration des bisherigen Themes bleibt gespeichert.</li>'
            . '<li>Die Core-Themes verwenden denselben Inhalts- und Baustein-Renderer.</li>'
            . '<li>Der Wechsel wird im Auditprotokoll erfasst.</li></ul>'
            . splitThemeCompatibilityHtml($issues);
        if ($confirm !== '') {
            $coreCompatibility = splitThemeCoreCompatibility($coreRelease['installed'], $catalog[$confirm]['release']);
            if ($coreCompatibility === 'outside') {
                echo '<p role="alert">Warnung: Der installierte Core liegt außerhalb des angegebenen Kompatibilitätsbereichs dieses Themes.</p>';
            } elseif ($coreCompatibility === 'unknown') {
                echo '<p>Die Core-Kompatibilität dieses Themes ist nicht bekannt.</p>';
            }
        }
        echo '<p>Geprüft werden Funktionsblöcke in veröffentlichten strukturierten Texten und definierte redaktionelle Pflichtfelder; Entwürfe nicht.</p>'
            . '<div class="theme-actions">'
            . '<a class="theme-button theme-button--secondary" href="admin-theme.php">Abbrechen</a>';
        if ($confirm !== '') {
            echo '<a class="theme-button theme-button--secondary" target="_blank" rel="noopener" href="'
                . h(splitThemePreviewUrl($confirm)) . '">Vorschau öffnen ↗</a>';
        }
        echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="activate"><input type="hidden" name="theme_id" value="'
            . h($confirm) . '"><input type="hidden" name="expected_theme_id" value="' . h($selected ?? '') . '">'
            . '<label>Optional: Zeitpunkt in UTC <input type="datetime-local" name="scheduled_at"></label> '
            . '<button class="theme-button" type="submit">'
            . ($site['require_theme_approval'] ? 'Freigabe anfordern' : 'Wechsel bestätigen')
            . '</button></form></div></section>';
    }

    if ($livePreview !== null) {
        $previewName = $catalog[$livePreview]['name'];
        $previewLink = 'admin-theme.php?live_preview=' . rawurlencode($livePreview);
        echo '<section class="theme-panel theme-live-panel" id="live-preview" aria-labelledby="theme-live-heading">'
            . '<div class="theme-page-head"><div><p class="theme-eyebrow">Live-Vorschau</p><h2 id="theme-live-heading">'
            . h($previewName) . '</h2><p>Die echte Website mit ihren aktuellen veröffentlichten Inhalten und gespeicherten '
            . 'Theme-Einstellungen. Nur Ansicht, keine Aktivierung.</p></div><div class="theme-actions">'
            . '<a class="theme-button theme-button--secondary" href="' . h($previewLink . '&preview_size=desktop#live-preview')
            . '"' . ($previewSize === 'desktop' ? ' aria-current="true"' : '') . '>Desktop</a>'
            . '<a class="theme-button theme-button--secondary" href="' . h($previewLink . '&preview_size=mobile#live-preview')
            . '"' . ($previewSize === 'mobile' ? ' aria-current="true"' : '') . '>Mobil</a>'
            . '<a class="theme-button theme-button--secondary" target="_blank" rel="noopener noreferrer" href="'
            . h(splitThemePreviewUrl($livePreview)) . '">Interaktiv im neuen Tab öffnen</a>'
            . '<a href="admin-theme.php">Schließen</a></div></div>'
            . '<div class="theme-live-viewport theme-live-viewport--' . h($previewSize) . '"><iframe title="'
            . h('Live-Vorschau: ' . $previewName) . '" src="' . h(splitThemePreviewUrl($livePreview, true))
            . '" sandbox="allow-same-origin" referrerpolicy="no-referrer" loading="eager"></iframe></div>'
            . '<p><small>Die eingebettete Vorschau dient nur zur visuellen Prüfung. Navigation und interaktive Elemente '
            . 'stehen in der Vorschau im neuen Tab zur Verfügung. Nach 20 Minuten bitte neu öffnen.</small></p></section>';
    }

    if ($configure !== null) {
        $theme = $catalog[$configure];
        $effective = splitThemeEffectiveSettings($configure);
        $overrides = $settings[$configure] ?? [];
        $child = splitThemeChildForSettings($theme, $overrides);
        echo '<section class="theme-panel" id="konfiguration"><p class="theme-eyebrow">Konfiguration</p><h2>'
            . h($theme['name']) . ' konfigurieren</h2><p>Aktiviere einen Website-Override oder verwende den Theme-Default. '
            . 'Die Akzentfarbe sollte auf ausreichenden Kontrast geprüft werden.</p><form method="post" class="theme-config">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="settings">'
            . '<input type="hidden" name="theme_id" value="' . h($configure) . '"><input type="hidden" name="revision" value="'
            . h(splitThemeSettingsRevision($settings)) . '">';
        $groups = ['inheritance' => ['Vorlagenvererbung', ['child_template']], 'design' => ['Gestaltung', ['accent', 'background', 'font', 'width', 'header',
                'header_position', 'navigation_alignment', 'navigation_style', 'footer_layout',
                'box_style', 'image_style', 'section_spacing', 'animation', 'palette', 'heading_font']],
            'typography' => ['Typografie & Bedienelemente', ['secondary_accent', 'body_size', 'body_line_height', 'heading_scale', 'button_shape', 'link_style']],
            'layout' => ['Raster & Mobilgeräte', ['page_gutter', 'desktop_columns', 'grid_gap', 'mobile_menu', 'mobile_columns', 'mobile_spacing']],
            'media-layout' => ['Bilder & Galerien', ['card_ratio', 'card_fit', 'mobile_media', 'gallery_columns', 'caption_style']],
            'custom-css' => ['Eigenes CSS (Expert)', ['custom_css']],
            'brand' => ['Marke und Symbole', ['logo', 'favicon']],
            'home' => ['Startseite', ['hero_image', 'hero_label', 'hero_title', 'hero_intro',
                'hero_button', 'hero_art_text', 'hero_art_caption', 'home_layout', 'discover_slot_1', 'discover_slot_2', 'discover_slot_3', 'discover_slot_4']],
            'regions' => ['Regionen', ['hero', 'discover', 'recent', 'discover_title', 'recent_title', 'source_link_label', 'timeline_anchors']],
            'language' => ['Sprache', ['language_selector', 'language_default']],
            'accessibility' => ['Lesedarstellung', ['reader_controls', 'reader_size_default', 'reader_contrast_default']],
            'illustrations' => ['Übersichten & Bilder', ['places_title', 'place_art', 'story_art', 'landscape_art',
                'placeholder_1', 'placeholder_2', 'placeholder_3', 'image_tone', 'cover_art']],
            'workshop' => ['Themenwerkstatt', ['topics_workshop', 'topics_workshop_title', 'topics_workshop_intro']]];
        // Every validated schema field is reachable, including additions from future theme packages.
        $assigned = [];
        foreach ($groups as $group) {
            $assigned = array_merge($assigned, $group[1]);
        }
        $remaining = array_values(array_diff(array_keys($theme['config_schema']), $assigned));
        if ($remaining !== []) {
            $groups['all-other'] = ['Weitere Einstellungen', $remaining];
        }
        $groups = array_filter($groups, static fn(array $group): bool =>
            array_intersect($group[1], array_keys($theme['config_schema'])) !== []);
        echo '<div class="theme-tabs" role="tablist" aria-label="Theme-Einstellungen" hidden>';
        foreach ($groups as $groupId => [$label]) {
            echo '<button type="button" role="tab" id="theme-tab-' . h($groupId) . '" aria-controls="theme-panel-'
                . h($groupId) . '" aria-selected="false">' . h($label) . '</button>';
        }
        echo '</div>';
        $availableLogos = [];
        if (isset($theme['config_schema']['logo'])) {
            foreach (splitPublishedPages() as $logoPage) {
                foreach ($logoPage['public_media'] as $image) {
                    $availableLogos[$image['media_id']] = $image['title'] ?: $image['media_id'];
                }
            }
            $assetDirectory = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
            if (is_dir($assetDirectory) && !is_link($assetDirectory)) {
                foreach (new FilesystemIterator($assetDirectory, FilesystemIterator::SKIP_DOTS) as $asset) {
                    $name = $asset->getFilename();
                    if (!$asset->isLink() && $asset->isFile()
                        && preg_match('/\A[a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp)\z/D', $name) === 1) {
                        $availableLogos['asset:' . $name] = $name . ' · öffentliche Website-Datei';
                    }
                }
                $siteAssets = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-assets';
                if (is_dir($siteAssets) && !is_link($siteAssets)) {
                    foreach (new FilesystemIterator($siteAssets, FilesystemIterator::SKIP_DOTS) as $asset) {
                        $name = $asset->getFilename();
                        if (splitThemeSiteAssetPath($name) !== null) {
                            $availableLogos['siteasset:' . $name] = $name . ' · Website-Daten';
                        }
                    }
                }
            }
        }
        foreach ($groups as $groupId => [$label, $keys]) {
            echo '<section id="theme-panel-' . h($groupId) . '" role="tabpanel" aria-labelledby="theme-tab-'
                . h($groupId) . '" data-theme-panel><h3>' . h($label) . '</h3>';
            if ($groupId === 'inheritance') {
                echo '<p>Kindvorlagen erben das vollständige Layout der Basisvorlage. Nur gespeicherte '
                    . 'Gestaltungs- und Layoutvorgaben überschreiben den Standard; individuelle Website- '
                    . 'und Inhalts-Overrides haben weiterhin Vorrang.</p>';
                if ($theme['child_templates_invalid']) {
                    echo '<p role="alert">Der optionale Kindvorlagen-Katalog ist nicht gültig. '
                        . 'Die Basisvorlage bleibt vollständig verfügbar; vorhandene Einstellungen bleiben erhalten.</p>';
                } elseif ($child === null && ($overrides['child_template'] ?? SPLIT_THEME_CHILD_PARENT) !== SPLIT_THEME_CHILD_PARENT) {
                    echo '<p role="alert">Die ausgewählte Kindvorlagen-Version fehlt. '
                        . 'Die Basisvorlage wird bis zur Wiederherstellung verwendet.</p>';
                }
                if ($child !== null && $child['layouts'] !== []) {
                    echo '<dl>';
                    foreach ($child['layouts'] as $role => $layout) {
                        echo '<dt>' . h(splitContentTypeLabel($role)) . '</dt><dd>' . h(SPLIT_CONTENT_LAYOUT_TYPES[$layout]) . '</dd>';
                    }
                    echo '</dl>';
                }
            }
            if ($groupId === 'design') {
                if (isset($theme['config_schema']['palette'])) {
                    echo '<p>Die Farbvariante bestimmt die Grundfarben und Schrift. Individuelle Akzent-, Hintergrund- und Schrift-Overrides haben Vorrang. Nordlicht ist eine Farbvariante desselben Themes.</p>';
                }
                echo '<div class="theme-color-profiles"><label for="theme-color-profile">Farbprofil</label>'
                    . '<select id="theme-color-profile" data-theme-color-profile>'
                    . '<option value="">Eigenes Profil / nicht ändern</option>'
                    . '<option data-accent="#21472d" data-background="#f5f0e7">Heimat &amp; Natur</option>'
                    . '<option data-accent="#155e75" data-background="#f3f6f7">Klar &amp; Kühl</option>'
                    . '<option data-accent="#8a4b20" data-background="#f8f2e8">Warm &amp; Historisch</option>'
                    . '<option data-accent="#333333" data-background="#f5f5f5">Monochrom</option>'
                    . '</select><small>Übernimmt Akzent und Hintergrund. Erst „Einstellungen speichern“ aktiviert das Profil.</small></div>';
            }
            if ($groupId === 'brand') {
                echo '<p class="theme-media-help">Logo und Favicon wählen ein freigegebenes Bild aus veröffentlichten Inhalten '
                    . 'oder den Website-Dateien. Neue Bilder kannst du im <a href="admin-media.php">Medienarchiv hochladen</a> '
                    . 'und nach der redaktionellen Freigabe hier auswählen.</p>';
            }
            if ($groupId === 'home') {
                echo '<p class="theme-media-help">Startseitenkarten, Beitragsziele und Kartenbilder bearbeitest du kompakt in den '
                    . '<a href="admin-website.php">Website-Bausteinen</a>.</p>';
            }
            foreach ($keys as $key) {
                if (!isset($theme['config_schema'][$key])) {
                    continue;
                }
                $field = $theme['config_schema'][$key];
            $value = $effective[$key] ?? $field['default'];
            echo '<fieldset><legend>' . h($field['label']) . '</legend><label><input type="checkbox" name="custom['
                . h($key) . ']" value="1"' . (($key === 'custom_css' && $failedCssTheme === $configure ? $failedCssEnabled : isset($overrides[$key])) ? ' checked' : '')
                . '> Website-Override verwenden</label> ';
            if ($field['type'] === 'color') {
                echo '<input aria-label="' . h($field['label']) . '" type="color" name="values[' . h($key)
                    . ']" value="' . h($value) . '">';
            } elseif ($field['type'] === 'text') {
                echo '<input aria-label="' . h($field['label']) . '" type="text" maxlength="250" name="values['
                    . h($key) . ']" value="' . h($value) . '">';
            } elseif ($field['type'] === 'css') {
                $cssValue = $failedCssTheme === $configure && $failedCss !== null ? $failedCss : $value;
                echo '<p>Begrenzte CSS-Regeln ausschließlich für sichtbare Inhalte. Keine Uploads, URLs, Skripte, '
                    . 'freien Selektoren, At-Regeln oder Layout-Manipulationen. Updates bewahren den Website-Override. '
                    . 'Änderungen an einem aktiven Theme werden beim Speichern sichtbar. Die Vorschau aktiviert kein anderes Theme.</p>'
                    . '<textarea rows="12" cols="64" spellcheck="false" maxlength="' . SPLIT_THEME_CUSTOM_CSS_MAX_BYTES
                    . '" aria-label="Eigenes CSS" name="values[' . h($key) . ']">' . h($cssValue) . '</textarea>'
                    . '<small>Maximal 2048 Zeichen (ASCII), 16 Regeln und 64 Deklarationen. '
                    . 'Zum Zurücksetzen nur den Website-Override oben abwählen und speichern.</small>'
                    . '<details><summary>Erlaubte Selektoren und Eigenschaften anzeigen</summary><dl>';
                foreach (splitThemeCustomCssSelectors() as $selector => $properties) {
                    echo '<dt><code>' . h($selector) . '</code></dt><dd>' . h(implode(', ', $properties)) . '</dd>';
                }
                echo '</dl><p>Farben: <code>#123456</code>; Schriftgrößen 12–64 px, Zeilenhöhe 1.2–2.4, Rahmen 0–4 px, '
                    . 'Radius und Innenabstand 0–32 px. Längen auch in rem.</p><pre><code>h2 { color: #355577; font-size: 28px; }' . "\n"
                    . '.atlas-card { border-color: #355577; border-style: solid; border-width: 1px; border-radius: 8px; }</code></pre></details>'
                    . '<button class="theme-button" name="action" value="settings-preview" type="submit">Speichern und echte Vorschau öffnen</button>';
            } elseif ($field['type'] === 'media') {
                echo '<select aria-label="' . h($field['label']) . '" name="values[' . h($key) . ']">'
                    . '<option value="">Theme-Vorgabe</option><option value="none"'
                    . ($value === 'none' ? ' selected' : '') . '>Kein Bild</option>';
                if ($value !== '' && $value !== 'none' && !isset($availableLogos[$value])) {
                    echo '<option selected value="' . h($value) . '">Nicht mehr öffentlich verfügbar</option>';
                }
                foreach ($availableLogos as $mediaId => $label) {
                    echo '<option value="' . h($mediaId) . '"' . ($mediaId === $value ? ' selected' : '') . '>'
                        . h($label) . '</option>';
                }
                echo '</select><small>Auswahl: freigegebene Bilder veröffentlichter Inhalte oder Website-Dateien. '
                    . 'Ausgewählte Website-Dateien werden öffentlich ausgeliefert.</small>';
            } else {
                echo '<select aria-label="' . h($field['label']) . '" name="values[' . h($key) . ']">';
                if ($key === 'child_template' && !array_key_exists($value, $field['choices'])) {
                    echo '<option selected value="' . h($value) . '">Nicht mehr verfügbar: ' . h($value) . '</option>';
                }
                foreach ($field['choices'] as $choice => $label) {
                    echo '<option value="' . h((string) $choice) . '"' . ((string) $choice === $value ? ' selected' : '') . '>'
                        . h($label) . '</option>';
                }
                echo '</select>';
            }
            if ($field['type'] !== 'media') {
                echo '<small>Default: ' . h($field['type'] === 'choice' ? $field['choices'][$field['default']] : $field['default'])
                    . '</small>';
            }
            if ($key !== 'child_template' && $child !== null && array_key_exists($key, $child['defaults'])) {
                echo '<small>Dieser Wert wird ohne Website-Override aus der gewählten Kindvorlage geerbt.</small>';
            }
            echo '</fieldset>';
            }
            echo '</section>';
        }
        echo '<div class="theme-actions"><button class="theme-button">Einstellungen speichern</button>'
            . '<button class="theme-button theme-button--secondary" name="action" value="reset">Alle auf Default zurücksetzen</button>'
            . ($child === null ? '' : '<button class="theme-button theme-button--secondary" name="action" value="reset-overrides">Nur Website-Overrides entfernen (Kindvorlage behalten)</button>')
            . '<a href="admin-theme.php">Schließen</a></div></form><script src="assets/theme-tabs.js" defer></script>';
        if (!$theme['child_templates_invalid']) {
            echo '<details><summary>Kindvorlage als neue Version anlegen</summary>'
                . '<p>Die gespeicherten individuellen Einstellungen und geerbten Overrides werden übernommen. '
                . 'Unveränderte Basiseinstellungen werden weiterhin geerbt. Die neue Version wird nicht automatisch aktiviert.</p>'
                . '<form method="post"><input type="hidden" name="action" value="child-create">'
                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="theme_id" value="' . h($configure) . '">'
                . '<input type="hidden" name="revision" value="' . h(splitThemeSettingsRevision($settings)) . '">'
                . '<input type="hidden" name="child_revision" value="' . h($theme['child_templates_revision']) . '">'
                . '<label>Kennung <input name="child_id" required maxlength="63" pattern="[a-z][a-z0-9-]{0,62}"></label>'
                . '<label>Name <input name="child_name" required maxlength="120"></label>'
                . '<label>Version <input name="child_version" value="1.0.0" required maxlength="11" pattern="[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}"></label>'
                . '<fieldset><legend>Optionale Darstellung nach Inhaltstyp (individuelle Inhalts-Layouts haben Vorrang)</legend>';
            foreach (splitContentTypeLabels() as $role => $label) {
                echo '<label>' . h($label) . ' <select name="layouts[' . h($role) . ']"><option value="">Basisvorlage</option>';
                foreach (SPLIT_CONTENT_LAYOUT_TYPES as $layout => $layoutLabel) {
                    echo '<option value="' . h($layout) . '"' . (($child['layouts'][$role] ?? null) === $layout ? ' selected' : '')
                        . '>' . h($layoutLabel) . '</option>';
                }
                echo '</select></label>';
            }
            echo '</fieldset><button type="submit">Kindvorlagen-Version anlegen</button></form></details>';
        }
        if ($configure === 'klar' && ($selected === 'nordlicht' || isset($settings['nordlicht']))) {
            echo '<details><summary>Bisherige Nordlicht-Einstellungen in Klar übernehmen</summary>'
                . '<p>Die gespeicherten Nordlicht-Einstellungen bleiben unverändert. Nur nach Bestätigung ersetzt die Kopie die bisherigen Klar-Overrides. Das aktive Theme wird nicht gewechselt.</p>'
                . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken())
                . '"><input type="hidden" name="action" value="copy-nordlicht"><input type="hidden" name="theme_id" value="klar">'
                . '<input type="hidden" name="revision" value="' . h(splitThemeSettingsRevision($settings)) . '">'
                . '<label><input type="checkbox" name="acknowledge" value="1" required> Klar-Overrides durch Nordlicht-Einstellungen ersetzen</label>'
                . '<button type="submit">Einstellungen kopieren</button></form></details>';
        }
        if ($configure === 'nordlicht') {
            echo '<p>Dies ist die erhaltene Nordlicht-Bestandskonfiguration. Neue Auswahlen nutzen Klar. '
                . '<a href="admin-theme.php?configure=klar#konfiguration">In Klar übernehmen</a></p>';
        }
        echo '</section>';
    }

    echo '<section class="theme-panel"><p class="theme-eyebrow">Aktives Theme</p>';
    if ($selected === null) {
        echo '<h2>Bisherige Darstellung</h2><p>Es ist noch kein Core-Theme aktiviert.</p>';
    } else {
        $active = $catalog[$selected];
        echo '<div class="theme-active">' . splitThemeCardImage($selected, $active['name'])
            . '<div><span class="theme-badge">Aktiv</span><h2>' . h($active['name']) . ' · v' . h($active['version'])
            . '</h2><p>' . h($active['description']) . '</p><p>Aktiv seit: '
            . h($state['activated_at'] ?? 'nicht erfasst') . ' · ' . h(is_string($actor) ? $actor : 'Person nicht erfasst')
            . '</p><div class="theme-actions"><a class="theme-button" href="admin-theme.php?configure=' . rawurlencode($selected)
            . '#konfiguration">Konfigurieren</a><a class="theme-button theme-button--secondary" href="'
            . h(splitThemePreviewUrl($selected)) . '" target="_blank" rel="noopener">Vorschau ↗</a>'
            . '<a class="theme-button theme-button--secondary" href="admin-theme.php?confirm=">Deaktivieren</a></div></div></div>';
    }
    if ($state['previous_theme_id'] !== null && $state['previous_theme_id'] !== $selected) {
        $previous = $catalog[$state['previous_theme_id']];
        echo '<p><a href="admin-theme.php?confirm=' . rawurlencode($previous['id']) . '">Zurück zu '
            . h($previous['name']) . ' v' . h($previous['version']) . '</a> (mit Bestätigung)</p>';
    }
    if (is_array($state['pending_change'])) {
        $pending = $state['pending_change'];
        $targetName = $pending['target'] === null ? 'Bisherige Darstellung' : $catalog[$pending['target']]['name'];
        $revision = hash('sha256', json_encode($pending, JSON_THROW_ON_ERROR));
        echo '<div class="theme-notice"><strong>'
            . ($pending['status'] === 'pending' ? 'Freigabe ausstehend' : 'Wechsel geplant')
            . ':</strong> ' . h($targetName) . ' · '
            . h($pending['scheduled_at'] ?? 'nach Freigabe') . '<div class="theme-actions">';
        foreach (['approve' => 'Freigeben', 'cancel' => 'Zurückziehen'] as $action => $label) {
            if ($action === 'approve' && ($pending['status'] !== 'pending' || $pending['requester'] === $user['user_id'])) {
                continue;
            }
            echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="theme_id" value=""><input type="hidden" name="revision" value="'
                . h($revision) . '"><button class="theme-button theme-button--secondary" name="action" value="'
                . h($action) . '">' . h($label) . '</button></form>';
        }
        echo '</div></div>';
    }
    echo '</section><section><div class="theme-section-head"><div><p class="theme-eyebrow">Core-Katalog</p>'
        . '<h2>Verfügbare Themes (' . count($selectable) . ')</h2></div>'
        . '<div class="theme-catalog-search"><label class="cms-visually-hidden" for="theme-catalog-search">Themes suchen</label>'
        . '<input id="theme-catalog-search" type="search" placeholder="Theme suchen"></div></div><div class="theme-grid">';
    foreach ($selectable as $theme) {
        $id = $theme['id'];
        $activeCard = $id === $selected || ($id === 'klar' && $selected === 'nordlicht');
        echo '<article class="theme-card" data-theme-card-search="' . h(mb_strtolower($theme['name'] . ' ' . $theme['description'] . ' ' . $id)) . '">'
            . '<a class="theme-card-preview-link" href="admin-theme.php?live_preview=' . rawurlencode($id)
            . '#live-preview" aria-label="' . h('Echte Website-Vorschau: ' . $theme['name']) . '">'
            . splitThemeCardImage($id, $theme['name']) . '<span>Live-Vorschau öffnen</span></a>'
            . '<div class="theme-card-body"><div class="theme-card-title"><h3>' . h($theme['name'])
            . '</h3>' . ($activeCard ? '<span class="theme-badge">Aktiv</span>' : '') . '</div><p>v'
            . h($theme['version']) . ' · Core-Team</p><p>' . h($theme['description']) . '</p><p>'
            . (isset($settings[$id]) ? 'Website-Overrides gespeichert' : 'Theme-Defaults')
            . '</p>';
        $available = $coreRelease['available']['themes'][$id] ?? null;
        if ($available === null) {
            echo '<p>Verfügbare Updates: nicht bekannt</p>';
        } elseif (version_compare($available, $theme['version'], '>')) {
            echo '<p>Update v' . h($available) . ' mit Core v' . h($coreRelease['available']['core_version']) . ' verfügbar.</p>';
        } else {
            echo '<p>Kein neueres Theme-Release gemeldet.</p>';
        }
        if ($theme['release']['deprecation'] !== null) {
            echo '<p role="alert">' . h($theme['release']['deprecation']) . '</p>';
        }
        $coreCompatibility = splitThemeCoreCompatibility($coreRelease['installed'], $theme['release']);
        if ($coreCompatibility === 'outside') {
            echo '<p role="alert">Der installierte Core liegt außerhalb des angegebenen Kompatibilitätsbereichs.</p>';
        } elseif ($coreCompatibility === 'within') {
            echo '<p>Der installierte Core liegt innerhalb der angegebenen Versionsgrenzen.</p>';
        }
        echo '<details><summary>Changelog und Core-Kompatibilität</summary><p>Installierter Core: '
            . h($coreRelease['installed'] ?? 'nicht versioniert') . ' · Unterstützter Core-Bereich: '
            . h($theme['release']['min_core'] ?? 'nicht angegeben') . ' bis '
            . h($theme['release']['max_core'] ?? 'nicht angegeben') . '</p><ul>';
        foreach ($theme['release']['changelog'] as $change) {
            echo '<li>v' . h($change['version']) . ($change['breaking'] ? ' · Breaking Change' : '')
                . ': ' . h($change['note']) . '</li>';
        }
        echo '</ul></details><div class="theme-actions"><a href="' . h(splitThemePreviewUrl($id))
            . '" target="_blank" rel="noopener">Vorschau ↗</a><a href="admin-theme.php?configure=' . rawurlencode($id)
            . '#konfiguration">Konfigurieren</a>';
        if ($id === 'theme-builder') {
            echo '<a class="theme-button" href="admin-theme-builder.php">Builder öffnen</a>';
        }
        if (!$activeCard) {
            echo '<a class="theme-button" href="admin-theme.php?confirm=' . rawurlencode($id) . '">Aktivieren</a>';
        }
        echo '</div></div></article>';
    }
    echo '</div><p>Die Vorschaubilder sind unverbindliche Orientierung. Jede Theme-Karte öffnet eine echte Vorschau der aktuellen Website. Damit die Übersicht schnell bleibt, wird immer nur das ausgewählte Theme geladen.</p></section>';
    echo '<section class="theme-panel"><h2>Eigene Themes</h2><p>Im Theme Builder erstellte Versionen behalten ihre Basis und sind vor Aktivierung einzeln prüfbar.</p><div class="theme-grid">';
    foreach ($catalog as $parent => $baseTheme) {
        foreach ($baseTheme['child_templates'] as $reference => $profile) {
            $chosen = ($settings[$parent]['child_template'] ?? null) === $reference;
            echo '<article class="theme-card"><div class="theme-card-body"><h3>' . h($profile['name']) . '</h3><p>v'
                . h($profile['version']) . ' · Basis: ' . h($baseTheme['name'])
                . ($chosen ? ($selected === $parent ? ' · Aktiv' : ' · Für Basis ausgewählt') : '') . '</p>'
                . '<p><a target="_blank" rel="noopener noreferrer" href="' . h(splitThemePreviewUrl($parent,false,$reference))
                . '">Echte Vorschau ↗</a></p><a class="theme-button" href="admin-theme-builder.php?base='
                . rawurlencode($parent) . '&amp;profile=' . rawurlencode($reference) . '">Version bearbeiten / auswählen</a></div></article>';
        }
    }
    echo '</div><a href="admin-theme-builder.php">Neues Theme erstellen</a></section><section class="theme-panel"><h2>Regionen &amp; Kompatibilität</h2>'
        . '<p>Hauptnavigation: Links · Startseite: Inhaltskarten · Fußzeile: Hinweis und Links. '
        . '<a href="admin-website.php">Website-Bausteine bearbeiten</a>.</p>'
        . '<p>Unterstützte Funktionsblöcke: FAQ, Öffnungszeiten, Person und Quellenhinweis. '
        . 'Alle angebotenen Themes verwenden denselben Renderer für Inhaltsarten und Funktionsblöcke. '
        . 'Vor einem Wechsel werden veröffentlichte strukturierte Texte auf nicht unterstützte Funktionsblöcke geprüft. '
        . '<a href="admin-site-check.php">Website prüfen</a>.</p>'
        . '<p>Theme-Updates werden mit Core-Updates ausgeliefert. <a href="admin-audit.php">Auditprotokoll ansehen</a></p>'
        . '</section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

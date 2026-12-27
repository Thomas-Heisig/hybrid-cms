<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-site-verification.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'site-portfolio.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-theme-peers.php';

try {
    splitSecurityHeaders(true);
    header('Referrer-Policy: no-referrer');
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen das Website-Portfolio einsehen.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    if ($method === 'POST') {
        checkCsrf();
        if (($_POST['action'] ?? null) !== 'theme-status') {
            http_response_code(400);
            exit('Ungültige Anfrage.');
        }
    }
    $entries = [];
    $error = '';
    try {
        $entries = \HybridCms\Portfolio\sitePortfolio(splitVerificationSites());
    } catch (\HybridCms\Verification\SiteVerificationConfigurationException
        | \HybridCms\Portfolio\PortfolioConfigurationException $exception) {
        http_response_code(503);
        $error = $exception->getMessage();
    }
    $peers = splitThemePeers();
    $observed = [];
    if ($method === 'POST' && $error === '') {
        foreach ($entries as $id => $entry) {
            if (!isset($peers[$id])) {
                continue;
            }
            try {
                $result = splitThemePeerRequest($entry['public_url'] . 'theme-status.php', $peers[$id]['token']);
                if ($result['site_id'] !== $peers[$id]['site_id']) {
                    throw new SplitRuntimeException('Die Kennung der Gegenstelle stimmt nicht überein.');
                }
                $observed[$id] = ['site_id' => $result['site_id'], 'theme_id' => $result['theme_id'],
                    'version' => $result['theme_version'], 'error' => null];
            } catch (SplitRuntimeException | JsonException $exception) {
                error_log('Theme-Portfolio-Abfrage fehlgeschlagen: ' . $exception->getMessage());
                $observed[$id] = ['theme_id' => null, 'version' => null, 'error' => $exception->getMessage()];
            }
        }
    }
    $selected = [];
    $options = [];
    foreach (['brand' => 'Marke', 'market' => 'Land', 'locale' => 'Sprache'] as $field => $caption) {
        $choices = array_values(array_unique(array_column($entries, $field)));
        sort($choices, SORT_STRING);
        $options[$field] = [$caption, $choices];
        $value = $_GET[$field] ?? '';
        $selected[$field] = is_string($value) && in_array($value, $choices, true) ? $value : '';
    }
    $search = \HybridCms\Portfolio\searchTerm($_GET['q'] ?? null);
    $visible = \HybridCms\Portfolio\filterSites(
        $entries, $selected['brand'], $selected['market'], $selected['locale'], $search
    );
    splitHtmlStart($site, 'Website-Portfolio', true);
    $localTheme = splitThemeSelection();
    $localCatalog = splitThemeCatalog();
    echo '<header class="portfolio-header"><div><h1>Website-Portfolio</h1>'
        . '<p>Websites, Marken und Sprachmärkte zentral vergleichen.</p></div>'
        . '<div class="portfolio-header-actions"><a class="cms-secondary-action" href="admin-site-check.php">Website prüfen</a>'
        . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<button class="portfolio-refresh-button" name="action" value="theme-status">Theme-Iststände abrufen</button></form></div></header>'
        . '<section class="portfolio-local-status"><span>Diese Website</span><strong>' . h($site['site_name']) . '</strong>'
        . '<span>Aktuelles Theme</span><strong>' . h($localTheme === null ? 'Bisherige Darstellung'
            : $localCatalog[$localTheme]['name'] . ' v' . $localCatalog[$localTheme]['version']) . '</strong></section>';
    if ($peers === []) {
        echo '<div class="portfolio-notice">Keine Theme-Verbindungen eingerichtet. Sollwerte sind keine abgefragten Ist-Stände.</div>';
    }
    if ($method === 'POST') {
        $summary = splitThemeKnownSiteCounts($site['site_id'], $localTheme,
            $localTheme === null ? null : $localCatalog[$localTheme]['version'], $observed);
        echo '<section class="portfolio-theme-summary"><div class="portfolio-section-heading"><div><h2>Theme-Nutzung</h2>'
            . '<p>Bekannte Ist-Stände der verbundenen Websites.</p></div></div><div class="portfolio-theme-counts">';
        foreach ($summary['counts'] as $id => $count) {
            $id = (string) $id;
            $label = $id === '' ? 'Bisherige Darstellung' : ($localCatalog[$id]['name'] ?? $id);
            echo '<article><span>' . h($label) . '</span><strong>' . $count . '</strong></article>';
        }
        echo '</div><p class="portfolio-summary-note">Nicht verbundene oder fehlgeschlagene Abfragen sind nicht enthalten.</p>';
        if ($summary['conflicts'] !== []) {
            echo '<p role="alert">Widersprüchliche Ist-Stände für folgende Website-Kennungen wurden nicht gezählt: '
                . h(implode(', ', $summary['conflicts'])) . '.</p>';
        }
        echo '</section>';
    }
    if ($error !== '') {
        echo '<div class="portfolio-alert portfolio-alert--error" role="alert">' . h($error) . '</div>';
    } elseif ($entries === []) {
        echo '<div class="portfolio-empty"><strong>Keine Portfolioangaben vorhanden</strong>'
            . '<p>Ergänzen Sie Websites in <code>private/config/sites.json</code>.</p></div>';
    } else {
        echo '<form class="portfolio-filters" method="get" role="search">'
            . '<div><label for="portfolio-q">Name, Adresse oder Theme</label>'
            . '<input id="portfolio-q" type="search" name="q" maxlength="120" value="' . h($search) . '"></div>';
        foreach ($options as $field => [$caption, $choices]) {
            echo '<div><label for="portfolio-' . h($field) . '">' . h($caption) . '</label>'
                . '<select id="portfolio-' . h($field) . '" name="' . h($field) . '"><option value="">Alle</option>';
            foreach ($choices as $choice) {
                echo '<option value="' . h($choice) . '"' . ($selected[$field] === $choice ? ' selected' : '')
                    . '>' . h($choice) . '</option>';
            }
            echo '</select></div>';
        }
        echo '<div class="portfolio-filter-actions"><button type="submit">Filtern</button>'
            . '<a href="admin-site-portfolio.php">Zurücksetzen</a></div></form>'
            . '<div class="portfolio-results-heading"><div><h2>Websites</h2><p>'
            . count($visible) . ' von ' . count($entries) . ' Treffern</p></div></div>';
        if ($visible === []) {
            echo '<div class="portfolio-empty"><strong>Keine passenden Websites gefunden</strong>'
                . '<p>Ändern Sie die Suche oder setzen Sie die Filter zurück.</p></div>';
        }
        echo '<div class="portfolio-grid">';
        foreach ($visible as $entry) {
            $id = $entry['id'];
            echo '<article class="portfolio-card"><header><div class="portfolio-card-title">'
                . '<span class="portfolio-monogram" aria-hidden="true">' . h(mb_strtoupper(mb_substr($entry['name'], 0, 1))) . '</span>'
                . '<div><h3>' . h($entry['name']) . '</h3><code>' . h($entry['canonical_host']) . '</code></div></div>'
                . '<span class="portfolio-status">' . h($entry['brand']) . '</span></header>'
                . '<dl class="portfolio-meta">';
            foreach (['brand' => 'Marke', 'market' => 'Land', 'locale' => 'Sprache',
                'theme' => 'Theme (Soll)', 'check_count' => 'Detailseiten zur Prüfung',
                'release_pin' => 'Erwartete Release-ID'] as $field => $label) {
                $value = (string) $entry[$field];
                echo '<dt>' . h($label) . '</dt><dd>' . h($value !== '' ? $value : 'Nicht festgelegt') . '</dd>';
            }
            echo '</dl><div class="portfolio-card-actions"><a class="cms-primary-action" href="' . h($entry['public_url'])
                . '" rel="noreferrer">Website öffnen</a><a class="cms-secondary-action" href="' . h($entry['editor_url'])
                . '" rel="noreferrer">Redaktion öffnen</a></div>';
            if (!isset($peers[$id])) {
                echo '<div class="portfolio-live-status is-neutral"><span>Theme-Iststand</span><strong>Nicht verbunden</strong></div>';
            } elseif (!isset($observed[$id])) {
                echo '<div class="portfolio-live-status is-neutral"><span>Theme-Iststand</span><strong>Noch nicht abgerufen</strong></div>';
            } elseif ($observed[$id]['error'] !== null) {
                echo '<div class="portfolio-live-status is-error" role="alert"><span>Theme-Iststand</span><strong>'
                    . h($observed[$id]['error']) . '</strong></div>';
            } else {
                echo '<div class="portfolio-live-status is-ok"><span>Abgefragtes Theme</span><strong>'
                    . h($observed[$id]['theme_id'] ?? 'Bisherige Darstellung')
                    . ($observed[$id]['version'] === null ? '' : ' v' . h($observed[$id]['version'])) . '</strong></div>';
            }
            echo '</article>';
        }
        echo '</div><p class="portfolio-summary-note">Abgefragte Theme-Iststände sind eine Momentaufnahme. Nicht verbundene Websites werden nicht mitgezählt.</p>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

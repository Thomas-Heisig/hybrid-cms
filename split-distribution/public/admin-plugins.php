<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-plugins.php';

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Plugins verwalten.');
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
        $id = $_POST['plugin_id'] ?? null;
        $action = $_POST['action'] ?? null;
        $revision = $_POST['revision'] ?? null;
        if (!is_string($id) || !is_string($action) || !is_string($revision)) {
            http_response_code(400);
            exit('Ungültige Plugin-Aktion.');
        }
        try {
            splitChangePluginState($id, $action, $revision, $user['user_id']);
            redirect('admin-plugins.php?saved=1#plugins-' . ($action === 'remove' ? 'verfuegbar' : 'installiert'));
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $state = splitPluginState();
    $revision = splitPluginRevision($state);
    $catalog = splitPluginCatalog();
    $entries = array_column($catalog['entries'], null, 'id');
    $ids = array_unique(array_merge(array_keys($entries), array_keys($state)));
    sort($ids);
    $installedCount = count($state);
    $activeCount = 0;
    $changedCount = 0;
    foreach ($state as $id => $installed) {
        if ($installed['enabled']) {
            $activeCount++;
        }
        $entry = $entries[$id] ?? null;
        if (is_array($entry)
            && !hash_equals($installed['manifest_sha256'], \HybridCms\Plugins\manifestDigest($entry['manifest']))) {
            $changedCount++;
        }
    }
    $search = $_GET['suche'] ?? '';
    $search = is_string($search) ? trim($search) : '';
    if (strlen($search) > 128) {
        $search = substr($search, 0, 128);
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Plugins', true);
    echo '<header class="plugin-page-header"><div><h1>Plugins</h1>'
        . '<p>Geprüfte Erweiterungen verwalten und aktivieren.</p></div>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>';
    echo '<div class="plugin-info"><strong>Sicherer Erweiterungsbereich</strong>'
        . '<p>Der Core verwendet ausschließlich deklarative Plugins aus dem lokalen, geprüften Katalog. '
        . 'Es werden keine Dateien heruntergeladen und kein fremder PHP-Code ausgeführt.</p></div>';
    echo '<section class="plugin-stats" aria-label="Plugin-Übersicht">'
        . '<article><span>Installiert</span><strong>' . $installedCount . '</strong></article>'
        . '<article><span>Aktiv</span><strong>' . $activeCount . '</strong></article>'
        . '<article><span>Deaktiviert</span><strong>' . ($installedCount - $activeCount) . '</strong></article>'
        . '<article><span>Updates nötig</span><strong>' . $changedCount . '</strong></article></section>';
    if ($error !== '') {
        echo '<div class="plugin-alert plugin-alert--error" role="alert">' . h($error) . '</div>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<div class="plugin-alert plugin-alert--success" role="status">Plugin-Auswahl gespeichert.</div>';
    }
    if ($catalog['problems'] !== []) {
        echo '<section class="plugin-catalog-errors" role="alert"><h2>Katalogfehler</h2><ul>';
        foreach ($catalog['problems'] as $problem) {
            echo '<li>' . h($problem) . '</li>';
        }
        echo '</ul></section>';
    }
    $button = static function (string $id, string $action, string $label) use ($revision): void {
        echo '<form method="post" action="admin-plugins.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="plugin_id" value="' . h($id) . '">'
            . '<input type="hidden" name="revision" value="' . h($revision) . '">'
            . '<input type="hidden" name="action" value="' . h($action) . '">'
            . '<button type="submit" class="'
            . ($action === 'remove' ? 'plugin-action plugin-action--danger'
                : ($action === 'disable' ? 'plugin-action plugin-action--secondary' : 'plugin-action plugin-action--primary'))
            . '"' . ($action === 'remove' ? ' data-confirm="Plugin wirklich entfernen?"' : '')
            . '>' . h($label) . '</button></form>';
    };
    $availableActive = $method === 'POST' && ($action ?? null) === 'install';
    if ($method !== 'POST') {
        $availableActive = $state === [];
    }
    echo '<form class="plugin-search" method="get" role="search">'
        . '<label for="plugin-search">Plugins suchen</label>'
        . '<input id="plugin-search" name="suche" type="search" maxlength="128" value="' . h($search) . '" '
        . 'placeholder="Name, Kennung oder Fähigkeit">'
        . '<button type="submit">Suchen</button>'
        . '<a href="admin-plugins.php">Zurücksetzen</a></form>';
    echo '<div class="cms-tab-container" data-cms-tabs="Plugins">';
    foreach ([true => 'Installiert', false => 'Verfügbar'] as $showInstalled => $label) {
        $active = (bool) $showInstalled !== $availableActive;
        echo '<section id="plugins-' . ($showInstalled ? 'installiert' : 'verfuegbar')
            . '" data-cms-tab="' . h($label) . '"' . ($active ? ' data-cms-tab-active' : '')
            . '><div class="plugin-section-heading"><div><h2>' . h($label) . '</h2>'
            . '<p>' . ($showInstalled ? 'Aktive und deaktivierte Erweiterungen dieser Website.'
                : 'Erweiterungen aus dem lokalen Katalog.') . '</p></div></div>'
            . '<div class="plugin-grid">';
        $shown = 0;
        foreach ($ids as $id) {
            if (isset($state[$id]) !== (bool) $showInstalled) {
                continue;
            }
            $entry = $entries[$id] ?? null;
            $installed = $state[$id] ?? null;
            $changed = $installed !== null && is_array($entry)
                && !hash_equals($installed['manifest_sha256'], \HybridCms\Plugins\manifestDigest($entry['manifest']));
            $haystack = mb_strtolower($id . ' ' . ($entry['name'] ?? '') . ' '
                . ($entry['description'] ?? '') . ' ' . implode(' ', $entry['capabilities'] ?? []));
            if ($search !== '' && !str_contains($haystack, mb_strtolower($search))) {
                continue;
            }
            $shown++;
            $status = 'verfuegbar';
            $statusLabel = 'Verfügbar';
            if ($installed !== null) {
                $status = $changed ? 'update' : ($installed['enabled'] ? 'aktiv' : 'deaktiviert');
                $statusLabel = $changed ? 'Update nötig' : ($installed['enabled'] ? 'Aktiv' : 'Deaktiviert');
            }
            echo '<article class="plugin-card"><header><div class="plugin-card-title">'
                . '<span class="plugin-monogram" aria-hidden="true">' . h(mb_strtoupper(mb_substr($entry['name'] ?? $id, 0, 1))) . '</span>'
                . '<div><h3>' . h($entry['name'] ?? $id) . '</h3><code>' . h($id) . '</code></div></div>'
                . '<span class="plugin-status plugin-status--' . h($status) . '">' . h($statusLabel) . '</span></header>';
            if (is_array($entry)) {
                echo '<p class="plugin-description">' . h($entry['description']) . '</p>'
                    . '<dl class="plugin-meta"><div><dt>Version</dt><dd>' . h($entry['version']) . '</dd></div>'
                    . '<div><dt>Lizenz</dt><dd>' . h($entry['license'] ?? 'Nicht angegeben') . '</dd></div></dl>'
                    . '<div class="plugin-capabilities"><span>Fähigkeiten</span><div>';
                foreach ($entry['capabilities'] as $capability) {
                    echo '<span>' . h($capability) . '</span>';
                }
                echo '</div></div>';
            } else {
                echo '<p class="plugin-description">Dieses installierte Plugin ist nicht mehr im geprüften Katalog vorhanden.</p>';
            }
            if ($installed === null) {
                echo '<div class="plugin-card-actions">';
                $button($id, 'install', 'Installieren');
                echo '</div>';
            } else {
                if ($installed['enabled'] && !$changed && $catalog['problems'] === []
                    && is_array($entry) && in_array('public.api-info', $entry['capabilities'], true)) {
                    echo '<p><a href="plugin-api.php?plugin=' . h(rawurlencode($id))
                        . '">Öffentliche Plugin-API öffnen</a></p>';
                }
                echo '<div class="plugin-card-actions">';
                if ($installed['enabled']) {
                    $button($id, 'disable', 'Deaktivieren');
                } elseif (is_array($entry) && !$changed) {
                    $button($id, 'enable', 'Aktivieren');
                }
                if (is_array($entry) && $changed) {
                    $button($id, 'update', 'Manifest aktualisieren');
                }
                $button($id, 'remove', 'Entfernen');
                echo '</div>';
            }
            echo '</article>';
        }
        if ($shown === 0) {
            echo '<div class="plugin-empty"><strong>Keine Plugins gefunden</strong>'
                . '<p>Ändern Sie den Suchbegriff oder setzen Sie die Suche zurück.</p></div>';
        }
        echo '</div></section>';
    }
    echo '</div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

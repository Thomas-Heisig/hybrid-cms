<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-link-audit.php';

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen die Linkprüfung ausführen.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $report = null;
    if ($method === 'POST') {
        checkCsrf();
        $report = splitAuditPublicLinks();
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Linkprüfung', true);
    splitWebsiteDiagnosisTabs('links');
    echo '<header class="link-audit-header"><div><h1>Linkprüfung</h1>'
        . '<p>Öffentliche Verlinkungen und Weiterleitungen lokal überprüfen.</p></div>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>'
        . '<section class="link-audit-info"><strong>Geprüfter Umfang</strong>'
        . '<p>Veröffentlichte Inhaltstexte, öffentliche Quellenlinks und zugeordnete Weiterleitungen. '
        . 'Externe Links und nicht nachweisbare Sprungmarken werden nicht bewertet. Es werden keine Daten geändert.</p></section>'
        . '<div class="cms-tab-container" data-cms-tabs="Linkprüfung">'
        . '<section id="linkpruefung-start" data-cms-tab="Prüfung">'
        . '<div class="link-audit-run"><div><span class="link-audit-run-icon" aria-hidden="true">✓</span>'
        . '<div><h2>Prüfung ausführen</h2><p>Startet eine vollständige, lokale Prüfung des aktuellen Veröffentlichungsstands.</p></div></div>'
        . '<form method="post" action="admin-link-audit.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<button type="submit" class="link-audit-run-button">Linkprüfung starten</button></form></div></section>';
    if (is_array($report)) {
        echo '<section id="linkpruefung-ergebnis" data-cms-tab="Ergebnis" data-cms-tab-active>'
            . '<div class="link-audit-result-heading"><div><h2>Prüfergebnis</h2>'
            . '<p>' . ($report['broken'] === 0 ? 'Keine konkreten Defekte im geprüften Umfang.' : 'Es wurden konkrete Probleme gefunden.') . '</p></div>'
            . '<span class="link-audit-result-status ' . ($report['broken'] === 0 ? 'is-ok' : 'is-error') . '">'
            . ($report['broken'] === 0 ? 'Geprüft' : 'Handlungsbedarf') . '</span></div>';
        if (!$report['complete']) {
            echo '<div class="link-audit-alert link-audit-alert--warning" role="alert">Teilprüfung: Ein Prüflimit wurde erreicht; Ziele können nicht vollständig bewertet werden.</div>';
        }
        echo '<div class="link-audit-stats">';
        foreach ([
            'sources' => 'Veröffentlichte Quellen', 'links' => 'Links', 'ok' => 'Gültig',
            'redirect' => 'Weiterleitung', 'broken' => 'Defekt oder mehrdeutig',
            'skipped' => 'Nicht bewertet', 'unresolved_redirects' => 'Nicht zugeordnete alte Adressen',
        ] as $key => $label) {
            $tone = in_array($key, ['broken', 'unresolved_redirects'], true) && (int) $report[$key] > 0
                ? ' is-error' : ($key === 'ok' ? ' is-ok' : '');
            echo '<article class="' . trim($tone) . '"><span>' . h($label) . '</span><strong>' . (int) $report[$key] . '</strong></article>';
        }
        echo '</div>';
        if ($report['findings_truncated']) {
            echo '<div class="link-audit-alert link-audit-alert--info">Es werden nur die ersten 1000 Befunde angezeigt.</div>';
        }
        if ($report['findings'] === []) {
            echo '<div class="link-audit-empty"><strong>Keine konkreten Probleme gefunden</strong>'
                . '<p>Nicht bewertete Ziele bleiben außerhalb des lokalen Prüfergebnisses.</p></div>';
        } else {
            echo '<div class="link-audit-findings"><div class="link-audit-findings-heading">'
                . '<strong>Gefundene Befunde</strong><span>' . count($report['findings']) . ' Einträge</span></div>'
                . '<ul>';
            foreach ($report['findings'] as $entry) {
                if ($entry['kind'] === 'link') {
                    echo '<li><span class="link-audit-finding-icon" aria-hidden="true">!</span>'
                        . '<div><strong>Link-Ziel fehlt oder ist mehrdeutig</strong>'
                        . '<p><a href="index.php?seite=' . rawurlencode($entry['slug']) . '">'
                        . h($entry['slug']) . '</a> · Linkposition ' . (int) $entry['position'] . '</p></div>'
                        . '<a class="cms-secondary-action" href="admin.php?bereich=inhalte&suche='
                        . rawurlencode($entry['slug']) . '">Inhalt prüfen</a></li>';
                } else {
                    echo '<li><span class="link-audit-finding-icon" aria-hidden="true">!</span>'
                        . '<div><strong>Weiterleitung ist ungültig oder mehrdeutig</strong>'
                        . '<p><code>' . h($entry['id']) . '</code></p></div>'
                        . '<a class="cms-secondary-action" href="admin-redirects.php">Alte Adressen prüfen</a></li>';
                }
            }
            echo '</ul></div>';
        }
        echo '</section>';
    }
    echo '</div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}

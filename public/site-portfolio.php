<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/site-portfolio.php';
require_once __DIR__ . '/../app/admin-layout.php';

use HybridCms\Portfolio\PortfolioConfigurationException;
use HybridCms\Verification\SiteVerificationConfigurationException;

starterHeaders(true);
header('Referrer-Policy: no-referrer');

function starter_action(string $action): void
{
    // The shared Admin-Shell uses this entrypoint helper for its logout form.
    echo '<input type="hidden" name="csrf" value="' . h(csrfToken())
        . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

try {
    session_name('STARTERCMS');
    $authenticated = starterAuthenticated();
    // PHP's session cache limiter may set its own header when the session opens.
    header('Cache-Control: no-store');
    if (!$authenticated) {
        http_response_code(403);
        echo 'Bitte zuerst in der Redaktion anmelden.';
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }

    $entries = [];
    $error = '';
    try {
        $entries = \HybridCms\Portfolio\sitePortfolio(\HybridCms\Verification\loadSites());
    } catch (PortfolioConfigurationException|SiteVerificationConfigurationException) {
        http_response_code(503);
        $error = 'Das Website-Portfolio ist nicht verfügbar. Bitte config/sites.json in der Installation prüfen.';
    }

    $selected = [];
    $options = [];
    foreach (['brand' => 'Marke', 'market' => 'Land', 'locale' => 'Sprache'] as $field => $caption) {
        $choices = array_values(array_unique(array_column($entries, $field)));
        sort($choices, SORT_STRING);
        $options[$field] = [$caption, $choices];
        $selection = $_GET[$field] ?? '';
        $selected[$field] = is_string($selection) && in_array($selection, $choices, true) ? $selection : '';
    }
    $visible = \HybridCms\Portfolio\filterSites($entries, $selected['brand'], $selected['market'], $selected['locale']);

    adminShellStart('Website-Portfolio', 'portfolio', starterStorage()->name());
    adminPageHeader('Website-Portfolio',
        'Websites, Marken und Sprachmärkte im Überblick. Jede Zielredaktion behält ihre eigene Anmeldung.');
    if ($error !== '') { adminAlert($error); }
    ?>
    <?php if ($entries === [] && $error === ''): ?>
      <?php adminEmptyState('Noch keine Websites eingetragen', 'Ergänze die Portfolioangaben der gewünschten Sites in config/sites.json.'); ?>
    <?php elseif ($entries !== []): ?>
    <form method="get" class="admin-form-grid" aria-label="Website-Portfolio filtern">
      <?php foreach ($options as $field => [$caption, $choices]): ?>
      <label class="admin-field"><?= h($caption) ?>
        <select name="<?= h($field) ?>">
          <option value="">Alle</option>
          <?php foreach ($choices as $choice): ?>
          <option value="<?= h($choice) ?>"<?= $selected[$field] === $choice ? ' selected' : '' ?>><?= h($choice) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php endforeach; ?>
      <div class="admin-verify-actions">
        <button type="submit" class="admin-button admin-button--primary">Filtern</button>
        <a class="admin-button" href="site-portfolio.php">Zurücksetzen</a>
      </div>
    </form>
    <p><?= count($visible) ?> von <?= count($entries) ?> Websites</p>
    <?php if ($visible === []): ?>
      <?php adminEmptyState('Keine passenden Websites', 'Wähle eine andere Filterkombination.'); ?>
    <?php endif; ?>
    <div class="admin-verify-grid">
      <?php foreach ($visible as $entry): ?>
      <article class="admin-verify-card">
        <h2><?= h($entry['name']) ?></h2>
        <dl class="admin-status-list">
          <div><dt>Marke</dt><dd><?= h($entry['brand']) ?></dd></div>
          <div><dt>Land</dt><dd><?= h($entry['market']) ?></dd></div>
          <div><dt>Sprache</dt><dd><?= h($entry['locale']) ?></dd></div>
          <?php if ($entry['theme'] !== ''): ?><div><dt>Theme (Soll)</dt><dd><?= h($entry['theme']) ?></dd></div><?php endif; ?>
        </dl>
        <div class="admin-verify-actions">
          <a class="admin-button" href="<?= h($entry['public_url']) ?>" rel="noreferrer">Website öffnen</a>
          <a class="admin-button admin-button--primary" href="<?= h($entry['editor_url']) ?>" rel="noreferrer">Redaktion öffnen</a>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <p><a href="<?= h(function_exists('hybridCmsSiteVerificationPath') ? hybridCmsSiteVerificationPath() : 'verify-sites.php') ?>">Veröffentlichte Zielsites prüfen (CMS-07)</a></p>
    <?php endif;
    adminShellEnd();
} catch (Throwable $problem) {
    starterError($problem);
}

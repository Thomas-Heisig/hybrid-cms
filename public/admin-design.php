<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/admin-layout.php';

use HybridCms\Design\DesignPresetException;
use function HybridCms\Design\environmentKey;
use function HybridCms\Design\hasStylesheet;
use function HybridCms\Design\presets;
use function HybridCms\Design\readInstalledState;
use function HybridCms\Design\revision;
use function HybridCms\Design\saveChoice;
use function HybridCms\Design\validKey;

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
session_name('STARTERCMS');
$authenticated = starterAuthenticated();
header('Cache-Control: no-store');
if (!$authenticated) {
    http_response_code(403);
    exit('Bitte zuerst in der CMS-Redaktion anmelden.');
}
$catalogue = presets();
$editor = 'admin-design.php';
if (function_exists('hybridCmsSiteDesignEditor')) {
    $editor = hybridCmsSiteDesignEditor();
    if (!array_key_exists('vorschau', $_GET)) {
        if ($method !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit;
        }
        redirect($editor);
    }
    $catalogue = hybridCmsSiteDesignPreviewCatalogue();
}
if (array_key_exists('vorschau', $_GET)) {
    if ($method !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit;
    }
    $key = validKey($_GET['vorschau'], $catalogue);
    if ($key === null || !hasStylesheet($catalogue[$key])) {
        http_response_code(404);
        exit('Diese Gestaltungsvorlage ist nicht verfügbar.');
    }
    if (function_exists('hybridCmsSiteDesignEditor')) {
        $GLOBALS['siteDesignPreview'] = $key;
    }
    starterPage('Gestaltungsvorschau · ' . $catalogue[$key]['label'], isPreview: true, designPreviewKey: $key);
    ?>
    <p><a class="public-button" href="<?= h($editor) ?>">Zurück zur Auswahl</a></p>
    <section class="public-hero" aria-labelledby="beispiel">
    <p class="eyebrow">Muster für die Redaktion</p>
    <h1 id="beispiel"><?= h($catalogue[$key]['label']) ?></h1>
    <p>So werden Überschrift, Leseflächen und Karten dargestellt. Die öffentliche Website bleibt unverändert.</p>
    <div class="public-hero-meta"><span>3 Themen</span><span>12 Beiträge</span></div>
    </section>
    <ul class="public-card-grid" aria-label="Musterkarten">
    <li><a href="#leseprobe"><strong class="public-card-title">Themen im Überblick</strong><p class="public-card-excerpt">Hier beginnt ein fiktiver Abschnitt mit einer kurzen Zusammenfassung.</p></a></li>
    <li><a href="#leseprobe"><strong class="public-card-title">Ein Beitrag mit Quellen</strong><p class="public-card-excerpt">Eine zweite Karte zeigt Farben, Typografie und Abstände.</p></a></li>
    <li><a href="#leseprobe"><strong class="public-card-title">Projekt und Dokumentation</strong><p class="public-card-excerpt">Ein drittes Beispiel macht den Spaltenwechsel auf Mobilgeräten sichtbar.</p></a></li>
    </ul>
    <section class="public-section" id="leseprobe"><h2>Leseprobe</h2><p>Beispieltext, keine gespeicherten Inhalte.</p></section>
    <?php
    starterEnd();
    exit;
}

$problem = '';
if ($method === 'POST') {
    checkCsrf();
    try {
        if (($_POST['action'] ?? null) !== 'save') {
            throw new DesignPresetException('Unbekannte Aktion.');
        }
        saveChoice($_POST['preset'] ?? null, $_POST['expected'] ?? null, $_POST['revision'] ?? null,
            $_POST['design_mode'] ?? 'keep', $_POST);
        $_SESSION['design_preset_saved'] = true;
        redirect('admin-design.php');
    } catch (DesignPresetException $error) {
        http_response_code(422);
        $problem = $error->getMessage();
    } catch (Throwable $error) {
        http_response_code(503);
        $problem = 'Die Gestaltung konnte nicht gespeichert werden. Bitte die Schreibrechte der Installation prüfen.';
        error_log('CMS design preset save failed: ' . get_class($error));
    }
}
$saved = ($_SESSION['design_preset_saved'] ?? false) === true;
unset($_SESSION['design_preset_saved']);
$serverKey = environmentKey($catalogue);
$state = ['preset' => null, 'expert' => []];
$invalidFile = false;
try {
    $state = readInstalledState($catalogue);
} catch (DesignPresetException $error) {
    $invalidFile = true;
    $problem = $problem ?: $error->getMessage();
}
$installed = $state['preset'];
$configured = $serverKey ?? $installed ?? 'standard';
$active = hasStylesheet($catalogue[$configured]) ? $configured : 'standard';

$requestedEdit = $_GET['bearbeiten'] ?? ($method === 'POST' ? ($_POST['preset'] ?? null) : null);
$editing = validKey($requestedEdit, $catalogue) ?? $active;

adminShellStart('Gestaltung', 'design-presets', starterStorage()->name());
adminPageHeader('Gestaltung',
    'Eine Vorlage ausprobieren und erst danach bewusst öffentlich aktivieren. Inhalte und Freigaben ändern sich dabei nicht.',
    '<a class="admin-button" href="index.php">Aktuelle Website öffnen</a>');
if ($problem !== '') { adminAlert($problem); }
if ($saved) { adminAlert('Gestaltungsauswahl gespeichert.', 'success'); }
?>
<div class="admin-stack">
<section class="admin-card">
<div class="admin-card-body"><h2>Aktive Vorlage</h2>
<p><strong id="active-design"><?= h($catalogue[$active]['label']) ?></strong></p>
<?php if ($active !== $configured): ?><p>Die gewählte CSS-Datei fehlt. Deshalb bleibt der Standard aktiv.</p><?php endif; ?>
<?php if ($serverKey !== null): ?>
<p>Eine Vorgabe des PHP-Servers ist aktiv. Vorschauen bleiben möglich; eine Aktivierung im Browser ist gesperrt.</p>
<?php if ($installed !== null): ?><p>Separat gespeichert: <?= h($catalogue[$installed]['label']) ?></p><?php endif; ?>
<?php endif; ?>
<?php if ($invalidFile): ?><p>Eine unlesbare oder neuere Auswahl wird nicht überschrieben.</p><?php endif; ?>
</div></section>
<?php if (hasStylesheet($catalogue[$editing])): ?>
<section class="admin-card" id="anpassen" aria-labelledby="expert-title">
<div class="admin-card-body"><h2 id="expert-title"><?= h($catalogue[$editing]['label']) ?> anpassen</h2>
<p>Farben, Typografie, Abstände und Layout gelten bei Aktivierung für alle öffentlichen Seiten.</p>
<form method="get" action="admin-design.php" class="admin-form">
<label class="admin-field"><span>Vorlage für die Experteneinstellungen</span>
<select name="bearbeiten">
<?php foreach ($catalogue as $key => $entry): ?>
<option value="<?= h($key) ?>"<?= $key === $editing ? ' selected' : '' ?>><?= h($entry['label']) ?></option>
<?php endforeach; ?>
</select></label>
<button type="submit" class="admin-button">Einstellungen anzeigen</button>
</form>
<p><a href="admin-design.php?vorschau=<?= h($editing) ?>">Vorschau der gespeicherten Werte öffnen</a></p>
<?php if ($serverKey === null && !$invalidFile): ?>
<form method="post" action="admin-design.php" class="admin-form">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="expected" value="<?= h($installed ?? '') ?>">
<input type="hidden" name="revision" value="<?= h(revision($state)) ?>">
<input type="hidden" name="preset" value="<?= h($editing) ?>">
<input type="hidden" name="enabled" value="1">
<details class="admin-details"<?= $method === 'POST' ? ' open' : '' ?>>
<summary>Expert-Einstellungen</summary>
<div class="admin-details-body">
<?php
$expertPreset = $state['expert'][$editing] ?? \HybridCms\TemplateEngine\expertDefaults($editing, \HybridCms\DesignExpert\defaults());
$expertOpenRubrics = false;
$expertInvalidInput = $method === 'POST' ? $_POST : [];
require __DIR__ . '/../app/views/design-expert.php';
?>
</div></details>
<label class="admin-field"><span>Beim Aktivieren</span>
<select name="design_mode">
<option value="keep">Gespeicherte Einstellungen unverändert lassen</option>
<option value="custom"<?= ($_POST['design_mode'] ?? null) === 'custom' ? ' selected' : '' ?>>Diese Expert-Einstellungen verwenden</option>
<option value="builtin">Standardwerte verwenden, eigene Werte behalten</option>
</select></label>
<button type="submit" class="admin-button admin-button--primary">Vorlage aktivieren</button>
</form>
<?php endif; ?>
</div></section>
<?php endif; ?>
<div class="admin-dashboard-grid">
<?php foreach ($catalogue as $key => $preset): ?>
<section class="admin-card" aria-labelledby="design-<?= h($key) ?>">
<div class="admin-card-body"><h2 id="design-<?= h($key) ?>"><?= h($preset['label']) ?></h2>
<p class="admin-field-help"><?= h(\HybridCms\TemplateEngine\description($key)) ?></p>
<?php if (hasStylesheet($preset)): ?>
<p><a class="admin-button" href="admin-design.php?vorschau=<?= h($key) ?>">Vorschau öffnen <span class="admin-sr-only">für <?= h($preset['label']) ?></span></a></p>
<p><a href="admin-design.php?bearbeiten=<?= h($key) ?>#anpassen">Einstellungen bearbeiten <span class="admin-sr-only">für <?= h($preset['label']) ?></span></a></p>
<?php if ($serverKey === null && !$invalidFile && $key !== $active): ?>
<form method="post" action="admin-design.php">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="expected" value="<?= h($installed ?? '') ?>">
<input type="hidden" name="revision" value="<?= h(revision($state)) ?>">
<input type="hidden" name="preset" value="<?= h($key) ?>">
<button type="submit" class="admin-button admin-button--primary">Öffentlich aktivieren <span class="admin-sr-only"><?= h($preset['label']) ?></span></button>
</form>
<?php elseif ($key === $active): ?><p>Aktuell aktiv</p><?php endif; ?>
<?php else: ?><p>Programmpaket unvollständig: Die CSS-Datei fehlt.</p><?php endif; ?>
</div></section>
<?php endforeach; ?>
</div>
</div>
<?php adminShellEnd();

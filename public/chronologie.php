<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/chronology.php';

use const HybridCms\Chronology\KINDS;
use const HybridCms\Chronology\SORT_KEYS;
use function HybridCms\Chronology\publicEntries;

starterHeaders();

function chronologyQuery(): array
{
    $q = $_GET['q'] ?? '';
    $kind = $_GET['kind'] ?? '';
    $sort = $_GET['sort'] ?? 'event_desc';
    $rawPage = $_GET['page'] ?? '1';
    if (array_diff(array_keys($_GET), ['q','kind','sort','page']) !== [] ||
        !is_string($q) || strlen($q) > 160 || !mb_check_encoding($q, 'UTF-8') ||
        !is_string($kind) || ($kind !== '' && !isset(KINDS[$kind])) ||
        !is_string($sort) || !isset(SORT_KEYS[$sort]) ||
        !is_string($rawPage) || !preg_match('/\A[1-9][0-9]{0,4}\z/D', $rawPage)) {
        throw new InvalidArgumentException('Suche, Filter oder Sortierung sind ungültig.');
    }
    return [trim($q), $kind, $sort, (int)$rawPage];
}

function chronologyPageLink(string $q, string $kind, string $sort, int $page): string
{
    return 'chronologie.php?' . http_build_query(compact('q','kind','sort','page'), '', '&', PHP_QUERY_RFC3986);
}

function renderChronologyForm(string $q, string $kind, string $sort): void
{
    $sortLabels = [
        'event_desc'=>'Ereignis: neu zuerst', 'event_asc'=>'Ereignis: alt zuerst',
        'recorded_desc'=>'Veröffentlichung/Erfassung: neu zuerst', 'recorded_asc'=>'Veröffentlichung/Erfassung: alt zuerst',
        'verified_desc'=>'Prüfung: neu zuerst', 'verified_asc'=>'Prüfung: alt zuerst',
    ];
    ?>
    <form method="get" action="chronologie.php" class="public-section">
        <label>Chronologie durchsuchen <input type="search" name="q" value="<?= h($q) ?>" maxlength="160"></label>
        <label>Art <select name="kind"><option value="">Alle Arten</option>
            <?php foreach (KINDS as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $value === $kind ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Sortieren nach <select name="sort">
            <?php foreach ($sortLabels as $value => $label): ?>
                <option value="<?= h($value) ?>"<?= $value === $sort ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select></label>
        <button type="submit">Anzeigen</button>
    </form>
    <?php
}

function renderChronologyResults(array $entries, int $page, string $q, string $kind, string $sort): void
{
    $count = count($entries);
    $last = max(1, (int)ceil($count / 30));
    $page = min($page, $last);
    echo '<p>' . $count . ' ' . ($count === 1 ? 'Eintrag' : 'Einträge') . ' · Seite ' . $page . ' von ' . $last . '</p>';
    if ($entries === []) {
        echo '<p class="public-empty">Keine veröffentlichten Einträge passen zur Auswahl. <a href="chronologie.php">Filter zurücksetzen</a></p>';
        return;
    }
    $journey = \HybridCms\Zeitspuren\active();
    echo '<ol class="starter-list' . ($journey ? ' zeitspuren-timeline' : '') . '" start="' . (($page - 1) * 30 + 1) . '">';
    foreach (array_slice($entries, ($page - 1) * 30, 30) as ['item'=>$item, 'meta'=>$meta]) {
        $date = $meta['event_date'] === '' ? 'nicht dokumentiert' : $meta['event_date'];
        $datetime = $meta['event_date'] !== '' && \HybridCms\Chronology\validDate($meta['event_date'])
            ? ' datetime="' . h($meta['event_date']) . '"' : '';
        if ($journey) {
            $fullDate = preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $meta['event_date']) === 1 && \HybridCms\Chronology\validDate($meta['event_date'], true);
            $visibleDate = $fullDate ? implode('.', array_reverse(explode('-', $date))) : $date;
            echo '<li>' . ($fullDate ? '<time datetime="' . h($date) . '">' . h($visibleDate) . '</time>' : '<span class="zeitspuren-date">' . h($visibleDate) . '</span>')
                . '<article><p class="eyebrow">' . h(KINDS[$meta['kind']]) . '</p><h2><a href="structured.php?slug=' . h(rawurlencode($item->slug)) . '">' . h($item->title) . '</a></h2>';
            if ($meta['place'] !== '') { echo '<p>' . h($meta['place']) . '</p>'; }
            if ($meta['source'] !== '') { echo '<p><strong>Quelle:</strong> ' . h($meta['source']) . '</p>'; }
            echo '<p>Prüfstatus: ' . h(\HybridCms\Chronology\VERIFICATION_STATUSES[$meta['verification']] ?? 'Noch nicht bewertet') . '</p>';
        } else {
            echo '<li><p class="eyebrow">' . h(KINDS[$meta['kind']]) . '</p><a href="structured.php?slug=' . h(rawurlencode($item->slug)) . '">' . h($item->title) . '</a>';
            echo '<p>Ereignisdatum: <time' . $datetime . '>' . h($date) . '</time>' . ($meta['place'] !== '' ? ' · ' . h($meta['place']) : '') . '</p>';
        }
        if ($item->summary !== '') { echo '<p>' . h($item->summary) . '</p>'; }
        echo ($journey ? '</article>' : '') . '</li>';
    }
    echo '</ol>';
    if ($last > 1) {
        echo '<nav aria-label="Ergebnisseiten">';
        if ($page > 1) { echo '<a rel="prev" href="' . h(chronologyPageLink($q,$kind,$sort,$page-1)) . '">Vorige Seite</a> '; }
        if ($page < $last) { echo '<a rel="next" href="' . h(chronologyPageLink($q,$kind,$sort,$page+1)) . '">Nächste Seite</a>'; }
        echo '</nav>';
    }
}

try {
    [$q, $kind, $sort, $page] = chronologyQuery();
    $entries = publicEntries(starterStorage()->structuredItems(true), $q, $kind, $sort);
    starterPage('Chronologie und Quellen');
    starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => 'Sammlungen', 'href' => 'structured.php'],
            ['label' => 'Chronologie und Quellen'],
        ]);
    echo '<h1>Chronologie und Quellen</h1><p>Veröffentlichte Ereignisse, Orte und Beiträge. Bei historischen Angaben werden Quelle, Überlieferung und redaktionelle Einordnung getrennt ausgewiesen.</p>';
    renderChronologyForm($q, $kind, $sort);
    if (\HybridCms\Zeitspuren\active()) {
        \HybridCms\Zeitspuren\chronologySummary($entries);
        if ($kind === 'place') { \HybridCms\Zeitspuren\places($entries); }
    }
    renderChronologyResults($entries, $page, $q, $kind, $sort);
    starterEnd();
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    starterPage('Ungültige Chronologie-Suche');
    echo '<h1>Ungültige Chronologie-Suche</h1><p><a href="chronologie.php">Zur Chronologie zurück</a></p>';
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}

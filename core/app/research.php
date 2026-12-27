<?php
declare(strict_types=1);

namespace HybridCms\Research;

const PREFIX = ':::cms12-research-v1';
const FIELDS = [
    'indicator' => 180, 'unit' => 48, 'observed' => 30, 'observed_on' => 10,
    'projection' => 30, 'projection_for' => 10, 'method' => 2000, 'source' => 1000,
    'source_url' => 2048, 'doi' => 256, 'orcid' => 19, 'osf' => 5,
    'download_label' => 100, 'download_url' => 2048,
    'source_locator' => 400, 'checked_on' => 10,
    'findings' => 1000, 'transmission' => 1000, 'interpretation' => 1000,
];
const LABELS = [
    'indicator'=>'Kennzahl', 'unit'=>'Einheit',
    'observed'=>'Ist-Wert', 'observed_on'=>'Stichtag des Ist-Werts',
    'projection'=>'Modellprojektion', 'projection_for'=>'Zieldatum der Projektion',
    'method'=>'Methode und Modellannahmen', 'source'=>'Quelle',
    'source_url'=>'Quellenlink (HTTPS)', 'doi'=>'DOI', 'orcid'=>'ORCID iD', 'osf'=>'OSF-Kennung',
    'download_label'=>'Bezeichnung der Datei', 'download_url'=>'Download-Link (HTTPS)',
    'source_locator'=>'Fundstelle (Seite, Blatt oder Signatur)', 'checked_on'=>'Zuletzt geprüft am',
    'findings'=>'Belegte Feststellungen', 'transmission'=>'Überlieferung oder ungesicherte Angaben',
    'interpretation'=>'Einordnung und Interpretation',
];

function hasBlock(string $body): bool
{
    return $body === PREFIX || str_starts_with($body, PREFIX . "\n") || str_starts_with($body, PREFIX . "\r");
}

function defaultFields(): array
{
    return array_fill_keys(array_keys(FIELDS), '');
}

function normalizeFields(array $data): array
{
    if (array_diff_key($data, FIELDS) !== []) {
        throw new \InvalidArgumentException('Forschungsblock enthält unbekannte Angaben.');
    }
    $values = [];
    foreach (FIELDS as $key => $limit) {
        $raw = $data[$key] ?? '';
        if (!is_string($raw) || strlen($raw) > $limit || !mb_check_encoding($raw, 'UTF-8') ||
            preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $raw)) {
            throw new \InvalidArgumentException('Ungültige Forschungsangabe: ' . LABELS[$key]);
        }
        $values[$key] = trim($raw);
    }
    return $values;
}

function hasMetric(array $v): bool
{
    return $v['indicator'] !== '' || $v['unit'] !== '' || $v['observed'] !== '' ||
        $v['observed_on'] !== '' || $v['projection'] !== '' || $v['projection_for'] !== '';
}

function validateDatedValue(string $number, string $date, string $label): void
{
    if ($number === '' && $date === '') { return; }
    if (!preg_match('/\A[+-]?[0-9]+(?:[.,][0-9]+)?\z/D', $number) || $date === '' ||
        !\HybridCms\Chronology\validDate($date, true)) {
        throw new \InvalidArgumentException($label . ': Bitte Zahl ohne Tausendertrennzeichen und gültiges Datum (JJJJ-MM-TT) angeben.');
    }
}

function validateMetrics(array $v): void
{
    if (!hasMetric($v)) { return; }
    if ($v['indicator'] === '' || $v['unit'] === '' || ($v['observed'] === '' && $v['projection'] === '')) {
        throw new \InvalidArgumentException('Kennzahl, Einheit und mindestens einen Wert angeben.');
    }
    validateDatedValue($v['observed'], $v['observed_on'], 'Ist-Wert');
    validateDatedValue($v['projection'], $v['projection_for'], 'Modellprojektion');
    if ($v['projection'] !== '' && $v['method'] === '') {
        throw new \InvalidArgumentException('Für eine Modellprojektion müssen Methode oder Annahmen angegeben werden.');
    }
}

function validDoi(string $value): bool
{
    if (!preg_match('~\A10\.[0-9]{4,}(?:\.[0-9]+)*/[A-Za-z0-9._;()+:/-]+\z~D', $value)) {
        return false;
    }
    foreach (explode('/', $value) as $segment) {
        if (in_array($segment, ['', '.', '..'], true)) { return false; }
    }
    return true;
}

/** ORCID's public check-digit format; no registration or ownership claim. */
function validOrcid(string $value): bool
{
    if (!preg_match('/\A[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9X]\z/D', $value)) { return false; }
    $compact = str_replace('-', '', $value);
    $total = 0;
    for ($i = 0; $i < 15; $i++) { $total = ($total + (int)$compact[$i]) * 2; }
    $digit = (12 - $total % 11) % 11;
    return $compact[15] === ($digit === 10 ? 'X' : (string)$digit);
}

function identifierLinks(array $v): array
{
    $links = [];
    if ($v['doi'] !== '') {
        $links['DOI'] = ['text'=>$v['doi'], 'url'=>'https://doi.org/' . implode('/', array_map('rawurlencode', explode('/', $v['doi'])))];
    }
    if ($v['orcid'] !== '') {
        $links['ORCID iD'] = ['text'=>$v['orcid'], 'url'=>'https://orcid.org/' . $v['orcid']];
    }
    if ($v['osf'] !== '') {
        $links['OSF'] = ['text'=>$v['osf'], 'url'=>'https://osf.io/' . $v['osf'] . '/'];
    }
    return $links;
}

function validateLinks(array $v): void
{
    foreach (['source_url','download_url'] as $field) {
        $link = $v[$field];
        if ($link !== '' && (!str_starts_with($link, 'https://') || !\HybridCms\Chronology\validSourceUrl($link))) {
            throw new \InvalidArgumentException(LABELS[$field] . ': Nur HTTPS-Links ohne Zugangsdaten sind zulässig.');
        }
    }
    if ($v['download_label'] !== '' && $v['download_url'] === '') {
        throw new \InvalidArgumentException('Zu einer Dateibezeichnung gehört ein Download-Link.');
    }
    if ($v['doi'] !== '' && !validDoi($v['doi'])) { throw new \InvalidArgumentException('Bitte eine DOI in unterstützter Kurzform angeben.'); }
    if ($v['orcid'] !== '' && !validOrcid($v['orcid'])) { throw new \InvalidArgumentException('ORCID iD ist ungültig.'); }
    if ($v['osf'] !== '' && !preg_match('/\A[a-z0-9]{5}\z/D', $v['osf'])) {
        throw new \InvalidArgumentException('OSF-Kennung muss aus fünf Kleinbuchstaben oder Ziffern bestehen.');
    }
}

function normalize(array $data): array
{
    $v = normalizeFields($data);
    if ($v === defaultFields()) { return []; }
    validateMetrics($v);
    validateLinks($v);
    validateHistoricalEvidence($v);
    return $v;
}

function validateHistoricalEvidence(array $v): void
{
    if ($v['checked_on'] !== '' && !\HybridCms\Chronology\validDate($v['checked_on'], true)) {
        throw new \InvalidArgumentException('Bitte das Prüfdatum als gültiges Datum (JJJJ-MM-TT) angeben.');
    }
    if (($v['findings'] !== '' || $v['source_locator'] !== '' || $v['checked_on'] !== '') &&
        $v['source'] === '' && $v['source_url'] === '' && $v['doi'] === '') {
        throw new \InvalidArgumentException('Für belegte Feststellungen, Fundstelle und Prüfdatum bitte eine Quelle angeben.');
    }
}

function decode(string $json): array
{
    if (strlen($json) > 16000) { throw new \InvalidArgumentException('Forschungsangaben sind zu lang.'); }
    try { $value = json_decode($json, true, 8, JSON_THROW_ON_ERROR); }
    catch (\JsonException $error) { throw new \InvalidArgumentException('Forschungsangaben sind ungültig.', 0, $error); }
    if (!is_array($value) || array_is_list($value) || ($meta = normalize($value)) === []) {
        throw new \InvalidArgumentException('Forschungsblock enthält keine Angaben.');
    }
    return $meta;
}

function parse(string $body): array
{
    if (!hasBlock($body)) { return ['content'=>$body, 'meta'=>[]]; }
    $parts = preg_split('/\r\n|\n|\r/', $body, 4);
    if (!is_array($parts) || count($parts) < 3 || $parts[2] !== ':::') {
        throw new \InvalidArgumentException('Forschungsblock unvollständig.');
    }
    $content = $parts[3] ?? '';
    if (hasBlock($content) || \HybridCms\Chronology\hasBlock($content)) {
        throw new \InvalidArgumentException('Forschungsangaben bitte in den vorgesehenen Feldern eingeben.');
    }
    return ['content'=>$content, 'meta'=>decode($parts[1])];
}

function readable(string $body): array
{
    try { return parse($body); }
    catch (\InvalidArgumentException) { return ['content'=>'', 'meta'=>[]]; }
}

function encode(string $narrative, array $metadata): string
{
    if (hasBlock($narrative) || \HybridCms\Chronology\hasBlock($narrative)) {
        throw new \InvalidArgumentException('Quellen und Forschung bitte in den vorgesehenen Feldern eingeben.');
    }
    $metadata = normalize($metadata);
    if ($metadata === []) { return $narrative; }
    // Keep empty new fields out of old versioned blocks when unchanged.
    foreach (['source_locator','checked_on','findings','transmission','interpretation'] as $key) {
        if ($metadata[$key] === '') { unset($metadata[$key]); }
    }
    $json = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($json) > 16000) { throw new \InvalidArgumentException('Forschungsangaben sind zu lang.'); }
    return PREFIX . "\n" . $json . "\n:::\n" . $narrative;
}

function searchText(string $body): string
{
    $research = readable($body);
    $terms = array_intersect_key($research['meta'], array_flip([
        'indicator','unit','observed','observed_on','projection','projection_for','method','source','doi','orcid','osf',
        'source_locator','checked_on','findings','transmission','interpretation',
    ]));
    return $research['content'] . ($terms === [] ? '' : ' ' . implode(' ', $terms));
}

function renderValue(string $heading, string $value, string $date, string $unit, string $dateLabel, string $label): string
{
    $result = '<dt>' . \h($heading) . '</dt><dd>' . ($value === '' ? 'Nicht angegeben' : \h($value . ' ' . $unit));
    if ($date !== '') {
        $result .= ' · ' . \h($dateLabel) . ': <time datetime="' . \h($date) . '">' . \h($date) . '</time>';
    }
    return $result . ($label === '' || $value === '' ? '' : ' <span>(' . \h($label) . ')</span>') . '</dd>';
}

function renderMetrics(array $meta): string
{
    if (!hasMetric($meta)) { return ''; }
    return '<p><strong>' . \h($meta['indicator']) . '</strong></p><dl>' .
        renderValue('Ist-Wert', $meta['observed'], $meta['observed_on'], $meta['unit'], 'Stichtag', '') .
        renderValue('Modellprojektion', $meta['projection'], $meta['projection_for'], $meta['unit'], 'Zieldatum', 'berechnet, nicht gemessen') .
        '</dl>';
}

function renderHistoricalEvidence(array $meta): string
{
    $html = '';
    foreach (['findings','transmission','interpretation','source_locator'] as $key) {
        if (($meta[$key] ?? '') !== '') {
            $html .= '<p><strong>' . \h(LABELS[$key]) . ':</strong> ' . nl2br(\h($meta[$key]), false) . '</p>';
        }
    }
    $checked = $meta['checked_on'] ?? '';
    if ($checked !== '') {
        $html .= '<p><strong>' . \h(LABELS['checked_on']) . ':</strong> <time datetime="' . \h($checked) . '">' . \h($checked) . '</time></p>';
    }
    return $html;
}

function render(array $meta): string
{
    if ($meta === []) { return ''; }
    $evidence = renderHistoricalEvidence($meta);
    $heading = $evidence !== '' && !hasMetric($meta) ? 'Quellen und Einordnung' : 'Forschung und Kennzahlen';
    $html = '<section class="public-section" aria-labelledby="research-evidence"><h2 id="research-evidence">' . \h($heading) . '</h2>';
    $html .= renderMetrics($meta);
    $html .= $evidence;
    foreach (['method','source'] as $key) {
        if ($meta[$key] !== '') {
            $html .= '<p><strong>' . \h(LABELS[$key]) . ':</strong> ' . nl2br(\h($meta[$key]), false) . '</p>';
        }
    }
    if ($meta['source_url'] !== '') {
        $html .= '<p><a rel="noopener noreferrer" href="' . \h($meta['source_url']) . '">Quelle öffnen</a></p>';
    }
    $identifiers = identifierLinks($meta);
    if ($identifiers !== []) {
        $html .= '<ul>';
        foreach ($identifiers as $kind => $id) {
            $html .= '<li><a rel="noopener noreferrer" href="' . \h($id['url']) . '">' . \h($kind . ': ' . $id['text']) . '</a></li>';
        }
        $html .= '</ul>';
    }
    if ($meta['download_url'] !== '') {
        $name = $meta['download_label'] !== '' ? $meta['download_label'] : 'Datei öffnen';
        $html .= '<p><a rel="noopener noreferrer" href="' . \h($meta['download_url']) . '">' . \h($name) . '</a></p>';
    }
    return $html . '</section>';
}

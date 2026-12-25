<?php
declare(strict_types=1);

namespace HybridCms\LinkAudit;

use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use HybridCms\Redirects;
use StarterStorage;
use Throwable;

require_once __DIR__ . '/chronology.php';
require_once __DIR__ . '/research.php';
require_once __DIR__ . '/library.php';
require_once __DIR__ . '/public-read-snapshot.php';

const MAX_SOURCES = 5000;
const MAX_LINKS = 20000;
const MAX_LINK_BYTES = 4000000;
const MAX_REDIRECTS = 20000;
const MAX_FINDINGS = 1000;

/** Only generated public HTML is inspected. No href is fetched or read as a file. */
function markupLinks(string $html): array
{
    if ($html === '') { return ['links'=>[], 'anchors'=>[]]; }
    $document = new \DOMDocument();
    if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new \RuntimeException('Öffentliche Links konnten nicht gelesen werden.');
    }
    $links = [];
    foreach ($document->getElementsByTagName('a') as $anchor) {
        if ($anchor->hasAttribute('href')) { $links[] = $anchor->getAttribute('href'); }
    }
    $anchors = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element->hasAttribute('id')) { $anchors[$element->getAttribute('id')] = true; }
    }
    return ['links'=>$links, 'anchors'=>$anchors];
}

function captured(callable $render): string
{
    ob_start();
    try {
        $render();
        return (string)ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function classicMarkup(array $page): string
{
    // A trusted site adapter may supply its actual public detail renderer.
    if (\function_exists('hybridCmsSiteLinkAuditClassicMarkup')) {
        return \hybridCmsSiteLinkAuditClassicMarkup($page);
    }
    return captured(static fn() => \starterArticle($page));
}

function structuredAddress(StructuredItem $item): string
{
    return '/' . ($item->type === StructuredType::topic ? 'topics.php' : 'structured.php')
        . '?slug=' . rawurlencode($item->slug);
}

function structuredMarkup(StarterStorage $store, StructuredItem $item): string
{
    if ($item->type === StructuredType::topic) {
        return \renderBody($item->body, 'plain');
    }
    $chronology = \HybridCms\Chronology\readable($item->body);
    $research = \HybridCms\Research\readable($chronology['content']);
    $narrative = $research['content'];
    $chapter = $item->type === StructuredType::chapter;
    $format = \structuredNarrativeFormat($item);
    $learning = $chapter && \HybridCms\Library\isLearningChapter($narrative)
        ? \HybridCms\Library\parseLearningChapter($narrative) : null;
    $html = $chapter
        ? \HybridCms\Library\renderChapterReadingNavigation($store, $item, $learning['body'] ?? ($format === 'structured' ? $narrative : '')) . '<article id="kapiteltext">'
        : '<article>';
    if ($narrative !== '') {
        $html .= $learning !== null ? \HybridCms\Library\renderLearningChapterDocument($learning, inlineContents: false)
            : \renderBody($narrative, $format);
    }
    $html .= \HybridCms\Chronology\renderProvenance($chronology['meta'])
        . \HybridCms\Research\render($research['meta']) . '</article>';
    // The collection's custom target is a real public card link. Record it
    // with its owning item so the editor can locate the field.
    $target = $item->target;
    if ($target !== '' && \HybridCms\Content\validStructuredTarget($target)) {
        $url = str_starts_with($target, 'https://') || str_starts_with($target, 'http://')
            ? $target : 'structured.php?slug=' . rawurlencode($target);
        $html .= '<a href="' . \h($url) . '">Katalogziel</a>';
    }
    return $html;
}

function source(string $address, callable $render): array
{
    try {
        return ['source'=>$address, 'render_error'=>false] + markupLinks($render());
    } catch (Throwable) {
        // Never echo exception strings or raw markup, even into the admin report.
        return ['source'=>$address, 'render_error'=>true, 'links'=>[], 'anchors'=>[]];
    }
}

/** A complete public projection uses a cursor, never the home-page 50-row list. */
function inventory(StarterStorage $store): array
{
    $sources = [];
    $complete = true;
    $cursor = 0;
    $totalLinks = 0;
    $totalBytes = 0;
    $append = static function (array $candidate) use (&$sources, &$complete, &$totalLinks, &$totalBytes): bool {
        $bytes = array_sum(array_map('strlen', $candidate['links']))
            + array_sum(array_map(static fn($key): int => strlen((string)$key) + 32, array_keys($candidate['anchors'])));
        if (count($sources) >= MAX_SOURCES || $totalLinks + count($candidate['links']) > MAX_LINKS
            || $totalBytes + $bytes > MAX_LINK_BYTES) {
            $complete = false;
            return false;
        }
        $totalLinks += count($candidate['links']);
        $totalBytes += $bytes;
        $sources[$candidate['source']] = $candidate;
        return true;
    };
    $append(source('/index.php', static function (): string {
        return \function_exists('hybridCmsSiteLinkAuditNavigationMarkup')
            ? \hybridCmsSiteLinkAuditNavigationMarkup() : \starterPublicNavigation(true);
    }));
    do {
        $window = $store->publicContentWindow($cursor, 50, null);
        foreach ($window as $entry) {
            $id = (int)$entry['id'];
            if ($id <= $cursor) { throw new \RuntimeException('Ungültiger Inhaltscursor.'); }
            $cursor = $id;
            $page = $store->publicPage($entry['slug']);
            if ($page === null) { continue; }
            // A site may retire a native page URL while keeping its source for editorial history.
            if (\function_exists('hybridCmsSiteLinkAuditClassicSource') && !\hybridCmsSiteLinkAuditClassicSource($page)) { continue; }
            if (!$append(source(Redirects\newPathForSlug($page['slug']), static fn() => classicMarkup($page)))) {
                break 2;
            }
        }
    } while (count($window) === 50);
    if ($complete) {
        foreach ($store->structuredItems(true) as $item) {
            if (!$append(source(structuredAddress($item), static fn() => structuredMarkup($store, $item)))) {
                break;
            }
        }
    }
    return ['sources'=>$sources, 'complete'=>$complete];
}

/** Resolve within the configured HTTPS mount only. Relative links stay local. */
function localAddress(string $address, string $source, ?string $base): ?array
{
    if ($address === '' || strlen($address) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $address)) {
        return null;
    }
    $url = parse_url($address);
    if (!is_array($url) || isset($url['user']) || isset($url['pass'])) { return null; }
    $absolute = isset($url['scheme']) || isset($url['host']) || str_starts_with($address, '//');
    $origin = $base === null ? null : parse_url($base);
    $mount = $origin === null ? '' : rtrim($origin['path'] ?? '', '/');
    if ($absolute && ($origin === null || !isset($url['host'])
        || ($url['scheme'] ?? 'https') !== 'https'
        || strcasecmp($url['host'], $origin['host']) !== 0
        || ($url['port'] ?? 443) !== ($origin['port'] ?? 443))) {
        return null;
    }
    $path = $url['path'] ?? '';
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|%(?:2f|5c|00|2e)~i', $path)) { return null; }
    $query = $url['query'] ?? null;
    if (!$absolute && $path === '') {
        $current = parse_url($source);
        $path = $current['path'] ?? '/index.php';
        $query ??= $current['query'] ?? null;
    } elseif ($absolute || str_starts_with($path, '/')) {
        $path = $path ?: '/';
        if ($mount !== '') {
            if ($path !== $mount && !str_starts_with($path, $mount . '/')) { return null; }
            $path = substr($path, strlen($mount)) ?: '/';
        }
    } else {
        $path = '/' . ltrim($path, '/');
    }
    return ['address'=>$path . ($query === null ? '' : '?' . $query), 'fragment'=>$url['fragment'] ?? null];
}

function validSlug(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $value) === 1;
}

function result(string $status, string $hint, array $extra = []): array
{
    return ['status'=>$status, 'hint'=>$hint] + $extra;
}

function storedRedirects(StarterStorage $store): array
{
    $index = [];
    foreach ($store->listRedirects() as $row) {
        $key = Redirects\sourceKey($row['old_path']);
        if ($key !== '') { $index[$key] = $row; }
    }
    return $index;
}

/** Runtime intentionally accepts only a one-hop redirect to a public page.
 * The graph is diagnosed separately, including predecessors of stored cycles.
 */
function cycleMap(array $redirects, callable $public): array
{
    $cycles = [];
    $done = [];
    foreach (array_keys($redirects) as $source) {
        $visited = [];
        $cursor = $source;
        while (isset($redirects[$cursor]) && !isset($done[$cursor]) && !isset($visited[$cursor])) {
            $visited[$cursor] = count($visited);
            $slug = Redirects\targetSlug($redirects[$cursor]['new_path']);
            if ($slug === null || $public($slug)) { $cursor = ''; break; }
            $cursor = Redirects\oldPathForSlug($slug);
        }
        if (isset($visited[$cursor])) {
            $members = array_slice(array_keys($visited), $visited[$cursor]);
            $ids = array_map(static fn(string $key): int => (int)$redirects[$key]['id'], $members);
            sort($ids, SORT_NUMERIC);
        } else {
            $ids = $cycles[$cursor] ?? [];
        }
        foreach ($visited as $key => $unused) {
            $done[$key] = true;
            if ($ids !== []) { $cycles[$key] = $ids; }
        }
    }
    return $cycles;
}

function redirectResult(string $key, array $redirects, array $cycles, callable $public): array
{
    if (isset($cycles[$key])) {
        return result('cycle', 'Redirect-Schleife: direkte Zielseite festlegen. Diese Adressen werden zur Laufzeit nicht weitergeleitet.',
            ['redirect_ids'=>$cycles[$key]]);
    }
    $slug = Redirects\targetSlug($redirects[$key]['new_path']);
    if ($slug !== null && $key !== Redirects\oldPathForSlug($slug) && $public($slug)) {
        return result('redirect', 'Gültige 301-Weiterleitung auf eine veröffentlichte Seite.',
            ['target'=>Redirects\newPathForSlug($slug)]);
    }
    return result('broken', $slug !== null && isset($redirects[Redirects\oldPathForSlug($slug)])
        ? 'Redirect-Kette ist nicht erlaubt. Ein direktes veröffentlichtes Ziel auswählen.'
        : 'Ziel der Weiterleitung ist nicht öffentlich verfügbar. Adresse und Veröffentlichung prüfen.');
}

function redirectKey(string $address, array $redirects): ?string
{
    $key = Redirects\sourceKey($address);
    if (isset($redirects[$key])) { return $key; }
    if (str_starts_with($address, '/index.php?')) {
        $alias = Redirects\sourceKey('/?' . substr($address, strlen('/index.php?')));
        if (isset($redirects[$alias])) { return $alias; }
    }
    return null;
}

function structuredRoute(StarterStorage $store, string $path, array $query): array
{
    if (array_key_exists('slug', $query)) {
        $slug = $query['slug'];
        $item = validSlug($slug) ? $store->structuredItemBySlug($slug, true) : null;
        return $item !== null && ($item->type === StructuredType::topic) === ($path === '/topics.php')
            ? result('ok', 'Öffentliche Detailseite.', ['anchor_source'=>structuredAddress($item)])
            : result('broken', 'Strukturierter Inhalt oder Thema nicht öffentlich verfügbar. Typ, Adresse und Freigabe prüfen.');
    }
    if ($path === '/topics.php') { return result('ok', 'Themenübersicht.'); }
    if (isset($query['type']) && (!is_string($query['type']) || !in_array($query['type'],
        ['service','reference','project','chapter','source'], true))) {
        return result('broken', 'Ungültiger Katalogtyp. Filterlink prüfen.');
    }
    if (isset($query['topic'])) {
        $topic = validSlug($query['topic']) ? $store->structuredItemBySlug($query['topic'], true) : null;
        if ($topic === null || $topic->type !== StructuredType::topic) {
            return result('broken', 'Katalogfilter verweist auf kein öffentliches Thema.');
        }
    }
    return result('ok', 'Öffentliche Katalogroute.');
}

function mediaRoute(StarterStorage $store, array $query): array
{
    if (isset($query['preview'])) {
        return result('restricted', 'Privater Vorschaulink. Eine veröffentlichte Medienreferenz verwenden.');
    }
    $id = filter_var($query['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $variant = $query['variant'] ?? 'original';
    if ($id === false || $id === null || !is_string($variant)
        || !in_array($variant, ['original','thumbnail','medium','large'], true)) {
        return result('broken', 'Ungültige Medienadresse. Referenz prüfen.');
    }
    $item = $store->mediaState() === null ? null : \HybridCms\Media\item($store, $id, true);
    if ($item === null || ($variant !== 'original' && !isset($item['variants'][$variant]))) {
        return result('broken', 'Medium oder Variante ist nicht öffentlich verfügbar.');
    }
    // Reading fileFor() can generate a derived image cache and large byte arrays.
    // The read-only audit deliberately does not do that.
    return result('skipped', 'Öffentliche Medienmetadaten vorhanden; Dateibytes nicht geprüft.');
}

function inspectRoute(StarterStorage $store, string $address, array $redirects, array $cycles, callable $public): array
{
    $path = parse_url($address, PHP_URL_PATH);
    $rawQuery = parse_url($address, PHP_URL_QUERY) ?? '';
    if (!is_string($path) || !is_string($rawQuery)) { return result('skipped', 'Route nicht prüfbar.'); }
    parse_str($rawQuery, $query);
    if (in_array($path, ['/', '/index.php'], true) && array_key_exists('seite', $query) && validSlug($query['seite'])
        && $public($query['seite'])) {
        return result('ok', 'Öffentliche klassische Seite.', ['anchor_source'=>Redirects\newPathForSlug($query['seite'])]);
    }

    $key = redirectKey($address, $redirects);
    if ($key !== null) { return redirectResult($key, $redirects, $cycles, $public); }

    if (($path === '/' || $path === '/index.php') && array_key_exists('seite', $query)) {
        return result('broken', 'Klassische Zielseite nicht öffentlich verfügbar. Adresse oder Freigabe prüfen.');
    }
    if (in_array($path, ['/', '/index.php'], true)) {
        return result('ok', 'Öffentliche Startseite.', ['anchor_source'=>'/index.php']);
    }
    if (in_array($path, ['/structured.php','/topics.php'], true)) { return structuredRoute($store, $path, $query); }
    if ($path === '/media.php') { return mediaRoute($store, $query); }
    if (in_array($path, ['/suche','/suche.php','/chronologie.php'], true)) {
        return result('ok', 'Öffentlicher Such- oder Chronologieeinstieg.');
    }
    if ($path === '/rechtliches.php') {
        return \starterLegalPages($store) === []
            ? result('broken', 'Keine veröffentlichten rechtlichen Dokumente vorhanden.')
            : result('ok', 'Öffentliche Übersicht rechtlicher Dokumente.');
    }
    if ($path === '/contact.php') {
        return \HybridCms\ContactInbox\available()
            ? result('ok', 'Öffentliches Kontaktformular.')
            : result('broken', 'Kontaktformular deaktiviert.');
    }
    if ($path === '/admin.php' && $rawQuery === '') {
        return result('skipped', 'Absichtlich geschützter Redaktionseinstieg.');
    }
    if (preg_match('~\A/(?:admin(?:[-./]|$)|preview\.php|verify-sites\.php|site-portfolio\.php|var(?:/|$)|app(?:/|$)|config(?:/|$)|bin(?:/|$)|content(?:/|$))~D', $path)) {
        return result('restricted', 'Geschützter oder interner Bereich. Öffentliches Inhaltsziel verwenden.');
    }
    if (\function_exists('hybridCmsSiteLinkAuditRoute')) {
        // Optional trusted PHP adapter, not an editable URL rule or remote probe.
        $siteResult = \hybridCmsSiteLinkAuditRoute($store, $path, $query);
        if (is_bool($siteResult)) {
            return $siteResult ? result('ok', 'Bekannte öffentliche Site-Route.')
                : result('broken', 'Site-spezifisches öffentliches Ziel nicht verfügbar.');
        }
    }
    if ($rawQuery === '' && preg_match('~\A/[a-z0-9]+(?:-[a-z0-9]+)*/?\z~D', $path)) {
        return result('broken', 'Keine öffentliche Route oder gültige alte Adresse gefunden. Weiterleitungen prüfen.');
    }
    return result('skipped', 'Statische Datei, zusätzliche Site-Route oder unbekannte URL; keine Aussage zur Erreichbarkeit.');
}

function inspectAnchor(array $route, ?string $fragment, array $sources): array
{
    if ($fragment === null || $fragment === '' || !in_array($route['status'], ['ok','redirect'], true)) {
        return $route;
    }
    $target = $route['anchor_source'] ?? $route['target'] ?? '';
    $anchor = rawurldecode($fragment);
    if (isset($sources[$target]['anchors'][$anchor])) { return $route; }
    if (isset($sources[$target]) && !$sources[$target]['render_error']
        && preg_match('/\A(?:abschnitt-[0-9]+|kapiteltext)\z/D', $anchor)) {
        return result('broken', 'Sprungmarke im öffentlichen Artikel oder Kapitel fehlt. Inhaltsverzeichnis oder Weiterlink prüfen.');
    }
    return result('skipped', 'Sprungmarke außerhalb der geprüften Inhaltsmarken; nicht bewertet.');
}

/** No request input controls site, storage or outbound connections. */
function audit(StarterStorage $store): array
{
    return \HybridCms\PublicReads\Snapshot::duringPublicAudit(
        static fn(): array => auditProjection($store)
    );
}

/** Internal implementation, called only inside the bounded public-read scope. */
function auditProjection(StarterStorage $store): array
{
    $base = \starterPublicBaseUrl();
    $inventory = inventory($store);
    $sources = $inventory['sources'];
    $redirects = storedRedirects($store);
    $redirectsComplete = count($redirects) <= MAX_REDIRECTS;
    $redirects = array_slice($redirects, 0, MAX_REDIRECTS, true);
    $publicCache = [];
    $public = static function (string $slug) use ($store, &$publicCache): bool {
        return $publicCache[$slug] ??= $store->publicPage($slug) !== null;
    };
    $cycles = cycleMap($redirects, $public);
    $counts = ['public_sources'=>count($sources), 'links'=>0, 'redirects'=>0, 'ok'=>0, 'redirect'=>0,
        'broken'=>0, 'cycle'=>0, 'restricted'=>0, 'skipped'=>0, 'render_errors'=>0];
    $findings = [];
    $findingsTruncated = false;
    $record = static function (array $where, array $outcome) use (&$counts, &$findings, &$findingsTruncated): void {
        $counts[$outcome['status']]++;
        // Nothing verbatim from href is returned, even if it is in public text.
        if (in_array($outcome['status'], ['ok','skipped'], true)) { return; }
        if (count($findings) >= MAX_FINDINGS) { $findingsTruncated = true; return; }
        unset($outcome['anchor_source']);
        $findings[] = $where + $outcome;
    };
    $cache = [];
    foreach ($sources as $item) {
        if ($item['render_error']) {
            $record(['source'=>$item['source']], result('render_errors', 'Öffentliches Inhaltsmarkup konnte nicht geprüft werden.'));
            continue;
        }
        foreach ($item['links'] as $offset => $href) {
            $counts['links']++;
            $local = localAddress($href, $item['source'], $base);
            if ($local === null) {
                $outcome = result('skipped', 'Externer Link, E-Mail, unsicherer oder nicht zuordenbarer Pfad.');
            } else {
                $route = $cache[$local['address']] ??= inspectRoute($store, $local['address'], $redirects, $cycles, $public);
                $outcome = inspectAnchor($route, $local['fragment'], $sources);
            }
            $record(['source'=>$item['source'], 'link'=>$offset + 1], $outcome);
        }
    }
    foreach ($redirects as $key => $row) {
        $counts['redirects']++;
        $record(['redirect_id'=>(int)$row['id']], redirectResult($key, $redirects, $cycles, $public));
    }
    return ['site'=>$base, 'complete'=>$inventory['complete'] && $redirectsComplete,
        'findings_truncated'=>$findingsTruncated, 'counts'=>$counts, 'findings'=>$findings];
}

function hasProblems(array $report): bool
{
    $counts = $report['counts'];
    return !$report['complete'] || $counts['broken'] + $counts['cycle'] + $counts['restricted'] + $counts['render_errors'] > 0;
}

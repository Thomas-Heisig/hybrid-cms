<?php
declare(strict_types=1);

namespace HybridCms\Library;

use HybridCms\Content\RelationType;
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use function HybridCms\Content\publishedRelationItems;

require_once __DIR__ . '/format.php';

const MARKER = ':::cms10';
const FIELDS = ['Titel', 'Lernziel', 'Dauer', 'Mikroaufgabe', 'Quelle', 'Weiterlink'];

function isLearningChapter(string $body): bool
{
    return preg_match('/\A:::cms10(?:\r\n|\r|\n|\z)/D', $body) === 1;
}

function validLearningLink(string $url, bool $allowAnchor): bool
{
    if ($allowAnchor && preg_match('/\A#abschnitt-[1-9][0-9]*\z/D', $url) === 1) {
        return true;
    }
    if (preg_match('/\Astructured\.php\?slug=[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $url) === 1) {
        return true;
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parts = parse_url($url);
    return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
        && !isset($parts['user']) && !isset($parts['pass']);
}

/**
 * Learning units live in the chapter's versioned body, not in a separate store.
 *
 * @return array{body:string,units:list<array<string,string>>}
 */
function parseLearningChapter(string $body): array
{
    if (!isLearningChapter($body)) {
        throw new \InvalidArgumentException('Das CMS-10-Kapitelformat beginnt mit :::cms10.');
    }
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
    array_shift($lines);
    $text = [];
    $units = [];
    $unit = null;
    $inFence = false;
    foreach ($lines as $line) {
        if ($unit === null && str_starts_with(trim($line), '```')) {
            $inFence = !$inFence;
            $text[] = $line;
        } elseif ($unit === null && $inFence) {
            $text[] = $line;
        } elseif ($line === ':::lernbaustein') {
            if ($unit !== null) {
                throw new \InvalidArgumentException('Lernbausteine dürfen nicht verschachtelt sein.');
            }
            $unit = [];
        } elseif ($line === ':::') {
            if ($unit === null || array_keys($unit) !== FIELDS) {
                throw new \InvalidArgumentException('Ein Lernbaustein benötigt alle sechs Felder in der angegebenen Reihenfolge.');
            }
            if (!preg_match('/\A[1-9][0-9]{0,3}\z/D', $unit['Dauer'])) {
                throw new \InvalidArgumentException('Die Dauer muss als positive Minutenzahl angegeben werden.');
            }
            if (!validLearningLink($unit['Quelle'], false) || !validLearningLink($unit['Weiterlink'], true)) {
                throw new \InvalidArgumentException('Quelle und Weiterlink müssen gültige HTTPS- oder interne Adressen sein.');
            }
            $units[] = $unit;
            $unit = null;
        } elseif ($unit !== null) {
            $next = FIELDS[count($unit)] ?? null;
            $prefix = $next === null ? '' : $next . ': ';
            if ($next === null || !str_starts_with($line, $prefix)) {
                throw new \InvalidArgumentException('Ungültiges Feld im Lernbaustein.');
            }
            $value = trim(substr($line, strlen($prefix)));
            if ($value === '' || strlen($value) > 2048) {
                throw new \InvalidArgumentException('Felder eines Lernbausteins dürfen nicht leer oder länger als 2048 Bytes sein.');
            }
            $unit[$next] = $value;
        } else {
            $text[] = $line;
        }
    }
    if ($unit !== null) {
        throw new \InvalidArgumentException('Der Lernbaustein muss mit ::: abgeschlossen werden.');
    }
    if ($units === []) {
        throw new \InvalidArgumentException('Ein CMS-10-Kapitel benötigt mindestens einen Lernbaustein.');
    }
    $text = implode("\n", $text);
    $anchors = [];
    foreach (\documentBlocks($text) as $block) {
        if ($block['kind'] === 'heading') {
            $anchors[] = '#' . $block['anchor'];
        }
    }
    foreach ($units as $block) {
        if (str_starts_with($block['Weiterlink'], '#') && !in_array($block['Weiterlink'], $anchors, true)) {
            throw new \InvalidArgumentException('Der interne Weiterlink verweist auf keinen vorhandenen Abschnitt.');
        }
    }
    return ['body' => $text, 'units' => $units];
}

function renderLearningChapter(string $body): string
{
    return renderLearningChapterDocument(parseLearningChapter($body));
}

/** @param array{body:string,units:list<array<string,string>>} $chapter */
function renderLearningChapterDocument(array $chapter, bool $inlineContents = true): string
{
    $html = $inlineContents ? \tableOfContents($chapter['body'], 'structured', 'In diesem Kapitel', 1) : '';
    $html .= '<div class="article-body">' . \renderBody($chapter['body'], 'structured') . '</div>';
    foreach ($chapter['units'] as $unit) {
        $html .= '<section class="public-section"><h2>' . \h($unit['Titel']) . '</h2><dl>';
        foreach (['Lernziel', 'Dauer', 'Mikroaufgabe'] as $field) {
            $value = $unit[$field] . ($field === 'Dauer' ? ' Minuten' : '');
            $html .= '<dt>' . \h($field) . '</dt><dd>' . \h($value) . '</dd>';
        }
        foreach (['Quelle', 'Weiterlink'] as $field) {
            $html .= '<dt>' . \h($field) . '</dt><dd><a href="' . \h($unit[$field]) . '">'
                . \h($field === 'Quelle' ? 'Quelle öffnen' : 'Weiter') . '</a></dd>';
        }
        $html .= '</dl></section>';
    }
    return $html;
}

/** @param array<int, StructuredItem> $items @return list<StructuredItem> */
function readingOrder(array $items): array
{
    $items = array_values($items);
    usort($items, static fn(StructuredItem $a, StructuredItem $b): int =>
        strnatcasecmp($a->title, $b->title) ?: strcmp($a->slug, $b->slug));
    return $items;
}

/**
 * Use the published snapshot's existing one-step partOf relations. No inferred
 * parent, no recursive traversal and no reader-specific content store.
 *
 * @return array{parents:list<StructuredItem>,siblings:list<StructuredItem>,children:list<StructuredItem>,topics:list<StructuredItem>}
 */
function chapterReadingContext(\StarterStorage $store, StructuredItem $item): array
{
    require_once __DIR__ . '/relations.php';
    $parents = publishedRelationItems($store, $item->id, RelationType::partOf);
    $children = publishedRelationItems($store, $item->id, RelationType::partOf, incoming: true);
    $onlyChapters = static fn(StructuredItem $candidate): bool => $candidate->type === StructuredType::chapter;
    $children = array_filter(array_diff_key($children, $parents), $onlyChapters);
    $siblings = [];
    // The full library remains available even when a project has many parents or chapters.
    foreach (array_slice(readingOrder($parents), 0, 8) as $parent) {
        $siblings += publishedRelationItems($store, $parent->id, RelationType::partOf, incoming: true);
    }
    $siblings = array_filter(array_diff_key($siblings, $parents, $children, [$item->id => true]), $onlyChapters);
    return [
        'parents' => readingOrder($parents),
        'siblings' => readingOrder($siblings),
        'children' => readingOrder($children),
        'topics' => readingOrder(publishedRelationItems($store, $item->id, RelationType::belongsTo)),
    ];
}

/** @param list<StructuredItem> $items */
function readingLinks(string $label, array $items, bool $topicLinks = false): string
{
    if ($items === []) { return ''; }
    $html = '<p class="reading-navigation-label">' . \h($label) . '</p><ul>';
    foreach (array_slice($items, 0, 24) as $item) {
        $route = $topicLinks ? 'topics.php?slug=' : 'structured.php?slug=';
        $html .= '<li><a href="' . \h($route . rawurlencode($item->slug)) . '">' . \h($item->title) . '</a></li>';
    }
    return $html . '</ul>';
}

function renderChapterReadingNavigation(\StarterStorage $store, StructuredItem $chapter, string $structuredText = ''): string
{
    // Do not display editorial titles or relationship data even if a caller hands us an editor item.
    $item = $store->structuredItem($chapter->id, true);
    if ($item === null || $item->type !== StructuredType::chapter) { return ''; }

    $context = chapterReadingContext($store, $item);
    $contents = '<nav aria-label="Kapitelnavigation"><ul>'
        . '<li><a href="#kapiteltext">Zum Kapiteltext</a></li>'
        . '<li><a href="structured.php?type=chapter">Alle Kapitel</a></li>'
        . '<li><a href="structured.php?slug=' . \h(rawurlencode($item->slug)) . '" aria-current="page">'
        . \h($item->title) . '</a></li></ul>'
        . readingLinks('Gehört zu', $context['parents'])
        . readingLinks('Kapitel im selben Bereich', $context['siblings'])
        . readingLinks('Unterkapitel', $context['children'])
        . readingLinks('Themen', $context['topics'], true) . '</nav>'
        . \tableOfContents($structuredText, 'structured', 'In diesem Kapitel', 1);

    // Exactly one copy is exposed to reading/keyboard navigation at each viewport.
    // Native details keeps the mobile control functional with JavaScript disabled.
    return '<aside class="reading-navigation" aria-label="Lese-Navigation">'
        . '<div class="reading-navigation-desktop"><p class="reading-navigation-title">Kapitel und Abschnitte</p>'
        . $contents . '</div><details class="reading-navigation-mobile"><summary>Kapitel und Abschnitte</summary>'
        . '<div class="reading-navigation-mobile-content">' . $contents . '</div></details></aside>';
}

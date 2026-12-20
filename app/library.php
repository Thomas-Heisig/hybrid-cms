<?php
declare(strict_types=1);

namespace HybridCms\Library;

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
    $chapter = parseLearningChapter($body);
    $html = \tableOfContents($chapter['body'], 'structured', 'In diesem Kapitel', 1);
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

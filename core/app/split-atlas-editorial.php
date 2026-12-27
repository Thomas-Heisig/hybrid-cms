<?php
declare(strict_types=1);

require_once __DIR__ . '/format.php';

/** Published editorial metadata only: never elevate an unreviewed account to a fact. */
function splitAtlasEditorialField(array $page, string $key): ?string
{
    foreach ($page['public_fields'] ?? [] as $field) {
        if (($field['field_key'] ?? '') === $key && is_string($field['value'] ?? null)) {
            return trim($field['value']);
        }
    }
    return null;
}

function splitAtlasIsLore(array $page, array $pages = []): bool
{
    if ($page['role_key'] === 'chronology') {
        return (splitAtlasChronologyDetails($page)['kind'] ?? '') === 'legend';
    }
    if ($page['role_key'] !== 'post') {
        return false;
    }
    $kind = splitAtlasEditorialField($page, 'inhaltsart');
    if ($kind !== null && $kind !== '') {
        return preg_match('/^(Sage|Märchen|Legende|Literarische|Religiöse Überlieferung)/iu', $kind) === 1;
    }
    foreach ($pages as $topic) {
        if ($topic['role_key'] === 'topic' && $topic['slug'] === 'sagen-und-legenden'
            && in_array($topic['content_id'], $page['topic_ids'], true)) {
            return true;
        }
    }
    return false;
}

function splitAtlasEditorialLabel(array $page, array $pages = []): string
{
    if (splitAtlasIsLore($page, $pages)) {
        return 'Sage und Überlieferung · kein historischer Tatsachenbeleg';
    }
    return match ($page['role_key']) {
        'post' => splitAtlasEditorialField($page, 'inhaltsart') ?: 'Historischer Beitrag · Einordnung offen',
        'place' => 'Ort und Bauwerk · dokumentierter Kenntnisstand',
        'chronology' => 'Chronologieeintrag · ' . (\HybridCms\Chronology\VERIFICATION_STATUSES[
            splitAtlasChronologyDetails($page)['verification'] ?? 'unreviewed'] ?? 'Noch nicht bewertet'),
        default => splitContentTypeLabel($page['role_key']),
    };
}

function splitAtlasArticleHeadings(array $page): array
{
    if ($page['body_format'] !== 'structured' || ($page['page_layout']['type'] ?? '') === 'bibliografie') {
        return [];
    }
    return array_values(array_filter(documentBlocks(splitPlainBody($page['body_json'], 200000), false),
        static fn(array $block): bool => $block['kind'] === 'heading'));
}

function splitAtlasArticleJumpLinks(array $page): string
{
    $count = count(splitAtlasArticleHeadings($page));
    return '<nav class="atlas-article-jumps" aria-label="Inhaltsnavigation">' . ($count > 0 ? '<span>' . $count . ' Abschnitte</span>' : '')
        . '<a href="#atlas-quellenlage">Quellenlage ansehen</a></nav>';
}

function splitAtlasArticleToc(array $page): string
{
    $headings = splitAtlasArticleHeadings($page);
    if (count($headings) < 2) {
        return '';
    }
    $html = '<nav class="atlas-reading-toc" aria-label="Inhaltsverzeichnis"><h2>Inhaltsverzeichnis</h2><ol>';
    foreach ($headings as $heading) {
        $html .= '<li><a href="#' . h($heading['anchor']) . '">' . h($heading['text']) . '</a></li>';
    }
    return $html . '</ol></nav>';
}

function splitAtlasArticleContext(array $page, array $pages): string
{
    $lore = splitAtlasIsLore($page, $pages);
    $html = '<aside class="atlas-reading-context" id="atlas-quellenlage" aria-label="Einordnung und Quellen"><section class="atlas-context-card'
        . ($lore ? ' atlas-context-lore' : '') . '"><h2>' . ($lore ? 'Überlieferung' : 'Quellenlage') . '</h2>';
    if ($lore) {
        $html .= '<p>Diese Erzählung gehört zur Sagen-, Märchen- oder Glaubensüberlieferung. Sie ist kein Beleg dafür, dass sich das Erzählte tatsächlich ereignete.</p>';
    }
    if ($page['role_key'] === 'chronology') {
        $details = splitAtlasChronologyDetails($page);
        $status = $details['verification'] ?? 'unreviewed';
        if (isset(\HybridCms\Chronology\KINDS[$details['kind'] ?? ''])) {
            $html .= '<p><strong>Ereignisart:</strong> ' . h(\HybridCms\Chronology\KINDS[$details['kind']]) . '</p>';
        }
        $html .= '<p><strong>' . h(\HybridCms\Chronology\VERIFICATION_STATUSES[$status] ?? 'Noch nicht bewertet') . '</strong></p>';
        if ($status !== 'verified' && !$lore) {
            $html .= '<p>Der Eintrag ist ein Forschungsstand; eine vollständige Quellenprüfung steht noch aus.</p>';
        }
        foreach (['place' => 'Ort', 'source' => 'Quellenhinweis'] as $key => $label) {
            if (is_string($details[$key] ?? null) && $details[$key] !== '') {
                $html .= '<p><strong>' . $label . ':</strong> ' . h($details[$key]) . '</p>';
            }
        }
        if ($page['event_date'] === '') {
            $html .= '<p>Kein gesichertes Ereignisdatum hinterlegt.</p>';
        }
    } elseif ($page['role_key'] === 'place') {
        $html .= '<p>Ortsangaben werden nach dem vorhandenen Quellenstand gezeigt. Fehlende Datierungen, Koordinaten und Nachweise bleiben offen.</p>';
    } elseif ($page['role_key'] === 'post' && splitAtlasEditorialField($page, 'quellenstand') === null && !$lore) {
        $html .= '<p>Der Belegstand wurde noch nicht gesondert eingeordnet.</p>';
    }
    $visibleFields = array_values(array_filter($page['public_fields'], static fn(array $field): bool =>
        !in_array($field['field_key'], ['chronology_kind','chronology_verification','chronology_place','chronology_source'], true)));
    $order = ['inhaltsart' => 0, 'quellenstand' => 1, 'quellenbelege' => 2, 'ueberlieferung' => 3, 'offene_nachweise' => 4];
    usort($visibleFields, static fn(array $a, array $b): int => ($order[$a['field_key']] ?? 5) <=> ($order[$b['field_key']] ?? 5));
    $html .= splitRenderPublicFields($visibleFields);
    $html .= '</section>';
    if ($page['public_evidence'] !== []) {
        $html .= '<div class="atlas-context-card">' . splitRenderPublicEvidence($page['public_evidence']) . '</div>';
    } elseif (in_array($page['role_key'], ['post', 'place', 'chronology'], true)) {
        $html .= '<p class="atlas-context-note">Quellenangaben im Text beachten. Keine gesonderten bestätigten CMS-Quellenverknüpfungen hinterlegt.</p>';
    }
    return $html . '</aside>';
}

function splitAtlasStartReading(array $page): string
{
    $toc = splitAtlasArticleToc($page);
    return '<div class="atlas-reading-grid' . ($toc === '' ? ' atlas-reading-no-toc' : '') . '">'
        . $toc . '<div class="atlas-reading-body">';
}

/** A short visual selection is derived from the author's existing dated chronology list. */
function splitAtlasArticleTimeline(array $page, array $pages = []): string
{
    if ($page['body_format'] !== 'structured' || splitAtlasIsLore($page, $pages)) {
        return '';
    }
    $inChronology = false;
    $anchor = '';
    $entries = [];
    foreach (documentBlocks(splitPlainBody($page['body_json'], 200000), false) as $block) {
        if ($block['kind'] === 'heading') {
            if ($inChronology) { break; }
            $inChronology = preg_match('/^Chronologie(?:\s|$)/iu', $block['text']) === 1;
            if ($inChronology) { $anchor = $block['anchor']; }
        } elseif ($inChronology && in_array($block['kind'], ['ul','ol'], true)) {
            foreach ($block['items'] as $entry) {
                if (preg_match('/\A((?:\d{1,2}\.\d{1,2}\.\d{4}|\d{4}|um \d{4}))\s+—\s+(.+)\z/u', $entry, $m) === 1) {
                    $entries[] = [$m[1], $m[2]];
                }
            }
        }
    }
    if (count($entries) < 2) { return ''; }
    $count = min(4, count($entries));
    $html = '<section class="atlas-reading-milestones" aria-label="Chronologieauswahl"><div><h2>Chronologie <i>(Auswahl)</i></h2>'
        . '<a href="#' . h($anchor) . '">Alle Datierungen und Einordnung ansehen</a></div><ol class="atlas-related-timeline">';
    for ($i = 0; $i < $count; $i++) {
        $index = (int) round($i * (count($entries) - 1) / ($count - 1));
        [$date, $text] = $entries[$index];
        $html .= '<li><a href="#' . h($anchor) . '"><strong>' . h($date) . '</strong><span>'
            . h(mb_strimwidth($text, 0, 100, '…', 'UTF-8')) . '</span></a></li>';
    }
    return $html . '</ol><small>Datierungen aus dem Beitrag; Belegstand und Unsicherheiten stehen im vollständigen Text.</small></section>';
}

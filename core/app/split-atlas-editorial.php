<?php
declare(strict_types=1);

require_once __DIR__ . '/format.php';
require_once __DIR__ . '/split-media-captions.php';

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

/** An actual published editorial classification, not a title or a theme name. */
function splitAtlasIsHistoricalStory(array $page): bool
{
    if (($page['role_key'] ?? '') !== 'post') return false;
    $kind = splitAtlasEditorialField($page, 'inhaltsart');
    return $kind !== null && preg_match('/^(?:Historisch(?:er|e|es|en)?\s+(?:Beitrag|Bericht|Geschichte|Erzählung)|(?:Familien|Orts|Dorf|Heimat)?geschichte|Biograf(?:ie|ischer Beitrag))(?:$|[^\p{L}])/iu', $kind) === 1;
}

/** Historical copy is deliberate only when named by the owner or when all
 * ordinary listed posts have a positive historical editorial classification. */
function splitAtlasStoryContext(array $pages, string $ownerLabel = ''): bool
{
    if (preg_match('/(?:geschichten?|erzählungen?|stories|story|historische?\s+beiträge)(?:$|[^\p{L}])/iu', $ownerLabel) === 1) return true;
    $found = false;
    foreach ($pages as $page) {
        if (($page['role_key'] ?? '') !== 'post' || ($page['public_unlisted'] ?? false) === true
            || splitAtlasIsLore($page, $pages)) continue;
        if (!splitAtlasIsHistoricalStory($page)) return false;
        $found = true;
    }
    return $found;
}

/** Only listed public content and explicitly configured site navigation enable automatic overview links. */
function splitAtlasOverviewAvailability(array $pages, ?array $elements = null): array
{
    $elements ??= splitWebsiteElementsPublic();
    $available = [];
    foreach (array_merge($elements['navigation'] ?? [], $elements['footer_links'] ?? []) as $link) {
        $parts = parse_url($link['href'] ?? '');
        if (($parts['path'] ?? '') !== 'index.php') continue;
        parse_str($parts['query'] ?? '', $query);
        $view = $query['ansicht'] ?? null;
        if (is_string($view) && array_key_exists($view, splitPublicOverviewTypes())) $available[$view] = true;
    }
    $listed = array_values(array_filter($pages, static fn(array $page): bool => ($page['public_unlisted'] ?? false) !== true));
    $roles = array_fill_keys(array_column($listed, 'role_key'), true);
    foreach (splitPublicOverviewTypes() as $view => $role) {
        if (in_array($view, ['beitraege', 'sagen'], true)) continue;
        if (($view === 'alle' && $listed !== []) || isset($roles[$role])) $available[$view] = true;
    }
    foreach ($listed as $page) {
        if (($page['role_key'] ?? '') !== 'post') continue;
        $available[splitAtlasIsLore($page, $listed) ? 'sagen' : 'beitraege'] = true;
        if (isset($available['sagen'], $available['beitraege'])) break;
    }
    return $available;
}

function splitAtlasLoreNavigationAvailable(array $pages): bool
{
    return isset(splitAtlasOverviewAvailability($pages)['sagen']);
}

function splitAtlasEditorialLabel(array $page, array $pages = []): string
{
    if (splitAtlasIsLore($page, $pages)) {
        return 'Sage und Überlieferung · kein historischer Tatsachenbeleg';
    }
    return match ($page['role_key']) {
        'post' => splitAtlasEditorialField($page, 'inhaltsart') ?: 'Beitrag · Einordnung offen',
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

/** Public-only supplementary image lane: explicit inline media and cover always win. */
function splitAtlasSupplementalImages(array $media, array $inlineMedia, ?string $coverId): array
{
    $seenMedia = [];
    $seenFiles = [];
    foreach ($inlineMedia as $item) {
        $seenMedia[$item['media_id']] = true;
        $seenFiles[$item['file_id']] = true;
    }
    if ($coverId !== null) {
        $seenMedia[$coverId] = true;
        foreach ($media as $item) {
            if ($item['media_id'] === $coverId) {
                $seenFiles[$item['file_id']] = true;
            }
        }
    }
    $result = [];
    foreach ($media as $item) {
        if (isset($seenMedia[$item['media_id']]) || isset($seenFiles[$item['file_id']])) {
            continue;
        }
        $seenMedia[$item['media_id']] = true;
        $seenFiles[$item['file_id']] = true;
        $result[] = $item;
    }
    return $result;
}

/** Only attachments already approved by splitPublishedMediaUsages enter this renderer. */
function splitAtlasAttachmentGroups(array $attachments, bool $atlas = true, string $slug = '', array $tracks = []): array
{
    $unique = [];
    foreach ($attachments as $attachment) {
        if (!in_array($attachment['mime_type'] ?? '', ['audio/mpeg', 'video/mp4', 'application/pdf'], true)
            || !is_string($attachment['media_id'] ?? null) || !is_string($attachment['file_id'] ?? null)
            || preg_match('/\A[a-f0-9]{32}\z/D', $attachment['media_id']) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/D', $attachment['file_id']) !== 1) {
            continue;
        }
        $anchor = $attachment['block_id'] ?? '';
        $attachment['block_id'] = is_string($anchor) && preg_match('/\Aabschnitt-[1-9][0-9]*\z/D', $anchor) === 1
            ? $anchor : '';
        $key = $attachment['file_id'];
        // Explicit editorial placement wins if the same file is also attached without an anchor.
        if (!isset($unique[$key]) || ($unique[$key]['block_id'] === '' && $attachment['block_id'] !== '')) {
            $unique[$key] = $attachment;
        }
    }
    $groups = [];
    foreach ($unique as $attachment) {
        $url = 'media.php?id=' . rawurlencode($attachment['media_id']) . '&amp;file=' . rawurlencode($attachment['file_id']);
        $details = 'bilderbibliothek.php?id=' . rawurlencode($attachment['media_id']) . '&amp;file=' . rawurlencode($attachment['file_id']);
        $title = is_string($attachment['title'] ?? null) && trim($attachment['title']) !== ''
            ? trim($attachment['title']) : 'Mediendatei';
        [$nativeTracks, $textLinks] = $slug === '' ? ['', ''] : splitCaptionPlayerMarkup($slug, $attachment, $tracks);
        if (!$atlas) {
            $player = '<figure><figcaption>' . h($title) . ' · <a href="' . $details
                . '">Mediendetails und Quellenangaben</a></figcaption>';
            $player .= match ($attachment['mime_type']) {
                'audio/mpeg' => '<audio controls preload="none" src="' . $url . '">' . $nativeTracks . 'Audio wird nicht unterstützt.</audio>',
                'video/mp4' => '<video controls playsinline preload="none" src="' . $url . '">' . $nativeTracks . 'Video wird nicht unterstützt.</video>',
                default => '<a href="' . $url . '">PDF herunterladen</a>',
            };
            $groups[$attachment['block_id']][] = $player . $textLinks . '</figure>';
            continue;
        }
        $typeLabel = match ($attachment['mime_type']) {
            'audio/mpeg' => 'Audio',
            'video/mp4' => 'Video',
            default => 'PDF-Dokument',
        };
        $player = '<figure class="atlas-media-player' . ($attachment['mime_type'] === 'audio/mpeg' ? ' atlas-media-player--audio' : '')
            . '"><figcaption><span class="atlas-media-kind">' . $typeLabel
            . '</span><strong>' . h($title) . '</strong></figcaption>';
        if ($attachment['mime_type'] === 'audio/mpeg') {
            $player .= '<audio controls preload="none" aria-label="' . h('Audio: ' . $title)
                . '" src="' . $url . '">' . $nativeTracks . 'Audio wird nicht unterstützt.</audio>';
        } elseif ($attachment['mime_type'] === 'video/mp4') {
            $player .= '<video controls playsinline preload="none" aria-label="' . h('Video: ' . $title)
                . '" src="' . $url . '">' . $nativeTracks . 'Video wird nicht unterstützt.</video>';
        }
        $player .= '<div class="atlas-media-links"><a href="' . $url . '">'
            . ($attachment['mime_type'] === 'application/pdf' ? 'PDF herunterladen' : 'Datei öffnen')
            . '</a><a href="' . $details . '">Mediendetails und Quellenangaben</a></div>' . $textLinks . '</figure>';
        $groups[$attachment['block_id']][] = $player;
    }
    return $groups;
}

function splitAtlasReadingImageRail(array $images): string
{
    if ($images === []) {
        return '';
    }
    $html = '<details class="atlas-media-rail-detail" id="atlas-abbildungen" data-atlas-desktop-open>'
        . '<summary><span>Weitere Abbildungen</span><span class="atlas-media-count">' . count($images)
        . '</span></summary><div class="atlas-media-rail-images">';
    foreach ($images as $image) {
        $html .= splitRenderPublicMedia($image, compactCredit: true, readingImage: true);
    }
    return $html . '</div></details>';
}

function splitAtlasReadingAttachmentRail(array $players, string $sectionId): string
{
    if ($players === []) {
        return '';
    }
    return '<section class="atlas-media-rail-attachments"' . ($sectionId !== '' ? ' id="' . h($sectionId) . '"' : '')
        . ' aria-label="Ergänzende Medien"><h2>Audio, Video und Dokumente</h2>'
        . '<p>Medien zum Beitrag direkt ansehen oder anhören.</p>' . implode('', $players) . '</section>';
}

function splitAtlasArticleJumpLinks(array $page, bool $hasImages = false, bool $hasAttachments = false): string
{
    $count = count(splitAtlasArticleHeadings($page));
    return '<nav class="atlas-article-jumps" aria-label="Inhaltsnavigation">'
        . ($count >= 2 ? '<a href="#atlas-inhaltsverzeichnis">Inhaltsverzeichnis (' . $count . ' Abschnitte)</a>'
            : ($count > 0 ? '<span>' . $count . ' Abschnitt</span>' : ''))
        . '<a href="#atlas-quellenlage">Quellenlage ansehen</a>'
        . ($hasImages ? '<a href="#atlas-abbildungen">Weitere Abbildungen</a>' : '')
        . ($hasAttachments ? '<a href="#medienwiedergabe">Medien zum Beitrag</a>' : '') . '</nav>';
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

function splitAtlasArticleContext(array $page, array $pages, array $images = [], array $players = [], string $sectionId = ''): string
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
    $html .= splitAtlasReadingImageRail($images) . splitAtlasReadingAttachmentRail($players, $sectionId)
        . '<a class="atlas-back-to-article" href="#atlas-leseanfang">Zum Artikelanfang ↑</a>';
    return $html . '</aside>';
}

function splitAtlasStartReading(array $page, array $images = []): string
{
    $toc = splitAtlasArticleToc($page);
    $left = $toc === '' ? '' : '<aside class="atlas-reading-left" aria-label="Inhaltsnavigation und Abbildungen">'
        . '<details class="atlas-media-rail-detail atlas-toc-detail" id="atlas-inhaltsverzeichnis" data-atlas-desktop-open>'
        . '<summary><span>Inhaltsverzeichnis</span><span class="atlas-media-count">'
        . count(splitAtlasArticleHeadings($page)) . '</span></summary>' . $toc . '</details>'
        . splitAtlasReadingImageRail($images) . '</aside>';
    return '<link rel="stylesheet" href="assets/atlas-reading-media.css">'
        . '<script src="assets/atlas-reading-media.js" defer></script>'
        . '<div class="atlas-reading-grid' . ($toc === '' ? ' atlas-reading-no-toc' : '') . '">'
        . $left . '<div class="atlas-reading-body">';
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

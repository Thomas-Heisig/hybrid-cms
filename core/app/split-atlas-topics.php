<?php
declare(strict_types=1);

function splitAtlasTopicFeaturedFlag(array $topic): ?bool
{
    foreach ($topic['public_fields'] as $field) {
        if ($field['field_key'] === 'themenreise' && is_bool($field['value'])) {
            return $field['value'];
        }
    }
    return null;
}

function splitRenderAtlasTopics(array $pages, ?string $language): void
{
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $query = trim($_GET['q'] ?? '');
    $sort = $_GET['sort'] ?? 'recent';
    $requestedPage = (int) ($_GET['page'] ?? '1');
    $topics = array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'topic'));
    $counts = array_fill_keys(array_column($topics, 'content_id'), 0);
    foreach ($pages as $item) {
        foreach (array_unique($item['topic_ids']) as $id) {
            if ($id !== $item['content_id'] && isset($counts[$id])) {
                $counts[$id]++;
            }
        }
    }
    $workshopTitle = $settings['topics_workshop_title'] ?? 'Themenwerkstatt';
    $workshopIntro = $settings['topics_workshop_intro'] ?? 'Gemeinsam forschen, Hinweise und Quellen beitragen.';
    $workshopVisible = ($settings['topics_workshop'] ?? 'off') === 'on'
        && ($query === '' || mb_stripos($workshopTitle . ' ' . $workshopIntro, $query, 0, 'UTF-8') !== false);
    $featuredId = null;
    foreach ($topics as $topic) {
        if (splitAtlasTopicFeaturedFlag($topic) === true) {
            $featuredId = $topic['content_id'];
            break;
        }
    }
    if ($featuredId === null) {
        foreach ($topics as $topic) {
            if ($topic['slug'] === 'familiengeschichten' && splitAtlasTopicFeaturedFlag($topic) !== false) {
                $featuredId = $topic['content_id'];
                break;
            }
        }
    }
    $items = array_values(array_filter($topics, static fn(array $item): bool =>
        $query === '' || mb_stripos($item['title'] . ' ' . ($item['summary'] ?? ''), $query, 0, 'UTF-8') !== false));
    if ($sort === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
            ?: strcmp($a['content_id'], $b['content_id']));
    } elseif ($sort === 'oldest') {
        $items = array_reverse($items);
    }
    $featured = null;
    foreach ($items as $index => $item) {
        if ($item['content_id'] === $featuredId) {
            $featured = $item;
            unset($items[$index]);
            break;
        }
    }
    $items = array_values($items);
    if ($featured !== null) {
        $items[] = $featured;
    }
    $languageQuery = $language === null
        ? (array_key_exists('sprache', $_GET) ? '&sprache=' : '')
        : '&sprache=' . rawurlencode($language);
    $allUrl = 'index.php?ansicht=alle&sort=title' . $languageQuery;
    $searchUrl = 'suche.php' . ($query === '' ? '' : '?q=' . rawurlencode($query));
    echo '<section class="atlas-topics"><header class="atlas-topics-hero">'
        . '<p class="atlas-eyebrow">Themenwelten</p><h1>Themen entdecken</h1>'
        . '<p>Geschichte, Orte und Überlieferungen – thematisch erschlossen und mit Quellen verbunden.</p></header>'
        . '<form class="atlas-topics-toolbar" method="get" action="index.php"><input type="hidden" name="ansicht" value="themen">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    echo '<strong>' . count($items) . (count($items) === 1 ? ' Thema' : ' Themen') . '</strong>'
        . '<label class="atlas-sr-only" for="atlas-topics-search">Themen durchsuchen</label>'
        . '<input id="atlas-topics-search" type="search" name="q" maxlength="128" placeholder="Themen durchsuchen" value="'
        . h($query) . '"><label class="atlas-sr-only" for="atlas-topics-sort">Themenkarten sortieren</label>'
        . '<select id="atlas-topics-sort" name="sort">';
    foreach (['recent' => 'Neueste zuerst', 'oldest' => 'Älteste zuerst', 'title' => 'Titel A–Z'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($sort === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select><button type="submit">Suchen</button><a href="' . h($allUrl) . '">Alle Seiten A–Z</a>'
        . '<a href="' . h($searchUrl) . '">Website-Suche</a></form>';
    if ($items === [] && !$workshopVisible) {
        echo '<p>Keine passenden veröffentlichten Themen gefunden. <a href="'
            . h(splitAtlasOverviewHref('themen', $language, '', $sort, '', '', 1)) . '">Alle Themen anzeigen</a></p></section>';
        return;
    }
    $lastPage = max(1, (int) ceil(count($items) / 24));
    if ($requestedPage > $lastPage) {
        echo '<p>Diese Ergebnisseite ist nicht verfügbar. <a href="'
            . h(splitAtlasOverviewHref('themen', $language, $query, $sort, '', '', 1)) . '">Zur ersten Seite</a></p></section>';
        return;
    }
    $current = array_slice($items, ($requestedPage - 1) * 24, 24);
    $featuredOnPage = null;
    echo '<ul class="atlas-topics-grid">';
    foreach ($current as $item) {
        if ($item['content_id'] === $featuredId) {
            $featuredOnPage = $item;
            continue;
        }
        echo '<li><article class="atlas-topics-card" lang="' . h($item['language']) . '" dir="auto">';
        splitRenderAtlasTopicImage($item, $settings, $pages, languageQuery: $languageQuery);
        echo '<div><h2><a href="index.php?seite=' . rawurlencode($item['slug']) . h($languageQuery) . '">'
            . h($item['title']) . '</a></h2><p class="atlas-topics-count">' . $counts[$item['content_id']]
            . ($counts[$item['content_id']] === 1 ? ' Inhalt' : ' Inhalte') . '</p>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        echo '</div></article></li>';
    }
    if ($workshopVisible && $requestedPage === 1) {
        echo '<li><article class="atlas-topics-card atlas-topics-workshop"><figure><a class="atlas-preview-image-link" href="workshop.php" aria-label="'
            . h($workshopTitle) . '"><svg viewBox="0 0 160 85" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2">'
            . '<path d="M22 18h48q8 0 10 8v46q-5-7-13-7H22zM138 18H90q-8 0-10 8v46q5-7 13-7h45zM36 32h24M36 43h24M100 32h24M100 43h24"/>'
            . '<path d="m109 60 32-32 6 6-32 32-10 4z"/></svg></a><figcaption>Mitmachen</figcaption></figure>'
            . '<div><h2><a href="workshop.php">' . h($workshopTitle) . '</a></h2><p class="atlas-topics-count">Offene Redaktion</p><p>'
            . h($workshopIntro) . '</p></div></article></li>';
    }
    echo '</ul>';
    if ($featuredOnPage !== null) {
        echo '<section class="atlas-topics-feature" lang="' . h($featuredOnPage['language']) . '" dir="auto">';
        splitRenderAtlasTopicImage($featuredOnPage, $settings, $pages, true, $languageQuery);
        $count = $counts[$featuredOnPage['content_id']];
        echo '<div class="atlas-topics-feature-copy"><p class="atlas-eyebrow">Themenreisen</p>'
            . '<div class="atlas-topics-feature-heading"><h2>' . h($featuredOnPage['title'])
            . '</h2><span class="atlas-topics-feature-badge">Thema – keine konkrete Veranstaltung</span></div>';
        if (is_string($featuredOnPage['summary']) && $featuredOnPage['summary'] !== '') {
            echo '<p class="atlas-topics-feature-intro">' . h($featuredOnPage['summary']) . '</p>';
        }
        echo '<div class="atlas-topics-feature-actions"><a class="atlas-topics-link" href="index.php?seite='
            . rawurlencode($featuredOnPage['slug']) . h($languageQuery) . '">Thema ansehen <span aria-hidden="true">→</span></a>'
            . '<span class="atlas-topics-feature-count">' . $count . ($count === 1 ? ' Inhalt' : ' Inhalte')
            . '</span></div></div></section>';
    }
    if ($lastPage > 1) {
        echo '<nav class="atlas-pagination" aria-label="Themenseiten">';
        if ($requestedPage > 1) {
            echo '<a href="' . h(splitAtlasOverviewHref('themen', $language, $query, $sort, '', '', $requestedPage - 1))
                . '">← Zurück</a>';
        }
        echo '<span>Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
        if ($requestedPage < $lastPage) {
            echo '<a href="' . h(splitAtlasOverviewHref('themen', $language, $query, $sort, '', '', $requestedPage + 1))
                . '">Weiter →</a>';
        }
        echo '</nav>';
    }
    echo '</section>';
}

function splitRenderAtlasTopicImage(array $topic, array $settings, array $pages, bool $hoverCredit = false, string $languageQuery = ""): void
{
    $href = splitAtlasLinkHref('index.php?seite=' . rawurlencode($topic['slug']), $languageQuery);
    if (isset($topic['public_media'][0])) {
        echo splitRenderPublicMedia($topic['public_media'][0], compactCredit: true, hoverCredit: $hoverCredit, previewHref: $href);
    } else {
        echo splitAtlasCardPlaceholder($href);
    }
}

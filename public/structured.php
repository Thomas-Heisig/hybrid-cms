<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
require_once __DIR__ . '/../app/library.php';
starterHeaders();

function publicContentTypeLabels(): array
{
    return [
        'service' => 'Leistungen',
        'reference' => 'Referenzen',
        'project' => 'Projekte',
        'chapter' => 'Kapitel',
        'source' => 'Quellen',
    ];
}

function catalogueFilterUrl(?string $type, ?string $topic): string
{
    $query = array_filter(['type' => $type, 'topic' => $topic], static fn(?string $value): bool => $value !== null);
    return 'structured.php' . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
}

function renderContentTypeFilter(?\HybridCms\Content\StructuredType $active, ?string $topic): void
{
    echo '<nav class="public-type-filter" aria-label="Inhalte nach Typ filtern"><ul>';
    foreach (['' => 'Alle anzeigen'] + publicContentTypeLabels() as $value => $label) {
        $url = catalogueFilterUrl($value === '' ? null : $value, $topic);
        $current = $value === ($active?->value ?? '') ? ' aria-current="true"' : '';
        echo '<li><a href="' . h($url) . '"' . $current . '>' . h($label) . '</a></li>';
    }
    echo '</ul></nav>';
}

function renderTopicFilter(array $topics, ?\HybridCms\Content\StructuredType $type, ?string $active): void
{
    echo '<nav class="public-type-filter" aria-label="Inhalte nach Thema filtern"><ul>';
    $options = ['' => 'Alle Themen'];
    foreach ($topics as $topic) { $options[$topic->slug] = $topic->title; }
    foreach ($options as $slug => $label) {
        $url = catalogueFilterUrl($type?->value, $slug === '' ? null : $slug);
        $current = $slug === ($active ?? '') ? ' aria-current="true"' : '';
        echo '<li><a href="' . h($url) . '"' . $current . '>' . h($label) . '</a></li>';
    }
    echo '</ul></nav>';
}

try {
    $store = starterStorage();
    $slug = $_GET['slug'] ?? null;
    if ($slug !== null) {
        $item = is_string($slug) && strlen($slug) <= 100 &&
            preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)
            ? $store->structuredItemBySlug($slug, true) : null;
        if ($item === null || $item->type === \HybridCms\Content\StructuredType::topic) {
            http_response_code(404);
            starterPage('Nicht gefunden');
            echo '<h1>Nicht gefunden</h1><p class="public-empty"><strong>Dieser Inhalt ist nicht verfügbar.</strong>Der Datensatz wurde zurückgezogen oder die Adresse ist falsch.</p>';
        } else {
            starterPage($item->title, schemaContent: $item->toArray());
            starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => 'Sammlungen', 'href' => 'structured.php'],
            ['label' => $item->title],
        ]);
            $chronology = \HybridCms\Chronology\readable($item->body);
            $research = \HybridCms\Research\readable($chronology['content']);
            $narrative = $research['content'];
            $isChapter = $item->type === \HybridCms\Content\StructuredType::chapter;
            $format = structuredNarrativeFormat($item);
            $learning = $isChapter && \HybridCms\Library\isLearningChapter($narrative)
                ? \HybridCms\Library\parseLearningChapter($narrative) : null;
            if ($isChapter) {
                echo '<div class="reading-layout">'
                    . \HybridCms\Library\renderChapterReadingNavigation($store, $item, $learning['body'] ?? ($format === 'structured' ? $narrative : ''));
            }
            echo $isChapter ? '<article id="kapiteltext" tabindex="-1">' : '<article class="cms-reading-article">';
            if ($isChapter) {
                echo '<p class="eyebrow">' . h($item->type->label()) . '</p><h1>' . h($item->title) . '</h1>';
                if ($item->summary !== '') { echo '<p class="lead">' . h($item->summary) . '</p>'; }
            } else {
                cmsReadingHeader(['title' => $item->title, 'excerpt' => $item->summary], $item->type->label());
                ob_start();
            }
            if (preg_match('/\Amedia:([1-9][0-9]{0,8})\z/D', $item->image, $mediaId) === 1) {
                echo \HybridCms\Media\imageBlockMarkup((int)$mediaId[1]);
            }
            if (!$isChapter) {
                $feature = (string)ob_get_clean();
                if ($feature !== '') { echo '<div class="cms-reading-feature article-body">' . $feature . '</div>'; }
            }
            if ($narrative !== '') {
                echo $learning !== null
                    ? \HybridCms\Library\renderLearningChapterDocument($learning, inlineContents: false)
                    : ($isChapter ? '<div class="article-body">' . renderBody($narrative, $format) . '</div>'
                        : cmsReadingNarrative($narrative, $format, $item->image === ''));
            }
            echo \HybridCms\Chronology\renderProvenance($chronology['meta']);
            echo \HybridCms\Research\render($research['meta']);
            $articleSlug = $chronology['meta']['article_slug'] ?? '';
            if ($articleSlug !== '' && ($article = $store->publicPage($articleSlug)) !== null) {
                echo '<p><a href="index.php?seite=' . h(rawurlencode($articleSlug)) . '">Verknüpfter Beitrag: ' .
                    h($article['title']) . '</a></p>';
            }
            $topics = \HybridCms\Content\getTopicsFor($item);
            if ($topics) {
                echo '<section class="public-section" aria-labelledby="topics-heading"><h2 id="topics-heading">Themen</h2><ul>';
                foreach ($topics as $topic) {
                    echo '<li><a href="topics.php?slug=' . rawurlencode($topic->slug) . '"><span>' . h($topic->title) . '</span><span aria-hidden="true">→</span></a></li>';
                }
                echo '</ul></section>';
            }
            $related = [];
            foreach ([\HybridCms\Content\RelationType::references, \HybridCms\Content\RelationType::partOf,
                \HybridCms\Content\RelationType::cites, \HybridCms\Content\RelationType::relatedTo] as $relationType) {
                foreach (\HybridCms\Content\getRelated($item->id, $relationType) as $target) {
                    $related[$target->id] = $target;
                }
            }
            if ($related) {
                echo '<section class="public-section" aria-labelledby="related-heading"><h2 id="related-heading">Verknüpfte Inhalte</h2><ul>';
                foreach ($related as $target) {
                    echo '<li><a href="structured.php?slug=' . rawurlencode($target->slug) . '"><span>' . h($target->title) . '</span><span aria-hidden="true">→</span></a></li>';
                }
                echo '</ul></section>';
            }
            echo \HybridCms\ArticleFeedback\renderLink('structured', $item->slug);
            echo '</article>';
            if ($isChapter) { echo '</div>'; }
        }
    } else {
        $typeName = $_GET['type'] ?? null;
        $type = $typeName === null ? null : (is_string($typeName) ? \HybridCms\Content\StructuredType::tryFrom($typeName) : null);
        $topicName = $_GET['topic'] ?? null;
        $validTopic = $topicName === null || (is_string($topicName) && strlen($topicName) <= 100 &&
            preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $topicName) === 1);
        if (($typeName !== null && ($type === null || !isset(publicContentTypeLabels()[$type->value]))) || !$validTopic) {
            http_response_code(400);
            starterPage('Ungültige Auswahl');
            echo '<h1>Ungültige Auswahl</h1><p class="public-empty"><strong>Der Inhaltstyp oder das Thema ist nicht verfügbar.</strong><a href="structured.php">Alle Inhalte anzeigen</a></p>';
        } else {
            $items = array_values(array_filter(
                $store->structuredItems(true, $type),
                static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type !== \HybridCms\Content\StructuredType::topic,
            ));
            $topics = $store->structuredItems(true, \HybridCms\Content\StructuredType::topic);
            if ($topicName !== null) {
                $topic = $store->structuredItemBySlug($topicName, true);
                $ids = $topic !== null && $topic->type === \HybridCms\Content\StructuredType::topic
                    ? array_fill_keys(array_column(\HybridCms\Content\getItemsForTopic($topic), 'id'), true) : [];
                $items = array_values(array_filter($items, static fn($item): bool => isset($ids[$item->id])));
            }
            $heading = $type === \HybridCms\Content\StructuredType::chapter ? 'Bibliothek' : 'Sammlungen';
            starterPage($heading);
            starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => $heading],
        ]);
            echo '<nav class="public-collection-links" aria-label="Direkte Nachschlagewege"><a href="topics.php">Themen</a><a href="structured.php?type=chapter">Bibliothek</a></nav>';
            echo '<h1>' . h($heading) . '</h1>';
            foreach ($items as $item) {
                if (\HybridCms\Chronology\readable($item->body)['meta'] !== []) {
                    echo '<p><a href="chronologie.php">Chronologie und Quellen durchsuchen</a></p>';
                    break;
                }
            }
            if ($type === \HybridCms\Content\StructuredType::chapter) {
                echo '<p>Veröffentlichte Kapitel nach Thema entdecken.</p>';
            }
            renderContentTypeFilter($type, $topicName);
            renderTopicFilter($topics, $type, $topicName);
            $count = count($items);
            echo '<p class="public-filter-count">' . $count . ' Treffer' . '</p>';
            if ($items === []) {
                $empty = $topicName !== null ? 'Keine Treffer für diese Filter' :
                    ($type === null ? 'Keine Inhalte veröffentlicht' : 'Keine Treffer für diesen Inhaltstyp');
                echo '<p class="public-empty"><strong>' . h($empty) . '</strong>';
                if ($type !== null || $topicName !== null) {
                    echo 'Ändere die Filter oder <a href="structured.php">zeige alle Inhalte an</a>.';
                }
                echo '</p>';
            } else {
                echo '<ul class="public-card-grid">';
                foreach ($items as $item) {
                    $target = $item->target;
                    if (!\HybridCms\Content\validStructuredTarget($target)) { $target = ''; }
                    $external = str_starts_with($target, 'http://') || str_starts_with($target, 'https://');
                    $url = $external ? $target : 'structured.php?slug=' . rawurlencode($target !== '' ? $target : $item->slug);
                    echo '<li><a href="' . h($url) . '"' . ($external ? ' rel="noopener"' : '') . '>';
                    if (preg_match('/\Amedia:([1-9][0-9]{0,8})\z/D', $item->image, $mediaId) === 1) {
                        echo \HybridCms\Media\imageMarkup((int)$mediaId[1]);
                        echo \HybridCms\Media\publicCredit((int)$mediaId[1]);
                    } elseif ($item->image !== '' && \HybridCms\Content\validStructuredImage($item->image)) {
                        echo '<img class="public-card-image" src="' . h($item->image) . '" alt="" loading="lazy">';
                    } else {
                        echo '<span class="public-card-image public-card-image--empty" aria-hidden="true"></span>';
                    }
                    echo '<p class="eyebrow">' . h($item->type->label()) . '</p><span class="public-card-title">' . h($item->title) . '</span>';
                    if ($item->summary !== '') { echo '<p class="public-card-excerpt">' . h($item->summary) . '</p>'; }
                    echo '<span class="public-card-link">' . ($external ? 'Externe Website besuchen ↗' : 'Inhalt ansehen →') . '</span></a></li>';
                }
                echo '</ul>';
            }
            echo '<p><a class="public-button" href="topics.php">Themen anzeigen</a></p>';
        }
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}

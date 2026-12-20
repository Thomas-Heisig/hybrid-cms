<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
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

function renderContentTypeFilter(?\HybridCms\Content\StructuredType $active): void
{
    echo '<nav class="public-type-filter" aria-label="Inhalte nach Typ filtern"><ul>';
    foreach (['' => 'Alle anzeigen'] + publicContentTypeLabels() as $value => $label) {
        $url = 'structured.php' . ($value === '' ? '' : '?type=' . rawurlencode($value));
        $current = $value === ($active?->value ?? '') ? ' aria-current="true"' : '';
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
            echo '<article><p class="eyebrow">' . h($item->type->label()) . '</p><h1>' . h($item->title) . '</h1>';
            if ($item->summary !== '') { echo '<p class="lead">' . h($item->summary) . '</p>'; }
            if ($item->body !== '') { echo '<div class="article-body">' . renderBody($item->body, 'plain') . '</div>'; }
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
            echo '</article>';
        }
    } else {
        $typeName = $_GET['type'] ?? null;
        $type = $typeName === null ? null : (is_string($typeName) ? \HybridCms\Content\StructuredType::tryFrom($typeName) : null);
        if ($typeName !== null && ($type === null || !isset(publicContentTypeLabels()[$type->value]))) {
            http_response_code(400);
            starterPage('Ungültige Auswahl');
            echo '<h1>Ungültige Auswahl</h1><p class="public-empty"><strong>Der Inhaltstyp ist nicht verfügbar.</strong><a href="structured.php">Alle Inhalte anzeigen</a></p>';
        } else {
            $items = array_values(array_filter(
                $store->structuredItems(true, $type),
                static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type !== \HybridCms\Content\StructuredType::topic,
            ));
            starterPage('Inhalte');
            echo '<h1>Inhalte</h1>';
            renderContentTypeFilter($type);
            $count = count($items);
            echo '<p class="public-filter-count">' . $count . ' Treffer' . '</p>';
            if ($items === []) {
                $empty = $type === null ? 'Keine Inhalte veröffentlicht' : 'Keine Treffer für diesen Inhaltstyp';
                echo '<p class="public-empty"><strong>' . h($empty) . '</strong>';
                if ($type !== null) {
                    echo 'Wähle einen anderen Typ oder <a href="structured.php">zeige alle Inhalte an</a>.';
                }
                echo '</p>';
            } else {
                echo '<ul class="public-card-grid">';
                foreach ($items as $item) {
                    echo '<li><a href="structured.php?slug=' . rawurlencode($item->slug) . '"><p class="eyebrow">' . h($item->type->label()) . '</p><span class="public-card-title">' . h($item->title) . '</span>';
                    if ($item->summary !== '') { echo '<p class="public-card-excerpt">' . h($item->summary) . '</p>'; }
                    echo '<span class="public-card-link">Inhalt ansehen →</span></a></li>';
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

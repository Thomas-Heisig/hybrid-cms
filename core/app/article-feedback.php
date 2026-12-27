<?php
declare(strict_types=1);

namespace HybridCms\ArticleFeedback;

use InvalidArgumentException;
use Throwable;

const KINDS = ['classic', 'structured', 'topic'];
const REASONS = ['note'=>'Sonstige Nachricht', 'correction'=>'Fehlerhinweis', 'addition'=>'Ergänzung'];

function validSlug(mixed $slug): bool
{
    return is_string($slug) && strlen($slug) <= 100
        && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) === 1;
}

function sourceSystem(string $kind): string
{
    return $kind === 'classic' ? 'classic' : 'structured';
}

function sourceUrl(string $kind, string $slug): string
{
    return match ($kind) {
        'classic' => 'index.php?seite=' . rawurlencode($slug),
        'structured' => 'structured.php?slug=' . rawurlencode($slug),
        'topic' => 'topics.php?slug=' . rawurlencode($slug),
        default => throw new InvalidArgumentException('Ungültiger Inhaltstyp.'),
    };
}

/** Resolve from the same published projection as the public route, never from supplied titles, IDs or URLs. */
function resolve(string $kind, string $slug): ?array
{
    if (!in_array($kind, KINDS, true) || !validSlug($slug)) {
        return null;
    }
    if (function_exists('HybridCms\\UnifiedContent\\isActive') && \HybridCms\UnifiedContent\isActive()) {
        $record = \HybridCms\UnifiedContent\publicRecordBySlug($slug);
        if (!is_array($record) || ($record['source_system'] ?? null) !== sourceSystem($kind)
            || ($kind !== 'classic' && (($record['type'] ?? null) === 'topic') !== ($kind === 'topic'))) {
            return null;
        }
        return context($kind, (int)$record['source_id'], $slug, (string)$record['title']);
    }
    $store = \starterStorage();
    if ($kind === 'classic') {
        $page = $store->publicPage($slug);
        return $page === null ? null : context($kind, (int)$page['id'], $slug, $page['title']);
    }
    $item = $store->structuredItemBySlug($slug, true);
    if ($item === null || ($item->type === \HybridCms\Content\StructuredType::topic) !== ($kind === 'topic')) {
        return null;
    }
    return context($kind, $item->id, $slug, $item->title);
}

function context(string $kind, int $id, string $slug, string $title): array
{
    $context = ['kind'=>$kind, 'id'=>$id, 'slug'=>$slug, 'title'=>$title, 'reason'=>'note'];
    validateContext($context);
    return $context;
}

function validateContext(mixed $context): void
{
    if (!is_array($context) || count($context) !== 5
        || !in_array($context['kind'] ?? null, KINDS, true)
        || !is_int($context['id'] ?? null) || $context['id'] < 1
        || !validSlug($context['slug'] ?? null)
        || !is_string($context['title'] ?? null) || trim($context['title']) === ''
        || strlen($context['title']) > 720 || !mb_check_encoding($context['title'], 'UTF-8')
        || preg_match('/[\x00-\x1f\x7f]/u', $context['title'])
        || !is_string($context['reason'] ?? null) || !isset(REASONS[$context['reason']])) {
        throw new InvalidArgumentException('Die Zuordnung der Nachricht ist ungültig.');
    }
}

/** Native link, no extra session or client-side tracking on article pages. */
function renderLink(string $kind, string $slug): string
{
    if (!\HybridCms\ContactInbox\available() || !validSlug($slug) || !in_array($kind, KINDS, true)) {
        return '';
    }
    $query = http_build_query(['typ'=>$kind, 'artikel'=>$slug], '', '&', PHP_QUERY_RFC3986);
    return '<p class="article-feedback"><small><a href="' . \h('contact.php?' . $query)
        . '"><span aria-hidden="true">✉</span> Ergänzung oder Fehlerhinweis senden</a></small></p>';
}

/** Keep the recorded title/slug even after withdrawal; only offer a link if the identity still matches. */
function currentSourceUrl(array $context): ?string
{
    try {
        $current = resolve($context['kind'], $context['slug']);
        return $current !== null && $current['id'] === $context['id']
            ? sourceUrl($context['kind'], $context['slug']) : null;
    } catch (Throwable $problem) {
        error_log('CMS feedback source unavailable: ' . get_class($problem));
        return null;
    }
}

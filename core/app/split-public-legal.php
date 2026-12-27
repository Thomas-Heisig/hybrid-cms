<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-runtime.php';

/** Resolve only uniquely published and listed CMS pages, never draft or unlisted legal content. */
function splitPublicLegalPage(string $kind): ?array
{
    static $pages = [];
    if (array_key_exists($kind, $pages)) {
        return $pages[$kind];
    }
    $slugs = match ($kind) {
        'contact' => ['kontakt', 'impressum', 'legal-notice'],
        'privacy' => ['datenschutzerklaerung', 'datenschutz', 'privacy-policy'],
        default => [],
    };
    foreach ($slugs as $slug) {
        $matches = splitPublishedPages(slug: $slug, type: 'page');
        if (count($matches) === 1) {
            return $pages[$kind] = $matches[0];
        }
    }
    return $pages[$kind] = null;
}

function splitPublicLegalHref(string $kind): ?string
{
    $page = splitPublicLegalPage($kind);
    return $page === null ? null : 'index.php?seite=' . rawurlencode($page['slug']);
}

/** Use only an explicitly labelled public contact link; ambiguous addresses are never selected. */
function splitPublicLegalEmail(): ?string
{
    $page = splitPublicLegalPage('contact');
    if ($page === null) {
        return null;
    }
    $body = json_decode($page['body_json'], true, 64, JSON_THROW_ON_ERROR);
    if (!is_string($body)) {
        return null;
    }
    preg_match_all('/^\h*E-Mail:\h*\[([^\]\r\n]+)\]\(mailto:([^\s()]+)\)\h*\r?$/mi', $body, $matches, PREG_SET_ORDER);
    if (count($matches) !== 1 || strcasecmp($matches[0][1], $matches[0][2]) !== 0
        || filter_var($matches[0][2], FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }
    return $matches[0][2];
}

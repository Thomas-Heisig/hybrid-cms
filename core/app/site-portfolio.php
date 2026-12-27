<?php
declare(strict_types=1);

namespace HybridCms\Portfolio;

require_once __DIR__ . '/verification.php';

final class PortfolioConfigurationException extends \RuntimeException {}

/** @return array<string,array<string,string|int>> */
function sitePortfolio(array $sites): array
{
    $entries = [];
    $hostOwners = [];

    foreach ($sites as $id => $site) {
        if (!array_key_exists('portfolio', $site)) {
            continue;
        }
        $profile = $site['portfolio'];
        if (!is_array($profile) || array_diff(array_keys($profile), ['name','brand','market','locale','theme']) !== []) {
            throw new PortfolioConfigurationException('Portfolioangaben enthalten unbekannte Felder.');
        }

        // Links are derived from the validated CMS-07 target only, never from a browser
        // parameter or an arbitrary configured redirection URL.
        $base = is_string($site['base_url'] ?? null) ? \HybridCms\Verification\httpsUrl($site['base_url']) : null;
        $canonical = $site['canonical_host'] ?? null;
        $path = $base['path'] ?? '/';
        if ($base === null || !\HybridCms\Verification\verificationCanonicalValid($canonical)
            || isset($base['query']) || !preg_match('~\A/(?:[A-Za-z0-9][A-Za-z0-9._-]*/)*\z~D', $path)) {
            throw new PortfolioConfigurationException('Ein Portfolio-Ziel benötigt eine eindeutige HTTPS-Basisadresse.');
        }
        foreach (array_unique([strtolower($base['host']), $canonical]) as $host) {
            if (isset($hostOwners[$host])) {
                throw new PortfolioConfigurationException('Portfolio-Ziele müssen getrennte Hosts verwenden.');
            }
            $hostOwners[$host] = $id;
        }

        $market = $profile['market'] ?? '';
        $locale = $profile['locale'] ?? '';
        if (!is_string($market) || !preg_match('/\A[A-Z]{2}\z/D', $market)
            || !is_string($locale) || !preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2})?\z/D', $locale)) {
            throw new PortfolioConfigurationException('Ein Portfolio benötigt ein Länderkürzel und eine gültig formatierte Sprache.');
        }
        $url = 'https://' . $canonical . $path;
        $entries[$id] = [
            'id' => $id,
            'name' => label($profile['name'] ?? null, 80),
            'brand' => label($profile['brand'] ?? null, 60),
            'market' => $market,
            'locale' => $locale,
            'theme' => array_key_exists('theme', $profile) ? label($profile['theme'], 60) : '',
            'canonical_host' => $canonical,
            'check_count' => is_array($site['detail_pages'] ?? null) ? count($site['detail_pages']) : 0,
            'release_pin' => is_string($site['expected_release'] ?? null) ? $site['expected_release'] : '',
            'public_url' => $url,
            'editor_url' => $url . 'admin.php',
        ];
    }

    uasort($entries, static fn(array $a, array $b): int => [$a['brand'],$a['market'],$a['name'],$a['id']]
        <=> [$b['brand'],$b['market'],$b['name'],$b['id']]);
    return $entries;
}

function label(mixed $value, int $max): string
{
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max
        || preg_match('/[\p{C}<>]/u', $value) !== 0) {
        throw new PortfolioConfigurationException('Ein Portfolio-Name oder eine Bezeichnung ist ungültig.');
    }
    return trim($value);
}

function searchTerm(mixed $raw): string
{
    return is_string($raw) && strlen($raw) <= 120 && mb_check_encoding($raw, 'UTF-8') ? trim($raw) : '';
}

/** @return array<string,array<string,string|int>> */
function filterSites(array $entries, mixed $brand, mixed $market, mixed $locale, string $search = ''): array
{
    return array_filter($entries, static fn(array $entry): bool => ($brand === '' || $entry['brand'] === $brand)
        && ($market === '' || $entry['market'] === $market)
        && ($locale === '' || $entry['locale'] === $locale)
        && ($search === '' || mb_stripos(implode(' ', [
            $entry['id'], $entry['name'], $entry['brand'], $entry['theme'], $entry['canonical_host'],
        ]), $search) !== false));
}

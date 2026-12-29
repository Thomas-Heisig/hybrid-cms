<?php
declare(strict_types=1);

require_once __DIR__ . '/split-search-metadata.php';

/** Optional discovery aid: not a crawler policy, content grant or AI instruction. */
function splitAiIndexEnabled(array $site): bool
{
    return ($site['public_llms_index'] ?? false) === true;
}

/** Inline plain text only: never allow content to manufacture Markdown links or headings. */
function splitAiIndexLabel(mixed $value, int $limit = 180): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        return '';
    }
    $value = preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', strip_tags($value));
    if ($value === null) {
        return '';
    }
    $value = mb_strimwidth(trim($value), 0, $limit, '…', 'UTF-8');
    return str_replace(['\\', '[', ']', '(', ')', '#', '*', '_', '`', '<', '>', '!'],
        ['\\\\', '\\[', '\\]', '\\(', '\\)', '\\#', '\\*', '\\_', '\\`', '\\<', '\\>', '\\!'], $value);
}

/** Only canonical URLs to listed, currently published content. Never bodies, contact details,
 * private fields, attachments, IDs or protected endpoints. The sitemap covers larger archives.
 */
function splitAiIndexText(string $base, array $site, PDO $database, string $now): string
{
    $name = splitAiIndexLabel($site['site_name'] ?? '') ?: 'Website';
    $body = '# ' . $name . "\n\n"
        . "> Index of public, listed website content. Use the linked pages for the full text, source references and rights information.\n\n"
        . "This optional document is a discovery aid, not consent to training or other reuse. Respect robots.txt, access restrictions and rights notices.\n\n"
        . "## Navigation\n\n- [Website]($base)\n- [Sitemap]({$base}sitemap.xml)\n- [Crawler policy]({$base}robots.txt)\n";
    $query = splitPublicDiscoveryRows($database, $site['site_id'], $now);
    $roles = [];
    $groups = [];
    $seen = [];
    $truncated = false;
    $count = 0;
    while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
        if (++$count > 2000) {
            $truncated = true;
            break;
        }
        $slug = $row['slug'];
        $role = $row['role_key'];
        if (!is_string($slug) || strlen($slug) > 200 || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1
            || !is_string($role) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $role) !== 1
            || isset($seen[$slug])) {
            continue;
        }
        $seen[$slug] = true;
        $roles[$role] = true;
        $label = splitAiIndexLabel($row['title']) ?: splitAiIndexLabel($slug);
        $lang = is_string($row['language']) && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $row['language']) === 1
            ? ' (' . $row['language'] . ')' : '';
        $groups[$role][$slug] = '- [' . $label . '](' . $base . 'index.php?seite=' . rawurlencode($slug) . ')' . $lang . "\n";
    }
    $query->closeCursor();
    foreach (splitPublicOverviewTypes() as $view => $role) {
        if ($view === 'sagen' && (!isset($roles['post']) || !splitDiscoveryLoreAvailable($database, $site['site_id'], $now))) continue;
        if (($role === '' && $seen !== []) || isset($roles[$role])) {
            $body .= '- [' . splitAiIndexLabel($view) . '](' . splitSeoLandingUrl($base, $view, $site, null) . ")\n";
        }
    }
    ksort($groups);
    foreach ($groups as $role => $links) {
        ksort($links);
        $body .= "\n## " . splitAiIndexLabel(splitContentTypeLabel($role)) . "\n\n" . implode('', $links);
    }
    if ($truncated) {
        $body .= "\nThe full URL list is available in the linked sitemap; this document is limited to 2000 entries.\n";
    }
    if (strlen($body) > 4194304) {
        throw new RuntimeException('Public discovery index exceeds size limit.');
    }
    return $body;
}

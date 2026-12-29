<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'link-audit-parsing.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-redirects.php';

function splitAuditPublicLinks(): array
{
    $pages = splitPublishedPages();
    $report = [
        'sources' => 0, 'links' => 0, 'ok' => 0, 'redirect' => 0, 'broken' => 0,
        'skipped' => 0, 'unresolved_redirects' => 0, 'complete' => true,
        'findings_truncated' => false, 'findings' => [],
    ];
    $bySlug = [];
    $byId = [];
    $linkBytes = 0;
    foreach ($pages as $page) {
        if ($report['sources'] >= 5000) {
            $report['complete'] = false;
            break;
        }
        $markup = splitRenderBody($page['body_json'], $page['body_format']);
        foreach ($page['public_evidence'] as $evidence) {
            $markup .= '<a href="index.php?seite=' . rawurlencode($evidence['source_slug']) . '"></a>';
        }
        $parsed = \HybridCms\LinkAudit\markupLinks($markup);
        $bytes = array_sum(array_map('strlen', $parsed['links']))
            + array_sum(array_map('strlen', array_keys($parsed['anchors'])));
        if ($report['links'] + count($parsed['links']) > 20000 || $linkBytes + $bytes > 4000000) {
            $report['complete'] = false;
            break;
        }
        $linkBytes += $bytes;
        $report['sources']++;
        $report['links'] += count($parsed['links']);
        $entry = ['content_id' => $page['content_id'], 'slug' => $page['slug']] + $parsed;
        $byId[$page['content_id']] = $entry;
        $bySlug[$page['slug']][] = $entry;
    }

    $database = splitContentDatabase();
    $query = $database->prepare(
        'SELECT r.redirect_id, r.old_path, r.resolution_status, r.target_content_id, i.deleted_at '
        . 'FROM content_redirects r LEFT JOIN content_items i ON i.site_id = r.site_id '
        . 'AND i.content_id = r.target_content_id WHERE r.site_id = :site ORDER BY r.redirect_id LIMIT 20001'
    );
    $query->execute(['site' => splitSiteConfig()['site_id']]);
    $redirects = $query->fetchAll();
    if (count($redirects) > 20000) {
        $report['complete'] = false;
        array_pop($redirects);
    }
    $finding = static function (array $entry) use (&$report): void {
        if (count($report['findings']) < 1000) {
            $report['findings'][] = $entry;
        } else {
            $report['findings_truncated'] = true;
        }
    };
    $redirectIndex = [];
    foreach ($redirects as $redirect) {
        if ($redirect['resolution_status'] !== 'resolved') {
            $report['unresolved_redirects']++;
            continue;
        }
        try { $source = splitRedirectSource($redirect['old_path']); }
        catch (InvalidArgumentException) {
            if ($report['complete']) {
                $report['broken']++;
                $finding(['kind' => 'redirect', 'id' => $redirect['redirect_id'], 'status' => 'broken']);
            }
            continue;
        }
        $redirectIndex[$source][] = $redirect;
    }
    foreach ($redirectIndex as $entries) {
        foreach ($entries as $entry) {
            $target = $byId[$entry['target_content_id'] ?? ''] ?? null;
            $invalid = count($entries) !== 1 || $entry['deleted_at'] !== null || $target === null
                || !splitRedirectPublishedSlugIsSafe($target['slug'])
                || count($bySlug[$target['slug']] ?? []) !== 1;
            if ($invalid && $report['complete']) {
                $report['broken']++;
                $finding(['kind' => 'redirect', 'id' => $entry['redirect_id'], 'status' => 'broken']);
            }
        }
    }
    foreach ($byId as $page) {
        $source = '/index.php?seite=' . rawurlencode($page['slug']);
        foreach ($page['links'] as $index => $href) {
            $local = \HybridCms\LinkAudit\localAddress($href, $source, null);
            $status = 'skipped';
            if ($local !== null) {
                $address = $local['address'];
                if ($address === '/' || $address === '/index.php') {
                    $status = $local['fragment'] === null ? 'ok' : 'skipped';
                } elseif (preg_match('/\A\/index\.php\?seite=([a-z0-9]+(?:-[a-z0-9]+)*)\z/D', $address, $match) === 1) {
                    $targets = $bySlug[$match[1]] ?? [];
                    if ($report['complete'] && count($targets) === 1) {
                        $fragment = $local['fragment'];
                        $status = $fragment === null || $fragment === ''
                            || isset($targets[0]['anchors'][rawurldecode($fragment)]) ? 'ok' : 'skipped';
                    } elseif ($report['complete']) {
                        $status = 'broken';
                    }
                } else {
                    try {
                        $key = splitRedirectSource($address);
                    } catch (InvalidArgumentException) {
                        $key = '';
                    }
                    $matches = $redirectIndex[$key] ?? [];
                    if ($report['complete'] && count($matches) === 1) {
                        $target = $byId[$matches[0]['target_content_id'] ?? ''] ?? null;
                        if ($matches[0]['deleted_at'] === null && $target !== null
                            && splitRedirectPublishedSlugIsSafe($target['slug'])
                            && count($bySlug[$target['slug']] ?? []) === 1) {
                            $fragment = $local['fragment'];
                            $status = $fragment === null || $fragment === ''
                                || isset($target['anchors'][rawurldecode($fragment)]) ? 'redirect' : 'skipped';
                        } elseif ($report['complete']) {
                            $status = 'broken';
                        }
                    } elseif (count($matches) > 1 && $report['complete']) {
                        $status = 'broken';
                    }
                }
            }
            $report[$status]++;
            if ($status === 'broken') {
                $finding(['kind' => 'link', 'slug' => $page['slug'], 'position' => $index + 1, 'status' => $status]);
            }
        }
    }
    return $report;
}

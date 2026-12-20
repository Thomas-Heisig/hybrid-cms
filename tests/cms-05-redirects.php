<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/redirects.php';

function checkCms05(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL CMS-05: {$message}\n");
        exit(1);
    }
}

$normalized = \HybridCms\Redirects\normalizePath('//Alte//Seite/');
checkCms05($normalized === '/alte/seite', 'Pfadnormalisierung entfernt führende und doppelte Slashes.');
checkCms05(\HybridCms\Redirects\targetSlug('/neue-seite') === 'neue-seite',
    'Ein einfacher Zielpfad wird auf einen Slug aufgelöst.');
checkCms05(\HybridCms\Redirects\targetSlug('/index.php?seite=neue-seite') === 'neue-seite',
    'Eine bestehende index.php-Zieladresse wird aufgelöst.');
checkCms05(\HybridCms\Redirects\targetSlug('/mehr/ebenen') === null,
    'Mehrstufige Zielpfade werden nicht als einfacher CMS-Slug aufgelöst.');
checkCms05(\HybridCms\Redirects\targetSlug('/index.php?seite=' . str_repeat('a', 100)) === str_repeat('a', 100),
    'Maximale Slug-Länge bleibt zulässig.');
checkCms05(\HybridCms\Redirects\targetSlug('/' . str_repeat('a', 101)) === null,
    'Längere Slugs bleiben ungültig.');
checkCms05(\HybridCms\Redirects\sourceKey('/?p=145') === '/?p=145',
    'WordPress-Query bleibt Bestandteil der Quelladresse.');
$validated = \HybridCms\Redirects\validateRedirect([
    'old_path' => 'Alt',
    'new_path' => '/Neu',
    'source' => 'wordpress',
]);
checkCms05($validated['old_path'] === '/alt' && $validated['new_path'] === '/index.php?seite=neu',
    'CSV/Manuell-Daten werden normalisiert.');
checkCms05($validated['source'] === 'wordpress',
    'WordPress-Importe werden als WordPress-Quelle markiert.');

fwrite(STDOUT, "PASS CMS-05: redirect normalization and target parsing\n");

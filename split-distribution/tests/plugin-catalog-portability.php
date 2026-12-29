<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/plugins.php';

// The catalog intentionally hashes exact file bytes, not a normalized JSON representation.
// This runs on both Linux and Windows so worktree line endings cannot break verified plugins.
$catalog = \HybridCms\Plugins\loadCatalog();
$source = json_decode((string) file_get_contents(\HybridCms\Plugins\CATALOG_FILE), true, 32, JSON_THROW_ON_ERROR);
if ($catalog['problems'] !== [] || count($catalog['entries']) !== count($source['plugins']) || count($catalog['entries']) < 3) {
    throw new RuntimeException('Der Plugin-Katalog ist unvollständig oder seine Prüfsummen sind ungültig.');
}
foreach ($source['plugins'] as $entry) {
    $file = dirname(\HybridCms\Plugins\CATALOG_FILE) . '/' . $entry['manifest'];
    $bytes = file_get_contents($file);
    if (!is_string($bytes) || str_contains($bytes, "\r\n")
        || !hash_equals($entry['sha256'], hash('sha256', $bytes))) {
        throw new RuntimeException('Manifest-Bytes entsprechen dem katalogisierten LF-Stand nicht: ' . $entry['id']);
    }
}
fwrite(STDOUT, "Plugin-Katalog: exakte LF-Bytes, SHA-256 und Manifestprüfung erfolgreich.\n");

// The same checked registry supports independent releases and dependencies on both platforms.
require __DIR__ . '/plugin-module-versioning.php';

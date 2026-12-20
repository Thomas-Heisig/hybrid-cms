<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/plugins.php';

try {
    $migrated = \HybridCms\Plugins\migrateState();
    fwrite(STDOUT, $migrated ? "Erweiterungszustand übernommen.\n" : "Erweiterungsspeicher ist bereits vorbereitet.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Erweiterungsmigration fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

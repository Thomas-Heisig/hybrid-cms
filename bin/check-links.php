<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/link-audit.php';

try {
    $report = \HybridCms\LinkAudit\audit(starterStorage());
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(\HybridCms\LinkAudit\hasProblems($report) ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Die lokale Linkprüfung konnte nicht abgeschlossen werden. Speicher, PHP-DOM und öffentliche Ausgabe prüfen.\n");
    exit(2);
}

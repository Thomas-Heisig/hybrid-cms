<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';

try {
    starter_storage()->migrateStructured();
    fwrite(STDOUT, "CMS-03-Speicher ist bereit.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-03-Migration fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

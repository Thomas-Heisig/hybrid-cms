<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';

try {
    starterStorage()->migrateStructuredVersions();
    fwrite(STDOUT, "Strukturierte CMS-04-Fassungen sind bereit.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Strukturierte CMS-04-Migration fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

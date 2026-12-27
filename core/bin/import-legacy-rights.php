<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-rights-requests.php';

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    fwrite(STDERR, "Aufruf: php core/bin/import-legacy-rights.php <Quelldatei>\n");
    exit(1);
}

try {
    splitSiteInstance();
    $count = splitImportRights($argv[1]);
    fwrite(STDOUT, $count . " Rechteanfragen importiert. Die Quelldatei bleibt unverändert.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Import fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';
require_once dirname(__DIR__) . '/app/backup.php';

try {
    $target = $argv[1] ?? '';
    $confirmed = in_array('--confirm-switch', $argv, true);
    $emptyConfirmed = in_array('--confirm-empty-target', $argv, true);
    $quiescentConfirmed = in_array('--confirm-quiescent-source', $argv, true);
    if (!$confirmed || !$emptyConfirmed || !$quiescentConfirmed) {
        throw new InvalidArgumentException(
            'Aufruf: php bin/switch-storage.php json|sqlite|mysql --confirm-switch --confirm-empty-target --confirm-quiescent-source'
            . "\nZuerst Webzugriffe und Schreibprozesse der Installation stoppen."
        );
    }
    $result = \HybridCms\Backup\switchStorage($target);
    fwrite(STDOUT, 'Speicherwechsel abgeschlossen: ' . $result['source'] . ' -> ' . $result['target'] . ' (' .
        $result['counts']['content'] . " Inhalte, " .
        $result['counts']['relations'] . " Beziehungen, " .
        $result['counts']['versions'] . " Fassungen).\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-06-Speicherwechsel fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

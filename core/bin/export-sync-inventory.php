<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/app/split-sync-inventory.php';
try{
    if(count($argv)>2||(isset($argv[1])&&$argv[1]!=='--deep'))throw new InvalidArgumentException('Aufruf: php core/bin/export-sync-inventory.php [--deep]');
    // Operator CLI deliberately allows a higher still bounded file budget.
    $deep=($argv[1]??null)==='--deep';
    echo splitSyncJson(splitInventoryBuild($deep,8589934592,300))."\n";
}catch(Throwable $error){fwrite(STDERR,"Bestandsprüfung fehlgeschlagen: ".($error instanceof InvalidArgumentException?$error->getMessage():'Instanz oder Daten nicht prüfbar.')."\n");exit(1);}

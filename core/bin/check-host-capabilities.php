<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../app/split-sqlite-capabilities.php';
try {
    if ($argc===2 && $argv[1]==='--sqlite-only') {
        $sqlite=splitSqliteCapabilities();
        echo json_encode(['php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'sqlite'=>$sqlite,
            'cli_candidates'=>splitSqliteInterpreterCandidates()],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
        exit($sqlite['ready'] ? 0 : 2);
    }
    if ($argc!==1) throw new InvalidArgumentException('Nur --sqlite-only ist als Argument erlaubt.');
    require_once __DIR__.'/../app/split-public-delivery.php';
    $result=splitDeliveryHostScan(true);
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    exit($result['sqlite_ready'] ? 0 : 2);
} catch(Throwable $error) {fwrite(STDERR,"Hostprüfung nicht möglich. Instanzeinrichtung prüfen.\n");exit(1);}

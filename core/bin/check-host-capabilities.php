<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../app/split-public-delivery.php';
try {
    if ($argc!==1) throw new InvalidArgumentException('Keine Argumente erlaubt.');
    $result=splitDeliveryHostScan(true);
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $error) {fwrite(STDERR,"Hostprüfung nicht möglich. Instanzeinrichtung prüfen.\n");exit(1);}

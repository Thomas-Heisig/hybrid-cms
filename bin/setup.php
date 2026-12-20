<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../app/starter.php';

try {
    $driver = $argc === 3 ? $argv[2] : 'sqlite';
    if ($argc < 2 || $argc > 3 || trim($argv[1]) === '' || strlen($argv[1]) > 120 || !mb_check_encoding($argv[1],'UTF-8') ||
        !in_array($driver,['sqlite','json','mysql'],true)) {
        throw new InvalidArgumentException('Aufruf: php bin/setup.php "Name der neuen Website" [sqlite|json|mysql]');
    }
    starterSetup(trim($argv[1]),$driver);
    echo "Leerer Speicher angelegt ($driver). Jetzt ein eigenes Administrator-Passwort setzen.\n";
} catch (PDOException) {
    fwrite(STDERR,"SQL-Speicher nicht eingerichtet. Erreichbarkeit, Berechtigungen und leeres Datenbankziel prüfen.\n");
    exit(1);
} catch (InvalidArgumentException | RuntimeException $error) {
    fwrite(STDERR,$error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Die Einrichtung konnte nicht abgeschlossen werden.\n");
    exit(1);
}

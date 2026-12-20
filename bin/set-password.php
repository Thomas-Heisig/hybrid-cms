<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/starter.php';

try {
    $store = starter_storage();
    echo 'Administrator-Passwort (mindestens 12 Zeichen, Eingabe sichtbar): ';
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password) < 12 ||
        strlen($password) > 72 || str_contains($password, "\0")) {
        throw new RuntimeException('Das Passwort muss mindestens 12 Zeichen und höchstens 72 UTF-8-Bytes umfassen.');
    }
    echo 'Passwort wiederholen: ';
    if ($password !== rtrim((string) fgets(STDIN), "\r\n")) {
        throw new RuntimeException('Die Passwörter stimmen nicht überein.');
    }
    $store->setPassword(password_hash($password,PASSWORD_DEFAULT));
    echo "Administrator-Passwort gespeichert.\n";
} catch (PDOException) {
    fwrite(STDERR,"Passwort konnte nicht im konfigurierten SQL-Speicher gesetzt werden.
");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage() . PHP_EOL);
    exit(1);
}

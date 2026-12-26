<?php
declare(strict_types=1);

const SPLIT_LOGIN_WINDOW_SECONDS = 600;
const SPLIT_LOGIN_WINDOW_LIMIT = 10;
const SPLIT_LOGIN_CLIENT_LIMIT = 10000;

function splitLoginThrottle(string $siteId, string $address, int $now): int
{
    $packedAddress = @inet_pton($address);
    if ($packedAddress === false || $now < 0) {
        throw new SplitRuntimeException('Die Anmeldeadresse ist nicht verfügbar.');
    }
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    if (is_link($state) || !is_dir($state)) {
        throw new SplitRuntimeException('Das Laufzeitverzeichnis ist nicht verfügbar.');
    }
    $path = $state . DIRECTORY_SEPARATOR . 'login-throttle.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Der Anmeldeschutz ist nicht verfügbar.');
    }

    $previousMask = umask(0077);
    try {
        $database = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $database->exec('PRAGMA busy_timeout = 5000');
        $database->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $database->query('PRAGMA user_version')->fetchColumn();
            if ($version === 0) {
                $tables = (int) $database->query(
                    "SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'"
                )->fetchColumn();
                if ($tables !== 0) {
                    throw new SplitRuntimeException('Die Datenbank des Anmeldeschutzes ist ungültig.');
                }
                $database->exec(
                    'CREATE TABLE login_windows (client_key TEXT PRIMARY KEY NOT NULL, '
                    . 'window_start INTEGER NOT NULL, attempts INTEGER NOT NULL) WITHOUT ROWID'
                );
                $database->exec('PRAGMA user_version = 1');
            } elseif ($version !== 1) {
                throw new SplitRuntimeException('Die Version des Anmeldeschutzes wird nicht unterstützt.');
            }

            $delete = $database->prepare('DELETE FROM login_windows WHERE window_start <= :expired');
            $delete->execute(['expired' => $now - SPLIT_LOGIN_WINDOW_SECONDS]);
            $key = hash('sha256', $siteId . "\0" . $packedAddress);
            $query = $database->prepare(
                'SELECT window_start, attempts FROM login_windows WHERE client_key = :client'
            );
            $query->execute(['client' => $key]);
            $window = $query->fetch();
            $query->closeCursor();
            if (is_array($window) && (int) $window['attempts'] >= SPLIT_LOGIN_WINDOW_LIMIT) {
                $retryAfter = max(1, (int) $window['window_start'] + SPLIT_LOGIN_WINDOW_SECONDS - $now);
                $database->exec('COMMIT');
                return $retryAfter;
            }
            if ($window === false) {
                $count = (int) $database->query('SELECT COUNT(*) FROM login_windows')->fetchColumn();
                if ($count >= SPLIT_LOGIN_CLIENT_LIMIT) {
                    $database->exec('COMMIT');
                    return SPLIT_LOGIN_WINDOW_SECONDS;
                }
                $insert = $database->prepare(
                    'INSERT INTO login_windows (client_key, window_start, attempts) VALUES (:client, :start, 1)'
                );
                $insert->execute(['client' => $key, 'start' => $now]);
            } else {
                $update = $database->prepare(
                    'UPDATE login_windows SET attempts = attempts + 1 WHERE client_key = :client'
                );
                $update->execute(['client' => $key]);
            }
            $database->exec('COMMIT');
            return 0;
        } catch (Throwable $error) {
            $database->exec('ROLLBACK');
            throw $error;
        }
    } finally {
        umask($previousMask);
    }
}

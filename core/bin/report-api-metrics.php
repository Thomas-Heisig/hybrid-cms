<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}
if ($argc < 2) {
    fwrite(STDERR, "Aufruf: php core/bin/report-api-metrics.php [--since=UTC] [--until=UTC] <PHP-Fehlerprotokoll> [...]\n");
    exit(2);
}

function validMetricTime(string $value): bool
{
    $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    return $time !== false && $time->format('Y-m-d\TH:i:s\Z') === $value;
}

try {
    $paths = [];
    $since = null;
    $until = null;
    foreach (array_slice($argv, 1) as $argument) {
        if (str_starts_with($argument, '--since=')) {
            $value = substr($argument, 8);
            if ($since !== null || !validMetricTime($value)) {
                throw new InvalidArgumentException('Ungültiger oder wiederholter --since-Zeitpunkt.');
            }
            $since = $value;
        } elseif (str_starts_with($argument, '--until=')) {
            $value = substr($argument, 8);
            if ($until !== null || !validMetricTime($value)) {
                throw new InvalidArgumentException('Ungültiger oder wiederholter --until-Zeitpunkt.');
            }
            $until = $value;
        } elseif (str_starts_with($argument, '--')) {
            throw new InvalidArgumentException('Unbekannte Berichtsoption.');
        } else {
            $paths[] = $argument;
        }
    }
    if ($paths === [] || ($since !== null && $until !== null && $since >= $until)) {
        throw new InvalidArgumentException('Mindestens ein Protokoll und ein gültiges Zeitfenster sind erforderlich.');
    }
    $count = 0;
    $notModified = 0;
    $clientErrors = 0;
    $serverErrors = 0;
    $slow = 0;
    $duration = 0.0;
    $queryCount = 0;
    $slowQueries = 0;
    $queryDuration = 0.0;
    $seenPaths = [];
    $seenFiles = [];
    foreach ($paths as $path) {
        $resolved = realpath($path);
        if ($resolved === false || is_link($path) || !is_file($resolved) || !is_readable($resolved)) {
            throw new RuntimeException('Das Protokoll ist nicht als lesbare reguläre Datei verfügbar: ' . $path);
        }
        $pathKey = PHP_OS_FAMILY === 'Windows' ? strtolower($resolved) : $resolved;
        if (isset($seenPaths[$pathKey])) {
            throw new InvalidArgumentException('Ein Protokoll wurde mehrfach angegeben: ' . $path);
        }
        $seenPaths[$pathKey] = true;
        $file = fopen($resolved, 'rb');
        if ($file === false) {
            throw new RuntimeException('Das Protokoll konnte nicht geöffnet werden: ' . $path);
        }
        try {
            $stat = fstat($file);
            if ($stat === false) {
                throw new RuntimeException('Das Protokoll konnte nicht geprüft werden: ' . $path);
            }
            if ($stat['ino'] !== 0) {
                $fileKey = $stat['dev'] . ':' . $stat['ino'];
                if (isset($seenFiles[$fileKey])) {
                    throw new InvalidArgumentException('Ein Protokoll wurde über mehrere Dateinamen angegeben: ' . $path);
                }
                $seenFiles[$fileKey] = true;
            }
            $lineNumber = 0;
            while (($line = fgets($file, 65537)) !== false) {
                $lineNumber++;
                if (!str_ends_with($line, "\n") && !feof($file)) {
                    throw new RuntimeException('Protokollzeile ist länger als 65536 Bytes: ' . $path . ':' . $lineNumber);
                }
                $marker = strpos($line, 'CMS_API_METRIC ');
                if ($marker === false) {
                    continue;
                }
                $record = json_decode(trim(substr($line, $marker + strlen('CMS_API_METRIC '))), true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($record) || !in_array($record['version'] ?? null, [1, 2], true)
                    || count($record) !== ($record['version'] === 1 ? 4 : 5)
                    || !is_string($record['at'] ?? null) || !validMetricTime($record['at'])
                    || !is_int($record['status'] ?? null) || $record['status'] < 100 || $record['status'] > 599
                    || (!is_int($record['duration_ms'] ?? null) && !is_float($record['duration_ms'] ?? null))
                    || !is_finite((float) $record['duration_ms']) || $record['duration_ms'] < 0
                    || $record['duration_ms'] > 86400000) {
                    throw new RuntimeException('Ungültiger API-Metrikeintrag in ' . $path . ':' . $lineNumber);
                }
                if ($record['version'] === 2
                    && (!array_key_exists('published_query_ms', $record)
                        || ($record['published_query_ms'] !== null
                            && ((!is_int($record['published_query_ms']) && !is_float($record['published_query_ms']))
                                || !is_finite((float) $record['published_query_ms'])
                                || $record['published_query_ms'] < 0 || $record['published_query_ms'] > 86400000)))) {
                    throw new RuntimeException('Ungültige Abfragemetrik in ' . $path . ':' . $lineNumber);
                }
                if (($since !== null && $record['at'] < $since) || ($until !== null && $record['at'] >= $until)) {
                    continue;
                }
                if ($record['version'] === 2 && $record['published_query_ms'] !== null) {
                    $queryCount++;
                    $slowQueries += (int) ($record['published_query_ms'] >= 100);
                    $queryDuration += $record['published_query_ms'];
                }
                $count++;
                $notModified += (int) ($record['status'] === 304);
                $clientErrors += (int) ($record['status'] >= 400 && $record['status'] < 500);
                $serverErrors += (int) ($record['status'] >= 500);
                $slow += (int) ($record['duration_ms'] >= 1000);
                $duration += $record['duration_ms'];
            }
            if (!feof($file)) {
                throw new RuntimeException('Das Protokoll konnte nicht vollständig gelesen werden: ' . $path);
            }
        } finally {
            fclose($file);
        }
    }
    echo json_encode([
        'status' => $count === 0 ? 'no_data' : 'ok',
        'requests' => $count,
        'not_modified' => $notModified,
        'not_modified_percent' => $count === 0 ? null : round(100 * $notModified / $count, 2),
        'client_errors' => $clientErrors,
        'server_errors' => $serverErrors,
        'server_error_percent' => $count === 0 ? null : round(100 * $serverErrors / $count, 2),
        'mean_duration_ms' => $count === 0 ? null : round($duration / $count, 2),
        'requests_at_least_1000_ms' => $slow,
        'measured_published_queries' => $queryCount,
        'mean_published_query_ms' => $queryCount === 0 ? null : round($queryDuration / $queryCount, 2),
        'published_queries_at_least_100_ms' => $slowQueries,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'API-Metrikbericht fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

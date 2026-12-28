<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { throw new RuntimeException('Dieses Werkzeug ist ausschließlich für die Kommandozeile bestimmt.'); }
require_once dirname(__DIR__) . '/app/split-backup-paths.php';

// Run the established offline copy / SQLite checks in fresh processes.
// Output is bounded (no media contents or credentials); commands are argument arrays, never shell strings.
function restoreCommand(array $arguments): array
{
    $process = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Offline-Prüfwerkzeug konnte nicht gestartet werden.'); }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Offline-Prüfwerkzeug meldet einen Fehler: ' . trim((string) $err));
    }
    return json_decode((string) $out, true, 16, JSON_THROW_ON_ERROR);
}
function restoreSiteIdentity(string $root): array
{
    $path = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config' . DIRECTORY_SEPARATOR . 'site.json';
    backupCheckedPath($path);
    $json = file_get_contents($path, false, null, 0, 8193);
    if ($json === false || strlen($json) > 8192) { throw new RuntimeException('Website-Identität nicht lesbar.'); }
    $site = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    if (!is_string($site['site_id'] ?? null) || !is_string($site['site_key'] ?? null)) {
        throw new RuntimeException('Website-Identität nicht gültig.');
    }
    return [$site['site_id'], $site['site_key']];
}
function restorePathExists(string $path): bool { return file_exists($path) || is_link($path); }

if (count($argv) < 8 || count($argv) > 11 || !in_array($argv[1], ['prepare','activate'], true)) {
    fwrite(STDERR, "Aufruf: php core/bin/restore-instance-backup.php prepare <Instanz> <Sicherung> <neue-Testkopie> --confirm-stopped --confirm-encrypted-storage --confirm-private-target\n"
        . "        php core/bin/restore-instance-backup.php activate <Instanz> <Sicherung> <neuer-Rollbackpfad> --confirm-stopped --confirm-encrypted-storage --confirm-private-target --confirm-application-tested --confirm-full-state [--confirm-reviewed-warnings]\n");
    exit(2);
}
$mode = $argv[1];
$expectedFlags = ['--confirm-stopped', '--confirm-encrypted-storage', '--confirm-private-target'];
if ($mode === 'activate') { $expectedFlags = [...$expectedFlags,'--confirm-application-tested','--confirm-full-state']; }
if (array_slice($argv,5) !== $expectedFlags && !($mode === 'activate' && array_slice($argv,5) === [...$expectedFlags,'--confirm-reviewed-warnings'])) { fwrite(STDERR, "Erforderliche Bestätigungen fehlen.\n"); exit(2); }
$stage = null;
$rollback = null;
$originalMoved = false;
try {
    $live = realpath($argv[2]); $backup = realpath($argv[3]); $targetParent = realpath(dirname($argv[4]));
    $targetName = basename($argv[4]);
    if ($live === false || $backup === false || $targetParent === false || $targetName === ''
        || in_array($targetName, ['.','..'], true) || is_link($argv[2]) || is_link($argv[3]) || is_link(dirname($argv[4]))) {
        throw new InvalidArgumentException('Eingabe- oder Zielpfad ungültig.');
    }
    backupCheckedPath($live); backupCheckedPath($backup); backupCheckedPath($targetParent);
    $target = $targetParent . DIRECTORY_SEPARATOR . $targetName;
    if (backupContainsPath($live,$backup) || backupContainsPath($backup,$live)
        || backupContainsPath($live,$target) || backupContainsPath($target,$live)
        || backupContainsPath($backup,$target) || backupContainsPath($target,$backup)
        || restorePathExists($target) || restorePathExists($target . '.incomplete') || restorePathExists($backup . '.incomplete')) {
        throw new InvalidArgumentException('Instanz, vollständige Sicherung und neues Ziel müssen strikt getrennt sein.');
    }
    backupCheckLayout($live); backupCheckLayout($backup);
    if (restoreSiteIdentity($live) !== restoreSiteIdentity($backup)) { throw new RuntimeException('Sicherung gehört zu einer anderen Website.'); }
    if ($mode === 'activate') {
        if (backupComparePath(dirname($live)) !== backupComparePath($targetParent)) {
            throw new RuntimeException('Rollbackpfad muss neben der Instanz liegen, damit kein dateiweises Überschreiben stattfindet.');
        }
        if (restorePathExists($live . DIRECTORY_SEPARATOR . '.git') || restorePathExists($backup . DIRECTORY_SEPARATOR . '.git')) {
            throw new RuntimeException('Aktivierung in einem Git-Arbeitsverzeichnis ist nicht erlaubt.');
        }
        $cwd = getcwd();
        if ($cwd !== false && backupContainsPath($live, realpath($cwd) ?: $cwd)) {
            throw new RuntimeException('Aktivierung von einem Arbeitsverzeichnis außerhalb der Zielinstanz starten.');
        }
        $rollback = $target;
        $stage = $targetParent . DIRECTORY_SEPARATOR . '.restore-stage-' . bin2hex(random_bytes(12));
    } else { $stage = $target; }
    $copy = restoreCommand([__DIR__ . '/create-instance-backup.php',$backup,$stage,
        '--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target']);
    if (($copy['status'] ?? '') !== 'copied_and_compared') { throw new RuntimeException('Sicherungskopie nicht verifiziert.'); }
    $check = restoreCommand([__DIR__ . '/check-restored-instance.php',$live,$stage,'--confirm-isolated-copy','--confirm-offline']);
    if (!in_array($check['status'] ?? '', ['checks_passed','checks_passed_with_warnings'],true)) {
        throw new RuntimeException('Wiederherstellungsprüfung nicht erfolgreich.');
    }
    if ($mode === 'prepare') {
        echo json_encode(['status'=>'prepared_not_activated','path'=>$stage,'copy'=>$copy,'check'=>$check], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    if ($check['status'] !== 'checks_passed' && !in_array('--confirm-reviewed-warnings', $argv, true)) { throw new RuntimeException('Offene Prüfhinweise verhindern Aktivierung; Testkopie prüfen und gegebenenfalls geprüfte Warnungen gesondert bestätigen.'); }
    // Do not change files inside the live root. Rename the entire prepared sibling, retaining the original.
    if (restorePathExists($rollback) || !rename($live,$rollback)) { throw new RuntimeException('Original konnte nicht in den Rollbackpfad verschoben werden.'); }
    $originalMoved = true;
    if (!rename($stage,$live)) { throw new RuntimeException('Sicherung konnte nicht als Instanz aktiviert werden.'); }
    $originalMoved = false;
    echo json_encode(['status'=>'activated_original_retained','rollback'=>$rollback,'copy'=>$copy,'check'=>$check], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $error) {
    if ($originalMoved && $rollback !== null && isset($live) && !restorePathExists($live)) {
        if (rename($rollback,$live)) {
            $originalMoved = false;
            fwrite(STDERR, "Original nach fehlgeschlagenem Austausch zurückverschoben.\n");
        }
    }
    fwrite(STDERR, 'Wiederherstellung fehlgeschlagen: ' . $error->getMessage() . "\n");
    if ($originalMoved) { fwrite(STDERR, 'WARTUNG beibehalten; Original liegt unverändert unter: ' . $rollback . "\n"); }
    if ($stage !== null && restorePathExists($stage)) { fwrite(STDERR, 'Testkopie bleibt separat erhalten: ' . $stage . "\n"); }
    exit(1);
}

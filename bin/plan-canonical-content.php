<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/canonical-editorial-migration.php';
use function HybridCms\CanonicalEditorialMigration\plan;
try {
    $source=$argv[1]??'';
    if ($source==='' || !is_file($source)) { throw new InvalidArgumentException('Aufruf: php bin/plan-canonical-content.php <native-backup.json> [neue-private-plandatei.json]'); }
    $raw=file_get_contents($source);
    if (!is_string($raw)) { throw new RuntimeException('Sicherung nicht lesbar.'); }
    $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    $result=plan($data['data']??$data);
    $summary=$result['counts']+['native_roundtrip_verified'=>$result['native_roundtrip_verified'],'cutover_allowed'=>false];
    echo json_encode($summary,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
    if (!$result['native_roundtrip_verified']||$result['issues']!==[]) { exit(2); }
    if (isset($argv[2])) {
        $target=$argv[2];$parent=realpath(dirname($target));$public=realpath(dirname(__DIR__).'/public');
        if ($parent===false||($public!==false&&($parent===$public||str_starts_with($parent,$public.DIRECTORY_SEPARATOR)))
            || !str_ends_with(strtolower($target),'.json')||is_link($target)) {
            throw new InvalidArgumentException('Neues privates JSON-Ziel erforderlich.');
        }
        umask(0077);
        $fp=@fopen($target,'xb');
        if ($fp===false) { throw new RuntimeException('Zieldatei darf noch nicht existieren.'); }
        try {
            $bytes=json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $left=strlen($bytes);$written=0;
            while ($written<$left) {
                $n=fwrite($fp,substr($bytes,$written,65536));
                if (!is_int($n)||$n<1) { throw new RuntimeException('Plan konnte nicht vollständig geschrieben werden.'); }
                $written+=$n;
            }
            if (!fflush($fp)) { throw new RuntimeException('Plan konnte nicht synchronisiert werden.'); }
        } catch (Throwable $e) { fclose($fp);@unlink($target);throw $e; }
        fclose($fp);
    }
} catch (Throwable $e) {
    // Never print private native content or full exceptions.
    fwrite(STDERR,"Kanonischer Migrationsplan fehlgeschlagen: ".$e->getMessage()."\n"); exit(1);
}

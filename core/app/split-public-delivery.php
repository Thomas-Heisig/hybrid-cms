<?php
declare(strict_types=1);

require_once __DIR__ . '/split-runtime.php';
require_once __DIR__ . '/split-site-config.php';
require_once __DIR__ . '/split-sqlite-capabilities.php';

/** A preference, never a command to disable the installed dynamic PHP site. */
function splitDeliveryDefaults(): array
{
    return ['schema_version'=>1, 'site_id'=>splitSiteConfig()['site_id'], 'mode'=>'dynamic',
        'html_cache'=>['enabled'=>false, 'ttl_seconds'=>300]];
}

function splitDeliveryValidate(mixed $value): array
{
    $site = splitSiteConfig()['site_id'];
    if (!is_array($value) || count($value) !== 4 || array_diff(array_keys($value), ['schema_version','site_id','mode','html_cache']) !== []
        || ($value['schema_version'] ?? null) !== 1 || ($value['site_id'] ?? null) !== $site
        || !in_array($value['mode'] ?? null, ['dynamic','hybrid','static'], true)
        || !is_array($value['html_cache'] ?? null) || count($value['html_cache']) !== 2
        || array_diff(array_keys($value['html_cache']), ['enabled','ttl_seconds']) !== []
        || !is_bool($value['html_cache']['enabled'] ?? null) || !is_int($value['html_cache']['ttl_seconds'] ?? null)
        || $value['html_cache']['ttl_seconds'] < 30 || $value['html_cache']['ttl_seconds'] > 900
        || ($value['mode'] !== 'hybrid' && $value['html_cache']['enabled'])) {
        throw new InvalidArgumentException('Ungültige Betriebsart oder Cache-Einstellung.');
    }
    return ['schema_version'=>1,'site_id'=>$site,'mode'=>$value['mode'], 'html_cache'=>[
        'enabled'=>$value['html_cache']['enabled'],'ttl_seconds'=>$value['html_cache']['ttl_seconds']]];
}

/** Invalid imported settings are no permission to cache or deactivate anything. */
function splitDeliveryState(): array
{
    $path = splitSiteConfigFile('public-delivery.json');
    $defaults = splitDeliveryDefaults();
    if (is_link($path)) throw new SplitRuntimeException('Verlinkte Betriebskonfiguration wird verweigert.');
    if (!file_exists($path)) return ['settings'=>$defaults,'valid'=>true,'present'=>false,'revision'=>hash('sha256','absent')];
    if (!is_file($path) || !is_readable($path) || filesize($path) > 8192) throw new SplitRuntimeException('Betriebskonfiguration nicht verfügbar.');
    $raw = file_get_contents($path, false, null, 0, 8193);
    if (!is_string($raw) || strlen($raw) > 8192) throw new SplitRuntimeException('Betriebskonfiguration nicht verfügbar.');
    try { $settings = splitDeliveryValidate(json_decode($raw,true,8,JSON_THROW_ON_ERROR)); $valid = true; }
    catch (JsonException|InvalidArgumentException) { $settings = $defaults; $valid = false; }
    return ['settings'=>$settings,'valid'=>$valid,'present'=>true,'revision'=>hash('sha256',$raw)];
}

function splitDeliveryStateDirectory(): ?string
{
    $root = splitRuntimeRoot();
    $private = $root . DIRECTORY_SEPARATOR . 'private';
    $state = $private . DIRECTORY_SEPARATOR . 'state';
    return is_dir($state) && !is_link($private) && !is_link($state) && realpath($private) === $private
        && realpath($state) === $state ? $state : null;
}

/** No shell commands, remote requests, credentials, PHP info dump or public test files. */
function splitDeliveryProbeFilesystem(string $directory): bool
{
    $token = bin2hex(random_bytes(12));
    $path = $directory . DIRECTORY_SEPARATOR . '.delivery-probe-' . $token;
    $next = $path . '.ok';
    $file = @fopen($path, 'x+b');
    if ($file === false) return false;
    try {
        if (!@flock($file, LOCK_EX) || fwrite($file, 'hybrid-probe') !== 12 || !fflush($file)) return false;
        flock($file, LOCK_UN); fclose($file); $file = null;
        return !file_exists($next) && @rename($path, $next) && @hash_file('sha256',$next) === hash('sha256','hybrid-probe');
    } catch (Throwable) { return false; }
    finally {
        if (is_resource($file)) fclose($file);
        foreach ([$path,$next] as $entry) if (is_file($entry) && !is_link($entry)) @unlink($entry);
    }
}

function splitDeliveryHostScan(bool $probe = false): array
{
    $directory = splitDeliveryStateDirectory();
    $config = dirname(splitSiteConfigFile('public-delivery.json'));
    $functions = function_exists('hash_file') && function_exists('flock') && function_exists('rename') && function_exists('fopen');
    $sqliteRuntime = splitSqliteCapabilities();
    $sqlite = $sqliteRuntime['available'];
    $databaseReady = false;
    try { $databaseReady = (int)splitContentDatabase()->query('SELECT 1')->fetchColumn() === 1
            && (int)splitCmsDatabase()->query('SELECT 1')->fetchColumn() === 1; }
    catch (Throwable) { /* Report capabilities only, not host paths or errors. */ }
    $writeReady = $directory !== null && is_writable($directory) && is_writable($config);
    $free = $directory === null ? false : @disk_free_space($directory);
    $spaceReady = is_float($free) || is_int($free) ? $free >= 64 * 1024 * 1024 : false;
    $probeResult = $probe && $writeReady && $functions ? splitDeliveryProbeFilesystem($directory) : null;
    if ($probe && (!$writeReady || !$functions)) $probeResult = false;
    $phpReady = PHP_VERSION_ID >= 80300;
    $cacheCode = is_file(__DIR__ . '/split-public-html-cache.php') && !is_link(__DIR__ . '/split-public-html-cache.php');
    // Cache availability means the relevant runtime gates are present. No host configuration is changed.
    $compatibility = file_exists(splitRuntimeRoot().'/private/config/trusted-presentation.json') || is_link(splitRuntimeRoot().'/private/config/trusted-presentation.json');
    $existingCacheDir = $directory === null ? null : $directory.DIRECTORY_SEPARATOR.'public-html-cache';
    $cacheDirectorySafe = $existingCacheDir!==null && !is_link($existingCacheDir) && (!file_exists($existingCacheDir) || (is_dir($existingCacheDir) && realpath($existingCacheDir)===$existingCacheDir && is_writable($existingCacheDir) && (PHP_OS_FAMILY==='Windows'||((fileperms($existingCacheDir)?:0)&0077)===0)));
    $cacheReady = !$compatibility && $cacheDirectorySafe && $cacheCode && $phpReady && $sqliteRuntime['ready'] && $databaseReady && $writeReady && $spaceReady && $functions && $probeResult !== false;
    return [
        'php'=>PHP_VERSION,'sapi'=>PHP_SAPI,'php_ready'=>$phpReady,'sqlite'=>$sqlite,'sqlite_version'=>$sqliteRuntime['version'],'sqlite_minimum'=>$sqliteRuntime['minimum'],
        'sqlite_version_ready'=>$sqliteRuntime['version_ready'],'sqlite_json'=>$sqliteRuntime['json'],'sqlite_upsert'=>$sqliteRuntime['upsert'],
        'sqlite_window'=>$sqliteRuntime['window'],'sqlite_foreign_keys'=>$sqliteRuntime['foreign_keys'],'sqlite_ready'=>$sqliteRuntime['ready'],
        'cli_candidates'=>splitSqliteInterpreterCandidates(),'databases'=>$databaseReady,
        'gd'=>extension_loaded('gd'),'webp'=>function_exists('imagewebp'),'avif'=>function_exists('imageavif'),
        'dom'=>extension_loaded('dom'),'mbstring'=>extension_loaded('mbstring'),'zip'=>extension_loaded('zip'),
        'finfo'=>extension_loaded('fileinfo'),'zlib'=>extension_loaded('zlib'),'write_ready'=>$writeReady,
        'space_ready'=>$spaceReady,'disk_free_mib'=>is_float($free)||is_int($free) ? (int)floor($free/1048576) : null,
        'atomic_probe'=>$probeResult,'file_functions'=>$functions,'cache_code'=>$cacheCode,'cache_ready'=>$cacheReady,'cache_directory_safe'=>$cacheDirectorySafe,'compatibility_bypass'=>$compatibility,
        'static_export_code'=>is_file(ROOT . '/tools/export-static.py') && !is_link(ROOT . '/tools/export-static.py'),
        'cli_php'=>PHP_SAPI === 'cli' ? true : null,
        'external_build_required'=>true, // The public host may differ; PHP/Python CLI availability cannot be proved from web PHP.
    ];
}

function splitSaveDeliverySettings(array $value, string $revision, string $actorId): void
{
    $settings = splitDeliveryValidate($value);
    if (preg_match('/\A[a-f0-9]{64}\z/D',$revision)!==1) throw new InvalidArgumentException('Ungültiger Bearbeitungsstand.');
    $site = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase(); splitAssertAdminActor($cms, $site, $actorId);
    if ($settings['html_cache']['enabled'] && !splitDeliveryHostScan(true)['cache_ready']) {
        throw new InvalidArgumentException('Live-Cache auf diesem Host nicht bestätigt. Dynamischen Betrieb verwenden.');
    }
    $path = splitSiteConfigFile('public-delivery.json');
    splitAtomicSiteConfigUpdate($path,'public-delivery',static function () use ($settings,$revision): ?string {
        $current=splitDeliveryState();
        if (!hash_equals($current['revision'],$revision)) throw new InvalidArgumentException('Betriebseinstellungen geändert. Bitte neu laden.');
        if ($current['valid'] && $current['settings']===$settings) return null;
        return json_encode($settings,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    },static function () use ($settings,$site,$cms,$actorId): void {
        splitRecordAudit($cms,$site,$actorId,'delivery.settings_changed','site',$site,
            ['mode'=>$settings['mode'],'cache_enabled'=>$settings['html_cache']['enabled'],'ttl_seconds'=>$settings['html_cache']['ttl_seconds']],gmdate('Y-m-d\TH:i:s\Z'));
    });
}

/** Installation-local hash checks; authenticity needs a separately trusted expected digest. */
function splitDeliveryReleasePathAllowed(string $path): bool
{
    if (strlen($path)>256 || preg_match('~(?:^|/)\.{1,2}(?:/|$)~D',$path)===1) return false;
    return preg_match('~\Acore/(?:app/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.php|bin/[A-Za-z0-9._-]+\.php|admin/[A-Za-z0-9._-]+\.(?:css|js)|config/(?:core-release\.json|plugins/(?:manifests/)?[A-Za-z0-9._-]+\.json)|database/schema/[A-Za-z0-9._-]+\.sql|themes/[a-z0-9-]+/(?:manifest\.json|release\.json|theme\.css))\z~D',$path)===1
        || preg_match('~\Apublic/(?:[A-Za-z0-9_-]+\.php|\.htaccess|assets/[A-Za-z0-9_-]+\.(?:css|js|png|svg|webp)|assets/design/[A-Za-z0-9_-]+\.webp)\z~D',$path)===1
        || preg_match('~\Atools/[A-Za-z0-9_-]+\.(?:php|py|ps1)\z~D',$path)===1;
}

function splitDeliveryReadReleaseFile(string $filename): ?string
{
    $path=splitRuntimeRoot().DIRECTORY_SEPARATOR.$filename;
    if (is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>2097152) return null;
    $raw=@file_get_contents($path,false,null,0,2097153);
    return is_string($raw)&&strlen($raw)<=2097152 ? $raw : null;
}

function splitDeliveryReleaseCheck(?string $expectedCommit = null, ?string $expectedManifestHash = null): array
{
    if (($expectedCommit!==null&&preg_match('/\A[a-f0-9]{40}\z/D',$expectedCommit)!==1)
        || ($expectedManifestHash!==null&&preg_match('/\A[a-f0-9]{64}\z/D',$expectedManifestHash)!==1)) throw new InvalidArgumentException('Erwartete SHA-Werte sind ungültig.');
    $result=['valid'=>false,'source_commit'=>null,'manifest_sha256'=>null,'trusted_expected_hash'=>false,'checked'=>0,'total'=>0,'issues'=>[],'checked_at'=>gmdate('Y-m-d\TH:i:s\Z')];
    $manifestRaw=splitDeliveryReadReleaseFile('split-program-manifest.json');
    $releaseRaw=splitDeliveryReadReleaseFile('release-manifest.json');
    if ($manifestRaw===null||$releaseRaw===null) { $result['issues'][]='Programm- oder Release-Manifest fehlt oder ist nicht lesbar.'; return $result; }
    $result['manifest_sha256']=hash('sha256',$manifestRaw);
    try { $manifest=json_decode($manifestRaw,true,12,JSON_THROW_ON_ERROR); $release=json_decode($releaseRaw,true,8,JSON_THROW_ON_ERROR); }
    catch (JsonException) { $result['issues'][]='Manifest enthält ungültiges JSON.'; return $result; }
    $commit=$manifest['source_commit']??null;
    if (!is_array($manifest)||!is_array($release)||($manifest['format']??null)!=='hybrid-cms-split-program'
        || !is_string($commit)||preg_match('/\A[a-f0-9]{40}\z/D',$commit)!==1
        || ($release['coreSourceCommit']??null)!==$commit||($release['coreSourceRepository']??null)!=='https://github.com/Thomas-Heisig/hybrid-cms'
        || ($manifest['schema_version']??null)!==5||($release['schemaVersion']??null)!==5
        || !is_array($manifest['files']??null)||count($manifest['files'])<1||count($manifest['files'])>2000) {
        $result['issues'][]='Release-Identität, Programmformat oder Schema stimmt nicht.'; return $result;
    }
    foreach (['core/app/split-runtime.php','core/bin/initialize-split-databases.php','core/database/schema/content-v5.sql','public/index.php','public/admin.php','public/.htaccess'] as $required) {
        if (!isset($manifest['files'][$required])) { $result['issues'][]='Pflichtdatei nicht im Manifest: '.$required; return $result; }
    }
    $result['source_commit']=$commit; $result['total']=count($manifest['files']);
    if ($expectedCommit!==null && !hash_equals($expectedCommit,$commit)) $result['issues'][]='Core-Commit weicht von der erwarteten Freigabe ab.';
    if ($expectedManifestHash!==null) {
        $result['trusted_expected_hash']=hash_equals($expectedManifestHash,$result['manifest_sha256']);
        if (!$result['trusted_expected_hash']) $result['issues'][]='Manifest-Hash weicht von der extern vorgegebenen Freigabe ab.';
    }
    $root=splitRuntimeRoot(); $bytes=0;
    foreach ($manifest['files'] as $relative=>$entry) {
        if (!is_string($relative)||!splitDeliveryReleasePathAllowed($relative)||!is_array($entry)||!is_int($entry['bytes']??null)
            ||$entry['bytes']<0||$entry['bytes']>134217728||!is_string($entry['sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$entry['sha256'])!==1) {
            $result['issues'][]='Ungültiger oder nicht zulässiger Manifest-Dateieintrag.'; continue;
        }
        $bytes+=$entry['bytes']; if ($bytes>536870912) { $result['issues'][]='Prüfbudget überschritten.'; break; }
        $file=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative);
        $resolved=realpath($file);
        if ($resolved!==$file||is_link($file)||!is_file($file)||!is_readable($file)||filesize($file)!==$entry['bytes']) {
            $result['issues'][]='Fehlt oder Dateigröße weicht ab: '.$relative; continue;
        }
        $digest=@hash_file('sha256',$file);
        if (!is_string($digest)||!hash_equals($entry['sha256'],$digest)) { $result['issues'][]='Hashabweichung: '.$relative; continue; }
        $result['checked']++;
    }
    $metadataPath='core/config/core-release.json';
    if (isset($manifest['files'][$metadataPath]) || file_exists($root.DIRECTORY_SEPARATOR.$metadataPath) || is_link($root.DIRECTORY_SEPARATOR.$metadataPath)) {
        require_once __DIR__.'/split-cms-version.php';
        $raw=splitDeliveryReadReleaseFile($metadataPath);
        $meta=is_string($raw)&&strlen($raw)<=1024 ? json_decode($raw,true,8) : null;
        if (!isset($manifest['files'][$metadataPath]) || !splitCmsReleaseMetadataMatches($meta,$release['coreVersion']??null))
            $result['issues'][]='Deklarierte Core-Release-Version stimmt nicht mit dem Manifest überein.';
    }
    $result['valid']=$result['issues']===[]&&$result['checked']===$result['total'];
    return $result;
}
